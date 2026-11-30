<?php
/**
 * Backfill eligibility assertions (#12). Pure functions only; runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_backfill.php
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

$sql = pr_backfill_eligible_sql([1, 3]);
pr_check("eligible sql: types, archive and has_image all required",
         $sql === 'r.resource_type IN (1,3) AND r.archive >= 0 AND r.has_image > 0');
pr_check("eligible sql: alias honoured, junk types dropped",
         pr_backfill_eligible_sql([0, 2, -1], 'x') === 'x.resource_type IN (2) AND x.archive >= 0 AND x.has_image > 0');
$threw = false;
try { pr_backfill_eligible_sql([]); } catch (InvalidArgumentException $e) { $threw = true; }
pr_check("eligible sql: no types throws instead of matching everything", $threw);
$threw = false;
try { pr_backfill_eligible_sql([1], 'r; DROP'); } catch (InvalidArgumentException $e) { $threw = true; }
pr_check("eligible sql: alias is validated", $threw);

pr_check("preview extensions: null and empty fall back to jpg",
         pr_backfill_preview_extensions(null) === ['jpg'] && pr_backfill_preview_extensions('') === ['jpg']);
pr_check("preview extensions: recorded png tried first, jpg second",
         pr_backfill_preview_extensions('PNG') === ['png', 'jpg']);
pr_check("preview extensions: jpg not duplicated, junk ignored",
         pr_backfill_preview_extensions('jpg') === ['jpg'] && pr_backfill_preview_extensions('../x') === ['jpg']);
