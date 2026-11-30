<?php
/**
 * Studio trim (#32): edge flood removes a checkerboard background, and shots that cannot be trimmed
 * (frame-filling, light bag on a light sweep) become plain crops with no alpha. No database, no
 * service, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_studio_trim.php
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

if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
    echo "skip studio trim selfcheck (GD missing)\n";
    return;
}

$st_dir = sys_get_temp_dir() . '/pr_studio_trim_' . getmypid();
mkdir($st_dir);

/** Alpha of the PNG header (colour type 4 or 6), the test colour profiles and bag features use. */
$st_alpha = static function (string $path): bool {
    $head = file_get_contents($path, false, null, 0, 26);
    return is_string($head) && strlen($head) === 26 && in_array(ord($head[25]), [4, 6], true);
};
$st_pixel_alpha = static function (string $path, int $x, int $y): int {
    $png = imagecreatefrompng($path);
    return (imagecolorat($png, $x, $y) >> 24) & 0x7F;
};

# 1. Painted checkerboard (white / light gray squares) behind a dark bag: bag kept, background gone.
$st_src = $st_dir . '/checker.png';
$st_out = $st_dir . '/checker_cut.png';
$im = imagecreatetruecolor(200, 200);
$white = imagecolorallocate($im, 255, 255, 255);
$gray = imagecolorallocate($im, 215, 215, 215);
for ($y = 0; $y < 200; $y += 20) {
    for ($x = 0; $x < 200; $x += 20) {
        imagefilledrectangle($im, $x, $y, $x + 19, $y + 19, (($x + $y) / 20) % 2 === 0 ? $white : $gray);
    }
}
imagefilledrectangle($im, 50, 40, 150, 160, imagecolorallocate($im, 25, 25, 30));
imagepng($im, $st_src);
$st_ok = pr_write_product_mask($st_src, [0.0, 0.0, 1.0, 1.0], $st_out);
pr_check('checkerboard + dark bag: cutout written with alpha', $st_ok && is_file($st_out) && $st_alpha($st_out));
pr_check('checkerboard + dark bag: bag body opaque', $st_pixel_alpha($st_out, 100, 100) === 0);
pr_check('checkerboard + dark bag: white and gray squares transparent',
         $st_pixel_alpha($st_out, 5, 5) >= 64 && $st_pixel_alpha($st_out, 25, 5) >= 64 && $st_pixel_alpha($st_out, 30, 120) >= 64);

# 2. Frame-filling detail shot: product on every edge, studio-coloured corners only.
$st_src = $st_dir . '/frame.png';
$st_out = $st_dir . '/frame_cut.png';
$im = imagecreatetruecolor(200, 200);
imagefilledrectangle($im, 0, 0, 199, 199, imagecolorallocate($im, 30, 60, 160));
$white = imagecolorallocate($im, 255, 255, 255);
foreach ([[0, 0], [188, 0], [0, 188], [188, 188]] as [$cx, $cy]) {
    imagefilledrectangle($im, $cx, $cy, $cx + 11, $cy + 11, $white);
}
imagepng($im, $st_src);
$st_ok = pr_write_product_mask($st_src, [0.0, 0.0, 1.0, 1.0], $st_out);
pr_check('frame-filling shot: written as a plain crop (no alpha), not trimmed', $st_ok && is_file($st_out) && !$st_alpha($st_out));

# 3. Light bag on a white sweep: the flood would run into the body. Marked untrimmable, body not erased.
$st_src = $st_dir . '/white.png';
$st_out = $st_dir . '/white_cut.png';
$im = imagecreatetruecolor(200, 200);
imagefilledrectangle($im, 0, 0, 199, 199, imagecolorallocate($im, 255, 255, 255));
imagefilledrectangle($im, 60, 40, 140, 160, imagecolorallocate($im, 243, 243, 241));
imagepng($im, $st_src);
$st_ok = pr_write_product_mask($st_src, [0.1, 0.1, 0.9, 0.9], $st_out);
pr_check('white bag on white: plain crop (no alpha), not erased', $st_ok && is_file($st_out) && !$st_alpha($st_out));
pr_check('white bag on white: bag pixels still present', $st_pixel_alpha($st_out, 80, 80) === 0);

# The verdicts themselves.
$st_flood = static function (int $w, int $h, callable $is_bg): string {
    $s = '';
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $s .= $is_bg($x, $y) ? "\1" : "\0";
        }
    }
    return $s;
};
pr_check('verdict: bag with margin is trimmable',
         pr_studio_trim_untrimmable($st_flood(100, 100, static fn($x, $y) => !($x >= 25 && $x < 75 && $y >= 20 && $y < 80)), 100, 100) === null);
pr_check('verdict: almost no background is frame_filling',
         pr_studio_trim_untrimmable($st_flood(100, 100, static fn($x, $y) => $x < 2 && $y < 2), 100, 100) === 'frame_filling');
pr_check('verdict: everything flooded is body_erased',
         pr_studio_trim_untrimmable($st_flood(100, 100, static fn($x, $y) => !($x >= 45 && $x < 55 && $y >= 45 && $y < 55)), 100, 100) === 'body_erased');
pr_check('verdict: product on three sides is frame_filling',
         pr_studio_trim_untrimmable($st_flood(100, 100, static fn($x, $y) => $y > 30 && $x > 30 && $x < 70 || $y > 80 && $x > 5), 100, 100) === 'frame_filling');
pr_check('stamp suffix moved past cw4 so stale studio cutouts are recut', pr_region_stamp_suffix() !== ':cw4');

foreach (glob($st_dir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($st_dir);
