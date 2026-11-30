<?php
/**
 * Nightly / CLI region pass (#25): photos with no `product_region` row, or one whose stamp no longer
 * matches the file, get pr_ensure_regions() (studio trim for Ecomm/Studio, /segment for lifestyle -
 * the routing lives there, not here). The planning helpers are pure; standalone selfcheck:
 * scripts/product_recognition_selfcheck_regions_backfill.php.
 */
include_once dirname(__FILE__) . '/product_recognition_view.php';

const PR_REGIONS_BACKFILL_CURSOR = 'product_recognition_regions_backfill_position';
const PR_REGIONS_BACKFILL_STALE_CURSOR = 'product_recognition_regions_backfill_stale_position';

/**
 * The forward lane's share of $limit: the slice minus the stale lane's guaranteed half. The stale lane
 * (rows whose file changed behind the cursor) gets intdiv($limit, 2) plus whatever forward could not use,
 * so a failing stale row can never take the whole slice.
 */
function pr_regions_backfill_forward_limit(int $limit): int
{
    return $limit <= 0 ? 0 : $limit - intdiv($limit, 2);
}

/** Stale lane budget: the slice minus what the forward lane actually found. */
function pr_regions_backfill_stale_limit(int $limit, int $forward_found): int
{
    return max(0, $limit - $forward_found);
}

/**
 * Where a lane's cursor goes after a slice.
 *
 * $queued is the order the lane ran in; $run is the pr_regions_run() result, which says how many were
 * left untried when it stopped. The cursor only advances over refs that were tried (failing ones
 * included, so they are not retried first every night), and never goes backwards. Used for both lanes,
 * each with its own cursor; $lane is that lane's refs.
 *
 * @param list<int> $queued
 * @param list<int> $lane
 * @param array{remaining:int} $run
 */
function pr_regions_backfill_cursor(array $queued, array $lane, int $origin, array $run): int
{
    $tried = array_slice($queued, 0, max(0, count($queued) - (int)$run['remaining']));
    $moved = array_intersect($lane, $tried);
    return $moved === [] ? $origin : max($origin, (int)max($moved));
}

/** One summary line, shared by --regions-backfill and --all. */
function pr_format_regions_backfill_summary(array $s): string
{
    return sprintf(
        'regions %s%d done (%d with products, %d none found, %d no preview yet), skipped %d (unreadable or service down)%s, from %d to %d%s, remaining %d',
        !empty($s['dry_run']) ? 'would scan ' : '',
        (int)($s['done'] ?? 0),
        (int)($s['with_products'] ?? 0),
        (int)($s['none_found'] ?? 0),
        (int)($s['no_preview'] ?? 0),
        (int)($s['skipped'] ?? 0),
        empty($s['stopped']) ? '' : ', STOPPED after ' . PR_REGIONS_MAX_READ_ERRORS . ' in a row',
        (int)($s['resumed_from'] ?? 0),
        (int)($s['last'] ?? 0),
        empty($s['wrapped']) ? '' : ', wrapped',
        (int)($s['remaining'] ?? 0)
    );
}

/**
 * Photos still to scan: eligible (same test as the vector backfill), with no region row or a stale one.
 * "None found" is a row (empty bbox), so it counts as scanned. One `?` inside: the stamp suffix.
 */
function pr_regions_backfill_todo_sql(string $eligible): string
{
    return "FROM resource r LEFT JOIN product_region pr ON pr.resource = r.ref
            WHERE $eligible
              AND (pr.resource IS NULL OR NOT (pr.checksum <=> CONCAT(COALESCE(r.file_checksum, ''), ?)))";
}

/**
 * One bounded slice in two lanes, each its own pr_regions_run() pass with its own cursor, so one lane's
 * failure streak can neither end the other's run nor starve it:
 *  - forward: missing or stale rows past the cursor, wrapping at the end of the library;
 *  - stale: rows behind the cursor whose file changed, rotating on a second cursor.
 * $ensure($ref, &$error) defaults to: skip a photo with no preview file yet (nothing written), else
 * pr_ensure_regions plus a check that something was stored (a /segment outage returns [] without caching;
 * that is a skip, not "no product"). Caller holds the lock and has called pr_region_ensure_unique_key().
 *
 * @return array<string,mixed>
 */
function pr_regions_backfill(int $limit, bool $dry_run = false, ?callable $ensure = null): array
{
    if ($limit <= 0) {
        throw new RuntimeException("pr_regions_backfill: limit is $limit; set \$product_recognition_regions_nightly or pass --limit=N");
    }
    if (pr_resource_types() === []) {
        throw new RuntimeException('pr_regions_backfill: no resource types configured');
    }
    $eligible = pr_backfill_eligible_sql(pr_resource_types(), 'r');
    $todo = pr_regions_backfill_todo_sql($eligible);
    $suffix = pr_region_stamp_suffix();
    $origin = (int)get_sysvar(PR_REGIONS_BACKFILL_CURSOR, 0);
    $stale_origin = (int)get_sysvar(PR_REGIONS_BACKFILL_STALE_CURSOR, 0);

    $forward_sql = "SELECT r.ref AS value $todo AND r.ref > ? ORDER BY r.ref LIMIT ?";
    $f_limit = pr_regions_backfill_forward_limit($limit);
    $forward = array_map('intval', ps_array($forward_sql, ['s', $suffix, 'i', $origin, 'i', $f_limit]));
    $wrapped = false;
    $from = $origin;
    if ($forward === [] && $origin > 0) {
        # End of the library: wrap so arrivals below the cursor are picked up next time round.
        $wrapped = true;
        $from = 0;
        $forward = array_map('intval', ps_array($forward_sql, ['s', $suffix, 'i', 0, 'i', $f_limit]));
    }

    $stale_sql = "SELECT r.ref AS value FROM resource r JOIN product_region pr ON pr.resource = r.ref
          WHERE $eligible AND r.ref > ? AND r.ref <= ? AND NOT (pr.checksum <=> CONCAT(COALESCE(r.file_checksum, ''), ?))
          ORDER BY r.ref LIMIT ?";
    $s_limit = pr_regions_backfill_stale_limit($limit, count($forward));
    $stale = $s_limit > 0 ? array_map('intval', ps_array($stale_sql, ['i', $stale_origin, 'i', $origin, 's', $suffix, 'i', $s_limit])) : [];
    $stale_from = $stale_origin;
    if ($stale === [] && $s_limit > 0 && $stale_origin > 0) {
        $stale_from = 0;
        $stale = array_map('intval', ps_array($stale_sql, ['i', 0, 'i', $origin, 's', $suffix, 'i', $s_limit]));
    }
    # After a wrap the forward lane starts at 0 and already covers stale refs.
    $stale = array_values(array_diff($stale, $forward));

    $stats = ['done' => 0, 'with_products' => 0, 'none_found' => 0, 'no_preview' => 0, 'skipped' => 0, 'stopped' => false,
              'dry_run' => $dry_run, 'wrapped' => $wrapped, 'resumed_from' => $origin, 'last' => $from];
    if ($dry_run) {
        $stats['done'] = count($forward) + count($stale);
        $stats['last'] = $forward === [] ? $from : max($forward);
    } else {
        $no_preview = [];
        $ensure ??= static function (int $ref, ?string &$error) use (&$no_preview): array {
            # No preview file yet: write nothing. An empty row with the current stamp would hide the photo
            # until its file changed; this way it stays on the to-do list and is looked at again next lap.
            if (pr_preview_path($ref) === null) {
                $no_preview[$ref] = true;
                return [];
            }
            $boxes = pr_ensure_regions($ref, $error);
            if ($error === null && !pr_region_is_stored($ref)) {
                $error = 'segment service unavailable, nothing cached';
            }
            return $boxes;
        };
        $emit = function (int $ref, ?array $boxes, ?string $error) use (&$stats, &$no_preview): void {
            if ($error !== null) {
                return;
            }
            if (isset($no_preview[$ref])) {
                $stats['no_preview']++;
            } elseif ($boxes === []) {
                $stats['none_found']++;
            } else {
                $stats['with_products']++;
            }
        };
        $run = pr_regions_run($forward, $ensure, $emit);
        $stats['last'] = pr_regions_backfill_cursor($forward, $forward, $from, $run);
        set_sysvar(PR_REGIONS_BACKFILL_CURSOR, (string)$stats['last']);
        # A stopped forward pass means storage or /segment is down: do not send the stale lane at it too.
        $stale_run = $run['stopped']
            ? ['done' => 0, 'skipped' => 0, 'stopped' => false, 'last' => null, 'remaining' => count($stale)]
            : pr_regions_run($stale, $ensure, $emit);
        set_sysvar(PR_REGIONS_BACKFILL_STALE_CURSOR, (string)pr_regions_backfill_cursor($stale, $stale, $stale_from, $stale_run));
        foreach ([$run, $stale_run] as $r) {
            $stats['done'] += $r['done'];
            $stats['skipped'] += $r['skipped'];
            $stats['stopped'] = $stats['stopped'] || $r['stopped'];
        }
    }
    $stats['remaining'] = (int)ps_value("SELECT COUNT(*) AS value $todo", ['s', $suffix], 0);
    return $stats;
}

/** True when the photo has a region row for its current file (an empty box list counts). */
function pr_region_is_stored(int $ref): bool
{
    $checksum = (string)ps_value('SELECT file_checksum AS value FROM resource WHERE ref = ?', ['i', $ref], '');
    return (int)ps_value('SELECT COUNT(*) AS value FROM product_region WHERE resource = ? AND checksum = ?',
                         ['i', $ref, 's', pr_region_stamp($checksum)], 0) > 0;
}

/** Log the slice; a stop is also written to STDERR so a night that gave up is not silent. */
function pr_report_regions_backfill(array $stats): void
{
    $line = 'product_recognition: ' . pr_format_regions_backfill_summary($stats);
    function_exists('logScript') ? logScript($line) : error_log($line);
    if (!empty($stats['stopped']) && PHP_SAPI === 'cli') {
        fwrite(STDERR, 'product_recognition: ' . PR_REGIONS_MAX_READ_ERRORS . " photos in a row could not be scanned; regions pass stopped. Check preview storage and the segment service.\n");
    }
}
