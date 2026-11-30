<?php
/**
 * Backfill eligibility, pure logic only: no database, no ResourceSpace. Standalone selfcheck:
 * scripts/product_recognition_selfcheck_backfill.php.
 */

/**
 * SQL fragment: resources the backfill can possibly embed, given alias $a for `resource`.
 * Eligible type, not deleted, and RS recorded a generated preview (has_image > 0). Without the
 * has_image term, thousands of .lrprev/pdf/font rows that never get a preview are re-selected
 * on every lap, eat the slice, and inflate "outstanding" forever (#12).
 * has_image is only a prefilter; the file_exists check on the real preview path stays the truth.
 *
 * @param list<int> $types
 */
function pr_backfill_eligible_sql(array $types, string $a = 'r'): string
{
    $ids = [];
    foreach ($types as $t) {
        if ((int)$t > 0) {
            $ids[] = (int)$t;
        }
    }
    if ($ids === [] || !preg_match('/^[a-z_]+$/i', $a)) {
        throw new InvalidArgumentException('pr_backfill_eligible_sql: no resource types or bad alias');
    }
    return sprintf("%s.resource_type IN (%s) AND %s.archive >= 0 AND %s.has_image > 0", $a, implode(',', $ids), $a, $a);
}

/**
 * File extensions to try for a resource's 'pre' preview, most likely first. RS records the
 * extension it wrote in resource.preview_extension; a preview that is not a jpg (png for
 * formats that keep alpha, e.g. psd) is never found at the hard-coded .jpg path (#12).
 *
 * @return list<string>
 */
function pr_backfill_preview_extensions(?string $preview_extension): array
{
    $out = [];
    $ext = strtolower(trim((string)$preview_extension));
    if ($ext !== '' && preg_match('/^[a-z0-9]{1,5}$/', $ext)) {
        $out[] = $ext;
    }
    if (!in_array('jpg', $out, true)) {
        $out[] = 'jpg';
    }
    return $out;
}
