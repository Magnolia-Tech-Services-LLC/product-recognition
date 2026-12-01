<?php
/**
 * Metadata seeds (#34/#37): bag seeds made from a photo's own Name and Colorway tags, for a DAM where
 * nobody has tagged a bag yet. The decisions are pure functions (selfcheck:
 * scripts/product_recognition_selfcheck_metadata_seeds.php); the loaders and the CLI wrappers are below them.
 *
 * A photo seeds one bag only when its metadata cannot be read two ways: one Colorway leaf (not a mystery bag, and
 * a colorway the product catalog sells: the Colorway field also holds Dropbox folder names such as "JPEG WEB"),
 * one Name leaf that the pixels can tell apart, and one current cutout. The rows are written by
 * pr_bag_import_tags, the same validation and insert path as --import-bag-tags, with user
 * PR_BAG_METADATA_SEED_USER so --unseed-metadata-bag-tags can remove exactly them.
 */

include_once __DIR__ . '/product_recognition_bag_gates.php';
include_once __DIR__ . '/product_recognition_sheet.php';
include_once __DIR__ . '/product_recognition_view.php';

/** Seeds per (Name, Colorway) pair when --per-pair is not given. */
const PR_METADATA_SEED_PER_PAIR = 10;

/** The funnel steps, in the order the filters run. */
const PR_METADATA_SEED_STEPS = ['live', 'one_colorway', 'not_mystery', 'in_catalog', 'one_name', 'leaf_model', 'not_withheld',
                                'labels_bind', 'one_cutout', 'not_ignored', 'no_seed'];

/**
 * The studio test of pr_studio_seed: not a lifestyle path, and a studio, ecomm, jpeg_hr or png_hr one.
 */
function pr_metadata_seed_studio_path(string $path): bool
{
    $path = strtolower($path);
    return !str_contains($path, '/lifestyle/')
        && (str_contains($path, '/studio/') || str_contains($path, 'ecomm')
            || str_contains($path, 'jpeg_hr') || str_contains($path, 'png_hr'));
}

/** @param list<string> $paths */
function pr_metadata_seed_is_studio(array $paths): bool
{
    foreach ($paths as $path) {
        if (pr_metadata_seed_studio_path((string)$path)) {
            return true;
        }
    }
    return false;
}

/**
 * Run the filters over photos, in order, counting how many survive each step.
 *
 * @param list<array{resource:int,checksum:string,colorways:list<int>,names:list<int>,stamp:?string,bbox:string,seeded:bool,auto:list<array<string,mixed>>,feature:?array<string,mixed>,bad?:bool}> $photos
 *        bad: the photo's one cutout is marked bad (pr_cutout_bad_map); colorways and names are the photo's leaf nodes of the two fields; auto is pr_bag_auto_written() for the
 *        photo; feature is its region 0 feature row for the current file (null: none yet)
 * @param array{colorway_names:array<int,string>,catalog_colorways:array<string,true>,is_leaf_model:callable(int):bool,withheld:array<int,true>,binds:callable(int,int):bool} $deps
 *        catalog_colorways: pr_metadata_seed_catalog_colorways(), folded
 * @return array{counts:array<string,int>,candidates:list<array{resource:int,checksum:string,name_node:int,colorway_node:int,bbox:list<float>}>}
 */
function pr_metadata_seed_filter(array $photos, array $deps): array
{
    $counts = array_fill_keys(PR_METADATA_SEED_STEPS, 0);
    $candidates = [];
    foreach ($photos as $photo) {
        $counts['live']++;
        if (count($photo['colorways']) !== 1) {
            continue;
        }
        $counts['one_colorway']++;
        $colorway = (int)$photo['colorways'][0];
        $cw_name = pr_sheet_colorway_lookup_name((string)($deps['colorway_names'][$colorway] ?? ''));
        if ($cw_name === null) {
            continue;
        }
        $counts['not_mystery']++;
        if (!isset($deps['catalog_colorways'][pr_fold_label($cw_name)])) {
            continue;
        }
        $counts['in_catalog']++;
        if (count($photo['names']) !== 1) {
            continue;
        }
        $counts['one_name']++;
        $name = (int)$photo['names'][0];
        if (!$deps['is_leaf_model']($name)) {
            continue;
        }
        $counts['leaf_model']++;
        if (isset($deps['withheld'][$name])) {
            continue;
        }
        $counts['not_withheld']++;
        if (!$deps['binds']($name, $colorway)) {
            continue;
        }
        $counts['labels_bind']++;
        $checksum = (string)$photo['checksum'];
        $boxes = pr_decode_bboxes((string)$photo['bbox']);
        if ($checksum === '' || $photo['stamp'] === null || (string)$photo['stamp'] !== pr_region_stamp($checksum) || count($boxes) !== 1) {
            continue;
        }
        $counts['one_cutout']++;
        # A seed pr_bag_seed_reason would ignore must not take a cap slot: one that only repeats what the nightly pass
        # wrote on this cutout, or whose cutout features failed for good or are unusable.
        $now = ['file_checksum' => $checksum, 'bboxes' => [0 => array_map('floatval', array_values((array)$boxes[0]))]];
        $feature = $photo['feature'] ?? null;
        # A cutout a person marked bad takes no seed and no cap slot (pr_bag_seed_reason would ignore it).
        if (!empty($photo['bad'])) {
            continue;
        }
        if (pr_bag_seed_from_auto(['name_node' => $name, 'colorway_node' => $colorway], 0, $now, (array)($photo['auto'] ?? []))
            || ($feature !== null && (pr_bag_feature_state($feature) === 'given_up'
                || (pr_bag_feature_state($feature) === 'done' && (string)$feature['status'] !== 'ok')))) {
            continue;
        }
        $counts['not_ignored']++;
        if ($photo['seeded']) {
            continue;
        }
        $counts['no_seed']++;
        $candidates[] = ['resource' => (int)$photo['resource'], 'checksum' => $checksum, 'name_node' => $name,
                         'colorway_node' => $colorway, 'bbox' => array_map('floatval', array_values((array)$boxes[0]))];
    }
    return ['counts' => $counts, 'candidates' => $candidates];
}

/**
 * The colorways the product catalog sells, folded, after the sheet's normalisation (Canada suffix, aliases).
 * Mystery and slash colorways are left out: neither binds to one leaf.
 *
 * @param list<string> $colorway_texts product_catalog.colorway_text values
 * @return array<string,true>
 */
function pr_metadata_seed_catalog_colorways(array $colorway_texts): array
{
    $out = [];
    foreach ($colorway_texts as $text) {
        $text = trim((string)$text);
        if ($text === '' || str_contains($text, '/')) {
            continue;
        }
        $name = pr_sheet_colorway_lookup_name($text);
        if ($name !== null && pr_fold_label($name) !== '') {
            $out[pr_fold_label($name)] = true;
        }
    }
    return $out;
}

/**
 * Cap the candidates per (Name, Colorway) pair. Within a pair studio shots come first, then the lower
 * resource ref, so the same data always gives the same seeds.
 *
 * @param list<array<string,mixed>> $candidates as pr_metadata_seed_filter() gives them plus 'studio' (bool)
 * @param array<string,int> $taken seeds a pair already has from an earlier run ("name|colorway" => n); they count against the cap
 * @param callable(array):bool|null $usable asked of a candidate only when it would be picked (a mask that cannot be read is skipped)
 * @return array{picks:list<array<string,mixed>>,pairs:array<string,int>,unusable:int}
 */
function pr_metadata_seed_select(array $candidates, int $per_pair, array $taken = [], ?callable $usable = null): array
{
    $by_pair = [];
    foreach ($candidates as $c) {
        $by_pair[(int)$c['name_node'] . '|' . (int)$c['colorway_node']][] = $c;
    }
    ksort($by_pair);
    $picks = [];
    $pairs = [];
    $unusable = 0;
    foreach ($by_pair as $key => $group) {
        usort($group, static fn(array $a, array $b): int => [!empty($b['studio']) ? 1 : 0, (int)$a['resource']] <=> [!empty($a['studio']) ? 1 : 0, (int)$b['resource']]);
        $room = max(0, $per_pair - (int)($taken[$key] ?? 0));
        foreach ($group as $c) {
            if ($room <= 0) {
                break;
            }
            if ($usable !== null && !$usable($c)) {
                $unusable++;
                continue;
            }
            $picks[] = $c;
            $pairs[$key] = ($pairs[$key] ?? 0) + 1;
            $room--;
        }
    }
    return ['picks' => $picks, 'pairs' => $pairs, 'unusable' => $unusable];
}

/**
 * The --import-bag-tags rows for the picks: user is the metadata marker, names are the leaves' own names.
 *
 * @param list<array<string,mixed>> $picks
 * @param array<int,string> $name_text product leaf => name
 * @param array<int,string> $colorway_text colorway leaf => name
 * @return list<array<string,mixed>>
 */
function pr_metadata_seed_rows(array $picks, array $name_text, array $colorway_text): array
{
    $rows = [];
    foreach ($picks as $p) {
        $rows[] = ['resource' => (int)$p['resource'], 'region_index' => 0, 'file_checksum' => (string)$p['checksum'],
                   'bbox' => $p['bbox'], 'name' => (string)($name_text[(int)$p['name_node']] ?? ''),
                   'colorway' => (string)($colorway_text[(int)$p['colorway_node']] ?? ''),
                   'user' => PR_BAG_METADATA_SEED_USER];
    }
    return $rows;
}

/**
 * Top pairs by seed count, then by key, for the dry-run report.
 *
 * @param array<string,int> $pairs
 * @return list<array{key:string,seeds:int}>
 */
function pr_metadata_seed_top_pairs(array $pairs, int $limit = 20): array
{
    $out = [];
    foreach ($pairs as $key => $n) {
        $out[] = ['key' => (string)$key, 'seeds' => (int)$n];
    }
    usort($out, static fn(array $a, array $b): int => [$b['seeds'], $a['key']] <=> [$a['seeds'], $b['key']]);
    return array_slice($out, 0, $limit);
}

# ---------------------------------------------------------------------------------------------
# Database side
# ---------------------------------------------------------------------------------------------

/**
 * Plan (and, unless $dry_run, write) the metadata seeds.
 *
 * @return array<string,mixed> counts, pairs, seeds, top, accepted, rejected; 'error' or 'disabled_reason' when it cannot run
 */
function pr_metadata_seed_run(int $per_pair, bool $dry_run): array
{
    $out = ['counts' => [], 'candidates' => 0, 'pairs' => 0, 'seeds' => 0, 'top' => [], 'taken' => 0, 'mask_unusable' => 0,
            'accepted' => 0, 'rejected' => [], 'error' => null];
    pr_bag_arm_exceptions();
    if (!$dry_run) {
        pr_bag_prepare_tables();
    }
    if (!pr_bag_enabled()) {
        $out['disabled_reason'] = pr_bag_disabled_reason();
        return $out;
    }
    $types = pr_resource_types();
    if ($types === []) {
        $out['error'] = 'no resource types are configured';
        return $out;
    }
    $product_field = pr_product_field();
    $cw_field = (int)($GLOBALS['product_recognition_colorway_field'] ?? 0);
    $products = pr_leaf_models();
    $colorways = pr_field_leaves($cw_field);
    $is_leaf = [];
    $flat = pr_product_field_is_flat();
    $deps = [
        'colorway_names' => $colorways,
        'catalog_colorways' => pr_metadata_seed_catalog_colorways(array_column(
            ps_query("SELECT DISTINCT colorway_text FROM product_catalog WHERE colorway_text <> ''"), 'colorway_text')),
        'is_leaf_model' => static function (int $node) use (&$is_leaf): bool {
            return $is_leaf[$node] ??= pr_is_leaf_model($node);
        },
        'withheld' => pr_nodes_withheld_from_auto_apply(),
        # The import binds the label text back to a node: a name that folds to two leaves, or a colorway with a slash, would be rejected there.
        'binds' => static function (int $name, int $colorway) use ($products, $colorways, $flat): bool {
            $text = (string)($products[$name] ?? '');
            return $text !== '' && pr_bind_catalog_model($flat ? pr_reference_label($text) : $text, $products) === $name
                && pr_bind_catalog_colorway((string)($colorways[$colorway] ?? ''), $colorways) === $colorway;
        },
    ];
    $in = implode(',', array_map('intval', $types));
    $counts = array_fill_keys(PR_METADATA_SEED_STEPS, 0);
    $candidates = [];
    $after = 0;
    while (true) {
        pr_bag_arm_exceptions();
        $rows = ps_query(
            "SELECT r.ref, r.file_checksum FROM resource r
              WHERE r.ref > ? AND r.resource_type IN ($in) AND r.archive = 0 AND " . pr_bag_live_sql('r') . "
              ORDER BY r.ref LIMIT 1000",
            ['i', $after]
        );
        if ($rows === []) {
            break;
        }
        $ids = array_map(static fn(array $r): int => (int)$r['ref'], $rows);
        $after = max($ids);
        $photos = [];
        foreach ($rows as $r) {
            $photos[(int)$r['ref']] = ['resource' => (int)$r['ref'], 'checksum' => (string)$r['file_checksum'], 'colorways' => [],
                                       'names' => [], 'stamp' => null, 'bbox' => '', 'seeded' => false, 'auto' => [], 'feature' => null, 'bad' => false];
        }
        # Cutout indexes a person marked bad: those photos are dropped before the cap and the dry-run count.
        foreach (pr_cutout_bad_map($ids) as $res => $bad_regions) {
            $photos[(int)$res]['bad'] = pr_bag_cutout_is_bad($bad_regions, 0);
        }
        $marks = pr_bag_marks($ids);
        $params = pr_bag_int_params($ids);
        foreach (ps_query(
            "SELECT rn.resource, n.ref AS node, n.resource_type_field AS field
               FROM resource_node rn JOIN node n ON n.ref = rn.node
              WHERE rn.resource IN ($marks) AND n.resource_type_field IN (?, ?)
                AND NOT EXISTS (SELECT 1 FROM node ch WHERE ch.parent = n.ref)",
            array_merge($params, ['i', $product_field, 'i', $cw_field])
        ) as $n) {
            $photos[(int)$n['resource']][(int)$n['field'] === $cw_field ? 'colorways' : 'names'][] = (int)$n['node'];
        }
        foreach (ps_query("SELECT resource, bbox, checksum FROM product_region WHERE resource IN ($marks)", $params) as $g) {
            $photos[(int)$g['resource']]['stamp'] = (string)$g['checksum'];
            $photos[(int)$g['resource']]['bbox'] = (string)$g['bbox'];
        }
        foreach (ps_array("SELECT DISTINCT resource AS value FROM product_bag_tag WHERE resource IN ($marks)", $params) as $seeded) {
            $photos[(int)$seeded]['seeded'] = true;
        }
        foreach (pr_bag_auto_written($ids) as $res => $auto) {
            $photos[(int)$res]['auto'] = $auto;
        }
        # Only a feature row current for the cutout as it is now (checksum, box, mask) counts: a stale one is replaced
        # by the feature pass, so its failure says nothing about this cutout.
        $cuts = [];
        foreach ($photos as $res => $p) {
            $pb = pr_decode_bboxes((string)$p['bbox']);
            if ($p['checksum'] !== '' && $p['stamp'] !== null && count($pb) === 1) {
                $cuts[$res] = ['file_checksum' => $p['checksum'], 'bboxes' => [0 => array_map('floatval', array_values((array)$pb[0]))]];
            }
        }
        $feature_rows = ps_query("SELECT ref, resource, region_index, file_checksum, bbox, mask_mtime, status, attempts FROM product_cutout_feature
                                   WHERE region_index = 0 AND resource IN ($marks)", $params);
        foreach (pr_bag_current_features($feature_rows, $cuts, 'pr_bag_mask_mtime') as $key => $f) {
            $photos[(int)$f['resource']]['feature'] = $f;
        }
        $step = pr_metadata_seed_filter(array_values($photos), $deps);
        foreach ($step['counts'] as $k => $v) {
            $counts[$k] += $v;
        }
        array_push($candidates, ...$step['candidates']);
    }
    $out['counts'] = $counts;
    $out['candidates'] = count($candidates);

    # Studio shots first (the same path test as --studio-seed), for the photos that are left.
    $studio = [];
    if (pr_dropbox_location_ready()) {
        $left = array_map(static fn(array $c): int => $c['resource'], $candidates);
        foreach (array_chunk($left, 500) as $chunk) {
            foreach (ps_query("SELECT resource, path FROM dropbox_location WHERE resource IN (" . pr_bag_marks($chunk) . ")", pr_bag_int_params($chunk)) as $l) {
                $studio[(int)$l['resource']][] = (string)$l['path'];
            }
        }
    }
    foreach ($candidates as &$c) {
        $c['studio'] = pr_metadata_seed_is_studio($studio[$c['resource']] ?? []);
    }
    unset($c);

    # The cap counts every seed the matcher would use for the pair, a person's included: usable ones, and ones only
    # waiting for their features. Stale or ignored seeds do not count.
    $taken = [];
    $pair_of = [];
    foreach (ps_query('SELECT ref, name_node, colorway_node FROM product_bag_tag') as $t) {
        $pair_of[(int)$t['ref']] = (int)$t['name_node'] . '|' . (int)$t['colorway_node'];
    }
    $loaded = pr_bag_load_seeds();
    foreach ($loaded['usable'] as $u) {
        $taken[(int)$u['product'] . '|' . (int)$u['colorway']] = ($taken[(int)$u['product'] . '|' . (int)$u['colorway']] ?? 0) + 1;
    }
    foreach ($loaded['ignored'] as $i) {
        if ($i['reason'] === 'features_pending' && isset($pair_of[(int)$i['ref']])) {
            $taken[$pair_of[(int)$i['ref']]] = ($taken[$pair_of[(int)$i['ref']]] ?? 0) + 1;
        }
    }
    $out['taken'] = array_sum($taken);
    # The same test the import applies: a cutout with no readable alpha mask is no bag.
    $usable = static fn(array $c): bool => pr_bag_png_alpha(pr_mask_file((int)$c['resource'], (string)$c['checksum'], 0)) === true;
    $chosen = pr_metadata_seed_select($candidates, $per_pair, $taken, $usable);
    $out['pairs'] = count($chosen['pairs']);
    $out['seeds'] = count($chosen['picks']);
    $out['mask_unusable'] = $chosen['unusable'];
    $out['top'] = array_map(static function (array $p) use ($products, $colorways): array {
        [$n, $c] = array_map('intval', explode('|', $p['key']));
        return ['name' => (string)($products[$n] ?? $n), 'colorway' => (string)($colorways[$c] ?? $c), 'seeds' => $p['seeds']];
    }, pr_metadata_seed_top_pairs($chosen['pairs']));
    if ($dry_run || $chosen['picks'] === []) {
        return $out;
    }
    $stats = pr_bag_import_tags(pr_metadata_seed_rows($chosen['picks'], $products, $colorways), false, true);
    $out['accepted'] = (int)$stats['accepted'];
    $out['rejected'] = $stats['rejected'];
    return $out;
}

/**
 * --unseed-metadata-bag-tags: delete the seeds with user PR_BAG_METADATA_SEED_USER, nothing else. Cutout
 * features and matches are left as they are: an open suggestion found from a deleted seed is closed by the next
 * --bag-match (its seed is gone), and an applied match stays applied.
 *
 * 'applied_matches' counts applied matches found from those seeds: the tags they wrote stay on their photos, and
 * --undo-bag-matches takes back the ones the nightly pass wrote.
 *
 * @return array{found:int,deleted:int,applied_matches:int}
 */
function pr_metadata_seed_unseed(bool $dry_run): array
{
    pr_bag_arm_exceptions();
    if (!pr_bag_tables_exist(true)) {
        return ['found' => 0, 'deleted' => 0, 'applied_matches' => 0];
    }
    $found = (int)ps_value('SELECT COUNT(*) AS value FROM product_bag_tag WHERE user = ?', ['i', PR_BAG_METADATA_SEED_USER], 0);
    $applied = $found === 0 ? 0 : (int)ps_value("SELECT COUNT(*) AS value FROM product_bag_match m JOIN product_bag_tag t ON t.ref = m.seed_ref
                                                  WHERE m.state = 'applied' AND t.user = ?", ['i', PR_BAG_METADATA_SEED_USER], 0);
    if ($dry_run || $found === 0) {
        return ['found' => $found, 'deleted' => 0, 'applied_matches' => $applied];
    }
    ps_query('DELETE FROM product_bag_tag WHERE user = ?', ['i', PR_BAG_METADATA_SEED_USER]);
    return ['found' => $found, 'deleted' => sql_affected_rows(), 'applied_matches' => $applied];
}

/**
 * The dry-run and run report, as lines.
 *
 * @param array<string,mixed> $r pr_metadata_seed_run() result
 * @return list<string>
 */
function pr_metadata_seed_report(array $r, int $per_pair, bool $dry_run): array
{
    $label = ['live' => 'active photos of a configured resource type', 'one_colorway' => 'exactly one Colorway leaf',
              'not_mystery' => 'not a mystery colorway', 'in_catalog' => 'colorway is in the product catalog',
              'one_name' => 'exactly one Name leaf',
              'leaf_model' => 'Name is a leaf model', 'not_withheld' => 'not never-auto-apply',
              'labels_bind' => 'Name and Colorway bind by label', 'one_cutout' => 'current cutouts, exactly one box',
              'not_ignored' => 'not a seed the matcher would ignore', 'no_seed' => 'no seed yet'];
    $lines = [];
    foreach ($label as $k => $text) {
        $lines[] = sprintf('  %-8d %s', (int)($r['counts'][$k] ?? 0), $text);
    }
    $lines[] = sprintf('Candidates %d, seeds the pairs already have %d, per pair cap %d', $r['candidates'], $r['taken'], $per_pair);
    $lines[] = sprintf('Pairs %d, seeds %s %d, masks unusable %d', $r['pairs'], $dry_run ? 'it would write' : 'chosen', $r['seeds'], $r['mask_unusable']);
    $lines[] = 'Top pairs by seeds:';
    foreach ($r['top'] as $t) {
        $lines[] = sprintf('  %-4d %s / %s', $t['seeds'], $t['name'], $t['colorway']);
    }
    return $lines;
}
