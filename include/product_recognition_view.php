<?php
/**
 * View-page cutout of the recognized product. Not the classifier — that still embeds
 * the whole frame. This decides whether a faces-style panel has a product to draw
 * (studio trim → tight box + transparent PNG mask) and what name to put next to it.
 */

/** Consecutive photos whose file cannot be read before a --regions run gives up (#39). */
const PR_REGIONS_MAX_READ_ERRORS = 20;

include_once __DIR__ . '/product_recognition_cutout_edit.php';

/**
 * Run a file read with PHP warnings swallowed. `@` is not enough: ResourceSpace's errorhandler() ignores
 * error_reporting and exits the process on any warning (#39), so the read gets its own handler.
 *
 * @template T
 * @param callable():T $read
 * @return T
 */
function pr_quiet_read(callable $read)
{
    set_error_handler(static fn(): bool => true);
    try {
        return $read();
    } finally {
        restore_error_handler();
    }
}

/**
 * Open an image for GD. Null on any failure, with the reason in $error (missing, unreadable, empty, I/O error,
 * not an image, corrupt). Never warns, never exits.
 *
 * @return \GdImage|null
 */
function pr_read_image(string $path, ?string &$error = null)
{
    $error = null;
    if (!pr_quiet_read(static fn() => is_file($path))) {
        $error = 'file missing';
        return null;
    }
    if (!pr_quiet_read(static fn() => is_readable($path))) {
        $error = 'file not readable';
        return null;
    }
    $size = pr_quiet_read(static fn() => filesize($path));
    if ($size === false || $size === 0) {
        $error = $size === 0 ? 'file empty' : 'file size unreadable';
        return null;
    }
    $info = pr_quiet_read(static fn() => getimagesize($path));
    if ($info === false) {
        $error = 'not a readable image';
        return null;
    }
    $im = pr_quiet_read(static fn() => match ($info[2]) {
        IMAGETYPE_JPEG => imagecreatefromjpeg($path),
        IMAGETYPE_PNG => imagecreatefrompng($path),
        IMAGETYPE_GIF => imagecreatefromgif($path),
        default => (function_exists('imagecreatefromwebp') && $info[2] === IMAGETYPE_WEBP)
            ? imagecreatefromwebp($path) : false,
    });
    if ($im === false) {
        $error = 'image could not be decoded';
        return null;
    }
    return $im;
}

function pr_open_image(string $path)
{
    return pr_read_image($path);
}

/**
 * Read the whole file once, so an I/O error part way through (errno 5 on a flaky mount) shows up here as a
 * failure, not later as a warning. Null when fine, otherwise the reason.
 */
function pr_probe_file(string $path): ?string
{
    $bytes = pr_quiet_read(static fn() => file_get_contents($path));
    if ($bytes === false) {
        return pr_quiet_read(static fn() => is_file($path)) ? 'file read failed (I/O error)' : 'file missing';
    }
    return $bytes === '' ? 'file empty' : null;
}

/** The read-error streak after one more photo: grows on a failure, resets on a photo that read fine. */
function pr_read_streak_next(int $streak, bool $failed): int
{
    return $failed ? $streak + 1 : 0;
}

/**
 * The --regions loop. $ensure($ref, &$error) returns the boxes and sets $error when the photo could not be
 * read; $emit($ref, $boxes|null, $error|null) reports each one. Read errors are counted and skipped; $max in a
 * row stops the run.
 *
 * @param list<int> $refs
 * @return array{done:int,skipped:int,stopped:bool,last:?int,remaining:int}
 */
function pr_regions_run(array $refs, callable $ensure, callable $emit, int $max = PR_REGIONS_MAX_READ_ERRORS): array
{
    $done = 0;
    $skipped = 0;
    $streak = 0;
    $total = count($refs);
    foreach (array_values($refs) as $n => $ref) {
        $error = null;
        $boxes = $ensure($ref, $error);
        $streak = pr_read_streak_next($streak, $error !== null);
        if ($error !== null) {
            $skipped++;
            $emit($ref, null, $error);
        } else {
            $done++;
            $emit($ref, $boxes, null);
        }
        if ($max > 0 && $streak >= $max) {
            return ['done' => $done, 'skipped' => $skipped, 'stopped' => true, 'last' => $ref, 'remaining' => $total - $n - 1];
        }
    }
    return ['done' => $done, 'skipped' => $skipped, 'stopped' => false, 'last' => null, 'remaining' => 0];
}

/**
 * Mean corner colour when all four corners agree; null on a full-bleed / lifestyle frame.
 *
 * @return array{0:float,1:float,2:float,3:float}|null  r,g,b,fuzz_px
 */
function pr_studio_bg($im, float $fuzz = 0.12): ?array
{
    $w = imagesx($im);
    $h = imagesy($im);
    if ($w < 2 || $h < 2) {
        return null;
    }
    $bs = min(max(2, (int)(min($w, $h) * 0.04)), $w, $h);
    $corners = [
        pr_block_mean($im, 0, 0, $bs, $bs),
        pr_block_mean($im, $w - $bs, 0, $w, $bs),
        pr_block_mean($im, 0, $h - $bs, $bs, $h),
        pr_block_mean($im, $w - $bs, $h - $bs, $w, $h),
    ];
    $fuzz_px = $fuzz * 255;
    foreach ($corners as $c) {
        # Lifestyle / location still has similar-ish corners (pavement, sky). A studio
        # sweep is actually light. 3022 (cart, two bags) is 45–82; 57 (ecomm white) is 255.
        if (($c[0] + $c[1] + $c[2]) / 3 < 200) {
            return null;
        }
    }
    for ($i = 0; $i < 4; $i++) {
        for ($j = $i + 1; $j < 4; $j++) {
            if (pr_colour_dist($corners[$i], $corners[$j]) > $fuzz_px * 1.5) {
                return null;
            }
        }
    }
    return [
        ($corners[0][0] + $corners[1][0] + $corners[2][0] + $corners[3][0]) / 4,
        ($corners[0][1] + $corners[1][1] + $corners[2][1] + $corners[3][1]) / 4,
        ($corners[0][2] + $corners[1][2] + $corners[2][2] + $corners[3][2]) / 4,
        $fuzz_px,
    ];
}

function pr_image_max_edge($im, int $max_edge = 400)
{
    $w = imagesx($im);
    $h = imagesy($im);
    if ($w <= $max_edge && $h <= $max_edge) {
        return $im;
    }
    $scale = $max_edge / max($w, $h);
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $small = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($small, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    return $small;
}

/**
 * One tight box (largest component). Kept for the original selfcheck.
 *
 * @return array{0:float,1:float,2:float,3:float}|null
 */
function pr_bbox_from_image(string $path, float $fuzz = 0.12, float $pad = 0.06, float $max_area = 0.90): ?array
{
    $boxes = pr_bboxes_from_image($path, $fuzz, $pad, $max_area);
    return $boxes[0] ?? null;
}

/**
 * Studio trim split into connected components so two bags on white become two rows.
 *
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function pr_bboxes_from_image(string $path, float $fuzz = 0.12, float $pad = 0.06, float $max_area = 0.90): array
{
    $im = pr_open_image($path);
    if ($im === null) {
        return [];
    }

    $im = pr_image_max_edge($im);
    $w = imagesx($im);
    $h = imagesy($im);

    $bg = pr_studio_bg($im, $fuzz);
    if ($bg === null) {
        return [];
    }

    $fg = array_fill(0, $w * $h, false);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($im, $x, $y);
            $c = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
            if (pr_colour_dist($c, $bg) > $bg[3]) {
                $fg[$y * $w + $x] = true;
            }
        }
    }

    $min_pixels = (int)max(16, $w * $h * 0.015);
    $boxes = [];
    $seen = array_fill(0, $w * $h, false);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $i = $y * $w + $x;
            if (!$fg[$i] || $seen[$i]) {
                continue;
            }
            $stack = [$i];
            $seen[$i] = true;
            $minx = $maxx = $x;
            $miny = $maxy = $y;
            $count = 0;
            while ($stack !== []) {
                $p = array_pop($stack);
                $px = $p % $w;
                $py = intdiv($p, $w);
                $count++;
                if ($px < $minx) {
                    $minx = $px;
                }
                if ($px > $maxx) {
                    $maxx = $px;
                }
                if ($py < $miny) {
                    $miny = $py;
                }
                if ($py > $maxy) {
                    $maxy = $py;
                }
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
                    $nx = $px + $dx;
                    $ny = $py + $dy;
                    if ($nx < 0 || $ny < 0 || $nx >= $w || $ny >= $h) {
                        continue;
                    }
                    $ni = $ny * $w + $nx;
                    if (!$fg[$ni] || $seen[$ni]) {
                        continue;
                    }
                    $seen[$ni] = true;
                    $stack[] = $ni;
                }
            }
            if ($count < $min_pixels) {
                continue;
            }
            $x1 = max(0.0, $minx / $w - $pad);
            $y1 = max(0.0, $miny / $h - $pad);
            $x2 = min(1.0, ($maxx + 1) / $w + $pad);
            $y2 = min(1.0, ($maxy + 1) / $h + $pad);
            if (($x2 - $x1) * ($y2 - $y1) >= $max_area) {
                continue;
            }
            $boxes[] = [round($x1, 4), round($y1, 4), round($x2, 4), round($y2, 4)];
        }
    }
    usort($boxes, function ($a, $b) {
        return (($b[2] - $b[0]) * ($b[3] - $b[1])) <=> (($a[2] - $a[0]) * ($a[3] - $a[1]));
    });
    return pr_coalesce_boxes($boxes);
}

/**
 * Area of a 0–1 box. Zero for inverted / empty.
 *
 * @param array{0:float,1:float,2:float,3:float} $b
 */
function pr_box_area(array $b): float
{
    return max(0.0, ($b[2] - $b[0]) * ($b[3] - $b[1]));
}

/**
 * @param array{0:float,1:float,2:float,3:float} $a
 * @param array{0:float,1:float,2:float,3:float} $b
 */
function pr_box_intersect_area(array $a, array $b): float
{
    $x1 = max($a[0], $b[0]);
    $y1 = max($a[1], $b[1]);
    $x2 = min($a[2], $b[2]);
    $y2 = min($a[3], $b[3]);
    return pr_box_area([$x1, $y1, $x2, $y2]);
}

/**
 * One ecomm product is often two /segment fragments whose boxes overlap heavily.
 * Adjacent products must not merge: a 4% pad-touch rule collapsed two golf bags
 * into one full-frame box (35062).
 *
 * @param array{0:float,1:float,2:float,3:float} $a
 * @param array{0:float,1:float,2:float,3:float} $b
 */
function pr_boxes_should_merge(array $a, array $b): bool
{
    $inter = pr_box_intersect_area($a, $b);
    $aa = pr_box_area($a);
    $ab = pr_box_area($b);
    $smaller = min($aa, $ab);
    if ($smaller > 0 && $inter / $smaller >= 0.35) {
        return true;
    }
    $union = $aa + $ab - $inter;
    return $union > 0 && $inter / $union >= 0.15;
}

/**
 * @param list<array{0:float,1:float,2:float,3:float}> $boxes
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function pr_coalesce_boxes(array $boxes): array
{
    return array_column(pr_coalesce_box_groups($boxes), 'box');
}

/**
 * Merge overlapping boxes, keeping which input boxes went into each merged one so
 * their cutouts can be combined. Largest first; boxes padded after the merge.
 *
 * @param list<array{0:float,1:float,2:float,3:float}> $boxes
 * @return list<array{box:array{0:float,1:float,2:float,3:float}, members:list<int>}>
 */
function pr_coalesce_box_groups(array $boxes): array
{
    $groups = [];
    foreach (array_values($boxes) as $i => $box) {
        $groups[] = ['box' => $box, 'members' => [$i]];
    }
    $changed = true;
    while ($changed) {
        $changed = false;
        $n = count($groups);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $groups[$i]['box'];
                $b = $groups[$j]['box'];
                if (!pr_boxes_should_merge($a, $b)) {
                    continue;
                }
                $groups[$i] = [
                    'box' => [
                        round(min($a[0], $b[0]), 4),
                        round(min($a[1], $b[1]), 4),
                        round(max($a[2], $b[2]), 4),
                        round(max($a[3], $b[3]), 4),
                    ],
                    'members' => array_merge($groups[$i]['members'], $groups[$j]['members']),
                ];
                array_splice($groups, $j, 1);
                $changed = true;
                break 2;
            }
        }
    }
    usort($groups, function ($a, $b) {
        return pr_box_area($b['box']) <=> pr_box_area($a['box']);
    });
    $expanded = pr_expand_boxes(array_column($groups, 'box'));
    foreach ($groups as $i => $group) {
        $groups[$i]['box'] = $expanded[$i];
    }
    return $groups;
}

/**
 * One merged region's cutout from its members' /segment cutouts. Each member PNG is
 * transparent outside its mask and cropped to its mask bounds plus the service's
 * 4 px pad; it is placed by its box on a transparent canvas the size of the merged
 * box. Empty string when no member has a usable PNG.
 *
 * @param array{0:float,1:float,2:float,3:float} $box merged (padded) box, fractions
 * @param list<array{box:array{0:float,1:float,2:float,3:float}, png:string}> $members
 */
function pr_compose_cutout(array $box, array $members, int $width, int $height): string
{
    $pad = 4; # segment_products._cutout_png
    $x0 = (int)floor($box[0] * $width);
    $y0 = (int)floor($box[1] * $height);
    $cw = (int)ceil($box[2] * $width) - $x0;
    $ch = (int)ceil($box[3] * $height) - $y0;
    if ($cw < 1 || $ch < 1) {
        return '';
    }
    $canvas = imagecreatetruecolor($cw, $ch);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
    imagealphablending($canvas, true);
    $placed = 0;
    foreach ($members as $member) {
        if ($member['png'] === '') {
            continue;
        }
        $im = pr_quiet_read(static fn() => imagecreatefromstring($member['png']));
        if ($im === false) {
            continue;
        }
        $dx = max(0, (int)round($member['box'][0] * $width) - $pad) - $x0;
        $dy = max(0, (int)round($member['box'][1] * $height) - $pad) - $y0;
        imagecopy($canvas, $im, $dx, $dy, 0, 0, imagesx($im), imagesy($im));
        $placed++;
    }
    if ($placed === 0) {
        return '';
    }
    ob_start();
    imagepng($canvas);
    return (string)ob_get_clean();
}

/**
 * /segment and studio CCs often clip straps and club tops. Pad after merge.
 *
 * @param list<array{0:float,1:float,2:float,3:float}> $boxes
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function pr_expand_boxes(array $boxes, float $pad = 0.08): array
{
    $out = [];
    foreach ($boxes as $b) {
        $out[] = [
            round(max(0.0, $b[0] - $pad), 4),
            round(max(0.0, $b[1] - $pad), 4),
            round(min(1.0, $b[2] + $pad), 4),
            round(min(1.0, $b[3] + $pad), 4),
        ];
    }
    return $out;
}

/** Studio trim gives up (plain crop, no alpha) below this share of background found by the edge flood. */
const PR_TRIM_MIN_BG_SHARE = 0.04;
/** ...or when the trim would keep less than this share of the box (flood ran into a light body). */
const PR_TRIM_MIN_KEPT_SHARE = 0.15;
/** A box side counts as touched by the product when this share of its pixels is not background. */
const PR_TRIM_EDGE_TOUCH_SHARE = 0.25;

/**
 * Crop of $src inside $bbox, background pixels made transparent. When the studio trim
 * cannot be done honestly (frame-filling shot, light bag the flood would erase) the cutout
 * is the plain crop: no alpha, so colour profiles and bag features skip it.
 *
 * @param array{0:float,1:float,2:float,3:float} $bbox
 */
function pr_write_product_mask(string $src, array $bbox, string $dest, float $fuzz = 0.12): bool
{
    $im = pr_open_image($src);
    if ($im === null) {
        return false;
    }
    $bg = pr_studio_bg(pr_image_max_edge($im), $fuzz);
    if ($bg === null) {
        return pr_write_bbox_crop($src, $bbox, $dest);
    }

    $w = imagesx($im);
    $h = imagesy($im);
    $x1 = max(0, (int)floor($bbox[0] * $w));
    $y1 = max(0, (int)floor($bbox[1] * $h));
    $x2 = min($w, (int)ceil($bbox[2] * $w));
    $y2 = min($h, (int)ceil($bbox[3] * $h));
    $cw = $x2 - $x1;
    $ch = $y2 - $y1;
    if ($cw < 8 || $ch < 8) {
        return false;
    }

    $out = imagecreatetruecolor($cw, $ch);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    $clear = imagecolorallocatealpha($out, 0, 0, 0, 127);
    imagefill($out, 0, 0, $clear);

    # Background is what can be reached from the box edge through background-colored
    # pixels. A white bag inside its own outline stays; a painted checkerboard (two
    # border colors) goes. The analysis runs on a copy capped at PR_TRIM_ANALYSIS_EDGE
    # pixels; the mask is applied to the full-size crop.
    $scale = min(1.0, PR_TRIM_ANALYSIS_EDGE / max($cw, $ch));
    $aw = max(1, (int)round($cw * $scale));
    $ah = max(1, (int)round($ch * $scale));
    $an = $im;
    $ax = $x1;
    $ay = $y1;
    if ($scale < 1.0) {
        $an = imagecreatetruecolor($aw, $ah);
        imagecopyresampled($an, $im, 0, 0, $x1, $y1, $aw, $ah, $cw, $ch);
        $ax = 0;
        $ay = 0;
    }
    $palette = pr_border_palette($im, $bg);
    $is_bg = str_repeat("\0", $aw * $ah);
    for ($y = 0; $y < $ah; $y++) {
        for ($x = 0; $x < $aw; $x++) {
            $rgb = imagecolorat($an, $x + $ax, $y + $ay);
            $c = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
            foreach ($palette as $p) {
                if (pr_colour_dist($c, $p) <= $bg[3]) {
                    $is_bg[$y * $aw + $x] = "\1";
                    break;
                }
            }
        }
    }
    $reached = pr_flood_from_edges($is_bg, $aw, $ah);
    # A cutout that cannot be trimmed honestly is a plain crop, which has no alpha. Colour
    # profiles and bag features already skip a no-alpha cutout (pr_png_has_alpha,
    # pr_bag_png_alpha), so a bag with its body erased never feeds them.
    if (pr_studio_trim_untrimmable($reached, $aw, $ah) !== null) {
        $ok = pr_write_bbox_crop($src, $bbox, $dest);
        if ($ok) {
            pr_mark_studio_trim($dest);
        }
        return $ok;
    }
    for ($y = 0; $y < $ch; $y++) {
        $row = (int)min($ah - 1, intdiv($y * $ah, $ch)) * $aw;
        for ($x = 0; $x < $cw; $x++) {
            if ($reached[$row + (int)min($aw - 1, intdiv($x * $aw, $cw))] === "\1") {
                continue;
            }
            $rgb = imagecolorat($im, $x + $x1, $y + $y1);
            imagesetpixel(
                $out,
                $x,
                $y,
                imagecolorallocatealpha($out, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255, 0)
            );
        }
    }

    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $dest . '.tmp';
    if (!imagepng($out, $tmp) || !rename($tmp, $dest)) {
        pr_unlink($tmp);
        return false;
    }
    pr_unlink($dest . '.fail');
    pr_mark_studio_trim($dest);
    return true;
}

/** Studio-trim version written by this code. A mask without its marker predates it (see pr_studio_recut_ref). */
const PR_STUDIO_TRIM_VERSION = '2';
/** The longest side the trim analyses at; the mask is applied to the full-size crop. */
const PR_TRIM_ANALYSIS_EDGE = 600;

/** Sidecar recording which studio-trim version made a mask. */
function pr_studio_trim_marker(string $mask): string
{
    return $mask . '.trim';
}

function pr_mark_studio_trim(string $mask, string $version = PR_STUDIO_TRIM_VERSION): void
{
    pr_quiet_read(static fn() => file_put_contents(pr_studio_trim_marker($mask), $version));
}

/**
 * Recut one photo's studio regions with the current trim, for the operator pass
 * (--regions-recut-studio). Does nothing to a photo that is not a studio shot, or whose
 * masks all carry a marker already. A non-studio (/segment) photo gets a "-" marker so it is
 * not looked at again. Returns 'recut', 'current', 'not_studio', 'stale' (regions row not
 * current, left to the normal path), 'no_preview', 'skip' (preview unreadable; $error set) or 'dry' when
 * $dry_run would have recut it.
 */
function pr_studio_recut_ref(int $ref, bool $dry_run, ?string &$error = null): string
{
    $error = null;
    $resource = get_resource_data($ref);
    if ($resource === false) {
        return 'stale';
    }
    $checksum = (string)$resource['file_checksum'];
    $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    if ($row === [] || (string)$row[0]['checksum'] !== pr_region_stamp($checksum)) {
        return 'stale';
    }
    $boxes = pr_decode_bboxes((string)$row[0]['bbox']);
    if ($boxes === []) {
        return 'current';
    }
    $missing = false;
    foreach ($boxes as $i => $_b) {
        $marker = @file_get_contents(pr_studio_trim_marker(pr_mask_file($ref, $checksum, $i)));
        if ($marker !== PR_STUDIO_TRIM_VERSION && $marker !== '-') {
            $missing = true;
        }
    }
    if (!$missing) {
        return 'current';
    }
    $path = pr_preview_path($ref);
    if ($path === null) {
        return 'no_preview';
    }
    $error = pr_probe_file($path);
    if ($error !== null) {
        return 'skip';
    }
    $fresh = pr_bboxes_from_image($path);
    if ($fresh === []) {
        if (!$dry_run) {
            foreach ($boxes as $i => $_b) {
                pr_mark_studio_trim(pr_mask_file($ref, $checksum, $i), '-');
            }
        }
        return 'not_studio';
    }
    if ($dry_run) {
        return 'dry';
    }
    pr_commit_regions($ref, $checksum, $fresh, [], $path, $error);
    return $error !== null ? 'skip' : 'recut';
}

/**
 * Opaque crop when the frame has no studio background to punch out.
 *
 * @param array{0:float,1:float,2:float,3:float} $bbox
 */
function pr_write_bbox_crop(string $src, array $bbox, string $dest): bool
{
    $im = pr_open_image($src);
    if ($im === null) {
        return false;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $x1 = max(0, (int)floor($bbox[0] * $w));
    $y1 = max(0, (int)floor($bbox[1] * $h));
    $x2 = min($w, (int)ceil($bbox[2] * $w));
    $y2 = min($h, (int)ceil($bbox[3] * $h));
    $cw = $x2 - $x1;
    $ch = $y2 - $y1;
    if ($cw < 8 || $ch < 8) {
        return false;
    }
    $out = imagecreatetruecolor($cw, $ch);
    imagecopy($out, $im, 0, 0, $x1, $y1, $cw, $ch);
    $dir = dirname($dest);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $dest . '.tmp';
    if (!imagepng($out, $tmp) || !rename($tmp, $dest)) {
        pr_unlink($tmp);
        return false;
    }
    pr_unlink($dest . '.fail');
    return true;
}

/**
 * Background colors along the frame border: the studio color plus any other neutral
 * color that covers at least 10% of the border (the gray squares of a painted checkerboard).
 *
 * @param array{0:float,1:float,2:float,3:float} $bg
 * @return list<array{0:float,1:float,2:float}>
 */
function pr_border_palette($im, array $bg): array
{
    $w = imagesx($im);
    $h = imagesy($im);
    $step = max(1, (int)floor(max($w, $h) / 400));
    $samples = [];
    for ($x = 0; $x < $w; $x += $step) {
        $samples[] = imagecolorat($im, $x, 0);
        $samples[] = imagecolorat($im, $x, $h - 1);
    }
    for ($y = 0; $y < $h; $y += $step) {
        $samples[] = imagecolorat($im, 0, $y);
        $samples[] = imagecolorat($im, $w - 1, $y);
    }
    $clusters = [];
    foreach ($samples as $rgb) {
        $c = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
        foreach ($clusters as $i => $cl) {
            if (pr_colour_dist($c, [$cl[0] / $cl[3], $cl[1] / $cl[3], $cl[2] / $cl[3]]) <= $bg[3] / 2) {
                $clusters[$i] = [$cl[0] + $c[0], $cl[1] + $c[1], $cl[2] + $c[2], $cl[3] + 1];
                continue 2;
            }
        }
        $clusters[] = [$c[0], $c[1], $c[2], 1];
    }
    $palette = [[$bg[0], $bg[1], $bg[2]]];
    $total = max(1, count($samples));
    foreach ($clusters as $cl) {
        $mean = [$cl[0] / $cl[3], $cl[1] / $cl[3], $cl[2] / $cl[3]];
        # A painted checkerboard alternates white with a mid gray (about 156 on white): any
        # neutral color covering a tenth of the border is background too.
        # The floor (120) is lower than the corner gate (200, pr_studio_bg) on purpose: the corners
        # decide the frame is a studio sweep; the gray squares elsewhere on the border can be darker.
        $neutral = max($mean) - min($mean) <= 12;
        if ($cl[3] / $total >= 0.1 && $neutral && ($mean[0] + $mean[1] + $mean[2]) / 3 >= 120) {
            $palette[] = $mean;
        }
    }
    return $palette;
}

/**
 * Why a studio box cannot be trimmed by flooding from its edge, or null when it can.
 * $reached is the flood result ("\1" = background) over a w x h box.
 *  - frame_filling: product on at least three sides of the box, or almost no background found.
 *  - body_erased: the flood took most of the box. A white bag on a white sweep has no outline
 *    to stop it (white-on-white is open, #32), so the flood runs into the body.
 *
 * @return string|null 'frame_filling' | 'body_erased'
 */
function pr_studio_trim_untrimmable(string $reached, int $w, int $h): ?string
{
    $total = $w * $h;
    $bg = substr_count($reached, "\1");
    if ($bg / $total < PR_TRIM_MIN_BG_SHARE) {
        return 'frame_filling';
    }
    if (1 - $bg / $total < PR_TRIM_MIN_KEPT_SHARE) {
        return 'body_erased';
    }
    $touched = 0;
    $sides = [
        [0, 1, $w],                 # top row
        [($h - 1) * $w, 1, $w],     # bottom row
        [0, $w, $h],                # left column
        [$w - 1, $w, $h],           # right column
    ];
    foreach ($sides as [$start, $stride, $n]) {
        $product = 0;
        for ($k = 0; $k < $n; $k++) {
            if ($reached[$start + $k * $stride] !== "\1") {
                $product++;
            }
        }
        if ($product / $n >= PR_TRIM_EDGE_TOUCH_SHARE) {
            $touched++;
        }
    }
    return $touched >= 3 ? 'frame_filling' : null;
}

/**
 * 4-connected flood over background pixels ("\1" in $mask), seeded from every
 * background pixel on the edge of the w x h grid. Returns the reached pixels.
 */
function pr_flood_from_edges(string $mask, int $w, int $h): string
{
    $reached = str_repeat("\0", $w * $h);
    $stack = [];
    $seed = static function (int $i) use ($mask, &$reached, &$stack): void {
        if ($mask[$i] === "\1" && $reached[$i] === "\0") {
            $reached[$i] = "\1";
            $stack[] = $i;
        }
    };
    for ($x = 0; $x < $w; $x++) {
        $seed($x);
        $seed(($h - 1) * $w + $x);
    }
    for ($y = 0; $y < $h; $y++) {
        $seed($y * $w);
        $seed($y * $w + $w - 1);
    }
    while ($stack !== []) {
        $i = array_pop($stack);
        $x = $i % $w;
        if ($x > 0) {
            $seed($i - 1);
        }
        if ($x < $w - 1) {
            $seed($i + 1);
        }
        if ($i >= $w) {
            $seed($i - $w);
        }
        if ($i < ($h - 1) * $w) {
            $seed($i + $w);
        }
    }
    return $reached;
}

/** @param array{0:float,1:float,2:float} $a
 *  @param array{0:float,1:float,2:float} $b */
function pr_colour_dist(array $a, array $b): float
{
    return max(abs($a[0] - $b[0]), abs($a[1] - $b[1]), abs($a[2] - $b[2]));
}

/** @return array{0:float,1:float,2:float} */
function pr_block_mean($im, int $x0, int $y0, int $x1, int $y1): array
{
    $r = 0;
    $g = 0;
    $b = 0;
    $n = 0;
    $x0 = max(0, $x0);
    $y0 = max(0, $y0);
    $x1 = min(imagesx($im), $x1);
    $y1 = min(imagesy($im), $y1);
    for ($y = $y0; $y < $y1; $y++) {
        for ($x = $x0; $x < $x1; $x++) {
            $rgb = imagecolorat($im, $x, $y);
            $r += ($rgb >> 16) & 255;
            $g += ($rgb >> 8) & 255;
            $b += $rgb & 255;
            $n++;
        }
    }
    if ($n === 0) {
        return [0.0, 0.0, 0.0];
    }
    return [$r / $n, $g / $n, $b / $n];
}

function pr_mask_dir(): string
{
    global $storagedir;
    # tmp/, not filestore root: derived masks should not land on an original-file mount.
    return $storagedir . '/tmp/product_recognition';
}

function pr_unlink(string $path): void
{
    pr_quiet_read(static fn() => is_file($path) && unlink($path));
}

function pr_mask_file(int $ref, string $checksum, int $index = 0): string
{
    $safe = preg_replace('/[^a-fA-F0-9]/', '', $checksum);
    if ($safe === '') {
        $safe = 'none';
    }
    return pr_mask_dir() . '/' . $ref . '_' . $safe . '_' . $index . '.png';
}

function pr_mask_is_ready(int $ref, string $checksum, int $index): bool
{
    $mask = pr_mask_file($ref, $checksum, $index);
    return file_exists($mask) || file_exists($mask . '.fail');
}

function pr_mark_mask_failed(string $mask): void
{
    @file_put_contents($mask . '.fail', '');
}

function pr_purge_masks(int $ref): void
{
    $files = glob(pr_mask_dir() . '/' . $ref . '_*') ?: [];
    foreach ($files as $file) {
        unlink($file);
    }
}

function pr_purge_stale_masks(int $ref, string $checksum): void
{
    $safe = preg_replace('/[^a-fA-F0-9]/', '', $checksum);
    if ($safe === '') {
        $safe = 'none';
    }
    $keep = $ref . '_' . $safe . '_';
    foreach (glob(pr_mask_dir() . '/' . $ref . '_*') ?: [] as $file) {
        if (!str_starts_with(basename($file), $keep)) {
            unlink($file);
        }
    }
}

function pr_preview_path(int $ref): ?string
{
    foreach (['pre', 'scr'] as $size) {
        $path = get_resource_path($ref, true, $size, false, 'jpg');
        if (file_exists($path)) {
            return $path;
        }
    }
    return null;
}

function pr_write_mask_bytes(string $dest, string $bytes): bool
{
    if ($bytes === '') {
        return false;
    }
    $dir = dirname($dest);
    if (!is_dir($dir) && !pr_quiet_read(static fn() => mkdir($dir, 0777, true)) && !is_dir($dir)) {
        return false;
    }
    # A unique temp name in the same directory: two writers of one mask (web recut, nightly) must not share a file.
    # (Not tempnam: it makes the file 0600, and the web user must read the mask the CLI wrote.)
    $tmp = $dest . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (pr_quiet_read(static fn() => file_put_contents($tmp, $bytes)) === false
        || !pr_quiet_read(static fn() => rename($tmp, $dest))) {
        pr_unlink($tmp);
        return false;
    }
    pr_unlink($dest . '.fail');
    return true;
}

/**
 * Lifestyle instances from POST /segment. Null means the service did not answer
 * (do not cache a negative). Empty boxes means it looked and found nothing.
 *
 * @return array{boxes:list<array{0:float,1:float,2:float,3:float}>,pngs:list<string>}|null
 */
function pr_segment_products(string $file): ?array
{
    # First /segment loads YOLO-World + SAM2; 180s covers that. Connect is short so a
    # down service does not stall the resource view page.
    # Always send `classes` so FastAPI File+Form does not 422 when the field is omitted.
    $fields = [
        "classes" => trim((string)($GLOBALS["product_recognition_segment_classes"] ?? "")),
    ];
    $response = pr_service_post("/segment", $fields, $file, 180, 2);
    if ($response === null) {
        return null;
    }
    if (!isset($response['regions']) || !is_array($response['regions'])) {
        return ['boxes' => [], 'pngs' => []];
    }
    $boxes = [];
    $pngs = [];
    foreach ($response['regions'] as $region) {
        if (!isset($region['bbox']) || !is_array($region['bbox']) || count($region['bbox']) !== 4) {
            continue;
        }
        $boxes[] = [
            round((float)$region['bbox'][0], 4),
            round((float)$region['bbox'][1], 4),
            round((float)$region['bbox'][2], 4),
            round((float)$region['bbox'][3], 4),
        ];
        $png = '';
        if (!empty($region['png_base64'])) {
            $decoded = base64_decode((string)$region['png_base64'], true);
            if ($decoded !== false) {
                $png = $decoded;
            }
        }
        $pngs[] = $png;
    }
    return ['boxes' => $boxes, 'pngs' => $pngs];
}

function pr_region_stamp_suffix(): string
{
    # cw4: merge only on real overlap (no pad-touch); adjacent bags stay separate.
    # Not bumped for the studio trim (#32): that would stale every region, /segment ones
    # included. Old studio cutouts are recut by --regions-recut-studio (PR_STUDIO_TRIM_VERSION).
    return ':cw4';
}

function pr_region_stamp(string $checksum): string
{
    return $checksum . pr_region_stamp_suffix();
}

function pr_region_is_current_file(string $stored, string $checksum): bool
{
    return $stored === $checksum || str_starts_with($stored, $checksum . ':');
}

/**
 * Whether a product_region query result (rows of bbox, checksum) is the row for the file as it is now.
 * An empty bbox with the current stamp is a real row: the photo was looked at and nothing was found.
 *
 * @param list<array<string,mixed>> $rows
 */
function pr_region_row_is_current(array $rows, string $checksum): bool
{
    return $checksum !== '' && $rows !== [] && (string)$rows[0]['checksum'] === pr_region_stamp($checksum);
}

/**
 * Stored lifestyle/studio region count for the current file stamp. Zero means no row yet
 * (typical packshot) — not "multi-product".
 */
function pr_stored_region_count(int $ref): int
{
    $resource = get_resource_data($ref);
    if ($resource === false) {
        return 0;
    }
    $checksum = (string)$resource['file_checksum'];
    $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    if ($row === [] || (string)$row[0]['checksum'] !== pr_region_stamp($checksum)) {
        return 0;
    }
    return count(pr_decode_bboxes((string)$row[0]['bbox']));
}

/**
 * Which open suggestion a panel row shows. $open is the resource's open rows, best first, each
 * with region_index (null = whole-image, written before regions were keyed) and has_name
 * (the resource already carries a product Name).
 *
 * A row written from this region's crop wins and stays visible whatever the other bags have
 * been named. A whole-image row keeps the old rule: shown only while the resource has no Name.
 *
 * @param list<array{region_index:mixed,has_name:mixed}> $open
 * @return array<string,mixed>|null
 */
function pr_panel_open_for_region(array $open, int $region): ?array
{
    foreach ($open as $row) {
        if ($row['region_index'] !== null && (int)$row['region_index'] === $region) {
            return $row;
        }
    }
    foreach ($open as $row) {
        if ($row['region_index'] === null && !(int)$row['has_name']) {
            return $row;
        }
    }
    return null;
}

/**
 * The WHERE tail that closes an accepted suggestion's open siblings, or null for none.
 * Crop-keyed row: only that region's open rows (other bags' stay open). Whole-image row:
 * every open row when the photo has one bag, none on a multi-bag photo (the old stopgap,
 * since those rows cannot be told apart).
 *
 * @return array{0:string,1:list<mixed>}|null SQL after "WHERE resource = ? AND state = 'open'" and its ps_query params
 */
function pr_supersede_scope(?int $region_index, bool $multi): ?array
{
    if ($region_index !== null) {
        return [' AND region_index = ?', ['i', $region_index]];
    }
    return $multi ? null : ['', []];
}

/**
 * What one crop's /identify call amounted to.
 *   suggest   candidates at or above the similarity floor: write rows
 *   none      the service answered with no candidates
 *   low       nothing in the reference set looks like it
 *   refused   the service refused this mask (4xx): retrying cannot help
 *   transient no answer, timeout or 5xx: say nothing about the crop, try again later
 *
 * @param array<string,mixed>|null $result decoded /identify JSON, null when the call failed
 * @return 'suggest'|'none'|'low'|'refused'|'transient'
 */
function pr_region_identify_outcome(?array $result, int $http_status, float $min_similarity): string
{
    if ($result === null) {
        return in_array($http_status, [400, 413, 415, 422], true) ? 'refused' : 'transient';
    }
    if (empty($result['candidates'])) {
        return 'none';
    }
    return (float)($result['top_similarity'] ?? 0.0) < $min_similarity ? 'low' : 'suggest';
}

/**
 * Review-queue label for a crop-keyed suggestion: "Bag 1" for region 0.
 */
function pr_region_label(int $region_index): string
{
    return 'Bag ' . ($region_index + 1);
}

/**
 * The per-bag pass gives up for the night after this many crops in a row got no answer.
 */
function pr_region_failure_stop(int $consecutive_failures): bool
{
    return $consecutive_failures >= 3;
}

/**
 * Did a re-cut change the crop set? Same boxes under the same stamp (for instance a re-run
 * after a mask file went missing) keeps the per-bag suggestions; anything else invalidates
 * their indices. No stored row yet counts as changed (there is nothing to keep).
 */
function pr_regions_changed(?string $old_bbox, ?string $old_stamp, string $new_bbox, string $new_stamp): bool
{
    if ($old_bbox === null || $old_stamp === null || $old_stamp !== $new_stamp) {
        return true;
    }
    $round = static fn(array $boxes): array => array_map(
        static fn($b) => array_map(static fn($v) => round((float)$v, 4), array_values((array)$b)),
        $boxes
    );
    return $round(pr_decode_bboxes($old_bbox)) !== $round(pr_decode_bboxes($new_bbox));
}

function pr_cached_regions(int $ref): array
{
    $resource = get_resource_data($ref);
    if ($resource === false) {
        return [];
    }
    $checksum = (string)$resource['file_checksum'];
    $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    if ($row === [] || (string)$row[0]['checksum'] !== pr_region_stamp($checksum)) {
        return [];
    }
    $boxes = pr_decode_bboxes($row[0]['bbox']);
    foreach ($boxes as $i => $_bbox) {
        if (!pr_mask_is_ready($ref, $checksum, $i)) {
            return [];
        }
    }
    return $boxes;
}

/**
 * @param list<array{0:float,1:float,2:float,3:float}> $boxes
 * @param list<string> $pngs
 */
function pr_commit_regions(int $ref, string $checksum, array $boxes, array $pngs, ?string $path, ?string &$error = null): array
{
    # Serialised per photo against a web recut (pr_cutout_edit_apply_one). Without the lock a commit could lay
    # an automatic cut over a person's edit saved a moment ago, so on a timeout nothing is written: $error is
    # set (callers skip the photo and retry later, as for a down service) and the stored boxes come back.
    if (!pr_cutout_edit_lock($ref)) {
        $error = 'region lock busy, nothing written';
        logScript("product_recognition: region lock busy for resource $ref; not committing regions");
        $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
        return ($row !== [] && (string)$row[0]['checksum'] === pr_region_stamp($checksum))
            ? pr_decode_bboxes((string)$row[0]['bbox']) : [];
    }
    try {
        pr_commit_regions_locked($ref, $checksum, $boxes, $pngs, $path);
        return array_values($boxes);
    } finally {
        pr_cutout_edit_unlock($ref);
    }
}

/**
 * pr_commit_regions' body, run under the per-photo lock. Human edits are laid over the automatic
 * result first (read only); $boxes comes back as the boxes actually stored.
 *
 */
function pr_commit_regions_locked(int $ref, string $checksum, array &$boxes, array $pngs, ?string $path): void
{
    $human = [];
    $edits = pr_cutout_edits_load($ref, $checksum);
    if ($edits !== []) {
        $overlay = pr_cutout_edit_overlay($boxes, $pngs, $edits);
        $boxes = $overlay['boxes'];
        $pngs = $overlay['pngs'];
        $human = $overlay['human'];
    }
    # A re-cut (or a replaced file) makes the photo's cutout features and open bag matches stale.
    pr_bag_forget_cutouts($ref);
    $stored = $boxes === [] ? '' : json_encode($boxes);
    $old = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    $changed = pr_regions_changed(
        $old === [] ? null : (string)$old[0]['bbox'],
        $old === [] ? null : (string)$old[0]['checksum'],
        $stored,
        pr_region_stamp($checksum)
    );
    ps_query(
        'INSERT INTO product_region (resource, bbox, checksum) VALUES (?,?,?) AS new
         ON DUPLICATE KEY UPDATE bbox = new.bbox, checksum = new.checksum',
        ['i', $ref, 's', $stored, 's', pr_region_stamp($checksum)]
    );
    pr_purge_stale_masks($ref, $checksum);
    # Per-bag suggestions are keyed by crop index. A changed cut makes the old indices name other
    # bags: undecided rows (and tried markers) go and pr_classify_regions() suggests again from
    # the new crops; decided rows (accepted, rejected) are history, so they stay but lose their
    # crop key. An unchanged cut keeps everything.
    if ($changed) {
        ps_query(
            "DELETE FROM product_suggestion
              WHERE resource = ? AND region_index IS NOT NULL
                AND state NOT IN ('accepted','rejected')",
            ['i', $ref]
        );
        ps_query(
            'UPDATE product_suggestion SET region_index = NULL WHERE resource = ? AND region_index IS NOT NULL',
            ['i', $ref]
        );
    }
    $safe = preg_replace('/[^a-fA-F0-9]/', '', $checksum);
    if ($safe === '') {
        $safe = 'none';
    }
    foreach (glob(pr_mask_dir() . '/' . $ref . '_' . $safe . '_*.identify.json') ?: [] as $file) {
        unlink($file);
    }
    foreach ($boxes as $i => $bbox) {
        $mask = pr_mask_file($ref, $checksum, $i);
        $ok = false;
        if (isset($pngs[$i]) && $pngs[$i] !== '') {
            $ok = pr_write_mask_bytes($mask, $pngs[$i]);
            if ($ok && in_array($i, $human, true)) {
                # "-" keeps --regions-recut-studio from re-trimming a human mask.
                pr_mark_studio_trim($mask, '-');
            }
        } elseif ($path !== null) {
            $ok = pr_write_product_mask($path, $bbox, $mask);
        }
        if (!$ok) {
            logScript("product_recognition: mask write failed for resource $ref region $i");
            pr_mark_mask_failed($mask);
        }
    }
    # Again now the masks are written: features computed from the old masks while this ran are stale.
    pr_bag_forget_cutouts($ref);
}

/**
 * Cached studio trim + lifestyle cutouts. Recomputes when file_checksum changes.
 * Empty stored bbox means we already looked (studio, and /segment if it answered)
 * and there is no product instance.
 *
 * $read_error is set (and nothing is cached) when the preview exists but cannot be read, so the caller can
 * skip the photo and the next run retries it instead of remembering "no product".
 *
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function pr_ensure_regions(int $ref, ?string &$read_error = null, bool $force = false): array
{
    $read_error = null;
    $resource = get_resource_data($ref);
    if ($resource === false) {
        return [];
    }
    $checksum = (string)$resource['file_checksum'];
    $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    if (!$force && $row !== [] && (string)$row[0]['checksum'] === pr_region_stamp($checksum)) {
        $boxes = pr_decode_bboxes($row[0]['bbox']);
        if ($boxes === []) {
            return [];
        }
        $ready = true;
        foreach ($boxes as $i => $_bbox) {
            if (!pr_mask_is_ready($ref, $checksum, $i)) {
                $ready = false;
                break;
            }
        }
        if ($ready) {
            return $boxes;
        }
    }

    $path = pr_preview_path($ref);
    if ($path !== null) {
        # Only an I/O failure is a read error. A file that reads but will not decode is a settled "no product", as before.
        $read_error = pr_probe_file($path);
        if ($read_error !== null) {
            logScript("product_recognition: resource $ref preview unreadable ($read_error); skipped, nothing cached");
            return [];
        }
    }
    $boxes = $path !== null ? pr_bboxes_from_image($path) : [];
    $pngs = [];
    if ($boxes === [] && $path !== null) {
        $seg = pr_segment_products($path);
        if ($seg === null) {
            # Service down: do not cache a negative so the next compute can retry.
            return [];
        }
        # /segment often splits one bag into overlapping parts; coalesce before store,
        # and combine the parts' masked cutouts. A rewrite from the preview would be a
        # plain rectangle of the scene (no studio background to trim), not the bag.
        $groups = pr_coalesce_box_groups($seg['boxes']);
        $size = pr_quiet_read(static fn() => getimagesize($path));
        $boxes = [];
        $pngs = [];
        foreach ($groups as $group) {
            $boxes[] = $group['box'];
            $members = [];
            foreach ($group['members'] as $m) {
                $members[] = ['box' => $seg['boxes'][$m], 'png' => (string)($seg['pngs'][$m] ?? '')];
            }
            $png = $size === false ? '' : pr_compose_cutout($group['box'], $members, (int)$size[0], (int)$size[1]);
            if ($png === '') {
                logScript("product_recognition: no /segment cutout for resource $ref region " . count($pngs) . "; falling back to a preview crop");
            }
            $pngs[] = $png;
        }
    }
    return pr_commit_regions($ref, $checksum, $boxes, $pngs, $path, $read_error);
}

function pr_ensure_region(int $ref): ?array
{
    return pr_ensure_regions($ref)[0] ?? null;
}

/** @return list<array{0:float,1:float,2:float,3:float}> */
function pr_decode_bboxes(?string $stored): array
{
    if ($stored === null || $stored === '') {
        return [];
    }
    if ($stored[0] === '[') {
        $json = json_decode($stored, true);
        if (!is_array($json) || $json === []) {
            return [];
        }
        if (isset($json[0]) && is_array($json[0])) {
            return $json;
        }
        if (count($json) === 4) {
            return [$json];
        }
        return [];
    }
    $parts = array_map('floatval', explode(',', $stored));
    if (count($parts) !== 4) {
        return [];
    }
    return [$parts];
}

/** @return array{0:float,1:float,2:float,3:float}|null */
function pr_decode_bbox(?string $stored): ?array
{
    return pr_decode_bboxes($stored)[0] ?? null;
}

function pr_product_label(string $filename): string
{
    $base = pathinfo($filename, PATHINFO_FILENAME);
    $base = preg_replace('/_a\d+_HR$/i', '', $base) ?? $base;
    $base = preg_replace('/_HR$/i', '', $base) ?? $base;
    $base = preg_replace('/^s\d+_/i', '', $base) ?? $base;
    return trim(str_replace('_', ' ', $base));
}

function pr_field_leaf_names(int $resource, int $field): array
{
    if ($field <= 0) {
        return [];
    }
    $rows = ps_query(
        "SELECT n.name
           FROM resource_node rn
           JOIN node n ON n.ref = rn.node AND n.resource_type_field = ?
          WHERE rn.resource = ?
            AND NOT EXISTS (SELECT 1 FROM node ch WHERE ch.parent = n.ref)
          ORDER BY n.name",
        ['i', $field, 'i', $resource]
    );
    $out = [];
    foreach ($rows as $row) {
        $out[] = (string)$row['name'];
    }
    return $out;
}

/**
 * Distinct colorway leaves on reference photos of this model.
 *
 * @return list<string>
 */
function pr_reference_colorways(int $model_node): array
{
    global $product_recognition_colorway_field;

    $field = (int)($product_recognition_colorway_field ?? 0);
    if ($model_node <= 0 || $field <= 0) {
        return [];
    }
    $rows = ps_query(
        "SELECT DISTINCT n.name
           FROM product_reference r
           JOIN resource_node rn ON rn.resource = r.resource
           JOIN node n ON n.ref = rn.node AND n.resource_type_field = ?
          WHERE r.model_node = ?
            AND r.status IN ('derived','pinned')
            AND NOT EXISTS (SELECT 1 FROM node ch WHERE ch.parent = n.ref)
          ORDER BY n.name",
        ['i', $field, 'i', $model_node]
    );
    $out = [];
    foreach ($rows as $row) {
        $out[] = (string)$row['name'];
    }
    return $out;
}

function pr_identity_colorway(int $model_node, int $top_reference): string
{
    unset($top_reference);
    $name = pr_leaf_models()[$model_node] ?? '';
    $want = pr_fold_label($name);
    $catalog_cws = [];
    if ($want !== '') {
        foreach (pr_catalog_picker_rows() as $row) {
            if (pr_fold_label($row['model_text']) === $want && $row['colorway_text'] !== '') {
                $catalog_cws[] = $row['colorway_text'];
            }
        }
    }
    return pr_infer_colorway($catalog_cws, pr_reference_colorways($model_node));
}

/**
 * @param list<string> $prefer_models  If the resource is already tagged, use that model's
 *   candidate rather than a rival that won the vote. Colorway is voted from that
 *   Name's neighbors. A blank vote still falls through to the one-colour catalog.
 * @return array{model_node:int,model_name:string,colorway:string,confidence:?float,top_reference:?int}
 */
function pr_identity_from_identify_result(?array $result, array $leaf_models = [],
                                          array $prefer_models = []): array
{
    $empty = [
        'model_node' => 0,
        'model_name' => '',
        'colorway' => '',
        'confidence' => null,
        'top_reference' => null,
        'family_only_vote' => false,
    ];
    if ($result === null || empty($result['candidates']) || !is_array($result['candidates'][0])) {
        return $empty;
    }
    $top = $result['candidates'][0];
    if ($prefer_models !== []) {
        $matched = null;
        foreach ($result['candidates'] as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $node = (int)($candidate['model_node'] ?? 0);
            $name = ($node > 0 && isset($leaf_models[$node])) ? (string)$leaf_models[$node] : '';
            if ($name !== '' && in_array($name, $prefer_models, true)) {
                $matched = $candidate;
                break;
            }
        }
        if ($matched === null) {
            return $empty;
        }
        $top = $matched;
    }
    if ($prefer_models === [] && !empty($result['neighbors']) && is_array($result['neighbors'])) {
        $agg = pr_aggregate_service_neighbors($result['neighbors'], $leaf_models);
        if ($agg['suggest']) {
            $label = $agg['name'] !== '' ? $agg['name'] : $agg['family'];
            $node = 0;
            foreach ($leaf_models as $id => $leaf) {
                if (pr_fold_label((string)$leaf) === pr_fold_label($label)) {
                    $node = (int)$id;
                    break;
                }
            }
            return [
                'model_node' => $node,
                'model_name' => $label,
                'colorway' => $agg['name'] !== '' ? $agg['colorway'] : '',
                'confidence' => $agg['confidence'],
                'top_reference' => $agg['name'] !== '' && $agg['top_reference'] > 0 ? $agg['top_reference'] : null,
                'family' => $agg['family'],
                'subclass' => $agg['subclass'],
                'subclass2' => $agg['subclass2'],
                'name_resolved' => $agg['name'] !== '',
                # Only a vote that settled a family and no Name. The panel posts a blank Name for it.
                'family_only_vote' => $agg['name'] === '',
            ];
        }
    }
    $node = (int)($top['model_node'] ?? 0);
    $ref = (int)($top['top_reference'] ?? $result['top_reference'] ?? 0);
    $model_name = ($node > 0 && isset($leaf_models[$node])) ? (string)$leaf_models[$node] : '';
    $facets = ['family' => '', 'subclass' => '', 'subclass2' => ''];
    $identity = $model_name !== '' ? pr_identity_for_reference_label($model_name) : null;
    if ($identity !== null) {
        $facets = pr_facets_from_identity($identity);
    }
    $colorway = '';
    if ($prefer_models !== [] && $model_name !== ''
        && !empty($result['neighbors']) && is_array($result['neighbors'])) {
        $colorway = pr_voted_colorway_for_names($result['neighbors'], $leaf_models, [$model_name]);
    }
    return [
        'model_node' => $node,
        'model_name' => $model_name,
        'colorway' => $colorway,
        'confidence' => isset($top['confidence']) ? (float)$top['confidence'] : null,
        'top_reference' => $ref > 0 ? $ref : null,
        'family' => $facets['family'],
        'subclass' => $facets['subclass'],
        'subclass2' => $facets['subclass2'],
        'name_resolved' => $identity !== null,
        'family_only_vote' => false,
    ];
}

function pr_identify_cache_file(int $ref, string $checksum, int $index): string
{
    return preg_replace('/\.png$/', '.identify.json', pr_mask_file($ref, $checksum, $index)) ?? '';
}

/**
 * DINOv2 /identify on one cutout. A blank colorway vote is filled only when
 * that model has one colour in the catalog (or, with no sheet row, on its reference photos).
 *
 * @return array{model_node:int,model_name:string,colorway:string,confidence:?float,top_reference:?int}
 */
function pr_region_identity(int $ref, string $checksum, int $index, string $mask,
                            array $leaf_models = [], array $prefer_models = [],
                            bool $may_fetch = true): array
{
    global $product_recognition_space, $product_recognition_k, $mysql_db;

    $cache = pr_identify_cache_file($ref, $checksum, $index);
    if ($cache !== '' && is_file($cache)) {
        $cached = json_decode((string)file_get_contents($cache), true);
        if (is_array($cached) && array_key_exists('colorway', $cached)
            && array_key_exists('model_name', $cached)
            && array_key_exists('model_node', $cached)
            && ($cached['prefer_models'] ?? null) === $prefer_models) {
            unset($cached['prefer_models']);
            # Entries written before family_only_vote existed are never refetched (the panel reads
            # with $may_fetch = false), so derive the flag. Only the aggregate vote that settled a
            # family and no Name has name_resolved false with the family string as its model_name.
            if (!array_key_exists('family_only_vote', $cached)) {
                $cached_family = (string)($cached['family'] ?? '');
                $cached['family_only_vote'] = ($cached['name_resolved'] ?? true) === false
                    && $cached_family !== ''
                    && pr_fold_label((string)$cached['model_name']) === pr_fold_label($cached_family);
            }
            return $cached + pr_identity_from_identify_result(null);
        }
    }

    $empty = pr_identity_from_identify_result(null);
    if (!$may_fetch || !is_file($mask)) {
        return $empty;
    }

    # First call may load DINOv2. Connect stays short so a down service does not stall view.php.
    $result = pr_service_post('/identify', [
        'db' => (string)$mysql_db,
        'space' => (string)$product_recognition_space,
        'k' => (int)$product_recognition_k,
        'top_n' => 10,
    ], $mask, 90, 2);

    if ($leaf_models === []) {
        $leaf_models = pr_leaf_models();
    }
    $identity = pr_identity_from_identify_result($result, $leaf_models, $prefer_models);
    if ($identity['model_node'] > 0 && ($identity['name_resolved'] ?? true) && $identity['colorway'] === '') {
        $identity['colorway'] = pr_identity_colorway(
            $identity['model_node'],
            (int)($identity['top_reference'] ?? 0)
        );
    }

    if ($result !== null && $cache !== '') {
        $dir = dirname($cache);
        if (is_dir($dir) || mkdir($dir, 0777, true) || is_dir($dir)) {
            file_put_contents($cache, json_encode($identity + ['prefer_models' => $prefer_models]));
        }
    }
    return $identity;
}

/**
 * One panel row per detected region. Lifestyle frames with no studio trim and no
 * cached /segment still get one picker row (preview thumbnail) so an operator can
 * set Model / Colorway — view must not POST /segment (180s).
 *
 * @return list<array{region:int,suggestion:int,product:string,model_name:string,model_node:int,colorway:string,confidence:?float,fallback:bool}>
 */
function pr_view_product_rows(int $resource): array
{
    global $product_recognition_colorway_field;
    $product_recognition_field = pr_product_field();

    if (!pr_is_configured()) {
        return [];
    }

    $data = get_resource_data($resource);
    if ($data === false) {
        return [];
    }
    $checksum = (string)$data['file_checksum'];

    # Cache only. Studio trim stays on the preview hook and the CLI. Statting
    # or decoding the preview here waits on a cold Backblaze file.
    $boxes = pr_cached_regions($resource);
    $fallback = false;
    if ($boxes === []) {
        if ((int) ($data['has_image'] ?? 0) === 0) {
            return [];
        }
        # Not written to product_region — pickers only until segment/studio succeeds.
        $boxes = [[0.0, 0.0, 1.0, 1.0]];
        $fallback = true;
    }

    $filename_field = (int)($GLOBALS["filename_field"] ?? 51);
    $filename = ps_value(
        "SELECT n.name AS value FROM resource_node rn
           JOIN node n ON n.ref = rn.node AND n.resource_type_field = ?
          WHERE rn.resource = ? LIMIT 1",
        ['i', $filename_field, 'i', $resource],
        ''
    );
    if ($filename === '') {
        $filename = (string)($data['field8'] ?? '');
    }
    $product = pr_product_label($filename);
    $colorway_field = (int)($product_recognition_colorway_field ?? 0);
    $colorway = $colorway_field > 0
        ? implode(', ', pr_field_leaf_names($resource, $colorway_field))
        : '';

    # Every open row, with the crop it came from (region_index, NULL = whole-image) and whether
    # the resource already has a Name. Which row a panel row shows is pr_panel_open_for_region().
    $open = ps_query(
        "SELECT s.ref, s.confidence, s.region_index, n.name AS model_name,
                EXISTS (
                  SELECT 1 FROM resource_node rn
                    JOIN node mn ON mn.ref = rn.node AND mn.resource_type_field = ?
                   WHERE rn.resource = s.resource) AS has_name
           FROM product_suggestion s
           JOIN node n ON n.ref = s.model_node
          WHERE s.resource = ? AND s.state = 'open'
          ORDER BY s.rank_order ASC, s.confidence DESC",
        ['i', $product_recognition_field, 'i', $resource]
    );

    $catalog = pr_catalog_picker_rows();
    $model_leaves = pr_field_leaf_names($resource, (int)$product_recognition_field);
    $tagged_model = pr_primary_tagged_model($model_leaves, $catalog);

    $leaves = pr_leaf_models();
    # Multi-instance frames (3022: two bags) must identify each crop on its own.
    # A resource-level tag must not force every row onto the same model.
    $prefer = ($fallback || count($boxes) > 1 || $model_leaves === [])
        ? []
        : $model_leaves;
    $out = [];
    foreach ($boxes as $i => $_bbox) {
        $pick = pr_panel_open_for_region($open, (int)$i);
        $model = $pick !== null ? (string)$pick['model_name'] : $tagged_model;
        $suggestion = $pick !== null ? (int)$pick['ref'] : 0;
        $confidence = $pick !== null ? (float)$pick['confidence'] : null;
        if ($fallback) {
            $out[] = [
                'region' => 0,
                'suggestion' => $suggestion,
                'product' => $product,
                'model_name' => $model,
                'model_node' => 0,
                'colorway' => $colorway,
                'confidence' => $confidence,
                'name_resolved' => true,
                'fallback' => true,
            ];
            break;
        }
        $mask = pr_mask_file($resource, $checksum, $i);
        $identity = pr_region_identity($resource, $checksum, $i, $mask, $leaves, $prefer, false);
        # A crop-keyed suggestion is what Accept will apply, so label the row with it rather than
        # with the identity guess (which can name a different rank).
        $row_model = ($pick !== null && $pick['region_index'] !== null)
            ? $model
            : ($identity['model_name'] !== '' ? $identity['model_name'] : $model);
        # A vote that settled only a family labels the row with the family string. That is not a
        # Name: the panel must not post it as one.
        $from_identity = !($pick !== null && $pick['region_index'] !== null) && $identity['model_name'] !== '';
        $name_resolved = !($from_identity && ($identity['family_only_vote'] ?? false));
        # One Colorway on the resource applies only when there is one product. Two bags
        # (black+yellow vs coral) must not share one resource-level colour.
        $row_cw = '';
        if (count($boxes) === 1 && $colorway !== '') {
            $row_cw = $colorway;
        } elseif ($identity['colorway'] !== '') {
            $row_cw = $identity['colorway'];
        }
        if ($row_cw === '' && $row_model !== '' && ($identity['name_resolved'] ?? true) && is_file($mask)) {
            $row_cw = pr_colorway_from_mask($mask, $row_model, $catalog);
        }
        $out[] = [
            'region' => $i,
            'suggestion' => $suggestion,
            'product' => $product,
            'model_name' => $row_model,
            'model_node' => (int)$identity['model_node'],
            'family' => (string)($identity['family'] ?? ''),
            # A family-only vote preselects no sub-class: it settled none, and an untouched Apply
            # must write the Family rather than report a sub-class with no match.
            'subclass' => $name_resolved ? (string)($identity['subclass'] ?? '') : '',
            'subclass2' => $name_resolved ? (string)($identity['subclass2'] ?? '') : '',
            'colorway' => $row_cw,
            'name_resolved' => $name_resolved,
            # Tagged resources already have a model; the vote share is not a suggestion score.
            'confidence' => ($prefer === [] && !($pick !== null && $pick['region_index'] !== null))
                ? ($identity['confidence'] ?? $confidence)
                : $confidence,
            'fallback' => false,
        ];
    }
    return $out;
}
