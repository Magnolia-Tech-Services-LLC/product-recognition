<?php
/**
 * Metadata bag seeds: the filters, the per-pair cap, the order, the marker, and that unseed removes only the
 * marked rows. No database, no service, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_metadata_seeds.php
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
include_once dirname(__DIR__) . '/include/product_recognition_metadata_seeds.php';

# --- fixtures -----------------------------------------------------------------------------
$ms_cw = [1 => 'Matte Black', 2 => 'Cobalt Blue', 3 => 'Mystery', 4 => 'Mystery - Leather', 5 => 'Friar Brown'];
$ms_leaf = [10 => true, 11 => true, 12 => true];        # 13 is not a leaf model (an ignored label)
$ms_deps = [
    'colorway_names' => $ms_cw,
    'is_leaf_model' => static fn(int $n): bool => isset($ms_leaf[$n]),
    'withheld' => [12 => true],
    'binds' => static fn(int $n, int $c): bool => $c !== 5,        # 5 stands for a colorway the import cannot bind
];
$ms_photo = static function (int $resource, array $over = []): array {
    $sum = 'sum' . $resource;
    return $over + ['resource' => $resource, 'checksum' => $sum, 'colorways' => [1], 'names' => [10],
                    'stamp' => pr_region_stamp($sum), 'bbox' => '[[0.1,0.1,0.5,0.9]]', 'seeded' => false];
};
$ms_run = static fn(array $photos): array => pr_metadata_seed_filter($photos, $GLOBALS['ms_deps']);
$ms_ids = static fn(array $r): array => array_map(static fn(array $c): int => $c['resource'], $r['candidates']);

# --- every filter rule, one photo each ----------------------------------------------------
$good = $ms_run([$ms_photo(1)]);
pr_check("filter: a photo with one Colorway, one Name and one current box is a candidate (region 0, the box as floats)",
         $ms_ids($good) === [1] && $good['candidates'][0]['name_node'] === 10 && $good['candidates'][0]['colorway_node'] === 1
         && $good['candidates'][0]['bbox'] === [0.1, 0.1, 0.5, 0.9] && $good['counts']['no_seed'] === 1);
pr_check("filter: no Colorway, or two, is out",
         $ms_ids($ms_run([$ms_photo(2, ['colorways' => []]), $ms_photo(3, ['colorways' => [1, 2]])])) === []);
pr_check("filter: a mystery colorway is out (Mystery, and the Leather one), a normal one stays",
         $ms_ids($ms_run([$ms_photo(4, ['colorways' => [3]]), $ms_photo(5, ['colorways' => [4]]), $ms_photo(6, ['colorways' => [2]])])) === [6]);
pr_check("filter: no Name, or two, is out",
         $ms_ids($ms_run([$ms_photo(7, ['names' => []]), $ms_photo(8, ['names' => [10, 11]])])) === []);
pr_check("filter: a Name that is not a leaf model is out",
         $ms_ids($ms_run([$ms_photo(9, ['names' => [13]])])) === []);
pr_check("filter: a Name on the never-auto-apply list is out",
         $ms_ids($ms_run([$ms_photo(10, ['names' => [12]]), $ms_photo(11, ['names' => [11]])])) === [11]);
pr_check("filter: labels the import could not bind back to the nodes are out",
         $ms_ids($ms_run([$ms_photo(12, ['colorways' => [5]])])) === []);
pr_check("filter: a stale region stamp (older file, older cut version) or no region row is out",
         $ms_ids($ms_run([$ms_photo(13, ['stamp' => 'sum13']), $ms_photo(14, ['stamp' => 'other:cw4']), $ms_photo(15, ['stamp' => null, 'bbox' => '']),
                          $ms_photo(16, ['stamp' => pr_region_stamp('old16')])])) === []);
pr_check("filter: two boxes, or none, is out; one box in the flat 4-number form is in",
         $ms_ids($ms_run([$ms_photo(17, ['bbox' => '[[0.1,0.1,0.5,0.9],[0.5,0.1,0.9,0.9]]']), $ms_photo(18, ['bbox' => '']),
                          $ms_photo(19, ['bbox' => '[0.1,0.1,0.5,0.9]'])])) === [19]);
pr_check("filter: a photo that already has any seed is out, and an empty file checksum is out",
         $ms_ids($ms_run([$ms_photo(20, ['seeded' => true]), $ms_photo(21, ['checksum' => '', 'stamp' => pr_region_stamp('')])])) === []);
$funnel = $ms_run([$ms_photo(30), $ms_photo(31, ['colorways' => []]), $ms_photo(32, ['colorways' => [3]]), $ms_photo(33, ['names' => [10, 11]]),
                   $ms_photo(34, ['names' => [13]]), $ms_photo(35, ['names' => [12]]), $ms_photo(36, ['colorways' => [5]]),
                   $ms_photo(37, ['bbox' => '']), $ms_photo(38, ['seeded' => true])]);
pr_check("filter: counts are a funnel, each step counted among the survivors of the one before",
         $funnel['counts'] === array_combine(PR_METADATA_SEED_STEPS, [9, 8, 7, 6, 5, 4, 3, 2, 1]));

# --- studio test (the one pr_studio_seed uses) --------------------------------------------
pr_check("studio: /studio/, ecomm, jpeg_hr, png_hr count; /lifestyle/ never does, even beside one of them",
         pr_metadata_seed_studio_path('/Dropbox/Loma/Studio/a.jpg') === true
         && pr_metadata_seed_studio_path('/D/Ecomm/a.jpg') === true
         && pr_metadata_seed_studio_path('/D/JPEG_HR/a.jpg') === true
         && pr_metadata_seed_studio_path('/D/png_hr/a.png') === true
         && pr_metadata_seed_studio_path('/D/lifestyle/studio/a.jpg') === false
         && pr_metadata_seed_studio_path('/D/Lifestyle/ecomm/a.jpg') === false
         && pr_metadata_seed_studio_path('/D/other/a.jpg') === false);
pr_check("studio: a photo with any studio path is a studio shot; no paths is not",
         pr_metadata_seed_is_studio(['/D/lifestyle/a.jpg', '/D/studio/a.jpg']) === true
         && pr_metadata_seed_is_studio(['/D/lifestyle/a.jpg']) === false && pr_metadata_seed_is_studio([]) === false);

# --- per-pair cap and order ---------------------------------------------------------------
$ms_cand = static fn(int $resource, int $name, int $cw, bool $studio = false): array => [
    'resource' => $resource, 'checksum' => 'c' . $resource, 'name_node' => $name, 'colorway_node' => $cw, 'bbox' => [0.0, 0.0, 1.0, 1.0], 'studio' => $studio];
$pool = [$ms_cand(50, 10, 1), $ms_cand(40, 10, 1), $ms_cand(60, 10, 1, true), $ms_cand(70, 10, 1, true), $ms_cand(30, 10, 1),
         $ms_cand(5, 11, 2), $ms_cand(6, 11, 2)];
$sel = pr_metadata_seed_select($pool, 3);
$refs = static fn(array $s): array => array_map(static fn(array $c): int => $c['resource'], $s['picks']);
pr_check("cap: at most N per pair; studio shots first, then the lower resource ref; other pairs are independent",
         $refs($sel) === [60, 70, 30, 5, 6] && $sel['pairs'] === ['10|1' => 3, '11|2' => 2]);
pr_check("order: the same candidates in any input order give the same seeds",
         $refs(pr_metadata_seed_select(array_reverse($pool), 3)) === $refs($sel)
         && $refs(pr_metadata_seed_select($pool, 1)) === [60, 5]);
pr_check("cap: seeds a pair already has from an earlier run count against N, and a full pair adds none",
         $refs(pr_metadata_seed_select($pool, 3, ['10|1' => 2])) === [60, 5, 6]
         && $refs(pr_metadata_seed_select($pool, 3, ['10|1' => 3, '11|2' => 9])) === []);
$bad_mask = pr_metadata_seed_select($pool, 2, [], static fn(array $c): bool => $c['resource'] !== 60);
pr_check("cap: a cutout whose mask cannot be read is skipped and the next one takes its place; it is asked only for would-be picks",
         $refs($bad_mask) === [70, 30, 5, 6] && $bad_mask['unusable'] === 1);
$asked = [];
pr_metadata_seed_select($pool, 1, [], static function (array $c) use (&$asked): bool {
    $asked[] = $c['resource'];
    return true;
});
pr_check("cap: the mask test is not run for candidates past the cap", $asked === [60, 5]);

$top = pr_metadata_seed_top_pairs(['3|1' => 4, '1|2' => 9, '2|2' => 9, '5|5' => 1], 3);
pr_check("report: top pairs by seed count, ties by key, cut to the limit",
         array_map(static fn(array $t): string => $t['key'], $top) === ['1|2', '2|2', '3|1']);

# --- the marker ---------------------------------------------------------------------------
$rows = pr_metadata_seed_rows([$sel['picks'][0]], [10 => 'Loma'], [1 => 'Matte Black']);
pr_check("marker: a metadata seed is user -1: not a person (> 0), not an import with no user (0), not NULL",
         PR_BAG_METADATA_SEED_USER === -1 && $rows[0]['user'] === -1 && $rows[0]['region_index'] === 0
         && $rows[0]['name'] === 'Loma' && $rows[0]['colorway'] === 'Matte Black' && $rows[0]['file_checksum'] === 'c60');
$import_row = ['resource' => 7, 'region_index' => 0, 'file_checksum' => 'abc', 'bbox' => [0.1, 0.1, 0.5, 0.9], 'name' => 'Loma', 'colorway' => 'Matte Black'];
$import_now = ['file_checksum' => 'abc', 'bboxes' => [0 => [0.1, 0.1, 0.5, 0.9]]];
pr_check("marker: only the metadata path accepts -1 (a hand-made import file's -1 is rejected); other negatives and non-numbers never pass",
         pr_bag_import_check(['user' => -1] + $import_row, $import_now, 1, 1)['reason'] === 'user'
         && pr_bag_import_check(['user' => -1] + $import_row, $import_now, 1, 1, true)['ok'] === true
         && pr_bag_import_check(['user' => -2] + $import_row, $import_now, 1, 1, true)['reason'] === 'user'
         && pr_bag_import_check(['user' => '-1'] + $import_row, $import_now, 1, 1, true)['reason'] === 'user'
         && pr_bag_import_check(['user' => [1]] + $import_row, $import_now, 1, 1, true)['reason'] === 'user'
         && pr_bag_import_check(['user' => 0] + $import_row, $import_now, 1, 1)['ok'] === true);

# --- wiring: the rows go through the one import path, and nothing else deletes ------------
$ms_src = (string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_metadata_seeds.php');
$ms_run_src = (string)substr($ms_src, (int)strpos($ms_src, 'function pr_metadata_seed_run('), (int)strpos($ms_src, 'function pr_metadata_seed_unseed(') - (int)strpos($ms_src, 'function pr_metadata_seed_run('));
pr_check("wiring: seeds are written by pr_bag_import_tags (never an INSERT of its own), and not at all in a dry run",
         str_contains($ms_run_src, 'pr_bag_import_tags(pr_metadata_seed_rows($chosen[\'picks\'], $products, $colorways), false, true)')
         && !preg_match('/INSERT INTO|UPDATE \w+ SET|DELETE FROM/i', $ms_run_src)
         && preg_match('/if \(\$dry_run \|\| \$chosen\[\'picks\'\] === \[\]\) \{\s*return \$out;\s*\}\s*\$stats = pr_bag_import_tags/', $ms_run_src) === 1);
$un_src = (string)substr($ms_src, (int)strpos($ms_src, 'function pr_metadata_seed_unseed('), (int)strpos($ms_src, 'function pr_metadata_seed_report(') - (int)strpos($ms_src, 'function pr_metadata_seed_unseed('));
pr_check("wiring: unseed has exactly one DELETE, on product_bag_tag, keyed on the marker",
         substr_count($un_src, 'DELETE') === 1 && str_contains($un_src, "'DELETE FROM product_bag_tag WHERE user = ?', ['i', PR_BAG_METADATA_SEED_USER]")
         && !str_contains($un_src, 'UPDATE'));

# --- unseed against a fake table: marked rows go, a person's and an unattributed import's stay
if (!function_exists('ps_query') && !function_exists('ps_value') && !function_exists('sql_affected_rows')
    && !function_exists('pr_bag_tables_exist') && !function_exists('pr_bag_arm_exceptions')) {
    $GLOBALS['ms_tags'] = [['ref' => 1, 'user' => 5], ['ref' => 2, 'user' => -1], ['ref' => 3, 'user' => 0], ['ref' => 4, 'user' => -1],
                           ['ref' => 5, 'user' => null], ['ref' => 6, 'user' => 1], ['ref' => 7, 'user' => -1]];
    $GLOBALS['ms_deleted'] = 0;
    function pr_bag_arm_exceptions(): void
    {
    }
    function pr_bag_tables_exist(bool $refresh = false): bool
    {
        return true;
    }
    function ps_value(string $sql, array $params, $default)
    {
        return str_contains($sql, 'product_bag_match') ? 0 : count(array_filter($GLOBALS['ms_tags'], static fn(array $t): bool => $t['user'] === $params[1]));
    }
    function ps_query(string $sql, array $params = []): array
    {
        $before = count($GLOBALS['ms_tags']);
        $GLOBALS['ms_tags'] = array_values(array_filter($GLOBALS['ms_tags'], static fn(array $t): bool => $t['user'] !== $params[1]));
        $GLOBALS['ms_deleted'] = $before - count($GLOBALS['ms_tags']);
        return [];
    }
    function sql_affected_rows(): int
    {
        return $GLOBALS['ms_deleted'];
    }
    $dry = pr_metadata_seed_unseed(true);
    pr_check("unseed: a dry run counts the marked rows and deletes none", $dry === ['found' => 3, 'deleted' => 0, 'applied_matches' => 0] && count($GLOBALS['ms_tags']) === 7);
    $real = pr_metadata_seed_unseed(false);
    pr_check("unseed: deletes exactly the marked rows; a person's seeds, an unattributed import (user 0) and a NULL user stay",
             $real === ['found' => 3, 'deleted' => 3, 'applied_matches' => 0]
             && array_column($GLOBALS['ms_tags'], 'ref') === [1, 3, 5, 6]);
    pr_check("unseed: a second run finds nothing", pr_metadata_seed_unseed(false) === ['found' => 0, 'deleted' => 0, 'applied_matches' => 0]);
} else {
    printf("%-4s %s\n", 'skip', 'unseed against a fake table (the database functions are real here)');
}
