<?php
/**
 * Human cutout edits (#67). A person's recut, added cutout or "bad cutout" mark lives in
 * product_cutout_edit (a DB row, not tmp/), and the automatic passes lay it back over whatever they
 * compute (pr_commit_regions), so no nightly or --regions run can overwrite it.
 *
 * The overlay and bind functions are pure (no DB, no GD) so they run in the Test image.
 */

/** An edit binds to an automatic region when their boxes overlap at least this much (IoU). */
const PR_CUTOUT_EDIT_BIND_IOU = 0.5;
/** An automatic region this much inside a recut box is the same bag cut in pieces: it is dropped. */
const PR_CUTOUT_EDIT_CONTAIN = 0.6;
/** The web request's idea of a cutout must still match the live one this closely (R6). */
const PR_CUTOUT_EDIT_SEEN_IOU = 0.9;

/** @return array{0:float,1:float,2:float,3:float}|null */
function pr_cutout_edit_box($value): ?array
{
    if (is_string($value)) {
        $value = json_decode($value, true);
    }
    if (!is_array($value) || count($value) !== 4) {
        return null;
    }
    $v = array_values($value);
    foreach ($v as $n) {
        if (!is_numeric($n)) {
            return null;
        }
    }
    return [(float)$v[0], (float)$v[1], (float)$v[2], (float)$v[3]];
}

function pr_cutout_edit_area(array $r): float
{
    return max(0.0, $r[2] - $r[0]) * max(0.0, $r[3] - $r[1]);
}

function pr_cutout_edit_inter(array $a, array $b): float
{
    $w = min($a[2], $b[2]) - max($a[0], $b[0]);
    $h = min($a[3], $b[3]) - max($a[1], $b[1]);
    return ($w > 0 && $h > 0) ? $w * $h : 0.0;
}

/** IoU of two [x1,y1,x2,y2] fractions; 0 for a malformed or empty box. */
function pr_cutout_edit_iou($a, $b): float
{
    $a = pr_cutout_edit_box($a);
    $b = pr_cutout_edit_box($b);
    if ($a === null || $b === null) {
        return 0.0;
    }
    $union = pr_cutout_edit_area($a) + pr_cutout_edit_area($b) - pr_cutout_edit_inter($a, $b);
    return $union > 0 ? pr_cutout_edit_inter($a, $b) / $union : 0.0;
}

/** The share of $inner's area that lies inside $outer: 1 when $inner sits wholly inside $outer, whatever $outer's size. */
function pr_cutout_edit_contained($inner, $outer): float
{
    $inner = pr_cutout_edit_box($inner);
    $outer = pr_cutout_edit_box($outer);
    if ($inner === null || $outer === null) {
        return 0.0;
    }
    $area = pr_cutout_edit_area($inner);
    return $area > 0 ? pr_cutout_edit_inter($inner, $outer) / $area : 0.0;
}

/** An edit that carries a mask is a recut; one without is a bad-only mark. */
function pr_cutout_edit_has_mask(array $edit): bool
{
    return isset($edit['mask_png']) && is_string($edit['mask_png']) && $edit['mask_png'] !== '';
}

/**
 * Bind edits to automatic regions, one to one, greedy by IoU descending. An edit's score against a
 * region is the higher of its IoU with the edit's current box and with the automatic box it replaced.
 * Pairs below PR_CUTOUT_EDIT_BIND_IOU never bind. Ties go to the lower edit, then the lower region.
 *
 * @param array<int,array<string,mixed>> $edits rows with bbox and origin_bbox (array or JSON)
 * @param array<int,array<int,float|int>> $boxes automatic region boxes
 * @return array<int,int> edit index => region index
 */
function pr_cutout_edit_bind(array $edits, array $boxes): array
{
    $pairs = [];
    foreach ($edits as $e => $edit) {
        foreach ($boxes as $r => $box) {
            $iou = max(
                pr_cutout_edit_iou($edit['bbox'] ?? null, $box),
                pr_cutout_edit_iou($edit['origin_bbox'] ?? null, $box)
            );
            if ($iou >= PR_CUTOUT_EDIT_BIND_IOU) {
                $pairs[] = [$iou, $e, $r];
            }
        }
    }
    usort($pairs, static function (array $x, array $y): int {
        if (abs($x[0] - $y[0]) > 1e-12) {
            return $x[0] > $y[0] ? -1 : 1;
        }
        return [$x[1], $x[2]] <=> [$y[1], $y[2]];
    });
    $bound = [];
    $taken = [];
    foreach ($pairs as [$_iou, $e, $r]) {
        if (isset($bound[$e]) || isset($taken[$r])) {
            continue;
        }
        $bound[$e] = $r;
        $taken[$r] = true;
    }
    ksort($bound);
    return $bound;
}

/**
 * Lay the human edits over a list of automatic cutouts (R3).
 *
 * - A recut edit replaces the box and mask of the region it binds to.
 * - A recut edit that binds nothing is appended after the automatic regions.
 * - An unbound automatic region at least PR_CUTOUT_EDIT_CONTAIN inside a recut edit's box is dropped.
 * - A bad-only edit (no mask) never appends and never makes a mask; it stays dormant until it binds.
 *
 * Final indices: surviving automatic regions in order (replaced in place), then appended edits in
 * edit order. 'human' lists the final indices whose mask is a human mask, 'bad' the final indices
 * marked bad, 'dropped' the original automatic indices that were removed.
 *
 * @param array<int,array<int,float|int>> $boxes
 * @param array<int,string> $pngs
 * @param array<int,array<string,mixed>> $edits
 * @return array{boxes:list<array<int,float>>,pngs:list<string>,human:list<int>,bad:list<int>,dropped:list<int>}
 */
function pr_cutout_edit_overlay(array $boxes, array $pngs, array $edits): array
{
    $boxes = array_values($boxes);
    $bound = pr_cutout_edit_bind($edits, $boxes);
    $by_region = array_flip($bound);

    $dropped = [];
    foreach ($boxes as $r => $box) {
        if (isset($by_region[$r])) {
            continue;
        }
        foreach ($edits as $edit) {
            if (!pr_cutout_edit_has_mask($edit)) {
                continue;
            }
            if (pr_cutout_edit_contained($box, $edit['bbox'] ?? null) >= PR_CUTOUT_EDIT_CONTAIN) {
                $dropped[] = $r;
                break;
            }
        }
    }

    $out_boxes = [];
    $out_pngs = [];
    $human = [];
    $bad = [];
    foreach ($boxes as $r => $box) {
        if (in_array($r, $dropped, true)) {
            continue;
        }
        $final = count($out_boxes);
        $edit = isset($by_region[$r]) ? $edits[$by_region[$r]] : null;
        if ($edit !== null && pr_cutout_edit_has_mask($edit) && pr_cutout_edit_box($edit['bbox'] ?? null) !== null) {
            $out_boxes[] = pr_cutout_edit_box($edit['bbox']);
            $out_pngs[] = (string)$edit['mask_png'];
            $human[] = $final;
        } else {
            $out_boxes[] = array_values($box);
            $out_pngs[] = (string)($pngs[$r] ?? '');
        }
        if ($edit !== null && !empty($edit['bad'])) {
            $bad[] = $final;
        }
    }
    foreach ($edits as $e => $edit) {
        if (isset($bound[$e]) || !pr_cutout_edit_has_mask($edit)) {
            continue;
        }
        $box = pr_cutout_edit_box($edit['bbox'] ?? null);
        if ($box === null) {
            continue;
        }
        $final = count($out_boxes);
        $out_boxes[] = $box;
        $out_pngs[] = (string)$edit['mask_png'];
        $human[] = $final;
        if (!empty($edit['bad'])) {
            $bad[] = $final;
        }
    }
    return [
        'boxes' => $out_boxes,
        'pngs' => $out_pngs,
        'human' => $human,
        'bad' => $bad,
        'dropped' => $dropped,
    ];
}

/** Named per-photo lock that serialises a web edit against pr_commit_regions. */
function pr_cutout_edit_lock_name(int $ref): string
{
    return 'pr_region_' . $ref;
}

function pr_cutout_edit_lock(int $ref): bool
{
    return (int)ps_value('SELECT GET_LOCK(?, 10) AS value', ['s', pr_cutout_edit_lock_name($ref)], 0) === 1;
}

function pr_cutout_edit_unlock(int $ref): void
{
    ps_value('SELECT RELEASE_LOCK(?) AS value', ['s', pr_cutout_edit_lock_name($ref)], 0);
}

/**
 * Edits of one photo for the file it has now (other checksums are history and never load).
 * $with_masks false leaves the mask blobs unread (mask_png null): enough to bind edits and read prompts.
 *
 * @return list<array{ref:int,bbox:?array,origin_bbox:?array,prompt:?string,model:string,mask_png:?string,bad:int,user:?int}>
 */
function pr_cutout_edits_load(int $ref, string $checksum, bool $with_masks = true): array
{
    if ($checksum === '') {
        return [];
    }
    $rows = ps_query(
        'SELECT ref, bbox, origin_bbox, prompt, model, ' . ($with_masks ? 'mask_png' : 'NULL AS mask_png') . ', bad, user
           FROM product_cutout_edit WHERE resource = ? AND file_checksum = ? ORDER BY ref',
        ['i', $ref, 's', $checksum]
    );
    $out = [];
    foreach ($rows as $row) {
        $box = pr_cutout_edit_box((string)$row['bbox']);
        if ($box === null) {
            continue;
        }
        $out[] = [
            'ref' => (int)$row['ref'],
            'bbox' => $box,
            'origin_bbox' => $row['origin_bbox'] === null ? null : pr_cutout_edit_box((string)$row['origin_bbox']),
            'prompt' => $row['prompt'] === null ? null : (string)$row['prompt'],
            'model' => (string)$row['model'],
            'mask_png' => $row['mask_png'] === null ? null : (string)$row['mask_png'],
            'bad' => (int)$row['bad'],
            'user' => $row['user'] === null ? null : (int)$row['user'],
        ];
    }
    return $out;
}

/**
 * Bad cutouts by photo, as CURRENT region indices (bound against the stored boxes).
 *
 * @param list<int> $resources
 * @return array<int,list<int>> resource => indices; photos with none are absent
 */
function pr_cutout_bad_map(array $resources): array
{
    $resources = array_values(array_unique(array_map('intval', $resources)));
    if ($resources === []) {
        return [];
    }
    $current = pr_bag_current_cutouts($resources);
    $out = [];
    foreach (array_chunk($resources, 500) as $chunk) {
        $rows = ps_query(
            'SELECT resource, file_checksum, bbox, origin_bbox, bad
               FROM product_cutout_edit
              WHERE resource IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
              ORDER BY resource, ref',
            array_merge(...array_map(static fn(int $r): array => ['i', $r], $chunk))
        );
        $per = [];
        foreach ($rows as $row) {
            $res = (int)$row['resource'];
            if (!isset($current[$res]) || (string)$row['file_checksum'] !== $current[$res]['file_checksum']) {
                continue;
            }
            $per[$res][] = [
                'bbox' => pr_cutout_edit_box((string)$row['bbox']),
                'origin_bbox' => $row['origin_bbox'] === null ? null : pr_cutout_edit_box((string)$row['origin_bbox']),
                'bad' => (int)$row['bad'],
            ];
        }
        foreach ($per as $res => $edits) {
            $bound = pr_cutout_edit_bind($edits, $current[$res]['bboxes']);
            $bad = [];
            foreach ($bound as $e => $r) {
                if ($edits[$e]['bad'] !== 0) {
                    $bad[] = (int)$r;
                }
            }
            if ($bad !== []) {
                sort($bad);
                $out[$res] = $bad;
            }
        }
    }
    return $out;
}

/**
 * The live regions of a photo and whether the caller's view of it is still true.
 *
 * @return array{error:string,boxes:list<array>}
 */
function pr_cutout_edit_live(int $ref, string $checksum): array
{
    $resource = get_resource_data($ref);
    if ($resource === false || $checksum === '' || (string)$resource['file_checksum'] !== $checksum) {
        return ['error' => 'changed', 'boxes' => []];
    }
    $row = ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', $ref]);
    if ($row === [] || (string)$row[0]['checksum'] !== pr_region_stamp($checksum)) {
        return ['error' => 'changed', 'boxes' => []];
    }
    return ['error' => '', 'boxes' => pr_decode_bboxes((string)$row[0]['bbox'])];
}

/**
 * Save a human recut (index >= 0) or an added cutout (index -1), then apply it to that one cutout.
 * $seen_bbox is the cutout box the person was looking at; for an existing cutout the live region at
 * $index must still overlap it at PR_CUTOUT_EDIT_SEEN_IOU or the call fails with error 'changed' (R6).
 *
 * @param array<int,float|int> $new_bbox
 * @param array<string,mixed> $prompt v1 prompt
 * @param array<int,float|int> $seen_bbox
 * @return array{ok:bool,error:string,index?:int}
 */
function pr_cutout_edit_save(
    int $ref,
    string $checksum,
    int $index,
    array $new_bbox,
    array $prompt,
    string $png,
    string $model,
    int $user,
    array $seen_bbox = []
): array {
    $new = pr_cutout_edit_box($new_bbox);
    if ($new === null || $png === '') {
        return ['ok' => false, 'error' => 'invalid'];
    }
    if (!pr_cutout_edit_lock($ref)) {
        return ['ok' => false, 'error' => 'busy'];
    }
    try {
        $live = pr_cutout_edit_live($ref, $checksum);
        if ($live['error'] !== '') {
            return ['ok' => false, 'error' => $live['error']];
        }
        $boxes = $live['boxes'];
        $old = null;
        if ($index >= 0) {
            if (!isset($boxes[$index]) || pr_cutout_edit_iou($boxes[$index], $seen_bbox) < PR_CUTOUT_EDIT_SEEN_IOU) {
                return ['ok' => false, 'error' => 'changed'];
            }
            $old = pr_cutout_edit_box($boxes[$index]);
        }
        $edits = pr_cutout_edits_load($ref, $checksum);
        $existing = null;
        if ($old !== null) {
            $bound = pr_cutout_edit_bind($edits, $boxes);
            foreach ($bound as $e => $r) {
                if ($r === $index) {
                    $existing = $edits[$e];
                }
            }
        }
        $prompt_json = json_encode($prompt);
        $inserted = 0;
        if ($existing !== null) {
            ps_query(
                'UPDATE product_cutout_edit SET bbox = ?, prompt = ?, model = ?, mask_png = ?, bad = 0, user = ?, updated = NOW()
                  WHERE ref = ?',
                ['s', json_encode($new), 's', $prompt_json, 's', $model, 's', $png, 'i', $user, 'i', $existing['ref']]
            );
        } else {
            ps_query(
                'INSERT INTO product_cutout_edit (resource, file_checksum, bbox, origin_bbox, prompt, model, mask_png, bad, user, updated)
                 VALUES (?,?,?,?,?,?,?,0,?,NOW())',
                ['i', $ref, 's', $checksum, 's', json_encode($new),
                 's', $old === null ? null : json_encode($old),
                 's', $prompt_json, 's', $model, 's', $png, 'i', $user]
            );
            $inserted = (int)ps_value(
                'SELECT MAX(ref) AS value FROM product_cutout_edit WHERE resource = ? AND file_checksum = ? AND bbox = ? AND prompt = ?',
                ['i', $ref, 's', $checksum, 's', json_encode($new), 's', $prompt_json],
                0
            );
        }
        $applied = pr_cutout_edit_apply_locked($ref, $checksum, $index, $new, $png);
        if (!$applied['ok']) {
            # A failed apply must not leave an edit behind that the nightly would later lay over the photo.
            if ($existing !== null) {
                ps_query(
                    'UPDATE product_cutout_edit SET bbox = ?, prompt = ?, model = ?, mask_png = ?, bad = ?, user = ?, updated = NOW()
                      WHERE ref = ?',
                    ['s', json_encode($existing['bbox']), 's', $existing['prompt'], 's', $existing['model'],
                     's', $existing['mask_png'], 'i', (int)$existing['bad'], 'i', $existing['user'], 'i', $existing['ref']]
                );
            } elseif ($inserted > 0) {
                ps_query('DELETE FROM product_cutout_edit WHERE ref = ?', ['i', $inserted]);
            }
            return $applied;
        }
        return ['ok' => true, 'error' => '', 'index' => $applied['index']];
    } finally {
        pr_cutout_edit_unlock($ref);
    }
}

/**
 * Mark or unmark one cutout bad. A bad mark on a cutout with no edit row creates a bad-only row.
 *
 * @param array<int,float|int> $seen_bbox the cutout box the person was looking at (R6)
 * @return array{ok:bool,error:string,bad?:bool}
 */
function pr_cutout_edit_set_bad(int $ref, string $checksum, int $index, bool $bad, int $user, array $seen_bbox = []): array
{
    if (!pr_cutout_edit_lock($ref)) {
        return ['ok' => false, 'error' => 'busy'];
    }
    try {
        $live = pr_cutout_edit_live($ref, $checksum);
        if ($live['error'] !== '') {
            return ['ok' => false, 'error' => $live['error']];
        }
        $boxes = $live['boxes'];
        if (!isset($boxes[$index]) || ($seen_bbox !== [] && pr_cutout_edit_iou($boxes[$index], $seen_bbox) < PR_CUTOUT_EDIT_SEEN_IOU)) {
            return ['ok' => false, 'error' => 'changed'];
        }
        $edits = pr_cutout_edits_load($ref, $checksum);
        $existing = null;
        foreach (pr_cutout_edit_bind($edits, $boxes) as $e => $r) {
            if ($r === $index) {
                $existing = $edits[$e];
            }
        }
        if ($existing !== null) {
            if (!$bad && !pr_cutout_edit_has_mask(['mask_png' => $existing['mask_png']])) {
                ps_query('DELETE FROM product_cutout_edit WHERE ref = ?', ['i', $existing['ref']]);
            } else {
                ps_query(
                    'UPDATE product_cutout_edit SET bad = ?, user = ?, updated = NOW() WHERE ref = ?',
                    ['i', $bad ? 1 : 0, 'i', $user, 'i', $existing['ref']]
                );
            }
        } elseif ($bad) {
            $box = json_encode(pr_cutout_edit_box($boxes[$index]));
            ps_query(
                'INSERT INTO product_cutout_edit (resource, file_checksum, bbox, origin_bbox, model, bad, user, updated)
                 VALUES (?,?,?,?,?,1,?,NOW())',
                ['i', $ref, 's', $checksum, 's', $box, 's', $box, 's', '', 'i', $user]
            );
        }
        # Features of a bad cutout must go and open matches that used them close. So do its open per-bag
        # suggestions: they were made from the cutout now called bad.
        if ($bad) {
            ps_query("DELETE FROM product_suggestion WHERE resource = ? AND region_index = ? AND state = 'open'",
                     ['i', $ref, 'i', $index]);
        }
        pr_bag_forget_cutouts($ref);
        return ['ok' => true, 'error' => '', 'bad' => $bad];
    } finally {
        pr_cutout_edit_unlock($ref);
    }
}

/**
 * Delete a human-added cutout (origin_bbox IS NULL). Removes its product_cutout_edit row, drops it
 * from product_region, shifts higher-indexed mask/marker files and suggestions down by 1, deletes
 * any seed saved on it, and forgets cached bag features/matches so the photo stays consistent.
 * Automatic cutouts cannot be deleted here (use Bad cutout so automatic passes do not recreate them).
 *
 * @param array<int,float|int> $seen_bbox the cutout box the person was looking at (R6)
 * @return array{ok:bool,error:string}
 */
function pr_cutout_edit_delete(int $ref, string $checksum, int $index, array $seen_bbox = []): array
{
    if (!pr_cutout_edit_lock($ref)) {
        return ['ok' => false, 'error' => 'busy'];
    }
    try {
        $live = pr_cutout_edit_live($ref, $checksum);
        if ($live['error'] !== '') {
            return ['ok' => false, 'error' => $live['error']];
        }
        $boxes = $live['boxes'];
        if (!isset($boxes[$index]) || ($seen_bbox !== [] && pr_cutout_edit_iou($boxes[$index], $seen_bbox) < PR_CUTOUT_EDIT_SEEN_IOU)) {
            return ['ok' => false, 'error' => 'changed'];
        }
        $edits = pr_cutout_edits_load($ref, $checksum, false);
        $existing = null;
        foreach (pr_cutout_edit_bind($edits, $boxes) as $e => $r) {
            if ($r === $index) {
                $existing = $edits[$e];
            }
        }
        if ($existing === null || $existing['origin_bbox'] !== null) {
            return ['ok' => false, 'error' => 'invalid'];
        }
        $pre_boxes = $boxes;
        $count = count($boxes);
        ps_query('DELETE FROM product_cutout_edit WHERE ref = ?', ['i', $existing['ref']]);
        array_splice($boxes, $index, 1);
        ps_query(
            'INSERT INTO product_region (resource, bbox, checksum) VALUES (?,?,?) AS new
             ON DUPLICATE KEY UPDATE bbox = new.bbox, checksum = new.checksum',
            ['i', $ref, 's', json_encode(array_values($boxes)), 's', pr_region_stamp($checksum)]
        );
        for ($j = $index; $j < $count - 1; $j++) {
            $dst = pr_mask_file($ref, $checksum, $j);
            $src = pr_mask_file($ref, $checksum, $j + 1);
            if (is_file($src)) {
                pr_quiet_read(static fn() => rename($src, $dst));
            } else {
                pr_unlink($dst);
            }
            $dst_m = pr_studio_trim_marker($dst);
            $src_m = pr_studio_trim_marker($src);
            if (is_file($src_m)) {
                pr_quiet_read(static fn() => rename($src_m, $dst_m));
            } else {
                pr_unlink($dst_m);
            }
            $dst_f = $dst . '.fail';
            $src_f = $src . '.fail';
            if (is_file($src_f)) {
                pr_quiet_read(static fn() => rename($src_f, $dst_f));
            } else {
                pr_unlink($dst_f);
            }
            pr_unlink(pr_identify_cache_file($ref, $checksum, $j));
        }
        $last = pr_mask_file($ref, $checksum, $count - 1);
        pr_unlink($last);
        pr_unlink(pr_studio_trim_marker($last));
        pr_unlink($last . '.fail');
        pr_unlink(pr_identify_cache_file($ref, $checksum, $count - 1));
        ps_query(
            "DELETE FROM product_suggestion
              WHERE resource = ? AND region_index = ? AND state NOT IN ('accepted','rejected')",
            ['i', $ref, 'i', $index]
        );
        ps_query(
            'UPDATE product_suggestion SET region_index = NULL WHERE resource = ? AND region_index = ?',
            ['i', $ref, 'i', $index]
        );
        ps_query(
            'UPDATE product_suggestion SET region_index = region_index - 1 WHERE resource = ? AND region_index > ?',
            ['i', $ref, 'i', $index]
        );
        if (pr_bag_tables_exist()) {
            $seeds = ps_query(
                'SELECT ref, bbox, region_index FROM product_bag_tag WHERE resource = ? AND file_checksum = ?',
                ['i', $ref, 's', $checksum]
            );
            foreach (pr_cutout_edit_seeds_on($seeds, $checksum, $pre_boxes, $index) as $seed_ref) {
                ps_query('DELETE FROM product_bag_tag WHERE ref = ?', ['i', $seed_ref]);
                ps_query(
                    "UPDATE product_bag_match SET state = 'superseded', decided_at = NOW()
                      WHERE seed_ref = ? AND state = 'open'",
                    ['i', $seed_ref]
                );
            }
            ps_query(
                'UPDATE product_bag_tag SET region_index = region_index - 1
                  WHERE resource = ? AND file_checksum = ? AND region_index > ?',
                ['i', $ref, 's', $checksum, 'i', $index]
            );
        }
        pr_bag_forget_cutouts($ref);
        return ['ok' => true, 'error' => ''];
    } finally {
        pr_cutout_edit_unlock($ref);
    }
}

/**
 * Apply one saved edit to its cutout on its own, under the per-photo lock (R1). Writes only that
 * index: box, mask and studio marker, its undecided suggestions and identify cache; the other
 * cutouts are untouched. Index -1 appends.
 *
 * @param array<int,float|int> $new_bbox
 * @return array{ok:bool,error:string,index?:int}
 */
function pr_cutout_edit_apply_one(int $ref, string $checksum, int $index, array $new_bbox, string $png): array
{
    $new = pr_cutout_edit_box($new_bbox);
    if ($new === null || $png === '') {
        return ['ok' => false, 'error' => 'invalid'];
    }
    if (!pr_cutout_edit_lock($ref)) {
        return ['ok' => false, 'error' => 'busy'];
    }
    try {
        return pr_cutout_edit_apply_locked($ref, $checksum, $index, $new, $png);
    } finally {
        pr_cutout_edit_unlock($ref);
    }
}

/**
 * apply_one's body; the caller holds the per-photo lock.
 *
 * @param array{0:float,1:float,2:float,3:float} $new
 * @return array{ok:bool,error:string,index?:int}
 */
function pr_cutout_edit_apply_locked(int $ref, string $checksum, int $index, array $new, string $png): array
{
    $live = pr_cutout_edit_live($ref, $checksum);
    if ($live['error'] !== '') {
        return ['ok' => false, 'error' => $live['error']];
    }
    $boxes = $live['boxes'];
    $pre_boxes = $boxes;
    if ($index < 0) {
        $index = count($boxes);
        $old = null;
    } elseif (isset($boxes[$index])) {
        $old = pr_cutout_edit_box($boxes[$index]);
    } else {
        return ['ok' => false, 'error' => 'changed'];
    }
    $mask = pr_mask_file($ref, $checksum, $index);
    if (!pr_write_mask_bytes($mask, $png)) {
        $msg = "product_recognition: human mask write failed for resource $ref region $index";
        PHP_SAPI === 'cli' && function_exists('logScript') ? logScript($msg) : error_log($msg);
        return ['ok' => false, 'error' => 'write'];
    }
    # "-" keeps --regions-recut-studio from re-trimming (and so overwriting) a human mask.
    pr_mark_studio_trim($mask, '-');
    $boxes[$index] = $new;
    ps_query(
        'INSERT INTO product_region (resource, bbox, checksum) VALUES (?,?,?) AS new
         ON DUPLICATE KEY UPDATE bbox = new.bbox, checksum = new.checksum',
        ['i', $ref, 's', json_encode(array_values($boxes)), 's', pr_region_stamp($checksum)]
    );
    # Same rule as pr_commit_regions for this one index: undecided suggestions go, decided ones are
    # history and keep their key only while the index still names the same bag.
    ps_query(
        "DELETE FROM product_suggestion
          WHERE resource = ? AND region_index = ? AND state NOT IN ('accepted','rejected')",
        ['i', $ref, 'i', $index]
    );
    if ($old === null || pr_cutout_edit_iou($old, $new) < PR_CUTOUT_EDIT_BIND_IOU) {
        ps_query(
            'UPDATE product_suggestion SET region_index = NULL WHERE resource = ? AND region_index = ?',
            ['i', $ref, 'i', $index]
        );
    }
    pr_unlink(pr_identify_cache_file($ref, $checksum, $index));
    pr_bag_forget_cutouts($ref);
    if ($old !== null) {
        pr_cutout_edit_rekey_seeds($ref, $checksum, $pre_boxes, $index, $new);
    }
    return ['ok' => true, 'error' => '', 'index' => $index];
}

/**
 * Refs of the seeds that sit on cutout $index as the photo was BEFORE the edit: each seed binds against all
 * the pre-edit boxes (best overlap wins, as everywhere else) and must land on $index, so a seed of a
 * neighbouring cutout that overlaps the edited one is left alone.
 *
 * @param list<array{ref:int|string,bbox:string,region_index?:int|string}> $seeds product_bag_tag rows
 * @param array<int,array<int,float|int>> $pre_boxes the stored boxes before the edit
 * @return list<int>
 */
function pr_cutout_edit_seeds_on(array $seeds, string $checksum, array $pre_boxes, int $index): array
{
    $now = ['file_checksum' => $checksum, 'bboxes' => $pre_boxes];
    $out = [];
    foreach ($seeds as $seed) {
        $bound = pr_bag_bind_row([
            'region_index' => (int)($seed['region_index'] ?? 0),
            'file_checksum' => $checksum,
            'bbox' => (string)$seed['bbox'],
        ], $now);
        if ($bound === $index) {
            $out[] = (int)$seed['ref'];
        }
    }
    return $out;
}

/** R5: seeds that sat on the replaced box follow the new one. */
function pr_cutout_edit_rekey_seeds(int $ref, string $checksum, array $pre_boxes, int $index, array $new): void
{
    if (!pr_bag_tables_exist()) {
        return;
    }
    $seeds = ps_query(
        'SELECT ref, bbox, region_index FROM product_bag_tag WHERE resource = ? AND file_checksum = ?',
        ['i', $ref, 's', $checksum]
    );
    foreach (pr_cutout_edit_seeds_on($seeds, $checksum, $pre_boxes, $index) as $seed_ref) {
        ps_query('UPDATE product_bag_tag SET bbox = ? WHERE ref = ?', ['s', json_encode($new), 'i', $seed_ref]);
    }
}

/**
 * --regions for one photo. A photo with human edits keeps its stored regions and masks and is
 * recomputed in place (pr_ensure_regions forced), so a /segment outage loses nothing; any other
 * photo is wiped and recut as before.
 *
 * @return list<array{0:float,1:float,2:float,3:float}>
 */
function pr_regions_recompute(int $ref, ?string &$error): array
{
    # Do not wipe the stored regions of a photo whose preview cannot be read: keep them for the next run.
    $path = pr_preview_path($ref);
    if ($path !== null) {
        $error = pr_probe_file($path);
        if ($error !== null) {
            return [];
        }
    }
    # The edits check and the wipe happen under the per-photo lock, so an edit saved meanwhile cannot be wiped
    # (a save needs a current region row, which the wipe removes, and a commit overlays any edit it finds).
    if (!pr_cutout_edit_lock($ref)) {
        $error = 'region lock busy, nothing written';
        return [];
    }
    $has_edits = true;
    try {
        $resource = get_resource_data($ref);
        $has_edits = $resource !== false && pr_cutout_edits_load($ref, (string)$resource['file_checksum']) !== [];
        if (!$has_edits) {
            ps_query('DELETE FROM product_region WHERE resource = ?', ['i', $ref]);
            pr_purge_masks($ref);
        }
    } finally {
        pr_cutout_edit_unlock($ref);
    }
    return pr_ensure_regions($ref, $error, $has_edits);
}

/** A short sentence for the person; the language file wins, the English default keeps selfchecks standalone. */
function pr_recut_text(string $key, string $default): string
{
    $text = $GLOBALS['lang'][$key] ?? null;
    return is_string($text) && $text !== '' ? $text : $default;
}

/**
 * Ask the service to cut one object out of the photo's preview from a person's prompt (v1: box and/or
 * include/exclude points as fractions of the preview). One request, 60 s, 2 s to connect.
 *
 * @param array<string,mixed> $prompt a validated v1 prompt
 * @return array{bbox:array{0:float,1:float,2:float,3:float},png:string,model:string}|null null with $error set
 */
function pr_recut_request(int $ref, array $prompt, ?string &$error): ?array
{
    $error = null;
    $path = pr_preview_path($ref);
    if ($path === null) {
        $error = pr_recut_text('product_recognition_recut_no_preview', 'no preview');
        return null;
    }
    $http_status = 0;
    $res = pr_service_post('/recut', ['prompt' => (string)json_encode($prompt)], $path, 60, 2, $http_status);
    if ($res === null) {
        $error = $http_status === 422
            ? pr_recut_text('product_recognition_recut_nothing', 'that prompt found nothing, try a bigger box')
            : pr_recut_text('product_recognition_recut_busy', 'service busy, try again');
        return null;
    }
    $bbox = pr_cutout_edit_box($res['bbox'] ?? null);
    $png = base64_decode((string)($res['png_base64'] ?? ''), true);
    if ($bbox === null || $png === false || $png === '') {
        $error = pr_recut_text('product_recognition_recut_nothing', 'that prompt found nothing, try a bigger box');
        return null;
    }
    return ['bbox' => $bbox, 'png' => $png, 'model' => (string)($res['model'] ?? '')];
}

/**
 * Server-side check of a v1 prompt, the same rules as segment_products.parse_prompt.
 *
 * @param mixed $raw JSON string or decoded value
 * @return array{v:int,box:?array<int,float>,points:list<array{x:float,y:float,label:int}>}|null null when invalid
 */
function pr_recut_parse_prompt($raw): ?array
{
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw) || ($raw['v'] ?? null) !== 1) {
        return null;
    }
    $frac = static fn($n): ?float => (is_int($n) || is_float($n)) && is_finite((float)$n) && $n >= 0 && $n <= 1 ? (float)$n : null;
    $box = $raw['box'] ?? null;
    if ($box !== null) {
        if (!is_array($box) || !array_is_list($box) || count($box) !== 4) {
            return null;
        }
        $b = [];
        foreach ($box as $c) {
            $f = $frac($c);
            if ($f === null) {
                return null;
            }
            $b[] = $f;
        }
        if ($b[2] - $b[0] < 0.01 || $b[3] - $b[1] < 0.01) {
            return null;
        }
        $box = $b;
    }
    $pts = $raw['points'] ?? [];
    if ($pts === null) {
        $pts = [];
    }
    if (!is_array($pts) || !array_is_list($pts) || count($pts) > 32) {
        return null;
    }
    $points = [];
    $include = false;
    foreach ($pts as $p) {
        if (!is_array($p) || !isset($p['label']) || !is_int($p['label']) || ($p['label'] !== 0 && $p['label'] !== 1)) {
            return null;
        }
        $x = $frac($p['x'] ?? null);
        $y = $frac($p['y'] ?? null);
        if ($x === null || $y === null) {
            return null;
        }
        $include = $include || $p['label'] === 1;
        $points[] = ['x' => $x, 'y' => $y, 'label' => $p['label']];
    }
    if ($box === null && !$include) {
        return null;
    }
    return ['v' => 1, 'box' => $box, 'points' => $points];
}

/**
 * Automatic product detection right after a new or recut cutout is saved.
 * Skips when a human already tagged this cutout/photo (existing seed on this cutout, accepted
 * suggestion on this index, or any Product Name leaf already tagged on a single-cutout photo).
 * Fails soft if the recognition service does not answer so the saved cutout is unaffected.
 *
 * @return ?array{model_node:int,model_name:string,confidence:?float}
 */
function pr_cutout_auto_detect(int $ref, string $checksum, int $index): ?array
{
    if ($ref <= 0 || $checksum === '' || $index < 0 || !pr_is_configured()) {
        return null;
    }
    $live = pr_cutout_edit_live($ref, $checksum);
    if ($live['error'] !== '' || !isset($live['boxes'][$index])) {
        return null;
    }
    $boxes = $live['boxes'];
    # Photo already has a Product Name leaf for every cutout -> treat as accurate, do not re-detect.
    if (count(pr_resource_model_leaves($ref)) >= count($boxes)) {
        return null;
    }
    # Existing human seed on this cutout -> do not re-detect.
    if (pr_bag_tables_exist()) {
        $seeds = ps_query(
            'SELECT ref, bbox, region_index FROM product_bag_tag WHERE resource = ? AND file_checksum = ?',
            ['i', $ref, 's', $checksum]
        );
        if (pr_cutout_edit_seeds_on($seeds, $checksum, $boxes, $index) !== []) {
            return null;
        }
    }
    # Existing accepted suggestion on this cutout -> do not re-detect.
    $accepted = ps_value(
        "SELECT COUNT(*) AS value FROM product_suggestion WHERE resource = ? AND region_index = ? AND state = 'accepted'",
        ['i', $ref, 'i', $index],
        0
    );
    if ((int)$accepted > 0) {
        return null;
    }
    $mask = pr_mask_file($ref, $checksum, $index);
    if (!is_file($mask)) {
        return null;
    }
    try {
        $leaves = pr_leaf_models();
        $ident = pr_region_identity($ref, $checksum, $index, $mask, $leaves, [], true);
        $node = (int)($ident['model_node'] ?? 0);
        if ($node <= 0 || empty($ident['name_resolved']) || !isset($leaves[$node])) {
            return null;
        }
        $conf = isset($ident['confidence']) && $ident['confidence'] !== null ? (float)$ident['confidence'] : null;
        $top_ref = isset($ident['top_reference']) && (int)$ident['top_reference'] > 0 ? (int)$ident['top_reference'] : null;
        ps_query(
            "DELETE FROM product_suggestion WHERE resource = ? AND region_index = ? AND state = 'open'",
            ['i', $ref, 'i', $index]
        );
        ps_query(
            "INSERT INTO product_suggestion (resource, model_node, confidence, top_similarity, top_reference, rank_order, state, region_index)
             VALUES (?, ?, ?, NULL, ?, 1, 'open', ?)",
            ['i', $ref, 'i', $node, 'd', $conf, 'i', $top_ref, 'i', $index]
        );
        return [
            'model_node' => $node,
            'model_name' => (string)$leaves[$node],
            'confidence' => $conf,
        ];
    } catch (Throwable $e) {
        return null;
    }
}
