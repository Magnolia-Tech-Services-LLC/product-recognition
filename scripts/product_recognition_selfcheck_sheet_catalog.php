<?php
/**
 * Master Product List -> rows and product_catalog mapping (#33). Pure functions only: no
 * database, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_sheet_catalog.php
 *
 * and is required from product_recognition_selfcheck.php, which supplies pr_check() there.
 * The fixture is a trimmed `values:batchGet` body (scripts/fixtures/mpl-batchget-trimmed.json).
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
include_once dirname(__DIR__) . '/include/product_recognition_sheet.php';

$mpl_file = __DIR__ . '/fixtures/mpl-batchget-trimmed.json';
$mpl = pr_sheet_rows_from_file($mpl_file);
pr_check("file source: parses, one exact duplicate row collapsed (19 lines -> 18 sellable), 2 SMU",
         $mpl['error'] === null && $mpl['sellable'] === 18 && $mpl['smu'] === 2
         && count($mpl['rows']) === 20 && strlen($mpl['hash']) === 64);

$mpl_ranges = json_decode((string)file_get_contents($mpl_file), true)['valueRanges'];
pr_check("file source and value-range builder agree (shared loop, same hash)",
         pr_sheet_rows_from_value_ranges($mpl_ranges)['hash'] === $mpl['hash']);
pr_check("refuses a body that is not batchGet, a missing file, and a one-range body",
         pr_sheet_rows_from_file($mpl_file . '.missing')['error'] !== null
         && pr_sheet_rows_from_value_ranges([$mpl_ranges[0]])['error'] !== null
         && pr_sheet_rows_from_value_ranges([])['rows'] === []);

# What the catalog and the Model field hold, stubbed: folded model => spelling to store.
# pr_field_leaves(pr_product_field()) would supply the second half on a DAM.
$mpl_catalog_models = ['loma' => 'LOMA', 'el camino' => 'EL CAMINO', 'ryder' => 'RYDER'];
$mpl_leaf_models = ['Big Rig' => 'Big Rig'];
$known = static function (bool $with_big_rig) use ($mpl_catalog_models, $mpl_leaf_models): array {
    $out = $mpl_catalog_models;
    if ($with_big_rig) {
        foreach ($mpl_leaf_models as $leaf) {
            $out[pr_fold_label($leaf)] = $leaf;
        }
    }
    return $out;
};
$pdf_row = ['category' => '', 'family' => '', 'status' => 'active'];   # as the PDF ingest left it
$existing = ['bag101' => $pdf_row];                                    # stored lower-case, sheet says BAG101

$plan = pr_catalog_plan_from_sheet($mpl['rows'], $existing, $known(false));
$add = $plan['add'];
pr_check("existing SKU (matched case-insensitively) is never added or rewritten, only filled",
         !isset($add['BAG101']) && array_keys($plan['fill']) === ['BAG101']
         && array_keys($plan['fill']['BAG101']) === ['category', 'family']
         && $plan['fill']['BAG101'] === ['category' => 'Golf Bags', 'family' => 'Loma']);
pr_check("an existing row with nothing to fill counts as unchanged",
         pr_catalog_plan_from_sheet($mpl['rows'], ['bag101' => ['category' => 'x', 'family' => 'y', 'status' => 'z']], $known(false))['unchanged'] === 1);
foreach ([
    'BAG101-EVG' => ['LOMA', 'Evergreen'],
    'BAG301-EVG' => ['EL CAMINO', 'Evergreen'],
    'BAG401-EVG' => ['RYDER', 'Evergreen'],
    'BAG132' => ['LOMA', 'Lavender'],
] as $sku => [$model, $colorway]) {
    pr_check("$sku is added as $model / $colorway",
             ($add[$sku]['model_text'] ?? '') === $model && ($add[$sku]['colorway_text'] ?? '') === $colorway);
}
pr_check("the Color column (Green/White) is never the colorway",
         !str_contains(json_encode($add), 'Green\/White') && $add['BAG101-EVG']['colorway_text'] !== 'Green/White');
pr_check("added row carries the sheet's category, family and lowercase status",
         $add['BAG101-EVG']['section'] === 'Golf Bags' && $add['BAG101-EVG']['family'] === 'Loma'
         && $add['BAG101-EVG']['status'] === 'active' && $add['BAG101-EVG']['product'] === 'LOMA - Evergreen');
pr_check("Big Rig is skipped as an unknown model until a Big Rig leaf exists",
         !isset($add['BAG701-EVG']) && !isset($add['BAG701-GNY']) && ($plan['skipped']['unknown model'] ?? 0) >= 2);
$with_leaf = pr_catalog_plan_from_sheet($mpl['rows'], $existing, $known(true));
pr_check("with a 'Big Rig' Model leaf, Big Rig is added under the leaf's spelling (Augusta included)",
         ($with_leaf['add']['BAG701-GNY']['model_text'] ?? '') === 'Big Rig'
         && ($with_leaf['add']['BAG701-GNY']['colorway_text'] ?? '') === 'Augusta'
         && ($with_leaf['add']['BAG701-EVG']['model_text'] ?? '') === 'Big Rig');
pr_check("model matching folds case and punctuation: 'S-CLASS LOMA' needs its own model, 'LOMA' does not stand in",
         !isset($add['BAG101-CRM']));
pr_check("a model-less-spelling never creates one: every added model_text is a known spelling",
         array_diff(array_column($with_leaf['add'], 'model_text'), array_values($known(true))) === []);
pr_check("not-a-bag rows (apparel, headwear, clubs) are skipped, and counted",
         !isset($add['CT100-FRB-L']) && !isset($add['HAT123']) && !isset($add['COS-PY-KC'])
         && ($plan['skipped']['not a bag'] ?? 0) >= 4);
pr_check("SMU rows are not added (the parser already collapsed the repeated row)",
         ($plan['skipped']['not sellable'] ?? 0) === 2);

$row = static fn(string $sku, string $name): array => [
    'source' => 'sellable', 'category' => 'Golf Bags', 'sku' => $sku, 'product_name' => $name,
    'family' => 'Ranger', 'color' => 'Black', 'status' => 'Active',
];
$edge = pr_catalog_plan_from_sheet([$row('R1', 'RANGER - Black'), $row('R2', 'LOMA'), $row('R3', '(COSTCO) LOMA - Cream')], [], $known(false));
pr_check("'RANGER - Black' with no Ranger anywhere is skipped as an unknown model; no separator is its own reason",
         $edge['skipped'] === ['no separator' => 1, 'unknown model' => 1] && array_keys($edge['add']) === ['R3']
         && $edge['add']['R3']['model_text'] === 'LOMA');

# Colorway binding for the sheet import: normalise, bind to an existing leaf or to none, never create.
$cw_leaves = [1 => 'Matte Black', 2 => 'Mossy Oak Bottomland', 3 => 'Friars', 4 => 'Black', 5 => 'Heather Gray'];
$cw_bound = static fn(string $text): ?int => ($n = pr_sheet_colorway_lookup_name($text)) === null
    ? null : pr_unique_folded_node($n, $cw_leaves);
pr_check("Canada suffix is stripped, any case: the Canada row binds where the plain name binds",
         $cw_bound('Matte Black - Canada Version') === 1 && $cw_bound('Heather Gray - CANADA VERSION') === 5
         && $cw_bound('black - canada version') === 4 && $cw_bound('Black') === 4);
pr_check("aliases: Matt Black, Mossy Oak Original Bottomland, Friars Brown, Friars - Blink 182",
         $cw_bound('Matt Black') === 1 && $cw_bound('Mossy Oak Original Bottomland') === 2
         && $cw_bound('Friars Brown') === 3 && $cw_bound('Friars - Blink 182') === 3);
pr_check("an alias and the Canada suffix combine (Matt Black - Canada Version)",
         $cw_bound('Matt Black - Canada Version') === 1);
pr_check("mystery bags (Mystery, Mystery - Leather, the Mistery typo) bind to no leaf, even if one is named Mystery",
         pr_sheet_colorway_lookup_name('Mystery') === null && pr_sheet_colorway_lookup_name('Mystery - Leather') === null
         && pr_sheet_colorway_lookup_name('Mistery - Leather') === null
         && pr_unique_folded_node((string)pr_sheet_colorway_lookup_name('Mystery'), [9 => 'Mystery']) === null);
pr_check("aliases live in one function and point at one spelling each",
         count(pr_sheet_colorway_aliases()) === 4 && pr_sheet_colorway_lookup_name('Navy') === 'Navy');

$cw_by_sku = [
    'BAG601-CB-MB' => 'Matt Black', 'BAG601-CB-MB-CV' => 'Matte Black - Canada Version',
    'BAG401-FBR' => 'Friars Brown', 'BAG100-MSY-L' => 'Mistery - Leather', 'BAG700-MSY' => 'Mystery',
    'BAG101-BM-BLK' => 'Bob Marley - Black', 'BAG129' => 'Friar Brown/Yellow', 'BAG1' => '',
    'BAG2-CV' => 'Bob Marley - Black - Canada Version', 'BAG2' => 'Bob Marley - Black',
];
$cw_unbound = pr_catalog_unbound_colorways($cw_by_sku, $cw_leaves);
pr_check("an unknown colorway is listed with its SKUs; bound, aliased, mystery, slash and empty ones are not",
         array_keys($cw_unbound) === ['Bob Marley - Black', 'Bob Marley - Black - Canada Version']
         && $cw_unbound['Bob Marley - Black'] === ['BAG101-BM-BLK', 'BAG2']);
pr_check("no colorway leaf is ever created: the sheet import calls the node sync with colorways off, and the planner makes no leaf",
         $cw_leaves === [1 => 'Matte Black', 2 => 'Mossy Oak Bottomland', 3 => 'Friars', 4 => 'Black', 5 => 'Heather Gray']
         && str_contains((string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_functions.php'),
                         'pr_catalog_finish($out, $dry_run, false)')
         && !str_contains((string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_functions.php'),
                          "\$planned['colorway']"));
