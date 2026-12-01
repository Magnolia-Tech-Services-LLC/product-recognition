<?php
/**
 * Human cutout edits (#67). THE RULE under test: a person's recut is a human edit, and no automatic pass
 * may overwrite or remove it. The automatic passes are the nightly --all (pr_ensure_regions,
 * pr_regions_backfill forward and stale lanes), --regions (pr_regions_recompute), --regions-recut-studio
 * (pr_studio_recut_ref), the upload hook (pr_ensure_region), a mask file that is missing or purged, and
 * the /segment service being down or finding nothing.
 *
 * No database, no service, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_human_edit.php
 *
 * and is required from product_recognition_selfcheck.php (live). There the real ps_query() exists, so the
 * fake-database part is skipped (it must never run against a live database); the pure parts still run.
 *
 *   1. pure overlay        pr_cutout_edit_overlay keeps every human edit, whatever the automatic pass found
 *   2. fake database       every automatic path driven against in-memory fakes (GD optional, skips cleanly)
 *   3. one-cutout apply    pr_cutout_edit_apply_one touches only its own cutout
 *   4. seeds               rekey on a recut, features stale by mask_mtime
 *   5. structural guard    only allow-listed functions write product_region, edits or masks
 *   6. bad cutout          pure helper assertions plus source assertions that every bag path uses them
 *   7. prompt rules        same accept/reject table as scripts/test_recut.py; no model name in PHP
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
if (!function_exists('pr_he_skip')) {
    function pr_he_skip(string $label): void
    {
        printf("%-4s %s\n", 'skip', $label);
    }
}

# Real or fake database? Decided before anything below can define a fake.
$he_fake = !function_exists('ps_query');
if ($he_fake) {
    $he_dir = sys_get_temp_dir() . '/pr_human_edit_' . getmypid();
    @mkdir($he_dir . '/previews', 0777, true);
    $storagedir = $he_dir . '/storage';
    register_shutdown_function(static function () use ($he_dir): void {
        if (!is_dir($he_dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($he_dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($he_dir);
    });
    $GLOBALS['he'] = ['dir' => $he_dir];

    # --- in-memory fakes: only what the paths under test call ------------------------------------
    $he_vals = static function (array $p): array {
        $v = [];
        for ($i = 1; $i < count($p); $i += 2) {
            $v[] = $p[$i];
        }
        return $v;
    };
    $GLOBALS['he_vals'] = $he_vals;

    if (!function_exists('logScript')) {
        function logScript($line)
        {
            $GLOBALS['he']['logs'][] = (string)$line;
        }
    }
    if (!function_exists('get_resource_data')) {
        function get_resource_data($ref)
        {
            $cs = $GLOBALS['he']['resources'][(int)$ref] ?? null;
            return $cs === null ? false : ['ref' => (int)$ref, 'file_checksum' => $cs];
        }
    }
    if (!function_exists('get_resource_path')) {
        function get_resource_path($ref, $getfilepath, $size = '', $generate = true, $extension = 'jpg')
        {
            return $GLOBALS['he']['dir'] . '/previews/' . (int)$ref . '_' . $size . '.' . $extension;
        }
    }
    if (!function_exists('get_sysvar')) {
        function get_sysvar($name, $default = false)
        {
            return $GLOBALS['he']['sysvars'][$name] ?? $default;
        }
    }
    if (!function_exists('set_sysvar')) {
        function set_sysvar($name, $value)
        {
            $GLOBALS['he']['sysvars'][$name] = $value;
        }
    }
    if (!function_exists('pr_resource_types')) {
        function pr_resource_types(): array
        {
            return [1];
        }
    }
    if (!function_exists('pr_service_post')) {
        # The service: /segment answers $he['segment'] (null = down); /recut answers $he['recut'].
        function pr_service_post(string $path, array $fields, ?string $file = null, int $timeout = 600, int $connect_timeout = 10, ?int &$http_status = null): ?array
        {
            $GLOBALS['he']['service_calls'][] = ['path' => $path, 'fields' => $fields];
            $key = $path === '/recut' ? 'recut' : 'segment';
            $answer = $GLOBALS['he'][$key] ?? null;
            $http_status = $answer === null ? 0 : 200;
            return $answer;
        }
    }
    if (!function_exists('ps_value')) {
        function ps_value($sql, $params = [], $default = '')
        {
            $q = trim(preg_replace('/\s+/', ' ', $sql));
            $v = ($GLOBALS['he_vals'])($params);
            if (str_contains($q, 'GET_LOCK')) {
                $GLOBALS['he']['lock_calls'][] = $v;
                return ($GLOBALS['he']['lock_ok'] ?? true) ? 1 : 0;
            }
            if (str_contains($q, 'RELEASE_LOCK')) {
                return 1;
            }
            if (str_contains($q, 'information_schema.TABLES')) {
                return 3;       # the three lazy bag tables exist (they are faked below)
            }
            if (str_starts_with($q, 'SELECT MAX(ref) AS value FROM product_cutout_edit')) {
                $refs = array_column(array_filter($GLOBALS['he']['edits'] ?? [], static fn(array $e): bool => (int)$e['resource'] === (int)$v[0]
                    && (string)$e['file_checksum'] === $v[1] && (string)$e['bbox'] === $v[2] && (string)$e['prompt'] === $v[3]), 'ref');
                return $refs === [] ? $default : max($refs);
            }
            if (str_starts_with($q, 'SELECT file_checksum AS value FROM resource WHERE ref')) {
                return $GLOBALS['he']['resources'][(int)$v[0]] ?? $default;
            }
            if (str_starts_with($q, 'SELECT COUNT(*) AS value FROM product_region WHERE resource = ? AND checksum = ?')) {
                $row = $GLOBALS['he']['regions'][(int)$v[0]] ?? null;
                return $row !== null && $row['checksum'] === $v[1] ? 1 : 0;
            }
            if (str_starts_with($q, 'SELECT COUNT(*) AS value FROM resource r')) {
                return 0;       # pr_regions_backfill's "remaining"
            }
            throw new RuntimeException('human_edit selfcheck: unhandled ps_value: ' . $q);
        }
    }
    if (!function_exists('ps_array')) {
        function ps_array($sql, $params = [])
        {
            $q = trim(preg_replace('/\s+/', ' ', $sql));
            if (str_contains($q, 'r.ref <= ?')) {
                return $GLOBALS['he']['stale'] ?? [];      # the stale lane is the one bounded by the cursor
            }
            if (str_contains($q, 'ORDER BY r.ref LIMIT ?')) {
                return $GLOBALS['he']['forward'] ?? [];
            }
            throw new RuntimeException('human_edit selfcheck: unhandled ps_array: ' . $q);
        }
    }
    if (!function_exists('ps_query')) {
        function ps_query($sql, $params = [], $cache = '')
        {
            $he = &$GLOBALS['he'];
            $q = trim(preg_replace('/\s+/', ' ', $sql));
            $v = ($GLOBALS['he_vals'])($params);
            if (preg_match('/^(INSERT INTO|UPDATE|DELETE FROM) (\w+)/', $q, $m)) {
                $he['log'][] = [($m[1] === 'INSERT INTO' ? 'INSERT ' : ($m[1] === 'UPDATE' ? 'UPDATE ' : 'DELETE ')) . $m[2], $v];
            }
            if (str_starts_with($q, 'SELECT bbox, checksum FROM product_region WHERE resource = ?')) {
                $row = $he['regions'][(int)$v[0]] ?? null;
                return $row === null ? [] : [$row];
            }
            if (str_starts_with($q, 'INSERT INTO product_region ')) {
                $he['regions'][(int)$v[0]] = ['bbox' => (string)$v[1], 'checksum' => (string)$v[2]];
                return [];
            }
            if (str_starts_with($q, 'DELETE FROM product_region WHERE resource = ?')) {
                unset($he['regions'][(int)$v[0]]);
                return [];
            }
            if (str_contains($q, 'FROM product_cutout_edit WHERE resource = ? AND file_checksum = ?')) {
                $out = [];
                foreach ($he['edits'] ?? [] as $row) {
                    if ((int)$row['resource'] === (int)$v[0] && (string)$row['file_checksum'] === (string)$v[1]) {
                        $out[] = $row;
                    }
                }
                return $out;
            }
            if (str_starts_with($q, 'UPDATE product_suggestion SET region_index = region_index - 1')) {
                if (!empty($he['suggestions'])) {
                    foreach ($he['suggestions'] as &$s) {
                        if ((int)$s['resource'] === (int)$v[0] && $s['region_index'] !== null && (int)$s['region_index'] > (int)$v[1]) {
                            $s['region_index'] = (int)$s['region_index'] - 1;
                        }
                    }
                    unset($s);
                }
                return [];
            }
            if (str_starts_with($q, "UPDATE product_bag_match SET state = 'superseded'")) {
                if (!empty($he['matches'])) {
                    foreach ($he['matches'] as &$m) {
                        if (str_contains($q, 'seed_ref = ?') && (int)$m['seed_ref'] === (int)$v[0] && $m['state'] === 'open') {
                            $m['state'] = 'superseded';
                        }
                    }
                    unset($m);
                }
                return [];
            }
            if (str_starts_with($q, 'DELETE FROM product_suggestion') || str_starts_with($q, 'UPDATE product_suggestion')
                || str_starts_with($q, 'UPDATE product_bag_match')) {
                return [];
            }
            if (str_starts_with($q, 'DELETE FROM product_cutout_feature WHERE resource = ?')) {
                $he['features'] = array_values(array_filter($he['features'] ?? [], static fn(array $f): bool => (int)$f['resource'] !== (int)$v[0]));
                return [];
            }
            if (str_starts_with($q, 'SELECT ref, bbox, region_index FROM product_bag_tag WHERE resource = ? AND file_checksum = ?')) {
                $out = [];
                foreach ($he['tags'] ?? [] as $t) {
                    if ((int)$t['resource'] === (int)$v[0] && (string)$t['file_checksum'] === (string)$v[1]) {
                        $out[] = ['ref' => $t['ref'], 'bbox' => $t['bbox'], 'region_index' => $t['region_index'] ?? 0];
                    }
                }
                return $out;
            }
            if (str_starts_with($q, 'UPDATE product_bag_tag SET bbox = ? WHERE ref = ?')) {
                foreach ($he['tags'] as &$t) {
                    if ((int)$t['ref'] === (int)$v[1]) {
                        $t['bbox'] = (string)$v[0];
                    }
                }
                unset($t);
                return [];
            }
            if (str_starts_with($q, 'INSERT INTO product_cutout_edit ')) {
                $bad_only = str_contains($q, '?,?,?,?,?,1,?');
                $ref_new = 1 + (int)max(array_merge([0], array_column($he['edits'], 'ref')));
                $he['edits'][] = $bad_only
                    ? ['ref' => $ref_new, 'resource' => $v[0], 'file_checksum' => $v[1], 'bbox' => $v[2], 'origin_bbox' => $v[3],
                       'prompt' => null, 'model' => $v[4], 'mask_png' => null, 'bad' => 1, 'user' => $v[5]]
                    : ['ref' => $ref_new, 'resource' => $v[0], 'file_checksum' => $v[1], 'bbox' => $v[2], 'origin_bbox' => $v[3],
                       'prompt' => $v[4], 'model' => $v[5], 'mask_png' => $v[6], 'bad' => 0, 'user' => $v[7]];
                return [];
            }
            if (str_starts_with($q, 'UPDATE product_cutout_edit SET bbox = ?, prompt = ?')) {
                # A recut writes bad = 0 literally (a person's recut clears "bad"); a rollback restores bad from a param.
                $restores = str_contains($q, 'bad = ?');
                foreach ($he['edits'] as &$e) {
                    if ((int)$e['ref'] === (int)$v[$restores ? 6 : 5]) {
                        [$e['bbox'], $e['prompt'], $e['model'], $e['mask_png']] = [$v[0], $v[1], $v[2], $v[3]];
                        $e['bad'] = $restores ? (int)$v[4] : 0;
                        $e['user'] = $v[$restores ? 5 : 4];
                    }
                }
                unset($e);
                return [];
            }
            if (str_starts_with($q, 'UPDATE product_cutout_edit SET bad = ?')) {
                foreach ($he['edits'] as &$e) {
                    if ((int)$e['ref'] === (int)$v[2]) {
                        [$e['bad'], $e['user']] = [(int)$v[0], $v[1]];
                    }
                }
                unset($e);
                return [];
            }
            if (str_starts_with($q, 'DELETE FROM product_cutout_edit WHERE ref = ?')) {
                $he['edits'] = array_values(array_filter($he['edits'], static fn(array $e): bool => (int)$e['ref'] !== (int)$v[0]));
                return [];
            }
            if (str_starts_with($q, 'DELETE FROM product_bag_tag WHERE ref = ?')) {
                $he['tags'] = array_values(array_filter($he['tags'] ?? [], static fn(array $t): bool => (int)$t['ref'] !== (int)$v[0]));
                return [];
            }
            if (str_starts_with($q, 'UPDATE product_bag_tag SET region_index = region_index - 1')) {
                if (!empty($he['tags'])) {
                    foreach ($he['tags'] as &$t) {
                        if ((int)$t['resource'] === (int)$v[0] && (string)$t['file_checksum'] === (string)$v[1] && (int)$t['region_index'] > (int)$v[2]) {
                            $t['region_index'] = (int)$t['region_index'] - 1;
                        }
                    }
                    unset($t);
                }
                return [];
            }
            if (str_contains($q, 'FROM product_cutout_edit WHERE resource IN')) {
                return array_values(array_filter($he['edits'], static fn(array $e): bool => in_array((int)$e['resource'], array_map('intval', $v), true)));
            }
            if (str_contains($q, 'FROM resource r LEFT JOIN product_region pr')) {
                $out = [];
                foreach ($v as $res) {
                    if (isset($he['resources'][(int)$res])) {
                        $g = $he['regions'][(int)$res] ?? null;
                        $out[] = ['resource' => (int)$res, 'file_checksum' => $he['resources'][(int)$res],
                                  'bbox' => $g['bbox'] ?? null, 'stamp' => $g['checksum'] ?? null];
                    }
                }
                return $out;
            }
            throw new RuntimeException('human_edit selfcheck: unhandled SQL: ' . $q);
        }
    }
}

include_once dirname(__DIR__) . '/include/product_recognition_backfill.php';
include_once dirname(__DIR__) . '/include/product_recognition_view.php';
include_once dirname(__DIR__) . '/include/product_recognition_cutout_edit.php';
include_once dirname(__DIR__) . '/include/product_recognition_regions_backfill.php';
include_once dirname(__DIR__) . '/include/product_recognition_bag_gates.php';
if ($he_fake) {
    include_once dirname(__DIR__) . '/include/product_recognition_bag_match.php';
}

$he_root = dirname(__DIR__);
$he_read = static fn(string $rel): string => (string)file_get_contents($he_root . '/' . $rel);
/** Source of one top-level function, from "function name(" to the closing brace in column 0. */
$he_fn = static function (string $source, string $name): string {
    return preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}\n/ms', $source, $m) === 1 ? $m[0] : '';
};

const HE_REF = 7;
const HE_CS = 'aa11bb22';
const HE_HUMAN = "\x89PNG\r\n-HUMAN-MASK-\x00\x01\xfe-distinct";
$he_A = [0.05, 0.10, 0.30, 0.90];
$he_B = [0.55, 0.10, 0.95, 0.90];
$he_H = [0.07, 0.12, 0.28, 0.88];        # a person's recut of A (IoU with A about 0.8)
$he_box_eq = static function ($a, $b): bool {
    $a = pr_cutout_edit_box($a);
    $b = pr_cutout_edit_box($b);
    if ($a === null || $b === null) {
        return false;
    }
    foreach ($a as $i => $n) {
        if (abs($n - $b[$i]) > 1e-9) {
            return false;
        }
    }
    return true;
};
$he_has_box = static function (array $boxes, array $want) use ($he_box_eq): bool {
    foreach ($boxes as $b) {
        if ($he_box_eq($b, $want)) {
            return true;
        }
    }
    return false;
};

# =================================================================================================
# 1. The pure overlay (no GD, no database): the rule, asserted where the Test image can run it
# =================================================================================================
$he_edit = static fn(array $bbox, ?array $origin, ?string $png, int $bad = 0): array
    => ['bbox' => $bbox, 'origin_bbox' => $origin, 'mask_png' => $png, 'bad' => $bad];

$ov = pr_cutout_edit_overlay([$he_A, $he_B], ['AUTO-A', 'AUTO-B'], [$he_edit($he_H, $he_A, HE_HUMAN)]);
pr_check('overlay: a recut replaces the box and mask of the cutout it binds to; the other cutout is untouched',
         $he_box_eq($ov['boxes'][0], $he_H) && $ov['pngs'][0] === HE_HUMAN && $ov['human'] === [0]
         && $he_box_eq($ov['boxes'][1], $he_B) && $ov['pngs'][1] === 'AUTO-B' && count($ov['boxes']) === 2);
$ov = pr_cutout_edit_overlay([], [], [$he_edit($he_H, $he_A, HE_HUMAN)]);
pr_check('overlay: the automatic pass found nothing: the human cutout is appended, mask bytes identical',
         count($ov['boxes']) === 1 && $he_box_eq($ov['boxes'][0], $he_H) && $ov['pngs'][0] === HE_HUMAN && $ov['human'] === [0]);
$ov = pr_cutout_edit_overlay([[0.6, 0.6, 0.9, 0.95]], [''], [$he_edit($he_H, $he_A, HE_HUMAN)]);
pr_check('overlay: the automatic pass found only other things: the human cutout is kept next to them',
         count($ov['boxes']) === 2 && $he_has_box($ov['boxes'], $he_H) && $ov['pngs'][array_search(true, array_map(static fn($b) => $b[0] === 0.07, $ov['boxes']), true)] === HE_HUMAN);
$ov = pr_cutout_edit_overlay([$he_A, $he_B], ['AUTO-A', 'AUTO-B'], [$he_edit($he_H, $he_A, HE_HUMAN, 1)]);
pr_check('overlay: a recut that is also bad keeps its mask and is on the bad list',
         $ov['pngs'][0] === HE_HUMAN && $ov['bad'] === [0] && $ov['human'] === [0]);
$ov = pr_cutout_edit_overlay([$he_A, $he_B], ['AUTO-A', 'AUTO-B'], [$he_edit($he_A, $he_A, null, 1)]);
pr_check('overlay: a bad-only edit keeps the automatic box and mask and is on the bad list',
         $ov['human'] === [] && $ov['bad'] === [0] && $ov['pngs'] === ['AUTO-A', 'AUTO-B'] && $he_box_eq($ov['boxes'][0], $he_A));
$ov = pr_cutout_edit_overlay([], [], [$he_edit($he_A, $he_A, null, 1)]);
pr_check('overlay: a bad-only edit is dormant when nothing binds: it never appends a cutout or makes a mask',
         $ov['boxes'] === [] && $ov['pngs'] === [] && $ov['bad'] === []);
$ov = pr_cutout_edit_overlay([$he_A, $he_B], ['AUTO-A', 'AUTO-B'], [
    $he_edit($he_H, $he_A, HE_HUMAN), $he_edit([0.08, 0.13, 0.27, 0.87], $he_A, 'HUMAN-TWO'),
]);
pr_check('overlay: two edits near one cutout bind one to one; neither is lost',
         count($ov['human']) === 2 && in_array(HE_HUMAN, $ov['pngs'], true) && in_array('HUMAN-TWO', $ov['pngs'], true));
$ov = pr_cutout_edit_overlay([$he_A, $he_B], ['AUTO-A', 'AUTO-B'], [$he_edit([0.0, 0.0, 0.5, 1.0], $he_A, HE_HUMAN)]);
pr_check('overlay: an automatic cutout mostly inside a recut box is dropped (merged bag), the recut stays',
         in_array(HE_HUMAN, $ov['pngs'], true) && in_array(0, $ov['human'], true));
$ov = pr_cutout_edit_overlay([[0.1, 0.1, 0.9, 0.9]], ['AUTO-BIG'], [$he_edit([0.4, 0.4, 0.5, 0.5], null, HE_HUMAN)]);
pr_check('overlay: a small added cutout inside a big automatic one does not swallow it; both are kept',
         $ov['dropped'] === [] && count($ov['boxes']) === 2 && $ov['pngs'][0] === 'AUTO-BIG' && $ov['pngs'][1] === HE_HUMAN);
$ov = pr_cutout_edit_overlay([[0.42, 0.42, 0.48, 0.48]], ['AUTO-SMALL'], [$he_edit([0.1, 0.1, 0.9, 0.9], null, HE_HUMAN)]);
pr_check('overlay: an automatic cutout wholly inside a bigger recut box is dropped',
         $ov['dropped'] === [0] && count($ov['boxes']) === 1 && $ov['pngs'][0] === HE_HUMAN);
$in = [$he_A, $he_B];
$in_png = ['AUTO-A', 'AUTO-B'];
pr_cutout_edit_overlay($in, $in_png, [$he_edit($he_H, $he_A, HE_HUMAN)]);
pr_check('overlay: inputs are not modified', $in === [$he_A, $he_B] && $in_png === ['AUTO-A', 'AUTO-B']);

# Property: whatever the automatic pass returns, every recut edit survives exactly once, byte for byte,
# and every automatic cutout the edits did not claim or swallow keeps its bytes.
mt_srand(67);
$he_rand_box = static function (): array {
    $x1 = mt_rand(0, 80) / 100;
    $y1 = mt_rand(0, 80) / 100;
    return [$x1, $y1, min(1.0, $x1 + mt_rand(5, 60) / 100), min(1.0, $y1 + mt_rand(5, 60) / 100)];
};
$he_prop_ok = true;
$he_prop_why = '';
for ($t = 0; $t < 400; $t++) {
    $auto = [];
    $pngs = [];
    for ($i = 0, $n = mt_rand(0, 4); $i < $n; $i++) {
        $auto[] = $he_rand_box();
        $pngs[] = 'AUTO-' . $t . '-' . $i;
    }
    $edits = [];
    for ($i = 0, $n = mt_rand(1, 3); $i < $n; $i++) {
        $recut = mt_rand(0, 3) > 0;
        $origin = $auto !== [] && mt_rand(0, 1) ? $auto[array_rand($auto)] : $he_rand_box();
        $edits[] = $he_edit($he_rand_box(), $origin, $recut ? 'HUMAN-' . $t . '-' . $i : null, mt_rand(0, 1));
    }
    $o = pr_cutout_edit_overlay($auto, $pngs, $edits);
    foreach ($edits as $i => $e) {
        if ($e['mask_png'] === null) {
            continue;
        }
        $at = array_keys(array_filter($o['pngs'], static fn($p) => $p === $e['mask_png']));
        if (count($at) !== 1 || !$he_box_eq($o['boxes'][$at[0]], $e['bbox']) || !in_array($at[0], $o['human'], true)) {
            $he_prop_ok = false;
            $he_prop_why = "trial $t edit $i";
            break 2;
        }
    }
    if (count($o['boxes']) !== count($o['pngs'])) {
        $he_prop_ok = false;
        $he_prop_why = "trial $t lengths";
        break;
    }
}
pr_check('overlay property: over 400 random automatic results every recut survives once with its own bytes' . ($he_prop_ok ? '' : " ($he_prop_why)"), $he_prop_ok);

# Seeds follow a recut only when they bind (against the PRE-edit boxes) to the edited index.
$he_ov_a = [0.10, 0.10, 0.60, 0.90];
$he_ov_b = [0.101, 0.10, 0.60, 0.90];                # IoU with a >= 0.9: two overlapping cutouts
pr_check('rekey: fixture is two overlapping cutouts (IoU >= ' . PR_BAG_REBIND_IOU . ')', pr_cutout_edit_iou($he_ov_a, $he_ov_b) >= PR_BAG_REBIND_IOU);
$he_seeds = [['ref' => 31, 'bbox' => json_encode($he_ov_a), 'region_index' => 0], ['ref' => 32, 'bbox' => json_encode($he_ov_b), 'region_index' => 1]];
pr_check('rekey: recut of cutout 0 takes only the seed bound to 0; the seed on overlapping cutout 1 is left (and the other way round)',
         pr_cutout_edit_seeds_on($he_seeds, HE_CS, [$he_ov_a, $he_ov_b], 0) === [31]
         && pr_cutout_edit_seeds_on($he_seeds, HE_CS, [$he_ov_a, $he_ov_b], 1) === [32]
         && pr_cutout_edit_seeds_on($he_seeds, 'other', [$he_ov_a, $he_ov_b], 0) === [31]);
# A photo shows the Fix/Add controls only when it has a current-stamp region row (a recut needs that row).
pr_check('fix controls: no row and a stale stamp are not current; a current row of zero boxes is (add a missing cutout)',
         !pr_region_row_is_current([], HE_CS)
         && !pr_region_row_is_current([['bbox' => '[]', 'checksum' => HE_CS . ':cw3']], HE_CS)
         && !pr_region_row_is_current([['bbox' => '', 'checksum' => pr_region_stamp('old')]], HE_CS)
         && pr_region_row_is_current([['bbox' => '', 'checksum' => pr_region_stamp(HE_CS)]], HE_CS)
         && pr_region_row_is_current([['bbox' => json_encode([$he_A]), 'checksum' => pr_region_stamp(HE_CS)]], HE_CS)
         && !pr_region_row_is_current([['bbox' => '', 'checksum' => pr_region_stamp('')]], ''));
$he_view_hook = $he_read('hooks/view.php');
pr_check('fix controls: the hook gates the Fix and Add blocks on pr_region_row_is_current and scopes its script to the panel',
         str_contains($he_view_hook, 'pr_region_row_is_current(') && str_contains($he_view_hook, 'class="RecordBox pr-panel"')
         && !str_contains($he_view_hook, 'document.querySelector(\'img[data-pr-thumb')
         && !str_contains($he_view_hook, "document.querySelector('.pr-fix-badge")
         && !str_contains($he_view_hook, "document.querySelectorAll('.pr-bag-ui")
         && !str_contains($he_view_hook, 'function rowEl'));

# =================================================================================================
# 2. Every automatic path against the fake database
# =================================================================================================
if (!$he_fake) {
    pr_he_skip('human edit paths on a fake database (a real database is loaded; never run fakes against it)');
} else {
    $he_mask = static fn(int $i): string => pr_mask_file(HE_REF, HE_CS, $i);
    $he_service = static function (string $mode) use ($he_A, $he_B): ?array {
        $reg = static fn(array $b): array => ['bbox' => $b];
        return match ($mode) {
            'down' => null,
            'empty' => ['regions' => []],
            'auto' => ['regions' => [$reg($he_A), $reg($he_B)]],
            'other' => ['regions' => [$reg([0.6, 0.6, 0.9, 0.95])]],
        };
    };
    $he_reset = static function (): void {
        $d = $GLOBALS['he']['dir'];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @mkdir($d . '/previews', 0777, true);
        $GLOBALS['he'] = ['dir' => $d, 'resources' => [], 'regions' => [], 'edits' => [], 'features' => [], 'tags' => [],
                          'log' => [], 'logs' => [], 'sysvars' => [], 'service_calls' => [], 'segment' => null];
        $GLOBALS['storagedir'] = $d . '/storage';
    };
    /**
     * A photo with a human edit already applied: stored boxes, masks, markers, the edit row.
     *
     * @param 'recut'|'recut_bad'|'bad_only' $variant
     * @param 'current'|'stale' $stamp
     */
    $he_world = static function (string $variant, string $stamp, bool $purge, string $seg, bool $studio_preview = false)
        use ($he_reset, $he_mask, $he_service, $he_A, $he_B, $he_H): void {
        $he_reset();
        $he = &$GLOBALS['he'];
        $he['resources'][HE_REF] = HE_CS;
        file_put_contents(get_resource_path(HE_REF, true, 'pre'), "this is not an image\n");
        if ($variant === 'bad_only') {
            $he['edits'][] = ['ref' => 1, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_A), 'origin_bbox' => json_encode($he_A),
                              'prompt' => null, 'model' => '', 'mask_png' => null, 'bad' => 1, 'user' => 3];
            $stored = [$he_A, $he_B];
            $bytes = ['AUTO-A-BYTES', 'AUTO-B-BYTES'];
        } else {
            $he['edits'][] = ['ref' => 1, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_H), 'origin_bbox' => json_encode($he_A),
                              'prompt' => '{"v":1}', 'model' => 'fake-model', 'mask_png' => HE_HUMAN, 'bad' => $variant === 'recut_bad' ? 1 : 0, 'user' => 3];
            $stored = [$he_H, $he_B];
            $bytes = [HE_HUMAN, 'AUTO-B-BYTES'];
        }
        $he['regions'][HE_REF] = ['bbox' => json_encode($stored), 'checksum' => $stamp === 'current' ? pr_region_stamp(HE_CS) : HE_CS . ':cw3'];
        foreach ($bytes as $i => $b) {
            pr_write_mask_bytes($he_mask($i), $b);
            pr_mark_studio_trim($he_mask($i), $i === 0 && $variant !== 'bad_only' ? '-' : PR_STUDIO_TRIM_VERSION);
        }
        if ($purge) {
            pr_purge_masks(HE_REF);
        }
        $he['segment'] = $he_service($seg);
    };
    /** What must still be true after any automatic pass. Returns '' or the first thing that is not. */
    $he_intact = static function (string $variant, bool $purge, string $seg, array $writes_before, bool $restores) use ($he_mask, $he_box_eq, $he_has_box, $he_A, $he_H): string {
        $he = $GLOBALS['he'];
        $edit = $he['edits'][0] ?? null;
        if ($edit === null || count($he['edits']) !== 1) {
            return 'the edit row is gone';
        }
        foreach (($he['log'] ?? []) as [$what]) {
            if (str_contains($what, 'product_cutout_edit')) {
                return 'an automatic pass wrote product_cutout_edit (' . $what . ')';
            }
        }
        if ($variant === 'bad_only') {
            if ($edit['mask_png'] !== null || (int)$edit['bad'] !== 1 || !$he_box_eq($edit['bbox'], $he_A)) {
                return 'the bad-only edit changed';
            }
            return '';
        }
        $want_bad = $variant === 'recut_bad' ? 1 : 0;
        if ($edit['mask_png'] !== HE_HUMAN || (int)$edit['bad'] !== $want_bad || !$he_box_eq($edit['bbox'], $he_H)) {
            return 'the recut edit row changed';
        }
        $row = $he['regions'][HE_REF] ?? null;
        $boxes = $row === null ? [] : pr_decode_bboxes($row['bbox']);
        if (!$he_has_box($boxes, $he_H)) {
            return 'the stored box list lost the human box';
        }
        $at = null;
        foreach ($boxes as $i => $b) {
            if ($he_box_eq($b, $he_H)) {
                $at = $i;
            }
        }
        $file = $he_mask($at);
        # A purged tmp file is derived: it comes back when a pass commits (service answers), never with other bytes.
        $restorable = !($purge && ($seg === 'down' || !$restores));
        if ($restorable) {
            if (!is_file($file) || file_get_contents($file) !== HE_HUMAN) {
                return 'the human mask bytes changed or the file is missing';
            }
            if (@file_get_contents($file . '.trim') !== '-') {
                return 'the human mask lost its studio marker';
            }
        } elseif (is_file($file) && file_get_contents($file) !== HE_HUMAN) {
            return 'a purged human mask came back with other bytes';
        }
        if ($seg === 'down' && $writes_before !== ($he['log'] ?? [])) {
            return 'the service was down and something was still written';
        }
        return '';
    };

    $he_paths = [
        'nightly --all, stale lane (pr_regions_backfill)' => [static function (): void {
            $GLOBALS['he']['stale'] = [HE_REF];
            $GLOBALS['he']['forward'] = [];
            pr_regions_backfill(5);
        }, true],
        'nightly --all, forward lane (pr_regions_backfill)' => [static function (): void {
            $GLOBALS['he']['forward'] = [HE_REF];
            $GLOBALS['he']['stale'] = [];
            pr_regions_backfill(5);
        }, true],
        'pr_ensure_regions (stale lane, --regions-backfill, view page)' => [static function (): void {
            pr_ensure_regions(HE_REF, $error);
        }, true],
        'upload hook (pr_ensure_region)' => [static function (): void {
            pr_ensure_region(HE_REF);
        }, true],
        '--regions (pr_regions_recompute)' => [static function (): void {
            pr_regions_recompute(HE_REF, $error);
        }, true],
        '--regions-recut-studio (pr_studio_recut_ref), automatic masks unmarked' => [static function () use ($he_mask): void {
            foreach ([0, 1] as $i) {                # an old automatic mask with no marker is what makes the pass look at the photo
                if (@file_get_contents($he_mask($i)) !== HE_HUMAN) {
                    @unlink($he_mask($i) . '.trim');
                }
            }
            pr_studio_recut_ref(HE_REF, false, $error);
        }, false],
    ];
    foreach ($he_paths as $label => [$run, $restores]) {
        $combos = 0;
        $moved = 0;
        $why = '';
        foreach (['recut', 'recut_bad', 'bad_only'] as $variant) {
            foreach (['current', 'stale'] as $stamp) {
                foreach ([false, true] as $purge) {
                    foreach (['down', 'empty', 'auto', 'other'] as $seg) {
                        $he_world($variant, $stamp, $purge, $seg);
                        $before = $GLOBALS['he']['log'];
                        $row_before = $GLOBALS['he']['regions'][HE_REF] ?? null;
                        try {
                            $run();
                        } catch (Throwable $e) {
                            $why = "$variant/$stamp/purge=" . (int)$purge . "/$seg threw " . $e->getMessage();
                            break 4;
                        }
                        $bad = $he_intact($variant, $purge, $seg, $before, $restores);
                        $moved += ($GLOBALS['he']['regions'][HE_REF] ?? null) !== $row_before ? 1 : 0;
                        $combos++;
                        if ($bad !== '') {
                            $why = "$variant/$stamp/purge=" . (int)$purge . "/service $seg: $bad";
                            break 4;
                        }
                    }
                }
            }
        }
        # The pass must have actually run (not a no-op): with an answering service the stored row moves in some cases.
        pr_check($restores ? "$label really ran: it rewrote the stored regions in $moved of the cases" : "$label ran: it only recuts a studio frame (GD cases below), here it leaves the stored regions alone ($moved changed)", $restores ? $moved > 0 : $moved === 0);
        pr_check("human edit survives $label ($combos cases: 3 edit kinds x stale/current x mask purged x service down/empty/finds other/finds same)" . ($why === '' ? '' : " - $why"), $why === '');
    }

    # Where the pass may legitimately write, it must still keep the other photos' behaviour.
    $he_world('recut', 'current', false, 'down');
    $GLOBALS['he']['resources'][9] = 'cc33dd44';
    file_put_contents(get_resource_path(9, true, 'pre'), "not an image\n");
    $GLOBALS['he']['regions'][9] = ['bbox' => json_encode([$he_B]), 'checksum' => pr_region_stamp('cc33dd44')];
    pr_regions_recompute(9, $err9);
    pr_check('--regions on a photo with NO edit still wipes its row first (the allowed delete), with the service down nothing is cached',
             !isset($GLOBALS['he']['regions'][9])
             && in_array(['DELETE product_region', [9]], $GLOBALS['he']['log'], true));
    pr_check('--regions on a photo with an edit does not delete its row or purge its masks, service down',
             isset($GLOBALS['he']['regions'][HE_REF]) && is_file($he_mask(0)) && file_get_contents($he_mask(0)) === HE_HUMAN
             && !in_array(['DELETE product_region', [HE_REF]], $GLOBALS['he']['log'], true));

    # An edit made for another file (checksum) is history: it never loads and never lands on the new file.
    $he_world('recut', 'stale', false, 'empty');
    $GLOBALS['he']['edits'][0]['file_checksum'] = 'deadbeef';
    pr_ensure_regions(HE_REF, $err);
    $row = $GLOBALS['he']['regions'][HE_REF];
    pr_check('an edit made for another file is not applied to the new file, and its row stays as history',
             pr_decode_bboxes($row['bbox']) === [] && count($GLOBALS['he']['edits']) === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === HE_HUMAN);

    # Missing mask, service answers: the human bytes come back from the stored blob.
    $he_world('recut', 'current', true, 'empty');
    pr_ensure_regions(HE_REF, $err);
    pr_check('a purged human mask is restored from the edit row when the next pass runs',
             is_file($he_mask(0)) && file_get_contents($he_mask(0)) === HE_HUMAN);

    # --- GD: real previews, so the automatic cutouts really are cut --------------------------------
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        pr_he_skip('human edit with a real studio preview (GD missing); the overlay and fake-service cases above ran');
    } else {
        $he_studio = static function (string $path): void {
            $im = imagecreatetruecolor(200, 200);
            imagefilledrectangle($im, 0, 0, 199, 199, imagecolorallocate($im, 255, 255, 255));
            imagefilledrectangle($im, 60, 60, 140, 140, imagecolorallocate($im, 25, 25, 30));
            imagepng($im, $path);
        };
        $he_world('recut', 'stale', false, 'down');
        $he_studio(get_resource_path(HE_REF, true, 'pre'));
        $fresh = pr_bboxes_from_image(get_resource_path(HE_REF, true, 'pre'));
        pr_check('GD fixture: a studio frame gives one automatic box', count($fresh) === 1);
        $studio_box = $fresh[0];
        $human_here = [$studio_box[0] + 0.03, $studio_box[1] + 0.03, $studio_box[2] - 0.03, $studio_box[3] - 0.03];
        $GLOBALS['he']['edits'][0]['bbox'] = json_encode($human_here);
        $GLOBALS['he']['edits'][0]['origin_bbox'] = json_encode($studio_box);
        pr_ensure_regions(HE_REF, $err);
        $boxes = pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox']);
        pr_check('GD, stale stamp, automatic studio cut: the human cutout replaces the studio cut of the same bag, bytes identical',
                 count($boxes) === 1 && $he_box_eq($boxes[0], $human_here) && file_get_contents($he_mask(0)) === HE_HUMAN
                 && @file_get_contents($he_mask(0) . '.trim') === '-');
        # A second automatic cutout still gets its real (GD) cut and the human one is left alone.
        $he_world('recut', 'stale', false, 'down');
        $he_studio(get_resource_path(HE_REF, true, 'pre'));
        pr_ensure_regions(HE_REF, $err);
        $boxes = pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox']);
        pr_check('GD, a recut of a different bag is appended to the studio cut; both masks exist, the human one byte for byte',
                 count($boxes) === 2 && $he_has_box($boxes, $he_H) && $he_has_box($boxes, $studio_box)
                 && is_file($he_mask(array_search(true, array_map(fn($b) => $he_box_eq($b, $studio_box), $boxes), true)))
                 && file_get_contents($he_mask(array_search(true, array_map(fn($b) => $he_box_eq($b, $he_H), $boxes), true))) === HE_HUMAN);
        # --regions-recut-studio with a real studio frame goes through pr_commit_regions' overlay.
        $he_world('recut', 'current', false, 'down');
        $he_studio(get_resource_path(HE_REF, true, 'pre'));
        @unlink($he_mask(1) . '.trim');
        $verdict = pr_studio_recut_ref(HE_REF, false, $err);
        $boxes = pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox']);
        pr_check("GD, --regions-recut-studio on a studio frame ($verdict): the human recut is kept, bytes identical",
                 $verdict === 'recut' && $he_has_box($boxes, $he_H)
                 && file_get_contents($he_mask(array_search(true, array_map(fn($b) => $he_box_eq($b, $he_H), $boxes), true))) === HE_HUMAN
                 && count($GLOBALS['he']['edits']) === 1);
    }

    # =============================================================================================
    # 3. pr_cutout_edit_apply_one: one cutout, never a rectangle crop of the others
    # =============================================================================================
    $he_reset();
    $he = &$GLOBALS['he'];
    $he['resources'][HE_REF] = HE_CS;
    $he_C = [0.35, 0.10, 0.50, 0.90];
    $he['regions'][HE_REF] = ['bbox' => json_encode([$he_A, $he_B, $he_C]), 'checksum' => pr_region_stamp(HE_CS)];
    foreach (['AUTO-A', 'AUTO-B', 'AUTO-C'] as $i => $b) {
        pr_write_mask_bytes($he_mask($i), $b . "\x00cut-by-the-service");
        pr_mark_studio_trim($he_mask($i), PR_STUDIO_TRIM_VERSION);
    }
    $he['features'] = [['ref' => 1, 'resource' => HE_REF], ['ref' => 2, 'resource' => 99]];
    $he_B2 = [0.52, 0.12, 0.92, 0.88];
    $he['log'] = [];
    $res = pr_cutout_edit_apply_one(HE_REF, HE_CS, 1, $he_B2, 'NEW-B-HUMAN');
    $boxes = pr_decode_bboxes($he['regions'][HE_REF]['bbox']);
    pr_check('apply_one: only the edited cutout changes: its box, bytes and "-" marker',
             $res['ok'] && $res['index'] === 1 && count($boxes) === 3 && $he_box_eq($boxes[1], $he_B2)
             && file_get_contents($he_mask(1)) === 'NEW-B-HUMAN' && @file_get_contents($he_mask(1) . '.trim') === '-');
    pr_check('apply_one: the other cutouts keep their boxes, mask bytes and markers (no rectangle crop, no recut)',
             $he_box_eq($boxes[0], $he_A) && $he_box_eq($boxes[2], $he_C)
             && file_get_contents($he_mask(0)) === "AUTO-A\x00cut-by-the-service" && file_get_contents($he_mask(2)) === "AUTO-C\x00cut-by-the-service"
             && @file_get_contents($he_mask(0) . '.trim') === PR_STUDIO_TRIM_VERSION && !is_file($he_mask(0) . '.fail') && !is_file($he_mask(2) . '.fail'));
    $suggestion_writes = array_values(array_filter($he['log'], static fn(array $l): bool => str_contains($l[0], 'product_suggestion')));
    pr_check('apply_one: writes one product_region row and clears suggestions of its own index only',
             count(array_filter($he['log'], static fn(array $l): bool => $l[0] === 'INSERT product_region')) === 1
             && count(array_filter($he['log'], static fn(array $l): bool => str_contains($l[0], 'product_region'))) === 1
             && $suggestion_writes !== [] && array_reduce($suggestion_writes, static fn(bool $ok, array $l): bool => $ok && ($l[1][1] ?? null) === 1, true)
             && !in_array(['DELETE product_region', [HE_REF]], $he['log'], true));
    pr_check('apply_one: the photo\'s cutout features are forgotten (they are stale), another photo\'s are not',
             array_column($he['features'], 'resource') === [99]);
    $before_masks = [file_get_contents($he_mask(0)), file_get_contents($he_mask(1)), file_get_contents($he_mask(2))];
    $res = pr_cutout_edit_apply_one(HE_REF, HE_CS, -1, [0.60, 0.60, 0.90, 0.95], 'ADDED-HUMAN');
    $boxes = pr_decode_bboxes($he['regions'][HE_REF]['bbox']);
    pr_check('apply_one: index -1 appends a fourth cutout and leaves the three others alone',
             $res['ok'] && $res['index'] === 3 && count($boxes) === 4 && file_get_contents($he_mask(3)) === 'ADDED-HUMAN'
             && [file_get_contents($he_mask(0)), file_get_contents($he_mask(1)), file_get_contents($he_mask(2))] === $before_masks);
    $he['log'] = [];
    pr_check('apply_one: an index that does not exist is refused as "changed" and writes nothing',
             pr_cutout_edit_apply_one(HE_REF, HE_CS, 9, $he_B2, 'X')['error'] === 'changed' && $he['log'] === [] && !is_file($he_mask(9)));
    pr_check('apply_one: a photo whose file changed is refused as "changed" and writes nothing',
             pr_cutout_edit_apply_one(HE_REF, 'ffff0000', 1, $he_B2, 'X')['error'] === 'changed' && $he['log'] === []);
    $he['lock_ok'] = false;
    pr_check('apply_one: a busy per-photo lock is "busy" and writes nothing',
             pr_cutout_edit_apply_one(HE_REF, HE_CS, 1, $he_B2, 'X')['error'] === 'busy' && $he['log'] === []
             && file_get_contents($he_mask(1)) === 'NEW-B-HUMAN');
    $he['lock_ok'] = true;
    pr_check('apply_one: an empty mask or a bad box is invalid and writes nothing',
             pr_cutout_edit_apply_one(HE_REF, HE_CS, 1, $he_B2, '')['error'] === 'invalid'
             && pr_cutout_edit_apply_one(HE_REF, HE_CS, 1, [0.1, 0.2], 'X')['error'] === 'invalid' && $he['log'] === []);

    # =============================================================================================
    # 4. Seeds after a recut: re-keyed to the new box; features stale by mask_mtime
    # =============================================================================================
    $he_reset();
    $he = &$GLOBALS['he'];
    $he['resources'][HE_REF] = HE_CS;
    $he['regions'][HE_REF] = ['bbox' => json_encode([$he_A, $he_B]), 'checksum' => pr_region_stamp(HE_CS)];
    pr_write_mask_bytes($he_mask(0), 'AUTO-A');
    pr_write_mask_bytes($he_mask(1), 'AUTO-B');
    $he['tags'] = [
        ['ref' => 11, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_A), 'region_index' => 0],
        ['ref' => 12, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_B), 'region_index' => 1],
        ['ref' => 13, 'resource' => 99, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_A), 'region_index' => 0],
    ];
    $he['features'] = [['ref' => 21, 'resource' => HE_REF, 'region_index' => 0, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_A), 'mask_mtime' => 100]];
    $feature_before = $he['features'][0];
    $moved = [0.10, 0.18, 0.22, 0.80];            # IoU with A about 0.46: under PR_BAG_REBIND_IOU
    $unbound_before = pr_bag_rebind(['region_index' => 0, 'file_checksum' => HE_CS, 'bbox' => $he_A], HE_CS, [0 => $moved, 1 => $he_B]);
    $res = pr_cutout_edit_apply_one(HE_REF, HE_CS, 0, $moved, 'RECUT-A');
    $tag_box = static fn(int $ref): array => pr_bag_stored_bbox((string)array_values(array_filter($GLOBALS['he']['tags'], static fn(array $t): bool => $t['ref'] === $ref))[0]['bbox']);
    pr_check('stale seed: a seed under the old box would no longer bind (IoU < ' . PR_BAG_REBIND_IOU . ') ...',
             $unbound_before === null && pr_cutout_edit_iou($he_A, $moved) < PR_BAG_REBIND_IOU);
    pr_check('stale seed: ... so apply_one re-keys it to the new box; other cutout\'s seed and other photo\'s seed are not touched',
             $res['ok'] && $he_box_eq($tag_box(11), $moved) && $he_box_eq($tag_box(12), $he_B) && $he_box_eq($tag_box(13), $he_A));
    $now = ['file_checksum' => HE_CS, 'bboxes' => pr_decode_bboxes($he['regions'][HE_REF]['bbox'])];
    $seed_row = ['region_index' => 0, 'file_checksum' => HE_CS, 'bbox' => $he['tags'][0]['bbox']];
    pr_check('stale seed: the re-keyed seed binds to the recut cutout again', pr_bag_bind_row($seed_row, $now) === 0);
    pr_check('stale seed: the feature row of the photo is forgotten by the recut', $he['features'] === []);
    $feature_row = array_merge($feature_before, ['bbox' => json_encode($moved)]);       # bound to the new box, old mask_mtime
    $split = pr_bag_split_features([$feature_row], [HE_REF => $now], static fn(array $r): ?int => 200);
    pr_check('stale seed: a feature row that survived with the OLD mask_mtime is stale (bound, but the mask changed), never current',
             $split['stale'] === [21] && $split['current'] === [] && $split['unverified'] === []);
    $same = pr_bag_split_features([['mask_mtime' => 200] + $feature_row], [HE_REF => $now], static fn(array $r): ?int => 200);
    pr_check('stale seed: with the same mask_mtime the same row is current (the check is the mtime, nothing else)',
             array_keys($same['current']) === [HE_REF . ':0'] && $same['stale'] === []);

    # --- rekey through the database path --------------------------------------------------------------
    $he_ov_a = [0.10, 0.10, 0.60, 0.90];
    $he_ov_b = [0.101, 0.10, 0.60, 0.90];
    $he_reset();
    $he = &$GLOBALS['he'];
    $he['resources'][HE_REF] = HE_CS;
    $he['regions'][HE_REF] = ['bbox' => json_encode([$he_ov_a, $he_ov_b]), 'checksum' => pr_region_stamp(HE_CS)];
    $he['tags'] = [['ref' => 41, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($he_ov_b), 'region_index' => 1]];
    $res = pr_cutout_edit_apply_one(HE_REF, HE_CS, 0, [0.12, 0.12, 0.58, 0.88], 'X');
    pr_check('rekey: apply_one on cutout 0 leaves the seed of the overlapping cutout 1 untouched (database path)',
             $res['ok'] && $he_box_eq($GLOBALS['he']['tags'][0]['bbox'], $he_ov_b));

    # --- save: rollback of a failed apply, bad marks, the bad map -------------------------------------
    $he_reset();
    $he = &$GLOBALS['he'];
    $he['resources'][HE_REF] = HE_CS;
    $he['regions'][HE_REF] = ['bbox' => json_encode([$he_A, $he_B]), 'checksum' => pr_region_stamp(HE_CS)];
    $he_prompt = ['v' => 1, 'box' => $he_A, 'points' => []];
    $he_blocked = pr_mask_dir();
    $he_block = static function (bool $on) use ($he_blocked): void {
        # A regular file where the mask directory should be (the real one set aside): the mask write fails, nothing else does.
        if ($on) {
            if (is_dir($he_blocked)) {
                rename($he_blocked, $he_blocked . '.aside');
            }
            @mkdir(dirname($he_blocked), 0777, true);
            file_put_contents($he_blocked, 'not a directory');
        } else {
            @unlink($he_blocked);
            if (is_dir($he_blocked . '.aside')) {
                rename($he_blocked . '.aside', $he_blocked);
            }
        }
    };
    $he_block(true);
    $he_warned = false;
    set_error_handler(static function () use (&$he_warned): bool {
        $he_warned = true;
        return true;
    });
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H, $he_prompt, 'PNG-ONE', 'm1', 3, $he_A);
    restore_error_handler();
    pr_check('save: a failed apply of a NEW edit rolls the inserted row back with no PHP warning and leaves the stored boxes alone',
             !$he_warned && !$res['ok'] && $res['error'] === 'write' && $GLOBALS['he']['edits'] === []
             && pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox']) === [$he_A, $he_B]);
    $he_block(false);
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H, $he_prompt, 'PNG-ONE', 'm1', 3, $he_A);
    pr_check('save: success stores one edit row (new box, origin box, mask bytes, model) and applies it to cutout 0',
             $res['ok'] && count($GLOBALS['he']['edits']) === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-ONE'
             && $he_box_eq($GLOBALS['he']['edits'][0]['bbox'], $he_H) && $he_box_eq($GLOBALS['he']['edits'][0]['origin_bbox'], $he_A)
             && $GLOBALS['he']['edits'][0]['model'] === 'm1' && file_get_contents($he_mask(0)) === 'PNG-ONE'
             && $he_box_eq(pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox'])[0], $he_H));
    $he_H2 = [0.08, 0.13, 0.27, 0.87];
    $he_block(true);
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H2, $he_prompt, 'PNG-TWO', 'm2', 4, $he_H);
    pr_check('save: a failed apply of a RE-edit puts the previous edit row back exactly (box, mask, model, user)',
             !$res['ok'] && count($GLOBALS['he']['edits']) === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-ONE'
             && $GLOBALS['he']['edits'][0]['model'] === 'm1' && (int)$GLOBALS['he']['edits'][0]['user'] === 3
             && $he_box_eq($GLOBALS['he']['edits'][0]['bbox'], $he_H));
    $he_block(false);
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H2, $he_prompt, 'PNG-TWO', 'm2', 4, $he_H);
    pr_check('save: a second recut of the same cutout updates that row, it does not add another',
             $res['ok'] && count($GLOBALS['he']['edits']) === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-TWO');
    pr_check('save: a seen box that no longer overlaps the cutout is refused as "changed"',
             pr_cutout_edit_save(HE_REF, HE_CS, 1, $he_B, $he_prompt, 'P', 'm', 4, $he_A)['error'] === 'changed');
    pr_check('bad map: empty while nothing is marked bad', pr_cutout_bad_map([HE_REF]) === []);
    $res = pr_cutout_edit_set_bad(HE_REF, HE_CS, 1, true, 5, $he_B);
    pr_check('set_bad: marking a cutout with no edit row creates a bad-only row; the bad map lists exactly that index',
             $res['ok'] && $res['bad'] === true && count($GLOBALS['he']['edits']) === 2 && $GLOBALS['he']['edits'][1]['mask_png'] === null
             && pr_cutout_bad_map([HE_REF]) === [HE_REF => [1]]);
    $res = pr_cutout_edit_set_bad(HE_REF, HE_CS, 1, false, 5, $he_B);
    pr_check('set_bad: unmarking a bad-only row deletes it; the bad map is empty again',
             $res['ok'] && count($GLOBALS['he']['edits']) === 1 && pr_cutout_bad_map([HE_REF]) === []);
    pr_cutout_edit_set_bad(HE_REF, HE_CS, 0, true, 5, $he_H2);
    pr_check('set_bad: a recut cutout marked bad keeps its mask and shows on the bad map',
             $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-TWO' && (int)$GLOBALS['he']['edits'][0]['bad'] === 1
             && pr_cutout_bad_map([HE_REF]) === [HE_REF => [0]]);
    pr_cutout_edit_set_bad(HE_REF, HE_CS, 0, false, 5, $he_H2);
    pr_check('set_bad: unmarking a recut cutout keeps the edit row and its mask (only bad goes back to 0)',
             count($GLOBALS['he']['edits']) === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-TWO' && (int)$GLOBALS['he']['edits'][0]['bad'] === 0);
    # A person's recut clears "bad" on that cutout; a failed apply puts the bad flag back with the rest of the row.
    pr_cutout_edit_set_bad(HE_REF, HE_CS, 0, true, 5, $he_H2);
    $he_H3 = [0.09, 0.14, 0.26, 0.86];
    $he_block(true);
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H3, $he_prompt, 'PNG-THREE', 'm3', 6, $he_H2);
    pr_check('save: a failed recut of a bad cutout leaves it bad with its old mask',
             !$res['ok'] && (int)$GLOBALS['he']['edits'][0]['bad'] === 1 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-TWO'
             && pr_cutout_bad_map([HE_REF]) === [HE_REF => [0]]);
    $he_block(false);
    $res = pr_cutout_edit_save(HE_REF, HE_CS, 0, $he_H3, $he_prompt, 'PNG-THREE', 'm3', 6, $he_H2);
    pr_check('save: a recut clears "bad cutout" on that cutout (bad map empty, mask replaced)',
             $res['ok'] && (int)$GLOBALS['he']['edits'][0]['bad'] === 0 && $GLOBALS['he']['edits'][0]['mask_png'] === 'PNG-THREE'
             && pr_cutout_bad_map([HE_REF]) === []);
    pr_check('save: the clearing is in the recut SQL itself, not a later step',
             str_contains($he_fn($he_read('include/product_recognition_cutout_edit.php'), 'pr_cutout_edit_save'), 'mask_png = ?, bad = 0'));
    $he_before = count($GLOBALS['he']['log'] ?? []);
    pr_cutout_edit_set_bad(HE_REF, HE_CS, 0, true, 5, $he_H3);
    $he_sug = array_filter(array_slice($GLOBALS['he']['log'] ?? [], $he_before), static fn(array $l): bool => str_starts_with($l[0], 'DELETE product_suggestion'));
    pr_check('set_bad: marking a cutout bad deletes that cutout\'s open per-bag suggestions', count($he_sug) === 1);
    $he_before = count($GLOBALS['he']['log'] ?? []);
    pr_cutout_edit_set_bad(HE_REF, HE_CS, 0, false, 5, $he_H3);
    pr_check('set_bad: unmarking deletes no suggestions',
             array_filter(array_slice($GLOBALS['he']['log'] ?? [], $he_before), static fn(array $l): bool => str_starts_with($l[0], 'DELETE product_suggestion')) === []);
    pr_check('recut.php: mask URL version carries the file size as well as the mtime (same-second recuts)',
             str_contains($he_read('pages/recut.php'), "filesize(\$mask)"));
    $he_H2 = $he_H3;
    pr_check('set_bad: an index that does not exist is "changed"; a photo whose file changed is "changed"',
             pr_cutout_edit_set_bad(HE_REF, HE_CS, 7, true, 5)['error'] === 'changed'
             && pr_cutout_edit_set_bad(HE_REF, 'ffff0000', 0, true, 5)['error'] === 'changed');

    # --- lock gaps ---------------------------------------------------------------------------------
    $he_reset();
    $he = &$GLOBALS['he'];
    $he['resources'][HE_REF] = HE_CS;
    file_put_contents(get_resource_path(HE_REF, true, 'pre'), "not an image\n");
    $he['regions'][HE_REF] = ['bbox' => json_encode([$he_A]), 'checksum' => pr_region_stamp(HE_CS)];
    $he['segment'] = ['regions' => [['bbox' => $he_B]]];
    $he['lock_ok'] = false;
    $got = pr_commit_regions(HE_REF, HE_CS, [$he_B], [], null, $lock_err);
    pr_check('commit: on a lock timeout nothing is written; the stored boxes come back and $error says why',
             count($got) === 1 && $he_box_eq($got[0], $he_A) && is_string($lock_err) && $lock_err !== '' && $GLOBALS['he']['log'] === []
             && pr_decode_bboxes($GLOBALS['he']['regions'][HE_REF]['bbox']) === [$he_A]);
    $lock_err = null;
    pr_ensure_regions(HE_REF, $lock_err, true);
    pr_check('commit: pr_ensure_regions hands the lock error to its caller (the backfill then skips the photo)',
             is_string($lock_err) && $lock_err !== '' && $GLOBALS['he']['log'] === []);
    $lock_err = null;
    pr_regions_recompute(HE_REF, $lock_err);
    pr_check('recompute: on a lock timeout it deletes nothing, purges nothing and reports an error',
             is_string($lock_err) && $lock_err !== '' && isset($GLOBALS['he']['regions'][HE_REF]) && $GLOBALS['he']['log'] === []);
    $GLOBALS['he']['lock_ok'] = true;
    $lock_err = null;
    $GLOBALS['he']['lock_calls'] = [];
    pr_regions_recompute(HE_REF, $lock_err);
    pr_check('recompute: with the lock and no edits it still wipes the row first, after taking the lock',
             in_array(['DELETE product_region', [HE_REF]], $GLOBALS['he']['log'], true) && $GLOBALS['he']['lock_calls'] !== []);
    $he_mask_a = pr_mask_file(HE_REF, HE_CS, 0);
    pr_write_mask_bytes($he_mask_a, 'ONE');
    pr_write_mask_bytes($he_mask_a, 'TWO');
    pr_check('mask write: a unique temp name per write, no .tmp file left behind, last bytes win',
             file_get_contents($he_mask_a) === 'TWO' && glob(dirname($he_mask_a) . '/*.tmp') === []
             && !str_contains($he_fn($he_read('include/product_recognition_view.php'), 'pr_write_mask_bytes'), "\$dest . '.tmp'"));
}

# =================================================================================================
# 5. Structural guard: only allow-listed functions write regions, edits or masks
# =================================================================================================
# A new automatic writer has to be added here on purpose, which is the point.
$he_allow = [
    'region_write' => [
        'pr_commit_regions_locked' => 'the one automatic writer: overlays human edits first',
        'pr_cutout_edit_apply_locked' => 'a person\'s single-cutout apply (pr_cutout_edit_apply_one)',
        'pr_cutout_edit_delete' => 'a person deletes a human-added cutout (origin_bbox IS NULL)',
        'pr_regions_recompute' => 'DELETE only, and only after the has-edits branch returned (checked below)',
        'HookProduct_recognitionAllBeforedeleteresourcefromdb' => 'the resource really is deleted',
    ],
    'edit_write' => [
        'pr_cutout_edit_save' => 'a person saves or rolls back a recut',
        'pr_cutout_edit_set_bad' => 'a person marks a cutout bad or not bad',
        'pr_cutout_edit_delete' => 'a person deletes a human-added cutout (origin_bbox IS NULL)',
        'HookProduct_recognitionAllBeforedeleteresourcefromdb' => 'the resource really is deleted',
    ],
    'mask_write' => [
        'pr_write_mask_bytes' => 'definition',
        'pr_write_product_mask' => 'definition',
        'pr_write_bbox_crop' => 'definition (pr_write_product_mask\'s plain crop)',
        'pr_commit_regions_locked' => 'the one automatic writer',
        'pr_cutout_edit_apply_locked' => 'a person\'s single-cutout apply',
    ],
    'mask_purge' => [
        'pr_purge_masks' => 'definition',
        'pr_regions_recompute' => 'only after the has-edits branch returned (checked below)',
        'HookProduct_recognitionAllBeforedeleteresourcefromdb' => 'the resource really is deleted',
    ],
];
$he_rules = [
    'region_write' => '/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+product_region\b/i',
    'edit_write' => '/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+product_cutout_edit\b/i',
    'mask_write' => '/\b(pr_write_mask_bytes|pr_write_product_mask|pr_write_bbox_crop)\s*\(/',
    'mask_purge' => '/\bpr_purge_masks\s*\(/',
];
$he_files = array_merge(
    glob($he_root . '/include/*.php') ?: [],
    glob($he_root . '/scripts/*.php') ?: [],
    glob($he_root . '/hooks/*.php') ?: [],
    glob($he_root . '/pages/*.php') ?: [],
    glob($he_root . '/*.php') ?: []
);
$he_found = [];
$he_seen_total = 0;
foreach ($he_files as $file) {
    if (str_contains(basename($file), 'selfcheck')) {
        continue;           # the checks quote these strings
    }
    $src = (string)file_get_contents($file);
    $fn_at = [];
    preg_match_all('/^\s*(?:static\s+)?function\s+(\w+)\s*\(/m', $src, $fm, PREG_OFFSET_CAPTURE);
    foreach ($fm[1] as [$name, $pos]) {
        $fn_at[$pos] = $name;
    }
    foreach ($he_rules as $rule => $re) {
        preg_match_all($re, $src, $mm, PREG_OFFSET_CAPTURE);
        foreach ($mm[0] as [$hit, $pos]) {
            $line_start = strrpos(substr($src, 0, $pos), "\n");
            $line = substr($src, $line_start === false ? 0 : $line_start + 1, strpos($src . "\n", "\n", $pos) - ($line_start === false ? 0 : $line_start + 1));
            if (preg_match('/^\s*(\*|#|\/\/)/', $line) === 1) {
                continue;       # a comment
            }
            $in = '';
            foreach ($fn_at as $p => $name) {
                if ($p <= $pos) {
                    $in = $name;
                }
            }
            $he_seen_total++;
            # A function definition line is the definition itself; allow-listed under 'definition'.
            if (!isset($he_allow[$rule][$in])) {
                $he_found[] = substr($file, strlen($he_root) + 1) . ':' . (substr_count(substr($src, 0, $pos), "\n") + 1)
                    . " $rule in " . ($in === '' ? '(top level)' : $in . '()') . ': ' . trim($hit);
            }
        }
    }
}
pr_check('structural guard: scanned ' . count($he_files) . ' source files, ' . $he_seen_total . ' write/purge sites, all in the allow-list'
         . ($he_found === [] ? '' : ' - OFFENDING: ' . implode('; ', $he_found)), $he_found === [] && $he_seen_total >= 8);

$he_view = $he_read('include/product_recognition_view.php');
$he_edit_src = $he_read('include/product_recognition_cutout_edit.php');
$he_recompute = $he_fn($he_edit_src, 'pr_regions_recompute');
$he_cut = static fn(string $body, string $needle): int => ($p = strpos($body, $needle)) === false ? -1 : $p;
pr_check('structural guard: pr_regions_recompute takes the lock, checks the edits, and only then deletes (no edits) or forces the recompute',
         $he_recompute !== ''
         && $he_cut($he_recompute, 'pr_cutout_edit_lock($ref)') >= 0
         && $he_cut($he_recompute, 'pr_cutout_edits_load') > $he_cut($he_recompute, 'pr_cutout_edit_lock($ref)')
         && $he_cut($he_recompute, 'if (!$has_edits)') > $he_cut($he_recompute, 'pr_cutout_edits_load')
         && $he_cut($he_recompute, 'DELETE FROM product_region') > $he_cut($he_recompute, 'if (!$has_edits)')
         && $he_cut($he_recompute, 'pr_purge_masks') > $he_cut($he_recompute, 'DELETE FROM product_region')
         && $he_cut($he_recompute, 'pr_cutout_edit_unlock($ref)') > $he_cut($he_recompute, 'pr_purge_masks')
         && $he_cut($he_recompute, 'pr_ensure_regions($ref, $error, $has_edits)') > $he_cut($he_recompute, 'pr_cutout_edit_unlock($ref)'));
pr_check('structural guard: pr_commit_regions_locked loads the edits and overlays them before its first write',
         ($body = $he_fn($he_view, 'pr_commit_regions_locked')) !== ''
         && $he_cut($body, 'pr_cutout_edits_load') > 0 && $he_cut($body, 'pr_cutout_edit_overlay') > $he_cut($body, 'pr_cutout_edits_load')
         && $he_cut($body, 'INSERT INTO product_region') > $he_cut($body, 'pr_cutout_edit_overlay')
         && $he_cut($body, 'pr_write_mask_bytes') > $he_cut($body, 'pr_cutout_edit_overlay'));
pr_check('structural guard: every automatic region writer goes through pr_commit_regions (ensure, studio recut)',
         str_contains($he_fn($he_view, 'pr_ensure_regions'), 'pr_commit_regions(')
         && str_contains($he_fn($he_view, 'pr_studio_recut_ref'), 'pr_commit_regions(')
         && str_contains($he_fn($he_view, 'pr_ensure_region'), 'pr_ensure_regions(')
         && str_contains($he_fn($he_view, 'pr_commit_regions'), 'pr_commit_regions_locked('));
pr_check('structural guard: the resource delete hook removes the edit rows (a deleted photo has no edits to keep)',
         str_contains($he_fn($he_read('hooks/all.php'), 'HookProduct_recognitionAllBeforedeleteresourcefromdb'), 'DELETE FROM product_cutout_edit WHERE resource'));
$he_cli = $he_read('scripts/product_recognition_cli.php');
pr_check('structural guard: the CLI --regions mode calls pr_regions_recompute and keeps no delete of its own',
         str_contains($he_cli, 'pr_regions_recompute(') && !preg_match('/DELETE\s+FROM\s+product_region/i', $he_cli));
pr_check('structural guard: pr_cutout_edit_apply_locked gates logScript on CLI so web JSON replies stay clean',
         str_contains($he_fn($he_edit_src, 'pr_cutout_edit_apply_locked'), "PHP_SAPI === 'cli'")
         && !str_contains($he_fn($he_edit_src, 'pr_cutout_edit_apply_locked'), 'logScript("'));

# =================================================================================================
# 6. Bad cutouts
# =================================================================================================
$he_tag = ['ref' => 5, 'resource' => 5, 'region_index' => 0, 'file_checksum' => 'abc', 'bbox' => '[0.1,0.1,0.5,0.9]', 'name_node' => 7, 'colorway_node' => 3];
$he_now = ['file_checksum' => 'abc', 'bboxes' => [0 => [.1, .1, .5, .9], 1 => [.55, .1, .95, .9]]];
$he_feat = ['status' => 'ok', 'attempts' => 0];
pr_check('bad: a seed on a bad cutout is excluded with reason bad_cutout and the cutout it is on',
         pr_bag_seed_reason($he_tag, $he_now, $he_feat, [7 => 'P'], [3 => 'C'], [], [0]) === ['reason' => 'bad_cutout', 'region' => 0]
         && pr_bag_seed_reason($he_tag, $he_now, $he_feat, [7 => 'P'], [3 => 'C'], [], [1]) === ['reason' => '', 'region' => 0]
         && pr_bag_seed_reason($he_tag, $he_now, $he_feat, [7 => 'P'], [3 => 'C'])['reason'] === '');
pr_check('bad: the seed reason order is kept: gone node, gone photo, changed file and no overlap come before bad_cutout',
         pr_bag_seed_reason($he_tag, $he_now, $he_feat, [], [3 => 'C'], [], [0])['reason'] === 'node_gone'
         && pr_bag_seed_reason($he_tag, null, null, [7 => 'P'], [3 => 'C'], [], [0])['reason'] === 'resource_gone'
         && pr_bag_seed_reason(['file_checksum' => 'new'] + $he_tag, $he_now, null, [7 => 'P'], [3 => 'C'], [], [0])['reason'] === 'file_changed'
         && pr_bag_seed_reason(['bbox' => '[0.1,0.1,0.2,0.2]'] + $he_tag, $he_now, null, [7 => 'P'], [3 => 'C'], [], [0])['reason'] === 'no_cutout_overlaps');
pr_check('bad: a bad seed is not acceptable and not waiting for features either',
         !pr_bag_seed_reason_acceptable('bad_cutout'));
$he_pm = ['name_node' => null, 'colorway_node' => 3];
$he_ps = ['name_node' => 7, 'colorway_node' => 3];
$he_pp = ['products' => [7], 'colorways' => [], 'cutouts' => 1];
$he_pw = static fn(?int $bound, bool $bad): array
    => pr_bag_pre_write_verdict($bound, $he_pm, $he_ps, false, false, false, true, $he_pp, true, true, true, true, $bad);
pr_check('bad: pre-write verdict is gone/bad_cutout on a bad cutout, ok on the same facts when it is not bad',
         $he_pw(0, true)['status'] === 'gone' && $he_pw(0, true)['reason'] === 'bad_cutout' && $he_pw(0, true)['plan'] === null
         && $he_pw(0, false)['status'] === 'ok' && $he_pw(null, true)['reason'] === 'cutout');
pr_check('bad: the default (no bad flag) leaves every existing verdict as it was',
         pr_bag_pre_write_verdict(0, $he_pm, $he_ps, false, false, false, true, $he_pp, true, true)['status'] === 'ok');
$he_stored = [['ref' => 11, 'region_index' => 0], ['ref' => 12, 'region_index' => 1], ['ref' => 13, 'region_index' => 2]];
pr_check('bad: the feature refs to drop are exactly the bad cutouts\' rows',
         pr_bag_bad_feature_refs($he_stored, [0, 2]) === [11, 13] && pr_bag_bad_feature_refs($he_stored, []) === []
         && pr_bag_bad_feature_refs($he_stored, [5]) === [] && pr_bag_bad_feature_refs([], [0]) === []);
$he_rows = [['resource' => 5, 'region_index' => 0], ['resource' => 5, 'region_index' => 1], ['resource' => 6, 'region_index' => 1], ['resource' => 6, 'region_index' => 0]];
pr_check('bad: filtering drops only the bad index of the bad photo, keeps order, resets keys; no bad map is a no-op',
         pr_bag_without_bad($he_rows, [5 => [1]]) === [$he_rows[0], $he_rows[2], $he_rows[3]]
         && pr_bag_without_bad($he_rows, [5 => [0], 6 => [0, 1]]) === [$he_rows[1]]
         && pr_bag_without_bad($he_rows, []) === $he_rows && pr_bag_without_bad([], [5 => [1]]) === []
         && array_keys(pr_bag_without_bad($he_rows, [5 => [0]])) === [0, 1, 2]);
pr_check('bad: membership is by cutout index, strictly',
         pr_bag_cutout_is_bad([0, 2], 2) && !pr_bag_cutout_is_bad([0, 2], 1) && !pr_bag_cutout_is_bad([], 0));

$he_match = $he_read('include/product_recognition_bag_match.php');
$he_funcs = $he_read('include/product_recognition_functions.php');
$he_users = [
    ['pr_bag_backfill_features', $he_match, ['pr_cutout_bad_map(', 'pr_bag_bad_feature_refs(', 'pr_bag_cutout_is_bad(', 'pr_bag_drop_bad_features(']],
    ['pr_bag_load_competitors', $he_match, ['pr_cutout_bad_map(', 'pr_bag_cutout_is_bad(']],
    ['pr_bag_load_cutout_page', $he_match, ['pr_cutout_bad_map(', 'pr_bag_without_bad(']],
    ['pr_bag_save_tag', $he_match, ['pr_cutout_bad_map(', 'pr_bag_cutout_is_bad(']],
    ['pr_bag_import_tags', $he_match, ['pr_cutout_bad_map(', 'pr_bag_cutout_is_bad(']],
    ['pr_bag_pre_write', $he_match, ['pr_cutout_bad_map(', 'pr_bag_cutout_is_bad(', '$cutout_bad']],
    ['pr_bag_load_seeds', $he_match, ['pr_cutout_bad_map(', '$bad_map']],
    ['pr_bag_seed_reason_now', $he_match, ['pr_cutout_bad_map(']],
    ['pr_classify_regions', $he_funcs, ['pr_cutout_bad_map(', 'pr_bag_cutout_is_bad(']],
];
foreach ($he_users as [$fn, $src, $needles]) {
    $body = $he_fn($src, $fn);
    $missing = array_values(array_filter($needles, static fn(string $n): bool => !str_contains($body, $n)));
    pr_check("bad: $fn uses " . implode(', ', $needles), $body !== '' && $missing === []);
}
pr_check('bad: pr_bag_run_match pages the cutouts with bad ones skipped but keeps its cursor on the unfiltered page',
         str_contains($he_fn($he_match, 'pr_bag_run_match'), 'pr_bag_load_cutout_page($after, $page, true, $last_ref)')
         && str_contains($he_fn($he_match, 'pr_bag_drop_stale_pass'), 'pr_bag_load_cutout_page($after, 500, false)'));
pr_check('bad: saving a seed and accepting a match refuse a bad cutout (pr_bag_accept_match runs pr_bag_pre_write)',
         str_contains($he_fn($he_match, 'pr_bag_save_tag'), "'bad_cutout'")
         && str_contains($he_fn($he_match, 'pr_bag_accept_match'), 'pr_bag_pre_write('));

# =================================================================================================
# 7. Prompt rules: the same accept/reject table as scripts/test_recut.py; no model name in the PHP
# =================================================================================================
# KEEP IDENTICAL to PROMPT_CASES in scripts/test_recut.py (between its PROMPT-CASES markers): this
# file reads that table and fails when the two differ. label => [JSON text, valid].
$he_prompt_cases = [
    ['box only', '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":[]}', true],
    ['box, points key absent', '{"v":1,"box":[0.1,0.2,0.5,0.6]}', true],
    ['box, points null', '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":null}', true],
    ['box with integer corners', '{"v":1,"box":[0,0,1,1]}', true],
    ['unknown extra key is ignored', '{"v":1,"box":[0.1,0.2,0.5,0.6],"extra":1}', true],
    ['one include point, box null', '{"v":1,"box":null,"points":[{"x":0.5,"y":0.5,"label":1}]}', true],
    ['one include point, box absent', '{"v":1,"points":[{"x":0.5,"y":0.5,"label":1}]}', true],
    ['box plus exclude point', '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":[{"x":0.2,"y":0.3,"label":0}]}', true],
    ['include and exclude points, no box', '{"v":1,"points":[{"x":0.2,"y":0.3,"label":0},{"x":0.4,"y":0.4,"label":1}]}', true],
    ['no box, no points', '{"v":1,"box":null,"points":[]}', false],
    ['only an exclude point', '{"v":1,"points":[{"x":0.5,"y":0.5,"label":0}]}', false],
    ['version 2', '{"v":2,"box":[0.1,0.2,0.5,0.6]}', false],
    ['version missing', '{"box":[0.1,0.2,0.5,0.6]}', false],
    ['version true', '{"v":true,"box":[0.1,0.2,0.5,0.6]}', false],
    ['version as string', '{"v":"1","box":[0.1,0.2,0.5,0.6]}', false],
    ['version as float', '{"v":1.0,"box":[0.1,0.2,0.5,0.6]}', false],
    ['not JSON', '{nope', false],
    ['JSON list', '[1]', false],
    ['JSON scalar', '5', false],
    ['JSON null', 'null', false],
    ['inverted box', '{"v":1,"box":[0.5,0.2,0.1,0.6]}', false],
    ['tiny box', '{"v":1,"box":[0.1,0.1,0.105,0.5]}', false],
    ['pixel coordinates, not fractions', '{"v":1,"box":[10,20,300,400]}', false],
    ['coordinate above 1', '{"v":1,"box":[0.1,0.1,1.2,0.5]}', false],
    ['negative coordinate', '{"v":1,"box":[-0.1,0.1,0.5,0.5]}', false],
    ['NaN', '{"v":1,"box":[0.1,0.1,NaN,0.5]}', false],
    ['Infinity', '{"v":1,"box":[0.1,0.1,Infinity,0.5]}', false],
    ['string coordinate', '{"v":1,"box":["0.1",0.1,0.5,0.5]}', false],
    ['null coordinate', '{"v":1,"box":[null,0.1,0.5,0.5]}', false],
    ['boolean coordinate', '{"v":1,"box":[true,0.1,0.5,0.5]}', false],
    ['box with 3 numbers', '{"v":1,"box":[0.1,0.1,0.5]}', false],
    ['box with 5 numbers', '{"v":1,"box":[0.1,0.1,0.5,0.6,0.7]}', false],
    ['box as an object', '{"v":1,"box":{"a":0.1,"b":0.1,"c":0.5,"d":0.6}}', false],
    ['box as a string', '{"v":1,"box":"0.1,0.1,0.5,0.6"}', false],
    ['points as an object', '{"v":1,"points":{"a":{"x":0.5,"y":0.5,"label":1}}}', false],
    ['point that is not an object', '{"v":1,"points":[[0.5,0.5,1]]}', false],
    ['point label 2', '{"v":1,"points":[{"x":0.5,"y":0.5,"label":2}]}', false],
    ['point label true', '{"v":1,"points":[{"x":0.5,"y":0.5,"label":true}]}', false],
    ['point label 1.0', '{"v":1,"points":[{"x":0.5,"y":0.5,"label":1.0}]}', false],
    ['point label missing', '{"v":1,"points":[{"x":0.5,"y":0.5}]}', false],
    ['point x missing', '{"v":1,"points":[{"y":0.5,"label":1}]}', false],
    ['point x above 1', '{"v":1,"points":[{"x":1.5,"y":0.5,"label":1}]}', false],
];
$he_wrong = [];
foreach ($he_prompt_cases as [$label, $text, $valid]) {
    if ((pr_recut_parse_prompt($text) !== null) !== $valid) {
        $he_wrong[] = $label;
    }
}
pr_check('prompt: pr_recut_parse_prompt accepts/rejects all ' . count($he_prompt_cases) . ' table cases as segment_products.parse_prompt does'
         . ($he_wrong === [] ? '' : ' - WRONG: ' . implode('; ', $he_wrong)), $he_wrong === []);
$he_points = static fn(int $n): string => '{"v":1,"points":[' . implode(',', array_fill(0, $n, '{"x":0.5,"y":0.5,"label":1}')) . ']}';
pr_check('prompt: 32 points are accepted, 33 rejected (both implementations)',
         pr_recut_parse_prompt($he_points(32)) !== null && pr_recut_parse_prompt($he_points(33)) === null);
$he_ok = pr_recut_parse_prompt('{"v":1,"box":[0,0,1,1],"points":[{"x":1,"y":0,"label":0}]}');
pr_check('prompt: a valid prompt parses to fractions as floats, label kept; an array input works like its JSON',
         $he_ok === ['v' => 1, 'box' => [0.0, 0.0, 1.0, 1.0], 'points' => [['x' => 1.0, 'y' => 0.0, 'label' => 0]]]
         && pr_recut_parse_prompt(['v' => 1, 'box' => [0.1, 0.2, 0.5, 0.6]]) !== null);
$he_py = $he_read('scripts/test_recut.py');
$he_table_py = [];
if (preg_match('/# PROMPT-CASES-BEGIN\n(.*?)# PROMPT-CASES-END/s', $he_py, $m) === 1) {
    foreach (explode("\n", $m[1]) as $line) {
        if (preg_match('/^\s*\("([^"]*)",\s*\'(.*)\',\s*(True|False)\),\s*$/', $line, $c) === 1) {
            $he_table_py[] = [$c[1], $c[2], $c[3] === 'True'];
        }
    }
}
pr_check('prompt: the table above is identical to PROMPT_CASES in scripts/test_recut.py (' . count($he_table_py) . ' cases there)',
         $he_table_py === $he_prompt_cases && str_contains($he_py, 'product_recognition_selfcheck_human_edit.php'));

# Model-agnostic: coordinates are fractions of the image, and no model name lives in the PHP side.
$he_forbidden = '/\b(sam|sam2|sam3|sam_?vit|ultralytics|yolo|yolov?\d*|dinov?2?|segment anything|mobile_?sam)\b/i';
$he_recut_page = $he_read('pages/recut.php');
$he_surface = [
    'pages/recut.php' => $he_recut_page,
    'pr_recut_request' => $he_fn($he_edit_src, 'pr_recut_request'),
    'pr_recut_parse_prompt' => $he_fn($he_edit_src, 'pr_recut_parse_prompt'),
    'pr_recut_text' => $he_fn($he_edit_src, 'pr_recut_text'),
    'pr_cutout_edit_save' => $he_fn($he_edit_src, 'pr_cutout_edit_save'),
];
$he_named = [];
foreach ($he_surface as $where => $body) {
    if ($body === '') {
        $he_named[] = "$where (not found)";
    } elseif (preg_match($he_forbidden, $body, $m) === 1) {
        $he_named[] = "$where mentions '" . $m[0] . "'";
    }
}
pr_check('model-agnostic: pages/recut.php and the recut request/prompt/save code never name SAM or any model'
         . ($he_named === [] ? '' : ' - ' . implode('; ', $he_named)), $he_named === []);
pr_check('model-agnostic: the model string comes only from the service reply, and the request carries the prompt alone',
         str_contains($he_fn($he_edit_src, 'pr_recut_request'), "(string)(\$res['model'] ?? '')")
         && str_contains($he_fn($he_edit_src, 'pr_recut_request'), "['prompt' => (string)json_encode(\$prompt)]")
         && !preg_match('/[\'"]model[\'"]\s*=>\s*[\'"]/', $he_recut_page));
if ($he_fake) {
    $he_reset();
    $GLOBALS['he']['resources'][HE_REF] = HE_CS;
    file_put_contents(get_resource_path(HE_REF, true, 'pre'), "not an image\n");
    $GLOBALS['he']['recut'] = ['bbox' => [0.1, 0.2, 0.5, 0.6], 'png_base64' => base64_encode('SERVICE-PNG'), 'model' => 'whatever-model-9'];
    $prompt = pr_recut_parse_prompt('{"v":1,"box":[0.1,0.2,0.5,0.6],"points":[{"x":0.3,"y":0.4,"label":1}]}');
    $cut = pr_recut_request(HE_REF, $prompt, $err);
    $sent = $GLOBALS['he']['service_calls'][0] ?? [];
    pr_check('model-agnostic: pr_recut_request posts only {prompt} to /recut and returns the service\'s model string untouched',
             $cut !== null && $cut['model'] === 'whatever-model-9' && $cut['png'] === 'SERVICE-PNG' && ($sent['path'] ?? '') === '/recut'
             && array_keys($sent['fields'] ?? []) === ['prompt'] && json_decode($sent['fields']['prompt'], true) === $prompt);
    $GLOBALS['he']['recut'] = null;
    pr_check('model-agnostic: a service that is down gives an error sentence and no cutout',
             pr_recut_request(HE_REF, $prompt, $err) === null && is_string($err) && $err !== '');
} else {
    pr_he_skip('pr_recut_request against a fake service (real database loaded)');
}

# --- Delete added cutout, auto-refresh, Exclude mode & live preview ----------------------
$he_view_src = $he_read('hooks/view.php');
pr_check('cutout UX: pages/recut.php wires do=delete to pr_cutout_edit_delete() and runs pr_cutout_auto_detect() on recut',
         str_contains($he_recut_page, "\$do === 'delete'")
         && str_contains($he_recut_page, 'pr_cutout_edit_delete(')
         && str_contains($he_recut_page, 'pr_cutout_auto_detect('));
pr_check('cutout UX: view panel has Delete button for added cutouts, Exclude mode toggle, live cutout preview, and auto-reload on Add/Delete',
         str_contains($he_view_src, 'pr-fix-delete')
         && str_contains($he_view_src, 'pr-fix-mode')
         && str_contains($he_view_src, 'pr-fix-result')
         && str_contains($he_view_src, 'function reloadView()')
         && str_contains($he_view_src, "post({'do': 'delete'})"));
if ($he_fake) {
    $he_reset();
    $GLOBALS['he']['resources'][HE_REF] = HE_CS;
    $auto_box = [0.05, 0.05, 0.40, 0.40];
    $added_box = [0.50, 0.50, 0.90, 0.90];
    pr_commit_regions(HE_REF, HE_CS, [$auto_box], ['AUTO-PNG'], null);
    $added = pr_cutout_edit_save(HE_REF, HE_CS, -1, $added_box, ['v' => 1, 'box' => $added_box, 'points' => []], 'ADDED-PNG', 'm1', 1);
    pr_check('delete: human-added cutout is appended at index 1', $added['ok'] && ($added['index'] ?? -1) === 1);
    $deny_auto = pr_cutout_edit_delete(HE_REF, HE_CS, 0, $auto_box);
    pr_check('delete: automatic cutout cannot be deleted (returns invalid)', !$deny_auto['ok'] && $deny_auto['error'] === 'invalid');
    $del_added = pr_cutout_edit_delete(HE_REF, HE_CS, 1, $added_box);
    $after_boxes = pr_decode_bboxes((string)($GLOBALS['he']['regions'][HE_REF]['bbox'] ?? ''));
    pr_check('delete: human-added cutout is removed from product_cutout_edit, product_region, and mask file',
             $del_added['ok']
             && count($after_boxes) === 1
             && pr_cutout_edit_iou($after_boxes[0], $auto_box) > 0.999
             && !is_file(pr_mask_file(HE_REF, HE_CS, 1))
             && $GLOBALS['he']['edits'] === []);

    # Also test deleting index 0 of 2 human-added cutouts: masks, .trim, .fail, suggestions and seeds shift cleanly.
    $he_reset();
    $GLOBALS['he']['resources'][HE_REF] = HE_CS;
    pr_commit_regions(HE_REF, HE_CS, [], [], null);
    $box0 = [0.05, 0.05, 0.35, 0.35];
    $box1 = [0.55, 0.55, 0.90, 0.90];
    pr_cutout_edit_save(HE_REF, HE_CS, -1, $box0, ['v' => 1, 'box' => $box0, 'points' => []], 'PNG-ZERO', 'm1', 1);
    pr_cutout_edit_save(HE_REF, HE_CS, -1, $box1, ['v' => 1, 'box' => $box1, 'points' => []], 'PNG-ONE', 'm1', 1);
    file_put_contents(pr_mask_file(HE_REF, HE_CS, 0) . '.fail', '1');
    $GLOBALS['he']['suggestions'] = [['resource' => HE_REF, 'region_index' => 1, 'state' => 'open']];
    $GLOBALS['he']['tags'] = [
        ['ref' => 10, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($box0), 'region_index' => 0],
        ['ref' => 11, 'resource' => HE_REF, 'file_checksum' => HE_CS, 'bbox' => json_encode($box1), 'region_index' => 1],
    ];
    $GLOBALS['he']['matches'] = [
        ['seed_ref' => 10, 'state' => 'open'],
        ['seed_ref' => 11, 'state' => 'open'],
    ];
    $del0 = pr_cutout_edit_delete(HE_REF, HE_CS, 0, $box0);
    $boxes_after0 = pr_decode_bboxes((string)($GLOBALS['he']['regions'][HE_REF]['bbox'] ?? ''));
    pr_check('delete(0 of 2): shifts mask/trim/fail, supersedes deleted seed matches, shifts surviving suggestion & seed indices',
             $del0['ok']
             && count($boxes_after0) === 1
             && pr_cutout_edit_iou($boxes_after0[0], $box1) > 0.999
             && @file_get_contents(pr_mask_file(HE_REF, HE_CS, 0)) === 'PNG-ONE'
             && !is_file(pr_mask_file(HE_REF, HE_CS, 0) . '.fail')
             && !is_file(pr_mask_file(HE_REF, HE_CS, 1))
             && ($GLOBALS['he']['suggestions'][0]['region_index'] ?? -1) === 0
             && count($GLOBALS['he']['tags']) === 1 && ($GLOBALS['he']['tags'][0]['ref'] ?? 0) === 11 && ($GLOBALS['he']['tags'][0]['region_index'] ?? -1) === 0
             && ($GLOBALS['he']['matches'][0]['state'] ?? '') === 'superseded'
             && ($GLOBALS['he']['matches'][1]['state'] ?? '') === 'open');
}

echo "human edit selfcheck done\n";
