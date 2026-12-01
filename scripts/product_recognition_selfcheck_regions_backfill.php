<?php
/**
 * Region backfill cursor and budget logic (#25). Pure functions only; runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_regions_backfill.php
 *
 * and is required from product_recognition_selfcheck.php, which supplies pr_check() there.
 */
if (!function_exists('pr_check')) {
    function pr_check(string $label, bool $ok): void
    {
        printf("%-4s %s\n", $ok ? "ok" : "FAIL", $label);
        if (!$ok) {
            exit(1);
        }
    }
}
include_once dirname(__DIR__) . '/include/product_recognition_backfill.php';
include_once dirname(__DIR__) . '/include/product_recognition_regions_backfill.php';

pr_check('lanes: forward gets the larger half, stale the guaranteed half',
         pr_regions_backfill_forward_limit(10) === 5 && pr_regions_backfill_forward_limit(3) === 2
         && pr_regions_backfill_forward_limit(0) === 0);
pr_check('lanes: limit 1 goes to forward when it has work',
         pr_regions_backfill_forward_limit(1) === 1 && pr_regions_backfill_stale_limit(1, 1) === 0);
pr_check('lanes: limit 1 goes to the stale lane when forward is empty, so neither lane starves',
         pr_regions_backfill_stale_limit(1, 0) === 1);
pr_check('lanes: stale gets what forward could not use',
         pr_regions_backfill_stale_limit(10, 2) === 8 && pr_regions_backfill_stale_limit(10, 5) === 5
         && pr_regions_backfill_stale_limit(10, 10) === 0);

# Stale lane rotation: its own cursor moves past tried refs, failing ones included, so they are not
# retried first every night; a stop resumes at the first untried ref.
$rb_stale = [3, 4, 5];
$rb_failing = function (int $ref, ?string &$error): array {
    $error = 'file read failed (I/O error)';
    return [];
};
$rb_stale_all = pr_regions_run($rb_stale, $rb_failing, function (): void {}, 0);
pr_check('stale rotation: an all-failing slice still advances the stale cursor to the last tried ref',
         pr_regions_backfill_cursor($rb_stale, $rb_stale, 0, $rb_stale_all) === 5);
$rb_stale_stop = pr_regions_run($rb_stale, $rb_failing, function (): void {}, 2);
pr_check('stale rotation: a stop resumes at the first untried ref, not the start',
         $rb_stale_stop['stopped'] && pr_regions_backfill_cursor($rb_stale, $rb_stale, 0, $rb_stale_stop) === 4);
$rb_fwd = pr_regions_run([20, 21], function (int $ref, ?string &$error): array { return []; }, function (): void {});
pr_check('lanes are separate passes: a stopped stale pass does not touch a healthy forward pass',
         $rb_stale_stop['stopped'] && !$rb_fwd['stopped'] && $rb_fwd['done'] === 2);

$rb_all = ['remaining' => 0];
pr_check('cursor: full run moves to the last forward ref',
         pr_regions_backfill_cursor([3, 20, 21, 22], [20, 21, 22], 10, $rb_all) === 22);
pr_check('cursor: refs outside the lane never move it',
         pr_regions_backfill_cursor([3], [], 10, $rb_all) === 10);
pr_check('cursor: nothing queued keeps the origin',
         pr_regions_backfill_cursor([], [], 10, $rb_all) === 10);
pr_check('cursor: after a wrap the origin is 0 and the cursor starts over',
         pr_regions_backfill_cursor([1, 2], [1, 2], 0, $rb_all) === 2);
pr_check('cursor: a stop only advances over the forward refs tried',
         pr_regions_backfill_cursor([3, 20, 21, 22], [20, 21, 22], 10, ['remaining' => 1]) === 21);
pr_check('cursor: a stop before any lane ref was tried keeps the origin',
         pr_regions_backfill_cursor([3, 4, 20, 21], [20, 21], 10, ['remaining' => 3]) === 10);

# The cursor logic fed by the real run loop: 4 unreadable photos in a row stop it with 2 untried.
$rb_queued = [3, 20, 21, 22, 23, 24];
$rb_run = pr_regions_run($rb_queued, function (int $ref, ?string &$error): array {
    $error = $ref >= 20 && $ref <= 23 ? 'file read failed (I/O error)' : null;
    return [];
}, function (): void {}, 4);
pr_check('run + cursor: stopped, 1 untried', $rb_run['stopped'] && $rb_run['remaining'] === 1 && $rb_run['last'] === 23);
pr_check('run + cursor: cursor ends on the last photo tried, so the untried one is next',
         pr_regions_backfill_cursor($rb_queued, [20, 21, 22, 23, 24], 10, $rb_run) === 23);

pr_check('stamp suffix is what pr_ensure_regions compares against',
         pr_region_stamp('abc') === 'abc' . pr_region_stamp_suffix());
$rb_sql = pr_regions_backfill_todo_sql(pr_backfill_eligible_sql([1, 3]));
pr_check('todo sql: missing row or stale stamp, NULL-safe, one placeholder',
         str_contains($rb_sql, 'pr.resource IS NULL')
         && str_contains($rb_sql, '<=>')
         && substr_count($rb_sql, '?') === 1
         && str_contains($rb_sql, 'r.has_image > 0'));

$rb_line = pr_format_regions_backfill_summary(['done' => 7, 'with_products' => 4, 'none_found' => 3, 'no_preview' => 1, 'skipped' => 2,
                                               'resumed_from' => 10, 'last' => 99, 'remaining' => 50]);
pr_check('summary: done, none found, skipped, remaining',
         str_contains($rb_line, '7 done (4 with products, 3 none found, 1 no preview yet)')
         && str_contains($rb_line, 'skipped 2') && str_contains($rb_line, 'from 10 to 99')
         && str_contains($rb_line, 'remaining 50') && !str_contains($rb_line, 'STOPPED') && !str_contains($rb_line, 'wrapped'));
pr_check('summary: stop and wrap are called out',
         str_contains(pr_format_regions_backfill_summary(['stopped' => true, 'wrapped' => true]), 'STOPPED after 20 in a row')
         && str_contains(pr_format_regions_backfill_summary(['wrapped' => true]), 'wrapped'));
