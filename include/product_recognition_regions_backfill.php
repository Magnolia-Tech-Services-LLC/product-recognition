<?php
/**
 * Nightly / CLI region pass (#25): photos with no `product_region` row, or one whose stamp no longer
 * matches the file, get pr_ensure_regions() (studio trim for Ecomm/Studio, /segment for lifestyle -
 * the routing lives there, not here). The planning helpers are pure; standalone selfcheck:
 * scripts/product_recognition_selfcheck_regions_backfill.php.
 */
include_once dirname(__FILE__) . '/product_recognition_view.php';

const PR_REGIONS_BACKFILL_CURSOR = 'product_recognition_regions_backfill_position';

/**
 * How many of $limit go to stale rows behind the cursor. Half, and at least one, so a stale row
 * that keeps failing cannot starve the forward scan (same reasoning as pr_backfill).
 */
function pr_regions_backfill_stale_limit(int $limit): int
{
    return $limit <= 0 ? 0 : max(1, intdiv($limit, 2));
}

/**
 * Where the cursor goes after a slice.
 *
 * $queued is the order the slice ran in (stale-behind-cursor refs first, then forward refs);
 * $run is the pr_regions_run() result, which says how many were left untried when it stopped.
 * The cursor only advances over forward refs that were tried, and never goes backwards:
 * a stale ref below the cursor must not drag it back.
 *
 * @param list<int> $queued
 * @param list<int> $forward
 * @param array{remaining:int} $run
 */
function pr_regions_backfill_cursor(array $queued, array $forward, int $origin, array $run): int
{
    $tried = array_slice($queued, 0, max(0, count($queued) - (int)$run['remaining']));
    $moved = array_intersect($forward, $tried);
    return $moved === [] ? $origin : max($origin, (int)max($moved));
}

/** One summary line, shared by --regions-backfill and --all. */
function pr_format_regions_backfill_summary(array $s): string
{
    return sprintf(
        'regions %s%d done (%d with products, %d none found), skipped %d (unreadable or service down)%s, from %d to %d%s, remaining %d',
        !empty($s['dry_run']) ? 'would scan ' : '',
        (int)($s['done'] ?? 0),
        (int)($s['with_products'] ?? 0),
        (int)($s['none_found'] ?? 0),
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
 * One bounded slice. $ensure($ref, &$error) defaults to pr_ensure_regions plus a check that something was
 * stored (a /segment outage returns [] without caching; that is a skip, not "no product").
 * Caller holds the lock and has called pr_region_ensure_unique_key() (the CLI runner and pr_run_all do).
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

    # Stale rows behind the cursor are not cursor-gated: a replaced file would otherwise wait out the whole lap.
    $stale = array_map('intval', ps_array(
        "SELECT r.ref AS value FROM resource r JOIN product_region pr ON pr.resource = r.ref
          WHERE $eligible AND r.ref <= ? AND NOT (pr.checksum <=> CONCAT(COALESCE(r.file_checksum, ''), ?))
          ORDER BY r.ref LIMIT ?",
        ['i', $origin, 's', $suffix, 'i', pr_regions_backfill_stale_limit($limit)]
    ));
    $forward_sql = "SELECT r.ref AS value $todo AND r.ref > ? ORDER BY r.ref LIMIT ?";
    $room = max(0, $limit - count($stale));
    $forward = $room > 0 ? array_map('intval', ps_array($forward_sql, ['s', $suffix, 'i', $origin, 'i', $room])) : [];
    $wrapped = false;
    $from = $origin;
    if ($forward === [] && $room > 0 && $origin > 0) {
        # End of the library: wrap so arrivals below the cursor are picked up next time round.
        $wrapped = true;
        $from = 0;
        $forward = array_map('intval', ps_array($forward_sql, ['s', $suffix, 'i', 0, 'i', $room]));
    }

    # After a wrap the forward lane starts at 0 and can re-list a stale ref already queued above.
    $forward = array_values(array_diff($forward, $stale));
    $queued = array_merge($stale, $forward);
    $stats = ['done' => 0, 'with_products' => 0, 'none_found' => 0, 'skipped' => 0, 'stopped' => false,
              'dry_run' => $dry_run, 'wrapped' => $wrapped, 'resumed_from' => $origin, 'last' => $from];
    if ($dry_run) {
        $stats['done'] = count($queued);
        $stats['last'] = $forward === [] ? $from : max($forward);
    } else {
        $ensure ??= static function (int $ref, ?string &$error): array {
            $boxes = pr_ensure_regions($ref, $error);
            if ($error === null && !pr_region_is_stored($ref)) {
                $error = 'segment service unavailable, nothing cached';
            }
            return $boxes;
        };
        $run = pr_regions_run($queued, $ensure, function (int $ref, ?array $boxes, ?string $error) use (&$stats): void {
            if ($error === null) {
                $boxes === [] ? $stats['none_found']++ : $stats['with_products']++;
            }
        });
        $stats['done'] = $run['done'];
        $stats['skipped'] = $run['skipped'];
        $stats['stopped'] = $run['stopped'];
        $stats['last'] = pr_regions_backfill_cursor($queued, $forward, $from, $run);
        set_sysvar(PR_REGIONS_BACKFILL_CURSOR, (string)$stats['last']);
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
