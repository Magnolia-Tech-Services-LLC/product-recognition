<?php
/**
 * Certain-queue (100% open suggestions) logic, pure helpers only: no database, no ResourceSpace.
 * Standalone selfcheck: scripts/product_recognition_selfcheck_certain_queue.php.
 *
 * A displayed 100% row leaves the review queue only once it is actually accepted (state='accepted'
 * and the resource carries the product tag). Until then — including when certain-accept skips it,
 * is denied edit access, fails, or finds no Super Admin user — it stays open and visible (#6).
 */

include_once __DIR__ . '/product_recognition_identity.php';

/**
 * WHERE predicate for open review-queue rows (one `?` placeholder: the product field ref).
 *
 * Whole-image rows leave the queue only once state <> 'open' or the resource already has a node
 * on the product field. Never pre-hide open 100% rows before they are accepted (#6).
 * Crop-keyed rows (region_index IS NOT NULL) stay visible even once another bag has a Name (#11).
 */
function pr_open_suggestions_where_sql(): string
{
    return "s.state = 'open'
            AND (s.region_index IS NOT NULL OR NOT EXISTS (
                  SELECT 1 FROM resource_node rn
                    JOIN node mn ON mn.ref = rn.node AND mn.resource_type_field = ?
                   WHERE rn.resource = s.resource))";
}

/**
 * Empty stats structure returned by pr_certain_run() and pr_accept_certain_open_suggestions().
 *
 * @return array{accepted:int,tagged:int,kept:int,gone:int,skipped_never:int,skipped_non_leaf:int,no_super_admin:int,denied:int,failed:int,other:int,user:int}
 */
function pr_certain_empty_stats(): array
{
    return [
        'accepted' => 0,
        'tagged' => 0,
        'kept' => 0,
        'gone' => 0,
        'skipped_never' => 0,
        'skipped_non_leaf' => 0,
        'no_super_admin' => 0,
        'denied' => 0,
        'failed' => 0,
        'other' => 0,
        'user' => 0,
    ];
}

/**
 * Filter candidate 100% open rows and accept each eligible one through $accept.
 *
 * Pure over its callbacks so the standalone selfcheck can exercise every branch (accept, tagged,
 * keep, gone, never-auto-apply, non-leaf, no Super Admin, denied, failed, dry-run) without a DB.
 *
 * @param list<array{ref:mixed,model_node:mixed,confidence:mixed}> $rows
 * @param callable(int):bool $is_leaf
 * @param array<int,true> $never_nodes
 * @param callable():int $find_user
 * @param callable(int,int):string $accept
 * @param (callable(int):void)|null $on_progress
 * @return array{accepted:int,tagged:int,kept:int,gone:int,skipped_never:int,skipped_non_leaf:int,no_super_admin:int,denied:int,failed:int,other:int,user:int}
 */
function pr_certain_run(
    array $rows,
    callable $is_leaf,
    array $never_nodes,
    bool $dry_run,
    callable $find_user,
    callable $accept,
    ?callable $on_progress = null
): array {
    $stats = pr_certain_empty_stats();
    $todo = [];
    foreach ($rows as $row) {
        if (!pr_confidence_displays_as_100((float)$row['confidence'])) {
            continue;
        }
        $node = (int)$row['model_node'];
        if (!$is_leaf($node)) {
            $stats['skipped_non_leaf']++;
            continue;
        }
        if (isset($never_nodes[$node])) {
            $stats['skipped_never']++;
            continue;
        }
        $todo[] = (int)$row['ref'];
    }
    if ($dry_run) {
        $stats['accepted'] = count($todo);
        return $stats;
    }
    if ($todo === []) {
        return $stats;
    }
    $user = (int)$find_user();
    $stats['user'] = $user;
    if ($user <= 0) {
        $stats['no_super_admin'] = count($todo);
        return $stats;
    }
    $done = 0;
    foreach ($todo as $suggestion) {
        $status = (string)$accept($suggestion, $user);
        if ($status === 'accepted') {
            $stats['accepted']++;
        } elseif ($status === 'tagged') {
            $stats['tagged']++;
        } elseif ($status === 'keep') {
            $stats['kept']++;
        } elseif ($status === 'gone') {
            $stats['gone']++;
        } elseif ($status === 'denied') {
            $stats['denied']++;
        } elseif ($status === 'failed') {
            $stats['failed']++;
        } else {
            $stats['other']++;
        }
        $done++;
        if ($on_progress !== null) {
            $on_progress($done);
        }
    }
    return $stats;
}

/**
 * Number of 100% open rows that could not be accepted (and stay visible in review).
 * Excludes intentionally withheld never-auto-apply rows (skipped_never) and already-resolved
 * rows (kept, gone).
 */
function pr_certain_failed_count(array $stats): int
{
    return (int)($stats['no_super_admin'] ?? 0)
        + (int)($stats['denied'] ?? 0)
        + (int)($stats['failed'] ?? 0)
        + (int)($stats['skipped_non_leaf'] ?? 0)
        + (int)($stats['other'] ?? 0);
}

/**
 * One-line failure note when any 100% row was left unaccepted; null on a clean pass.
 */
function pr_certain_failure_note(array $stats): ?string
{
    $total = pr_certain_failed_count($stats);
    if ($total <= 0) {
        return null;
    }
    $parts = [];
    if ((int)($stats['no_super_admin'] ?? 0) > 0) {
        $parts[] = sprintf('%d skipped (no Super Admin user found)', (int)$stats['no_super_admin']);
    }
    if ((int)($stats['denied'] ?? 0) > 0) {
        $parts[] = sprintf('%d denied edit access', (int)$stats['denied']);
    }
    if ((int)($stats['failed'] ?? 0) > 0) {
        $parts[] = sprintf('%d failed', (int)$stats['failed']);
    }
    if ((int)($stats['skipped_non_leaf'] ?? 0) > 0) {
        $parts[] = sprintf('%d skipped (not a leaf model)', (int)$stats['skipped_non_leaf']);
    }
    if ((int)($stats['other'] ?? 0) > 0) {
        $parts[] = sprintf('%d unexpected status', (int)$stats['other']);
    }
    return sprintf(
        'product_recognition: certain-accept left %d 100%% suggestion(s) open in review (%s).',
        $total,
        implode(', ', $parts)
    );
}

/**
 * Log unaccepted 100% failures to the script log and STDERR so a broken pass is never silent.
 */
function pr_report_certain_failures(array $stats): void
{
    $note = pr_certain_failure_note($stats);
    if ($note === null) {
        return;
    }
    if (function_exists('logScript')) {
        logScript($note);
    } else {
        error_log($note);
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $note . "\n");
    }
}
