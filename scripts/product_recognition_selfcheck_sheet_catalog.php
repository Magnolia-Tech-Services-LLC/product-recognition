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

$cat = pr_catalog_rows_from_sheet($mpl['rows']);
$rows = $cat['rows'];
$pick = static fn(string $sku): array => $rows[$sku] ?? [];

foreach ([
    'BAG101-EVG' => ['LOMA', 'Evergreen'],
    'BAG301-EVG' => ['EL CAMINO', 'Evergreen'],
    'BAG401-EVG' => ['RYDER', 'Evergreen'],
    'BAG701-EVG' => ['BIG RIG', 'Evergreen'],
    'BAG701-GNY' => ['BIG RIG', 'Augusta'],
    'BAG132' => ['LOMA', 'Lavender'],
    'BAG101' => ['LOMA', 'Matte Black'],
] as $sku => [$model, $colorway]) {
    pr_check("$sku maps to model $model, colorway $colorway",
             $pick($sku)['model_text'] === $model && $pick($sku)['colorway_text'] === $colorway);
}
pr_check("the Color column (Green/White, Green/Yellow) is never the colorway",
         $pick('BAG101-EVG')['colorway_text'] !== 'Green/White'
         && $pick('BAG701-GNY')['colorway_text'] !== 'Green/Yellow'
         && !str_contains(json_encode($rows), 'Green\/White'));
pr_check("Evergreen row carries the sheet's family and status, lowercase",
         $pick('BAG101-EVG')['family'] === 'Loma' && $pick('BAG101-EVG')['category'] === 'Golf Bags'
         && $pick('BAG101-EVG')['status'] === 'active' && $pick('BAG701-GNY')['status'] === 'depleting'
         && $pick('BAG101-EVG')['product'] === 'LOMA - Evergreen');
pr_check("only the first spaced separator splits: hyphenated model and multi-part colorway stay whole",
         $pick('BAG101-CRM')['model_text'] === 'S-CLASS LOMA' && $pick('BAG101-CRM')['colorway_text'] === 'Cream'
         && $pick('BAG101-BM-BLK')['model_text'] === 'LOMA' && $pick('BAG101-BM-BLK')['colorway_text'] === 'Bob Marley - Black');
pr_check("a leading channel tag is not part of the model",
         $pick('BAG603-CB-TA')['model_text'] === 'PACIFIC CART BAG' && $pick('BAG603-CB-TA')['colorway_text'] === 'Toasted Almond');
pr_check("headwear and soft goods split the same way",
         $pick('HAT123')['model_text'] === 'DAD HAT' && $pick('BPACK101-BLK')['model_text'] === 'BALBOA 24L BACKPACK'
         && $pick('BPACK101-BLK')['colorway_text'] === 'Matte Black');
pr_check("apparel, clubs, sets and accessories stay out, each counted",
         !isset($rows['CT100-FRB-L']) && !isset($rows['COS-PY-SET']) && !isset($rows['COS-PY-KC'])
         && ($cat['skipped']['category not catalogued'] ?? 0) === 4);
pr_check("SMU rows never reach the catalog; a repeated SKU is kept once",
         ($cat['skipped']['not sellable'] ?? 0) === 2 && count($rows) === 14
         && count(array_unique(array_keys($rows))) === count($rows));
pr_check("a row with no spaced separator is left out, not guessed at",
         pr_catalog_rows_from_sheet([[
             'source' => 'sellable', 'category' => 'Golf Bags', 'sku' => 'X1', 'product_name' => 'BELT',
             'family' => 'Belt', 'color' => 'Black', 'status' => 'Active',
         ]])['skipped'] === ['no model - colorway separator' => 1]);
pr_check("the PDF split agrees on the shared shape (hyphen with no spaces)",
         !function_exists('pr_split_product') || pr_split_product('LOMA-Matte Black') === ['LOMA', 'Matte Black']);
