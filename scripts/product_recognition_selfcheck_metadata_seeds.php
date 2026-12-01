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
$ms_cw = [1 => 'Matte Black', 2 => 'Cobalt Blue', 3 => 'Mystery', 4 => 'Mystery - Leather', 5 => 'Friar Brown', 6 => 'JPEG WEB'];
$ms_leaf = [10 => true, 11 => true, 12 => true];        # 13 is not a leaf model (an ignored label)
$ms_deps = [
    'colorway_names' => $ms_cw,
    'catalog_colorways' => pr_metadata_seed_catalog_colorways(['Matte Black', 'Cobalt Blue - Canada Version', 'Friar Brown', 'Mystery', 'Friar Brown/Yellow']),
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
pr_check("filter: a colorway the product catalog does not sell (a Dropbox folder name like JPEG WEB) is out",
         $ms_ids($ms_run([$ms_photo(40, ['colorways' => [6]]), $ms_photo(41, ['colorways' => [2]])])) === [41]);
pr_check("catalog colorways: normalised (Canada suffix), mystery and slash values left out",
         pr_metadata_seed_catalog_colorways(['Cobalt Blue - Canada Version', 'Mystery', 'Friar Brown/Yellow', '', 'Matt Black'])
         === [pr_fold_label('Cobalt Blue') => true, pr_fold_label('Matte Black') => true]);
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
                   $ms_photo(37, ['bbox' => '']), $ms_photo(38, ['seeded' => true]), $ms_photo(39, ['colorways' => [6]])]);
pr_check("filter: counts are a funnel, each step counted among the survivors of the one before",
         $funnel['counts'] === array_combine(PR_METADATA_SEED_STEPS, [10, 9, 8, 7, 6, 5, 4, 3, 2, 2, 1]));

# --- seeds the matcher would ignore take no cap slot -------------------------------------
$ms_auto = [['resource' => 40, 'region_index' => 0, 'file_checksum' => 'sum40', 'bbox' => '[0.1,0.1,0.5,0.9]', 'name_node' => 10, 'colorway_node' => 1]];
pr_check("ignored: a cutout the nightly pass already tagged the same way is out; a different colorway or Name there is not",
         $ms_ids($ms_run([$ms_photo(40, ['auto' => $ms_auto])])) === []
         && $ms_ids($ms_run([$ms_photo(40, ['auto' => [['colorway_node' => 2] + $ms_auto[0]]])])) === [40]
         && $ms_ids($ms_run([$ms_photo(40, ['auto' => [['name_node' => 11] + $ms_auto[0]]])])) === [40]);
pr_check("ignored: features given up or unusable are out; ok, not yet computed, and mid-retry are in",
         $ms_ids($ms_run([$ms_photo(41, ['feature' => ['status' => 'attempt', 'attempts' => 3]]),
                          $ms_photo(42, ['feature' => ['status' => 'unusable', 'attempts' => 1]])])) === []
         && $ms_ids($ms_run([$ms_photo(43, ['feature' => ['status' => 'ok', 'attempts' => 1]]), $ms_photo(44),
                             $ms_photo(45, ['feature' => ['status' => 'attempt', 'attempts' => 1]])])) === [43, 44, 45]);

pr_check("ignored: a photo whose one cutout is marked bad is out before the cap, and takes no slot from a good one",
         $ms_ids($ms_run([$ms_photo(46, ['bad' => true]), $ms_photo(47, ['bad' => false]), $ms_photo(48)])) === [47, 48]
         && $ms_run([$ms_photo(46, ['bad' => true])])['counts']['one_cutout'] === 1
         && $ms_run([$ms_photo(46, ['bad' => true])])['counts']['not_ignored'] === 0);
$ms_bad_pool = $ms_run([$ms_photo(81, ['bad' => true]), $ms_photo(82), $ms_photo(83)]);
pr_check("ignored: with a cap of 1, the bad cutout does not eat the slot (the good photo is picked)",
         array_map(static fn(array $c): int => $c['resource'], pr_metadata_seed_select($ms_bad_pool['candidates'], 1)['picks']) === [82]);
pr_check("ignored: the loader asks pr_cutout_bad_map and feeds it to the filter",
         str_contains(file_get_contents(dirname(__DIR__) . '/include/product_recognition_metadata_seeds.php'), 'pr_cutout_bad_map($ids)'));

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

# --- the race, the report's truth set, the scan, the cap's count, the arguments (wiring) ---
$ms_bm = (string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_bag_match.php');
$ms_fn = static function (string $name) use ($ms_bm): string {
    $at = (int)strpos($ms_bm, "function $name(");
    $next = strpos($ms_bm, "\nfunction ", $at + 1);
    return substr($ms_bm, $at, ($next === false ? strlen($ms_bm) : $next) - $at);
};
$ms_locked = $ms_fn('pr_bag_store_tag_locked');
pr_check("race: an insert-only save checks for any seed on the resource first thing under the photo's lock and writes nothing if there is one, before any UPDATE",
         preg_match('/^[^{]*\{\s*if \(\$insert_only && \(int\)ps_value\(.SELECT COUNT\(\*\) AS value FROM product_bag_tag WHERE resource = \?.[^;]*> 0\) \{\s*return false;\s*\}/', $ms_locked) === 1
         && strpos($ms_locked, 'return false;') < strpos($ms_locked, 'UPDATE product_bag_tag'));
pr_check("race: pr_bag_store_tag rolls back and returns false when nothing was written; the import passes insert-only only for metadata seeds",
         preg_match('/pr_bag_store_tag_locked\([^;]*\$insert_only\);\s*if \(!\$saved\) \{[^}]*db_rollback_transaction\(.pr_bag_seed.\);\s*return false;/', $ms_fn('pr_bag_store_tag')) === 1
         && str_contains($ms_fn('pr_bag_import_tags'), '(int)($row[\'user\'] ?? 0), $metadata_seed'));
$ms_report = $ms_fn('pr_bag_report');
pr_check("report: seeds with the metadata marker are candidates but never queries or tally, and too few person seeds is an error (no verdict)",
         str_contains($ms_report, 'PR_BAG_METADATA_SEED_USER))') && str_contains($ms_report, 'pr_bag_report_chunks($judged)')
         && str_contains($ms_report, 'pr_bag_build_candidates($seeds, $competitors)') && str_contains($ms_report, 'if (count($judged) < 2)')
         && !str_contains($ms_report, 'pr_bag_report_chunks($seeds)') && str_contains($ms_fn('pr_bag_load_seeds'), "'user' => (int)(\$tag['user'] ?? 0)"));
pr_check("report: no person seed means no verdict, so pr_bag_auto_permit cannot allow writing on metadata agreement",
         pr_bag_auto_permit(['auto_apply' => true], ['error' => 'fewer than two usable seeds from a person', 'verdict' => ['ok' => false]]) === 'report_error');
pr_check("scan: active photos only (archive = 0), and the cap counts the matcher's usable and waiting seeds, any user",
         str_contains($ms_run_src, 'r.archive = 0') && str_contains($ms_run_src, 'pr_bag_load_seeds()')
         && str_contains($ms_run_src, "'features_pending'") && !str_contains($ms_run_src, 'WHERE user = ?'));
$ms_cli = (string)file_get_contents(__DIR__ . '/product_recognition_cli.php');
pr_check("cli: both seed modes reject any argument but their own",
         preg_match("/case '--seed-bag-tags-from-metadata':.*?Unknown argument for --seed-bag-tags-from-metadata/s", $ms_cli) === 1
         && preg_match("/case '--unseed-metadata-bag-tags':\s*foreach \(array_slice\(\\\$modes, 1\) as \\\$m\) \{\s*if \(\\\$m !== '--dry-run'\) \{\s*fwrite\(STDERR, \"Unknown argument for --unseed/", $ms_cli) === 1);

# --- every non-person path against a fake database ---------------------------------------
# A person's tag (user > 0) is replaced only by a person. The real store functions run on a small in-memory
# product_bag_tag; skipped when the database functions are real (the full self-check).
if (!function_exists('ps_query') && !function_exists('ps_value') && !function_exists('sql_affected_rows')) {
    $GLOBALS['ms_db'] = ['tags' => [], 'next' => 1, 'deleted' => 0];
    function ms_db_reset(array $tags): void
    {
        $GLOBALS['ms_db'] = ['tags' => $tags, 'next' => 100, 'deleted' => 0];
    }
    function ps_value(string $sql, array $params = [], $default = 0)
    {
        $tags = $GLOBALS['ms_db']['tags'];
        if (str_contains($sql, 'information_schema')) {
            return 3;
        }
        if (str_contains($sql, 'product_bag_match')) {
            return 0;
        }
        if (str_contains($sql, 'WHERE resource = ?')) {
            return count(array_filter($tags, static fn(array $t): bool => $t['resource'] === $params[1]));
        }
        return count(array_filter($tags, static fn(array $t): bool => $t['user'] === $params[1]));
    }
    function ps_query(string $sql, array $params = []): array
    {
        $db = &$GLOBALS['ms_db'];
        if (str_contains($sql, 'LEFT JOIN product_region')) {
            $rows = [];
            foreach (array_filter($params, 'is_int') as $res) {
                $rows[] = ['resource' => $res, 'file_checksum' => 'sum' . $res, 'bbox' => '[[0.1,0.1,0.5,0.9]]', 'stamp' => pr_region_stamp('sum' . $res)];
            }
            return $rows;
        }
        if (str_starts_with($sql, 'SELECT * FROM product_bag_tag WHERE resource = ? AND file_checksum = ?')) {
            return array_values(array_filter($db['tags'], static fn(array $t): bool => $t['resource'] === $params[1] && $t['file_checksum'] === $params[3]));
        }
        if (str_starts_with($sql, 'UPDATE product_bag_tag SET')) {
            foreach ($db['tags'] as &$t) {
                if ($t['ref'] === $params[11]) {
                    $t = ['region_index' => $params[1], 'bbox' => $params[3], 'name_node' => $params[5], 'colorway_node' => $params[7], 'user' => $params[9]] + $t;
                }
            }
            return [];
        }
        if (str_starts_with($sql, 'INSERT INTO product_bag_tag')) {
            $db['tags'][] = ['ref' => $db['next']++, 'resource' => $params[1], 'region_index' => $params[3], 'file_checksum' => $params[5],
                             'bbox' => $params[7], 'name_node' => $params[9], 'colorway_node' => $params[11], 'user' => $params[13]];
            return [];
        }
        if (str_starts_with($sql, 'DELETE FROM product_bag_tag WHERE user = ?')) {
            $before = count($db['tags']);
            $db['tags'] = array_values(array_filter($db['tags'], static fn(array $t): bool => $t['user'] !== $params[1]));
            $db['deleted'] = $before - count($db['tags']);
        }
        return [];
    }
    function sql_affected_rows(): int
    {
        return $GLOBALS['ms_db']['deleted'];
    }
    include_once dirname(__DIR__) . '/include/product_recognition_bag_match.php';
    $ms_tag = static fn(int $ref, int $resource, int $user, ?int $name = 10): array => [
        'ref' => $ref, 'resource' => $resource, 'region_index' => 0, 'file_checksum' => 'sum' . $resource, 'bbox' => '[0.1,0.1,0.5,0.9]',
        'name_node' => $name, 'colorway_node' => 1, 'user' => $user];
    $ms_box = [0.1, 0.1, 0.5, 0.9];
    $ms_tags = static fn(): array => $GLOBALS['ms_db']['tags'];

    $person = $ms_tag(1, 1, 5);
    ms_db_reset([$person]);
    $r1 = pr_bag_store_tag_locked(1, 0, 'sum1', $ms_box, 11, 2, PR_BAG_METADATA_SEED_USER, true);
    $r2 = pr_bag_store_tag_locked(1, 0, 'sum1', $ms_box, 11, 2, PR_BAG_METADATA_SEED_USER);
    $r3 = pr_bag_store_tag_locked(1, 0, 'sum1', $ms_box, 11, 2, 0);
    $r4 = pr_bag_store_tag_locked(1, 0, 'sum1', $ms_box, 11, 2, 0, true);
    pr_check("person tag: metadata seeding (insert-only or not), and an import with no user, leave a user > 0 row exactly as it is",
             $r1 === false && $r2 === false && $r3 === false && $r4 === false && $ms_tags() === [$person]);
    $dry = pr_metadata_seed_unseed(true);
    $real = pr_metadata_seed_unseed(false);
    pr_check("person tag: unseed (dry or real) neither updates nor deletes it", $dry['found'] === 0 && $real['deleted'] === 0 && $ms_tags() === [$person]);

    ms_db_reset([$ms_tag(1, 1, 5), $ms_tag(2, 2, -1), $ms_tag(3, 3, 0), $ms_tag(4, 4, -1), $ms_tag(5, 5, 1), $ms_tag(6, 6, -1)]);
    $dry = pr_metadata_seed_unseed(true);
    pr_check("unseed: a dry run counts the marked rows and deletes none", $dry === ['found' => 3, 'deleted' => 0, 'applied_matches' => 0] && count($ms_tags()) === 6);
    $real = pr_metadata_seed_unseed(false);
    pr_check("unseed: deletes exactly the marked rows; a person's seeds and an unattributed import (user 0) stay",
             $real === ['found' => 3, 'deleted' => 3, 'applied_matches' => 0] && array_column($ms_tags(), 'ref') === [1, 3, 5]);
    pr_check("unseed: a second run finds nothing", pr_metadata_seed_unseed(false) === ['found' => 0, 'deleted' => 0, 'applied_matches' => 0]);

    ms_db_reset([]);
    $ins = pr_bag_store_tag_locked(8, 0, 'sum8', $ms_box, 10, 1, PR_BAG_METADATA_SEED_USER, true);
    $again = pr_bag_store_tag_locked(8, 0, 'sum8', $ms_box, 11, 2, PR_BAG_METADATA_SEED_USER, true);
    pr_check("metadata seeding: inserts on a resource with no seed, and never again on one that has any (no update, a second row is not added)",
             $ins === true && $again === false && count($ms_tags()) === 1 && $ms_tags()[0]['user'] === -1 && $ms_tags()[0]['name_node'] === 10);

    ms_db_reset([$ms_tag(1, 1, 5), $ms_tag(2, 2, -1)]);
    pr_bag_store_tag_locked(1, 0, 'sum1', $ms_box, 11, 2, 7);
    pr_bag_store_tag_locked(2, 0, 'sum2', $ms_box, 11, 2, 7);
    $by = array_column($ms_tags(), null, 'ref');
    pr_check("a person's save still replaces another person's seed and a metadata seed (the row becomes theirs, so unseed keeps it)",
             $by[1]['user'] === 7 && $by[1]['name_node'] === 11 && $by[2]['user'] === 7 && $by[2]['colorway_node'] === 2
             && pr_metadata_seed_unseed(false)['deleted'] === 0);
} else {
    printf("%-4s %s\n", 'skip', 'non-person paths against a fake database (the database functions are real here)');
}
