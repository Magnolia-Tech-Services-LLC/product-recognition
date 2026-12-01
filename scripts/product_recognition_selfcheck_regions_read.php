<?php
/**
 * --regions read-error handling (#39). No database, no service, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_regions_read.php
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
include_once dirname(__DIR__) . '/include/product_recognition_view.php';

# A handler like ResourceSpace's errorhandler(): any warning ends the process. Reads must not reach it.
$rr_reached = false;
set_error_handler(static function () use (&$rr_reached): bool {
    $rr_reached = true;
    return true;
});

$rr_dir = sys_get_temp_dir() . '/pr_regions_read_' . getmypid();
mkdir($rr_dir);
$rr_empty = $rr_dir . '/empty.jpg';
$rr_corrupt = $rr_dir . '/corrupt.jpg';
$rr_text = $rr_dir . '/text.jpg';
$rr_trunc = $rr_dir . '/trunc.jpg';
$rr_dirpath = $rr_dir . '/dir.jpg';
touch($rr_empty);
file_put_contents($rr_corrupt, "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 40));
file_put_contents($rr_text, 'not an image');
mkdir($rr_dirpath);

foreach ([
    'missing file' => $rr_dir . '/nope.jpg',
    'empty file' => $rr_empty,
    'corrupt jpeg' => $rr_corrupt,
    'not an image' => $rr_text,
    'a directory' => $rr_dirpath,
] as $rr_label => $rr_path) {
    $rr_err = null;
    $rr_im = pr_read_image($rr_path, $rr_err);
    pr_check("pr_read_image: $rr_label returns null with a reason, no warning reaches the error handler",
             $rr_im === null && is_string($rr_err) && $rr_err !== '' && pr_open_image($rr_path) === null && !$rr_reached);
}
pr_check('pr_probe_file: missing, empty, directory all fail; no warning',
         pr_probe_file($rr_dir . '/nope.jpg') !== null && pr_probe_file($rr_empty) !== null
         && pr_probe_file($rr_dirpath) !== null && !$rr_reached);

if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
    $rr_good = $rr_dir . '/good.jpg';
    $rr_img = imagecreatetruecolor(20, 20);
    imagejpeg($rr_img, $rr_good, 90);
    $rr_err = 'unset';
    pr_check('pr_read_image: a valid jpeg opens, error stays null, probe passes',
             pr_read_image($rr_good, $rr_err) !== null && $rr_err === null && pr_probe_file($rr_good) === null);
    $rr_bytes = (string)file_get_contents($rr_good);
    file_put_contents($rr_trunc, substr($rr_bytes, 0, (int)(strlen($rr_bytes) / 2)));
    $rr_im = pr_read_image($rr_trunc, $rr_err);
    pr_check('pr_read_image: truncated jpeg never fatals or warns (opens partial or fails with a reason)',
             ($rr_im !== null || is_string($rr_err)) && !$rr_reached);
} else {
    printf("%-4s %s\n", 'skip', 'valid/truncated jpeg (GD not loaded)');
}
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $rr_locked = $rr_dir . '/locked.jpg';
    file_put_contents($rr_locked, 'x');
    chmod($rr_locked, 0000);
    $rr_err = null;
    pr_check('pr_read_image: unreadable (mode 000) file fails with a reason, no warning',
             pr_read_image($rr_locked, $rr_err) === null && $rr_err === 'file not readable'
             && pr_probe_file($rr_locked) !== null && !$rr_reached);
    chmod($rr_locked, 0600);
}

# --- the streak ---------------------------------------------------------------------------------
pr_check('streak: grows on failures, resets on a success',
         pr_read_streak_next(0, true) === 1 && pr_read_streak_next(19, true) === 20 && pr_read_streak_next(19, false) === 0);

# Loop: $plan[ref] = true means that photo cannot be read.
$rr_run = static function (array $plan, int $max) {
    $emitted = [];
    $res = pr_regions_run(array_keys($plan), static function (int $ref, ?string &$err) use ($plan): array {
        $err = $plan[$ref] ? 'file read failed (I/O error)' : null;
        return $plan[$ref] ? [] : [[0.1, 0.1, 0.9, 0.9]];
    }, static function (int $ref, ?array $boxes, ?string $err) use (&$emitted): void {
        $emitted[] = [$ref, $err];
    }, $max);
    return [$res, $emitted];
};
[$rr_res, $rr_out] = $rr_run([1 => false, 2 => true, 3 => false, 4 => true, 5 => false], 3);
pr_check('loop: scattered read errors are skipped, the run finishes, counts add up',
         $rr_res === ['done' => 3, 'skipped' => 2, 'stopped' => false, 'last' => null, 'remaining' => 0] && count($rr_out) === 5);
$rr_plan = [];
for ($rr_i = 1; $rr_i <= 30; $rr_i++) {
    $rr_plan[$rr_i] = $rr_i >= 6;
}
[$rr_res, $rr_out] = $rr_run($rr_plan, 20);
pr_check('loop: 20 failures in a row stop the run on the 20th, naming it and the photos left',
         $rr_res['stopped'] === true && $rr_res['skipped'] === 20 && $rr_res['done'] === 5
         && $rr_res['last'] === 25 && $rr_res['remaining'] === 5 && count($rr_out) === 25);
[$rr_res] = $rr_run([1 => true, 2 => true, 3 => true], 3);
pr_check('loop: the last photo failing as the Nth in a row still reports stopped with 0 remaining',
         $rr_res['stopped'] === true && $rr_res['remaining'] === 0 && $rr_res['skipped'] === 3);
$rr_plan = [];
for ($rr_i = 1; $rr_i <= 100; $rr_i++) {
    $rr_plan[$rr_i] = $rr_i % 20 !== 0;    # 19 bad, 1 good, repeating: never 20 in a row
}
[$rr_res] = $rr_run($rr_plan, 20);
pr_check('loop: a good photo resets the streak, so 19-bad-1-good never stops the run',
         $rr_res['stopped'] === false && $rr_res['done'] === 5 && $rr_res['skipped'] === 95);
[$rr_res] = $rr_run([1 => true, 2 => true], 0);
pr_check('loop: max 0 turns the stop off', $rr_res['stopped'] === false && $rr_res['skipped'] === 2);

restore_error_handler();
foreach (glob($rr_dir . '/*') ?: [] as $rr_f) {
    is_dir($rr_f) ? rmdir($rr_f) : unlink($rr_f);
}
rmdir($rr_dir);

# --- per-bag suggestions (#11): which row a panel row shows, and what Accept closes ----------
$pb_whole = ['ref' => 1, 'region_index' => null, 'has_name' => 0];
$pb_whole_named = ['ref' => 2, 'region_index' => null, 'has_name' => 1];
$pb_r0 = ['ref' => 3, 'region_index' => 0, 'has_name' => 1];
$pb_r1 = ['ref' => 4, 'region_index' => '1', 'has_name' => 1];
pr_check("panel: whole-image row shows while the resource has no Name (as before)",
         pr_panel_open_for_region([$pb_whole], 0)['ref'] === 1);
pr_check("panel: whole-image row hidden once the resource has a Name (as before)",
         pr_panel_open_for_region([$pb_whole_named], 0) === null);
pr_check("panel: the second bag keeps its own row after the first bag got a Name",
         pr_panel_open_for_region([$pb_r0, $pb_r1], 1)['ref'] === 4
         && pr_panel_open_for_region([$pb_r0, $pb_r1], 0)['ref'] === 3);
pr_check("panel: a crop row wins over a whole-image row; a region with no row gets none when named",
         pr_panel_open_for_region([$pb_whole, $pb_r1], 1)['ref'] === 4
         && pr_panel_open_for_region([$pb_whole_named, $pb_r1], 0) === null);
pr_check("supersede: single-bag whole-image row closes every open row (as before)",
         pr_supersede_scope(null, false) === ['', []]);
pr_check("supersede: multi-bag whole-image row closes none (old stopgap kept)",
         pr_supersede_scope(null, true) === null);
pr_check("supersede: crop row closes only its own region, on single or multi-bag photos",
         pr_supersede_scope(1, true) === [' AND region_index = ?', ['i', 1]]
         && pr_supersede_scope(0, false) === [' AND region_index = ?', ['i', 0]]);

# --- per-bag nightly pass: outcomes, failure stop, re-cut (#11 review) ---------------------------
$pb_ok = ['candidates' => [['model_node' => 1]], 'top_similarity' => 0.9];
pr_check("outcome: candidates above the floor suggest",
         pr_region_identify_outcome($pb_ok, 200, 0.5) === 'suggest');
pr_check("outcome: below the floor is low, empty is none",
         pr_region_identify_outcome($pb_ok, 200, 0.95) === 'low'
         && pr_region_identify_outcome(['candidates' => []], 200, 0.5) === 'none');
pr_check("outcome: 4xx refusals are refused (marked tried), 0/5xx/timeouts are transient (not marked)",
         pr_region_identify_outcome(null, 422, 0.5) === 'refused'
         && pr_region_identify_outcome(null, 400, 0.5) === 'refused'
         && pr_region_identify_outcome(null, 0, 0.5) === 'transient'
         && pr_region_identify_outcome(null, 500, 0.5) === 'transient'
         && pr_region_identify_outcome(null, 503, 0.5) === 'transient');
pr_check("failure stop: three in a row, not two",
         !pr_region_failure_stop(2) && pr_region_failure_stop(3));
$pb_b = '[[0.1,0.1,0.5,0.9],[0.5,0.1,0.9,0.9]]';
pr_check("re-cut: same boxes and stamp keeps decided and open rows",
         pr_regions_changed($pb_b, 'abc', $pb_b, 'abc') === false
         && pr_regions_changed($pb_b, 'abc', '[[0.1,0.1,0.50001,0.9],[0.5,0.1,0.9,0.9]]', 'abc') === false);
pr_check("re-cut: different boxes, a new stamp, or no stored row counts as changed",
         pr_regions_changed($pb_b, 'abc', '[[0.1,0.1,0.5,0.9]]', 'abc') === true
         && pr_regions_changed($pb_b, 'abc', $pb_b, 'def') === true
         && pr_regions_changed(null, null, $pb_b, 'abc') === true);
pr_check("region label is one-based", pr_region_label(0) === 'Bag 1' && pr_region_label(1) === 'Bag 2');
