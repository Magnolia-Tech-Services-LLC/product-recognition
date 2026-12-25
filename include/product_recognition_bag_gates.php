<?php
/**
 * Tag one bag, find the same bag (#34): the decisions, as pure functions.
 *
 * No database, no ResourceSpace call, no service call in this file, so the self-check can
 * load it on its own (scripts/product_recognition_selfcheck_bag_match.php) and the nightly
 * writer cannot drift from what the tests assert. The service returns raw scores
 * (POST /match_bags); every cutoff and every "may this be written" check is here.
 *
 * Vocabulary:
 *  - seed      a product_bag_tag row: a person's explicit answer for one cutout (user > 0), or a
 *              metadata seed (user PR_BAG_METADATA_SEED_USER, from --seed-bag-tags-from-metadata).
 *              Only seeds are positive matches. Tags a bag match wrote are never seeds.
 *  - competitor a cutout of a photo that has exactly one product, one colorway and one
 *              cutout. It can only lower a margin, never be the match.
 *  - gate      'colorway' (key = colorway, within the query photo's products) or 'pair'
 *              (key = product|colorway, same shoot only).
 *  - photo     ['products' => list<int> leaf ids, 'colorways' => list<int>, 'cutouts' => int]
 */

/**
 * product_bag_tag.user of a seed made from a photo's own Name and Colorway tags, not by a person
 * (--seed-bag-tags-from-metadata). A person's seed has user > 0 and an import with no user stores 0,
 * so -1 tells the set apart and --unseed-metadata-bag-tags removes exactly it. Nothing reads
 * product_bag_tag.user except the read-back in pr_bag_store_tag, which compares it as an integer
 * (a NULL would never match it). pr_bag_store_tag also stamps it as decided_by on the open matches it
 * supersedes, so those carry -1; the unattended-match tests read decided_by = 0 only and are unaffected.
 */
const PR_BAG_METADATA_SEED_USER = -1;

/** Tries the feature pass gives one cutout (same file checksum and box) before it leaves it alone. */
const PR_BAG_MAX_ATTEMPTS = 3;

/** A seed whose photo was re-cut keeps its bag when a current cutout overlaps it this much. */
const PR_BAG_REBIND_IOU = 0.9;

/**
 * Settings with their spec defaults. A person's Accept writes tags; the nightly pass writes only when
 * auto_apply is on (default off) and the safety report passes (pr_bag_auto_permit).
 *
 * @param array<string,mixed>|null $source defaults to the plugin globals
 * @return array{colorway_sim:float,colorway_margin:float,product_sim:float,product_margin:float,review_floor:float,copy_segments:list<string>,batch:int,report_min_hidden:int,auto_apply:bool}
 */
function pr_bag_config(?array $source = null): array
{
    $g = $source ?? $GLOBALS;
    $segments = $g['product_recognition_bag_copy_segments'] ?? '';
    if (is_string($segments)) {
        $segments = preg_split('/[,;\r\n]+/', $segments) ?: [];
    }
    $copy = [];
    foreach ((array)$segments as $name) {
        $folded = pr_bag_fold((string)$name);
        if ($folded !== '') {
            $copy[$folded] = $folded;
        }
    }
    return [
        'colorway_sim' => (float)($g['product_recognition_bag_colorway_min_similarity'] ?? 0.85),
        'colorway_margin' => (float)($g['product_recognition_bag_colorway_min_margin'] ?? 0.10),
        'product_sim' => (float)($g['product_recognition_bag_product_min_similarity'] ?? 0.90),
        'product_margin' => (float)($g['product_recognition_bag_product_min_margin'] ?? 0.10),
        'review_floor' => (float)($g['product_recognition_bag_review_floor'] ?? 0.75),
        'copy_segments' => array_values($copy),
        'batch' => max(1, (int)($g['product_recognition_bag_batch'] ?? 2000)),
        'report_min_hidden' => max(1, (int)($g['product_recognition_bag_report_min_hidden'] ?? 50)),
        # Off unless set to exactly true (#37). The classify pass's own product_recognition_auto_apply never turns it on.
        'auto_apply' => ($g['product_recognition_bag_auto_apply'] ?? false) === true,
    ];
}

/**
 * CREATE TABLE IF NOT EXISTS for the three bag tables, matching dbstruct/ column for column and
 * index for index (dbstruct lists NOT NULL but ResourceSpace's structure check ignores it, so the
 * check would create them nullable). Run only by the CLI writing modes (pr_bag_ensure_tables),
 * as pr_sheet_ensure_tables does for the sheet tables.
 *
 * @return array<string,string> table => statement
 */
function pr_bag_table_definitions(): array
{
    $tail = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
    return [
        'product_bag_tag' => "CREATE TABLE IF NOT EXISTS product_bag_tag (
            ref int NOT NULL AUTO_INCREMENT,
            resource int NOT NULL,
            region_index int NOT NULL DEFAULT '0',
            file_checksum varchar(64) NOT NULL DEFAULT '',
            bbox varchar(255) NOT NULL DEFAULT '',
            name_node int NOT NULL DEFAULT '0',
            colorway_node int NOT NULL DEFAULT '0',
            user int DEFAULT NULL,
            created datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (ref),
            KEY bag_tag_resource (resource, file_checksum)
        $tail",
        'product_cutout_feature' => "CREATE TABLE IF NOT EXISTS product_cutout_feature (
            ref int NOT NULL AUTO_INCREMENT,
            resource int NOT NULL,
            region_index int NOT NULL DEFAULT '0',
            file_checksum varchar(64) NOT NULL DEFAULT '',
            bbox varchar(255) NOT NULL DEFAULT '',
            mask_mtime int NOT NULL DEFAULT '0',
            attempts int NOT NULL DEFAULT '0',
            dinov2 blob,
            hist blob,
            status varchar(10) NOT NULL DEFAULT 'ok',
            created datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (ref),
            UNIQUE KEY cutout_feature_key (resource, region_index)
        $tail",
        'product_bag_match' => "CREATE TABLE IF NOT EXISTS product_bag_match (
            ref int NOT NULL AUTO_INCREMENT,
            resource int NOT NULL,
            region_index int NOT NULL DEFAULT '0',
            file_checksum varchar(64) NOT NULL DEFAULT '',
            bbox varchar(255) NOT NULL DEFAULT '',
            seed_ref int NOT NULL DEFAULT '0',
            name_node int DEFAULT NULL,
            colorway_node int NOT NULL DEFAULT '0',
            similarity double NOT NULL DEFAULT '0',
            margin double DEFAULT NULL,
            same_shoot tinyint(1) NOT NULL DEFAULT '0',
            state varchar(10) NOT NULL DEFAULT 'open',
            name_written varchar(255) NOT NULL DEFAULT '',
            colorway_written varchar(255) NOT NULL DEFAULT '',
            auto_run varchar(32) NOT NULL DEFAULT '',
            kept_written varchar(255) NOT NULL DEFAULT '',
            decided_by int DEFAULT NULL,
            decided_at datetime DEFAULT NULL,
            created datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (ref),
            KEY bag_match_cutout (resource, region_index),
            KEY bag_match_state (state),
            KEY bag_match_seed (seed_ref)
        $tail",
    ];
}

/**
 * Columns added after a table first shipped, with their definitions exactly as in
 * pr_bag_table_definitions(). pr_bag_ensure_columns adds them to a table created before them.
 *  - auto_run:     the nightly run that wrote the match unattended ('' for a person's Accept); undo by run.
 *  - kept_written: on an undone match, the nodes it wrote that the undo had to leave (something live still
 *                  relied on them); a later undo on the photo checks them again (#37).
 *
 * @return array<string,array<string,string>> table => column => definition
 */
function pr_bag_added_columns(): array
{
    return ['product_bag_match' => [
        'auto_run' => "varchar(32) NOT NULL DEFAULT ''",
        'kept_written' => "varchar(255) NOT NULL DEFAULT ''",
    ]];
}

/** Case, punctuation and spacing folded away, as pr_fold_label does for node names. */
function pr_bag_fold(string $name): string
{
    $name = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
    $name = strtolower(trim($name));
    $name = preg_replace("/['\x{2019}`]/u", '', $name) ?? $name;
    $name = preg_replace('/[^a-z0-9]+/', ' ', $name) ?? $name;
    return trim($name);
}

/**
 * Intersection over union of two [x1,y1,x2,y2] fractions. 0 for a malformed or empty box.
 *
 * @param array<int,float|int> $a
 * @param array<int,float|int> $b
 */
function pr_bag_bbox_iou(array $a, array $b): float
{
    if (count($a) !== 4 || count($b) !== 4) {
        return 0.0;
    }
    $a = array_map('floatval', array_values($a));
    $b = array_map('floatval', array_values($b));
    $area = static fn(array $r): float => max(0.0, $r[2] - $r[0]) * max(0.0, $r[3] - $r[1]);
    $w = min($a[2], $b[2]) - max($a[0], $b[0]);
    $h = min($a[3], $b[3]) - max($a[1], $b[1]);
    $inter = ($w > 0 && $h > 0) ? $w * $h : 0.0;
    $union = $area($a) + $area($b) - $inter;
    return $union > 0 ? $inter / $union : 0.0;
}

/**
 * Where a seed lives now. A re-cut can renumber a photo's cutouts, so the seed is found again
 * by overlap, not by index. The file must be the same file (checksum) and the overlap at least
 * PR_BAG_REBIND_IOU; otherwise the seed is ignored and reported. The seed's own index wins a tie.
 *
 * @param array{region_index:int,file_checksum:string,bbox:array<int,float|int>} $seed
 * @param array<int,array<int,float|int>> $cutouts current region index => bbox
 * @return int|null current region index
 */
function pr_bag_rebind(array $seed, string $current_checksum, array $cutouts): ?int
{
    if ((string)$seed['file_checksum'] === '' || (string)$seed['file_checksum'] !== $current_checksum) {
        return null;
    }
    $best = null;
    $best_iou = 0.0;
    foreach ($cutouts as $index => $bbox) {
        $iou = pr_bag_bbox_iou((array)$seed['bbox'], (array)$bbox);
        if ($iou < PR_BAG_REBIND_IOU) {
            continue;
        }
        $better = $iou > $best_iou + 1e-12
            || (abs($iou - $best_iou) <= 1e-12 && (int)$index === (int)$seed['region_index']);
        if ($best === null || $better) {
            $best = (int)$index;
            $best_iou = $iou;
        }
    }
    return $best;
}

/**
 * A stored cutout box (tag or match row) as a plain [x1, y1, x2, y2] list of corners, fractions of the
 * image (the same as pr_bag_bbox_iou reads). Accepts a JSON list, a JSON list holding one list, or
 * "x1,y1,x2,y2". Anything else is [].
 *
 * @return list<float>
 */
function pr_bag_stored_bbox(string $stored): array
{
    $stored = trim($stored);
    if ($stored === '') {
        return [];
    }
    $parts = $stored[0] === '[' ? json_decode($stored, true) : explode(',', $stored);
    if (!is_array($parts)) {
        return [];
    }
    if (isset($parts[0]) && is_array($parts[0])) {
        $parts = $parts[0];
    }
    return count($parts) === 4 ? array_map('floatval', array_values($parts)) : [];
}

/**
 * Where a stored row's cutout is now. A cutout is its file checksum plus its box (IoU >= 0.9),
 * never its index: re-cuts renumber. A row for another file binds to nothing.
 *
 * @param array<string,mixed> $row resource, region_index, file_checksum, bbox
 * @param array{file_checksum:string,bboxes:array<int,array<int,float>>}|null $now
 */
function pr_bag_bind_row(array $row, ?array $now): ?int
{
    if ($now === null) {
        return null;
    }
    return pr_bag_rebind([
        'region_index' => (int)($row['region_index'] ?? 0),
        'file_checksum' => (string)($row['file_checksum'] ?? ''),
        'bbox' => pr_bag_stored_bbox((string)($row['bbox'] ?? '')),
    ], (string)$now['file_checksum'], (array)$now['bboxes']);
}

/**
 * Bind many stored rows. Each result is the row plus 'bound' (current index or null).
 * When two rows bind to one cutout, the higher ref is 'newest' and the other is not.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<int,array{file_checksum:string,bboxes:array<int,array<int,float>>}> $current by resource
 * @return list<array<string,mixed>>
 */
function pr_bag_bind_rows(array $rows, array $current): array
{
    $out = [];
    $top = [];
    foreach ($rows as $row) {
        $bound = pr_bag_bind_row($row, $current[(int)$row['resource']] ?? null);
        $row['bound'] = $bound;
        if ($bound !== null) {
            $key = (int)$row['resource'] . ':' . $bound;
            $top[$key] = max($top[$key] ?? 0, (int)($row['ref'] ?? 0));
        }
        $out[] = $row;
    }
    foreach ($out as &$row) {
        $row['newest'] = $row['bound'] !== null
            && (int)($row['ref'] ?? 0) === $top[(int)$row['resource'] . ':' . $row['bound']];
    }
    unset($row);
    return $out;
}

/**
 * Sort stored feature rows by what can be said about them now. 'current' rows describe the cutout now at
 * their index: the file is the current file, the stored box overlaps the current box (the service reads a
 * cutout's features by index, so a row at another index is no use to it), and the mask file is the one it
 * was computed from (mask_mtime). 'stale' rows are provably not the cutout: another file or box, or a mask
 * that was read and has another mtime. 'unverified' rows have a mask that could not be seen or read (gone
 * mount, I/O error): absence proves nothing, so they are neither used nor deleted.
 *
 * @param list<array<string,mixed>> $rows ref or feature_ref, resource, region_index, file_checksum, bbox, mask_mtime, ...
 * @param array<int,array{file_checksum:string,bboxes:array<int,array<int,float>>}> $current by resource
 * @param callable(array):?int|null $mtime the row's mask file mtime now, null when it cannot be seen or read; null skips the check
 * @return array{current:array<string,array<string,mixed>>,stale:list<int>,unverified:list<int>} current is "resource:index" => row
 */
function pr_bag_split_features(array $rows, array $current, ?callable $mtime = null): array
{
    $out = ['current' => [], 'stale' => [], 'unverified' => []];
    foreach ($rows as $row) {
        $ref = (int)($row['ref'] ?? $row['feature_ref'] ?? 0);
        if (pr_bag_bind_row($row, $current[(int)$row['resource']] ?? null) !== (int)$row['region_index']) {
            $out['stale'][] = $ref;
        } elseif ($mtime === null) {
            $out['current'][(int)$row['resource'] . ':' . (int)$row['region_index']] = $row;
        } elseif (($now = $mtime($row)) === null) {
            $out['unverified'][] = $ref;
        } elseif ((int)$row['mask_mtime'] === $now) {
            $out['current'][(int)$row['resource'] . ':' . (int)$row['region_index']] = $row;
        } else {
            $out['stale'][] = $ref;
        }
    }
    return $out;
}

/**
 * The 'current' part of pr_bag_split_features(): what seeds, competitors and queries may use.
 *
 * @return array<string,array<string,mixed>> "resource:index" => row
 */
function pr_bag_current_features(array $rows, array $current, ?callable $mtime = null): array
{
    return pr_bag_split_features($rows, $current, $mtime)['current'];
}

/**
 * What the feature pass does with a cutout, from its current stored row (null = none). A row with
 * status 'attempt' is a try that did not finish; after PR_BAG_MAX_ATTEMPTS the cutout is left alone
 * until its file checksum, box or mask changes (the row then stops being current and is replaced).
 *
 * @param array<string,mixed>|null $row
 * @return 'done'|'retry'|'given_up'
 */
function pr_bag_feature_state(?array $row): string
{
    if ($row === null) {
        return 'retry';
    }
    if ((string)$row['status'] !== 'attempt') {
        return 'done';
    }
    return (int)$row['attempts'] >= PR_BAG_MAX_ATTEMPTS ? 'given_up' : 'retry';
}

/**
 * Whether a seed (a product_bag_tag row) is one the matcher can stand behind, and which cutout it is on now.
 * The one place that decides it: loading the seeds and the check before Accept both use it.
 *
 * @param array<string,mixed> $tag the seed row
 * @param array{file_checksum:string,bboxes:array}|null $now the photo's cutouts now, null when the resource is gone
 * @param array<string,mixed>|null $feature the current feature row of the cutout the seed binds to
 * @param array<int,string> $products product leaves
 * @param array<int,string> $colorways colorway leaves
 * @param list<array<string,mixed>> $auto_written the photo's applied matches that the nightly pass wrote
 *        unattended (resource, region_index, file_checksum, bbox, name_node, colorway_node)
 * @param list<int> $bad_regions indexes of the photo's cutouts a person marked bad (pr_cutout_bad_map()[resource])
 * @return array{reason:string,region:?int} reason is '' when usable, else node_gone, resource_gone, file_changed,
 *         no_cutout_overlaps, bad_cutout, auto_written, features_pending, features_failed or cutout_unusable
 */
function pr_bag_seed_reason(array $tag, ?array $now, ?array $feature, array $products, array $colorways,
                            array $auto_written = [], array $bad_regions = []): array
{
    $out = static fn(string $reason, ?int $region = null): array => ['reason' => $reason, 'region' => $region];
    if (!isset($products[(int)$tag['name_node']]) || !isset($colorways[(int)$tag['colorway_node']])) {
        return $out('node_gone');        # deleted, or no longer a leaf: it would crowd out the answers that are live
    }
    if ($now === null) {
        return $out('resource_gone');
    }
    if ((string)$tag['file_checksum'] !== $now['file_checksum']) {
        return $out('file_changed');
    }
    $region = pr_bag_bind_row($tag, $now);
    if ($region === null) {
        return $out('no_cutout_overlaps');
    }
    if (pr_bag_cutout_is_bad($bad_regions, $region)) {
        return $out('bad_cutout', $region);      # a person marked this cutout bad (#67): it seeds nothing
    }
    if (pr_bag_seed_from_auto($tag, $region, $now, $auto_written)) {
        return $out('auto_written', $region);
    }
    $state = pr_bag_feature_state($feature);
    if ($state === 'retry') {
        return $out('features_pending', $region);
    }
    if ($state === 'given_up') {
        return $out('features_failed', $region);
    }
    return (string)$feature['status'] !== 'ok' ? $out('cutout_unusable', $region) : $out('', $region);
}

/**
 * Whether a seed only repeats what the nightly pass wrote unattended on the same cutout (#37): an
 * auto-applied match bound to the seed's cutout (file checksum + box) with the same Colorway, and the same
 * Product when the match had one. Such a seed is ignored, so an automatic tag never becomes a seed and an
 * error cannot spread. Scoped to the cutout: a person's seed on another bag of the photo still counts.
 *
 * @param array<string,mixed> $tag
 * @param array{file_checksum:string,bboxes:array} $now
 * @param list<array<string,mixed>> $auto_written
 */
function pr_bag_seed_from_auto(array $tag, int $region, array $now, array $auto_written): bool
{
    foreach ($auto_written as $m) {
        if ((int)$m['colorway_node'] !== (int)$tag['colorway_node']
            || ($m['name_node'] !== null && (int)$m['name_node'] !== (int)$tag['name_node'])) {
            continue;
        }
        if ((string)$m['file_checksum'] === $now['file_checksum'] && pr_bag_bind_row($m, $now) === $region) {
            return true;
        }
    }
    return false;
}

/**
 * Whether a cutout index is on a photo's bad list.
 *
 * @param list<int> $bad_regions
 */
function pr_bag_cutout_is_bad(array $bad_regions, int $region): bool
{
    return in_array($region, $bad_regions, true);
}

/**
 * Drop the cutouts a person marked bad from a list of rows that carry 'resource' and 'region_index'
 * (feature rows, competitors, queries). Order is kept, keys are reset.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<int,list<int>> $bad_map resource => bad cutout indexes (pr_cutout_bad_map())
 * @return list<array<string,mixed>>
 */
function pr_bag_without_bad(array $rows, array $bad_map): array
{
    if ($bad_map === []) {
        return array_values($rows);
    }
    return array_values(array_filter($rows, static fn(array $r): bool =>
        !pr_bag_cutout_is_bad($bad_map[(int)$r['resource']] ?? [], (int)$r['region_index'])));
}

/**
 * Refs of the stored feature rows that belong to a bad cutout of this photo: the feature pass deletes them.
 *
 * @param list<array<string,mixed>> $stored product_cutout_feature rows of one resource (ref, region_index)
 * @param list<int> $bad_regions
 * @return list<int>
 */
function pr_bag_bad_feature_refs(array $stored, array $bad_regions): array
{
    $refs = [];
    foreach ($stored as $f) {
        if (pr_bag_cutout_is_bad($bad_regions, (int)$f['region_index'])) {
            $refs[] = (int)$f['ref'];
        }
    }
    return $refs;
}

/** Whether Accept may still stand on a seed with this reason: usable, or only waiting for its features. */
function pr_bag_seed_reason_acceptable(string $reason): bool
{
    return $reason === '' || $reason === 'features_pending';
}

/**
 * The one check before any match is opened or written, on facts read just now (never on what the
 * nightly run read at its start). The caller gathers the facts; this decides.
 *
 *  - 'gone':    the match no longer describes anything true: its cutout is not on the photo or is marked bad, its seed
 *               is gone or was re-answered, the cutout has an answer of its own, the colorway was
 *               rejected for it, another match for the cutout was already accepted, or the seed is no
 *               longer one the matcher would use (pr_bag_seed_reason). Close it.
 *  - 'failed':  the Product is no longer a leaf, or the cutout's mask cannot be read right now (it stays open).
 *  - 'blocked': it cannot be written now (colorway gone, or what the photo has): leave it for review.
 *  - 'ok':      'plan' says what may be added.
 *
 * @param array{name_node:?int,colorway_node:int} $match
 * @param array{name_node:int,colorway_node:int}|null $seed the seed row now
 * @param array{products:list<int>,colorways:list<int>,cutouts:int}|null $photo
 * @return array{status:string,reason:string,plan:?array{add_name:bool,add_colorway:bool,blocked:string}}
 */
function pr_bag_pre_write_verdict(?int $bound, array $match, ?array $seed, bool $own_seed, bool $rejected,
                                  bool $answered, bool $seed_usable, ?array $photo, bool $name_ok, bool $colorway_ok,
                                  bool $cutout_verified = true, bool $seed_mask_ok = true, bool $cutout_bad = false): array
{
    $out = static fn(string $status, string $reason, ?array $plan = null): array => ['status' => $status, 'reason' => $reason, 'plan' => $plan];
    if ($bound === null) {
        return $out('gone', 'cutout');
    }
    if ($cutout_bad) {
        return $out('gone', 'bad_cutout');      # a person marked the cutout bad (#67): nothing is written onto it
    }
    if ($seed === null) {
        return $out('gone', 'seed_gone');
    }
    if ((int)$seed['colorway_node'] !== (int)$match['colorway_node']
        || ($match['name_node'] !== null && (int)$seed['name_node'] !== (int)$match['name_node'])) {
        return $out('gone', 'seed_changed');
    }
    if (!$seed_usable) {
        return $out('gone', 'seed_unusable');
    }
    if ($own_seed) {
        return $out('gone', 'own_seed');
    }
    if ($rejected) {
        return $out('gone', 'rejected');
    }
    if ($answered) {
        return $out('gone', 'answered');
    }
    if (!$seed_mask_ok) {
        return $out('failed', 'seed_mask_unverified');      # the seed image the reviewer sees cannot be confirmed: stays open
    }
    if (!$cutout_verified) {
        return $out('failed', 'cutout_unverified');      # its mask cannot be read right now: not proof of a change, so it stays open
    }
    if ($photo === null || !$name_ok) {
        return $out('failed', 'photo_or_product');
    }
    if (!$colorway_ok) {
        return $out('blocked', 'colorway_gone');
    }
    $plan = pr_bag_write_plan($photo, $match['name_node'], (int)$match['colorway_node'], (int)$seed['name_node']);
    return $plan['blocked'] !== '' ? $out('blocked', $plan['blocked'], $plan) : $out('ok', '', $plan);
}

/**
 * The shoot a photo belongs to: its Folder Path node set, minus the configured copy segments,
 * as one comparable string. Two photos are the same shoot when the strings are equal and not
 * empty. A photo with no Folder Path has no shoot.
 *
 * @param list<array{ref:int,name:string}> $folder_nodes
 * @param list<string> $copy_segments names to ignore (any case or punctuation)
 */
function pr_bag_shoot_key(array $folder_nodes, array $copy_segments = []): string
{
    $skip = [];
    foreach ($copy_segments as $name) {
        $folded = pr_bag_fold((string)$name);
        if ($folded !== '') {
            $skip[$folded] = true;
        }
    }
    $ids = [];
    foreach ($folder_nodes as $node) {
        if ((int)$node['ref'] <= 0 || isset($skip[pr_bag_fold((string)($node['name'] ?? ''))])) {
            continue;
        }
        $ids[(int)$node['ref']] = true;
    }
    $ids = array_keys($ids);
    sort($ids);
    return implode(',', $ids);
}

/**
 * A photo that can stand in as a rival (issue #34): exactly one cutout and one colorway. The
 * product is not required: with none known (or more than one, which says nothing about this
 * cutout) it is 0, and the rival counts as that colorway only.
 *
 * @param array{products:list<int>,colorways:list<int>,cutouts:int} $photo
 * @return array{product:int,colorway:int}|null
 */
function pr_bag_competitor_key(array $photo): ?array
{
    if ((int)$photo['cutouts'] !== 1 || count($photo['colorways']) !== 1) {
        return null;
    }
    return ['product' => count($photo['products']) === 1 ? (int)$photo['products'][0] : 0,
            'colorway' => (int)$photo['colorways'][0]];
}

/**
 * The best seed key of one pool and its margin over the best DIFFERENT key. A rival counts by
 * its best score over seeds AND competitors ('all'); only a key with a seed can win ('seed').
 * A key whose colorway a person rejected for this cutout cannot win, but it still counts as a
 * rival: the next best key is offered, with the rejected one lowering its margin.
 * With no other key at all the margin is null: unknown, which never passes a gate.
 *
 * @param array<string,array{all:float,seed:?float,ref:int,n?:int}> $keys service output for one pool
 * @param list<int> $rejected_colorways
 * @return array{key:string,similarity:float,margin:?float,ref:int}|null null when no key may win
 */
function pr_bag_pool_result(array $keys, array $rejected_colorways = []): ?array
{
    $best = null;
    foreach ($keys as $key => $entry) {
        $key = (string)$key;
        $cut = strrpos($key, '|');
        if ($entry['seed'] === null || in_array((int)($cut === false ? $key : substr($key, $cut + 1)), $rejected_colorways, true)) {
            continue;
        }
        if ($best === null || $entry['seed'] > $best['similarity'] + 1e-12
            || (abs($entry['seed'] - $best['similarity']) <= 1e-12 && strcmp($key, $best['key']) < 0)) {
            $best = ['key' => $key, 'similarity' => (float)$entry['seed'], 'margin' => null, 'ref' => (int)$entry['ref']];
        }
    }
    if ($best === null) {
        return null;
    }
    # A competitor with no known product ("0|colorway") says nothing against a key of its own colorway:
    # it may be the very bag. It rivals only the other colorways.
    $best_colorway = substr($best['key'], (int)strrpos('|' . $best['key'], '|'));
    $rival = null;
    foreach ($keys as $key => $entry) {
        if ((string)$key === $best['key'] || (string)$key === '0|' . $best_colorway) {
            continue;
        }
        $rival = $rival === null ? (float)$entry['all'] : max($rival, (float)$entry['all']);
    }
    $best['margin'] = $rival === null ? null : $best['similarity'] - $rival;
    return $best;
}

/** Whether one gate's numbers pass. An unknown margin never passes. */
function pr_bag_gate_passes(string $gate, float $similarity, ?float $margin, array $cfg): bool
{
    if ($margin === null) {
        return false;
    }
    $sim = $gate === 'pair' ? $cfg['product_sim'] : $cfg['colorway_sim'];
    $min_margin = $gate === 'pair' ? $cfg['product_margin'] : $cfg['colorway_margin'];
    return $similarity >= $sim - 1e-12 && $margin >= $min_margin - 1e-12;
}

/**
 * The one row a cutout gets: a passing pair, else a passing colorway, else the more similar of
 * what clears the review floor.
 *
 * @param array{key:string,similarity:float,margin:?float,ref:int}|null $colorway pr_bag_pool_result of the colorway pool
 * @param array{key:string,similarity:float,margin:?float,ref:int}|null $pair     pr_bag_pool_result of the pair pool
 * @return array{gate:string,name_node:?int,colorway_node:int,similarity:float,margin:?float,ref:int,passes:bool}|null
 */
function pr_bag_choose(?array $colorway, ?array $pair, array $cfg): ?array
{
    $options = [];
    if ($colorway !== null) {
        $options[] = ['gate' => 'colorway', 'name_node' => null, 'colorway_node' => (int)$colorway['key']] + $colorway;
    }
    if ($pair !== null) {
        $parts = explode('|', $pair['key']);
        if (count($parts) === 2 && (int)$parts[0] > 0 && (int)$parts[1] > 0) {
            $options[] = ['gate' => 'pair', 'name_node' => (int)$parts[0], 'colorway_node' => (int)$parts[1]] + $pair;
        }
    }
    $keep = [];
    foreach ($options as $option) {
        if ($option['colorway_node'] <= 0 || $option['similarity'] < $cfg['review_floor'] - 1e-12) {
            continue;
        }
        $option['passes'] = pr_bag_gate_passes($option['gate'], $option['similarity'], $option['margin'], $cfg);
        unset($option['key']);
        $keep[] = $option;
    }
    if ($keep === []) {
        return null;
    }
    usort($keep, static function (array $a, array $b): int {
        if ($a['passes'] !== $b['passes']) {
            return $a['passes'] ? -1 : 1;
        }
        if ($a['passes'] && $a['gate'] !== $b['gate']) {
            return $a['gate'] === 'pair' ? -1 : 1;
        }
        return $b['similarity'] <=> $a['similarity'];
    });
    return $keep[0];
}

/**
 * Whether this match is the kind a later, unattended step could write without a person: it clears
 * the rest of the strict gate once the numbers pass (the row's 'passes'). No path in this change
 * writes on it and no screen mentions it; the automatic path (#37) is the caller.
 *
 * colorway: the photo already has exactly one product, one cutout, and the seed has that product.
 * pair:     same shoot, and the photo has no product or already has the seed's product.
 * Either: the seed's product is not on the never-auto-apply list.
 *
 * @param array{products:list<int>,colorways:list<int>,cutouts:int} $photo
 * @param array<int,true> $withheld product node => true
 */
function pr_bag_auto_ok(string $gate, array $photo, int $seed_product, bool $same_shoot, array $withheld = []): bool
{
    if ($seed_product <= 0 || isset($withheld[$seed_product])) {
        return false;
    }
    if ($gate === 'pair') {
        return $same_shoot && ($photo['products'] === [] || in_array($seed_product, $photo['products'], true));
    }
    return count($photo['products']) === 1 && (int)$photo['cutouts'] === 1 && (int)$photo['products'][0] === $seed_product;
}

/**
 * What a match may add to its photo. Only ever adds. Pure; the caller writes.
 *
 *  - Product unknown and not inheritable (a colorway-only match on a photo with no product):
 *    nothing is written.
 *  - A colorway-only match whose seed product is no longer on the photo: blocked. The colorway was
 *    only compared within that product.
 *  - A single-cutout photo that already has a different Name or a different Colorway: blocked,
 *    the match stays in review.
 *  - A multi-cutout photo may gain the matched bag's Name and Colorway beside what it has.
 *
 * @param array{products:list<int>,colorways:list<int>,cutouts:int} $photo
 * @param int|null $seed_product the seed's product; null skips the product check
 * @return array{add_name:bool,add_colorway:bool,blocked:string}
 */
function pr_bag_write_plan(array $photo, ?int $name_node, int $colorway_node, ?int $seed_product = null): array
{
    $plan = ['add_name' => false, 'add_colorway' => false, 'blocked' => ''];
    if ($colorway_node <= 0) {
        $plan['blocked'] = 'no_colorway';
        return $plan;
    }
    if ($name_node === null && $photo['products'] === []) {
        $plan['blocked'] = 'no_product';
        return $plan;
    }
    if ($name_node === null && $seed_product !== null && !in_array($seed_product, $photo['products'], true)) {
        $plan['blocked'] = 'product_changed';
        return $plan;
    }
    if ((int)$photo['cutouts'] <= 1) {
        if ($name_node !== null && $photo['products'] !== [] && !in_array($name_node, $photo['products'], true)) {
            $plan['blocked'] = 'other_name';
            return $plan;
        }
        if ($photo['colorways'] !== [] && !in_array($colorway_node, $photo['colorways'], true)) {
            $plan['blocked'] = 'other_colorway';
            return $plan;
        }
    }
    $plan['add_name'] = $name_node !== null && !in_array($name_node, $photo['products'], true);
    $plan['add_colorway'] = !in_array($colorway_node, $photo['colorways'], true);
    return $plan;
}

/**
 * What the nightly pass does for one cutout, given the service's scores. No I/O.
 *
 * The one row a cutout gets is pr_bag_choose(). Against the open row it already has:
 * nothing to do, close it (it no longer qualifies), update its numbers (same match), or
 * replace it (a different match). The pass only suggests; a person's Accept writes.
 *
 * @param array{photo:array{products:list<int>,colorways:list<int>,cutouts:int},shoot:string} $query
 * @param array<string,array> $colorway_keys service 'colorway' pool
 * @param array<string,array> $pair_keys     service 'pair' pool
 * @param array<int,array{product:int,shoot:string}> $seeds seed ref => seed
 * @param array{ref:int,name_node:?int,colorway_node:int,seed_ref:int}|null $open the cutout's open row
 * @param list<int> $rejected colorways rejected for this cutout
 * @return array{action:string,match:?array,open_ref:int,blocked:string}
 */
function pr_bag_decide(array $query, array $colorway_keys, array $pair_keys, array $seeds, ?array $open,
                       array $rejected, array $cfg): array
{
    $out = ['action' => 'none', 'match' => null, 'open_ref' => (int)($open['ref'] ?? 0), 'blocked' => ''];
    $by_colorway = pr_bag_pool_result($colorway_keys, $rejected);
    $by_pair = pr_bag_pool_result($pair_keys, $rejected);

    # What one choice would do on this photo: its row and its plan.
    $assess = static function (?array $choice) use ($query, $seeds): ?array {
        $seed = $choice === null ? null : ($seeds[$choice['ref']] ?? null);
        if ($choice === null || $seed === null) {
            return null;
        }
        $same_shoot = $choice['gate'] === 'pair' || ($seed['shoot'] !== '' && $seed['shoot'] === $query['shoot']);
        $plan = pr_bag_write_plan($query['photo'], $choice['name_node'], $choice['colorway_node']);
        return [
            'match' => [
                'gate' => $choice['gate'], 'seed_ref' => $choice['ref'], 'name_node' => $choice['name_node'],
                'colorway_node' => $choice['colorway_node'], 'similarity' => $choice['similarity'],
                'margin' => $choice['margin'], 'same_shoot' => $same_shoot,
            ],
            'blocked' => $plan['blocked'],
            # The photo already says exactly this, or nothing could ever be written: not worth a row.
            'void' => in_array($plan['blocked'], ['no_product', 'no_colorway'], true)
                || ($plan['blocked'] === '' && !$plan['add_name'] && !$plan['add_colorway']),
        ];
    };
    # The usual preference, falling to either gate on its own if the preferred row is void. A row that
    # cannot be written (blocked) gives way to one from the other gate that can; a blocked row is
    # kept only when neither can be written.
    $picked = null;
    $blocked_pick = null;
    foreach ([pr_bag_choose($by_colorway, $by_pair, $cfg), pr_bag_choose(null, $by_pair, $cfg), pr_bag_choose($by_colorway, null, $cfg)] as $choice) {
        $one = $assess($choice);
        if ($one === null || $one['void']) {
            continue;
        }
        if ($one['blocked'] === '') {
            $picked = $one;
            break;
        }
        $blocked_pick ??= $one;
    }
    $picked ??= $blocked_pick;
    if ($picked === null) {
        $out['action'] = $open === null ? 'none' : 'close';
        return $out;
    }
    $match = $picked['match'];
    $out['match'] = $match;
    $out['blocked'] = $picked['blocked'];
    if ($open !== null && (int)$open['seed_ref'] === $match['seed_ref'] && (int)$open['colorway_node'] === $match['colorway_node']
        && ($open['name_node'] === null ? null : (int)$open['name_node']) === $match['name_node']) {
        $out['action'] = 'update';
    } else {
        $out['action'] = 'insert';
    }
    return $out;
}

/**
 * Node ids a match wrote, as stored in name_written / colorway_written.
 *
 * @param list<int> $ids
 */
function pr_bag_ids_csv(array $ids): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $n): bool => $n > 0)));
    return implode(',', $ids);
}

/**
 * What the feature pass does when a cutout fails. No I/O; the caller probes and checks the service.
 *
 *  - no answer and the service did not come back: it died on this cutout, or is down. The try stands
 *    (a cutout that keeps killing it is left alone after PR_BAG_MAX_ATTEMPTS), the run stops, and the
 *    cursor moves past the cutout.
 *  - no answer but the service came back: it died on this cutout and restarted. The try stands, go on.
 *  - an error answer: the service is probed with a cutout that is known to be good. If that fails
 *    too, the fault is the service's: the try is given back, the run stops, and this cutout is
 *    retried first next time. If it succeeds, the fault is the cutout's: the try stands, go on.
 *
 * @return array{keep_try:bool,stop:bool,cursor:string} cursor is 'past' (resume after this resource),
 *         'retry' (resume at this resource) or 'stay'
 */
function pr_bag_failure_plan(bool $no_answer, bool $service_back, bool $probe_ok): array
{
    if ($no_answer) {
        return $service_back
            ? ['keep_try' => true, 'stop' => false, 'cursor' => 'stay']
            : ['keep_try' => true, 'stop' => true, 'cursor' => 'past'];
    }
    return $probe_ok
        ? ['keep_try' => true, 'stop' => false, 'cursor' => 'stay']
        : ['keep_try' => false, 'stop' => true, 'cursor' => 'retry'];
}

/**
 * A fixed synthetic cutout (RGBA PNG, 64 x 64, a colored disc of about 2460 opaque pixels) that
 * passes the service's own checks (alpha, at least 1500 pixels with alpha > 128), so it reaches the
 * DINOv2 step. The feature pass posts it to tell a failing service from a failing cutout.
 */
function pr_bag_probe_png(): string
{
    $size = 64;
    $raw = '';
    for ($y = 0; $y < $size; $y++) {
        $raw .= "\0";
        for ($x = 0; $x < $size; $x++) {
            $inside = (($x - 32) ** 2 + ($y - 32) ** 2) <= 28 * 28;
            $raw .= chr(($x * 4) & 255) . chr(($y * 4) & 255) . chr((($x + $y) * 2) & 255) . chr($inside ? 255 : 0);
        }
    }
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 6, 0, 0, 0))
        . $chunk('IDAT', (string)gzcompress($raw, 9)) . $chunk('IEND', '');
}

/**
 * Whether a table has a UNIQUE index on exactly these columns, from information_schema.STATISTICS rows.
 * ResourceSpace ignores the unique flag in dbstruct index files, so a table it created may lack one.
 *
 * @param list<array{INDEX_NAME:string,NON_UNIQUE:int|string,SEQ_IN_INDEX:int|string,COLUMN_NAME:string}> $index_rows
 * @param list<string> $columns
 * @return 'ok'|'add'|'replace' replace = an index of that name exists but is not unique
 */
function pr_bag_unique_key_action(array $index_rows, string $name, array $columns): string
{
    $by = [];
    foreach ($index_rows as $r) {
        $by[(string)$r['INDEX_NAME']][(int)$r['SEQ_IN_INDEX']] = [(string)$r['COLUMN_NAME'], (int)$r['NON_UNIQUE']];
    }
    foreach ($by as $parts) {
        ksort($parts);
        if (array_column($parts, 0) === $columns && array_sum(array_column($parts, 1)) === 0) {
            return 'ok';
        }
    }
    return isset($by[$name]) ? 'replace' : 'add';
}

/**
 * Which planned nodes a failed Accept may take back: only ones that are on the photo now, and never one
 * another accepted match on the photo wrote or stands on ($protect). Planned nodes were absent from the
 * photo when the plan was made, so nothing the photo had before is on the list.
 *
 * @param list<int> $planned nodes the Accept meant to add
 * @param list<int> $present node ids on the photo now
 * @param list<int> $protect nodes written or relied on by the photo's other accepted matches
 * @return array{remove:list<int>,kept:list<int>}
 */
function pr_bag_recover_plan(array $planned, array $present, array $protect): array
{
    $there = array_values(array_intersect(array_map('intval', $planned), array_map('intval', $present)));
    $kept = array_values(array_intersect($there, array_map('intval', $protect)));
    return ['remove' => array_values(array_diff($there, $kept)), 'kept' => $kept];
}

/**
 * What a failed Accept does, from the match row as it reads after the failure (never assume the
 * rollback worked):
 *  - 'completed': it is applied and decided_at is set, so the last step committed. Leave everything.
 *  - 'reopen':    applied with decided_at empty, the claim committed (an implicit commit) but the
 *                 accept did not finish. Take back the planned nodes, return the row to open.
 *  - 'clean':     the claim was rolled back, but a retried node insert can have committed outside it.
 *                 Take back the planned nodes (those absent before the claim) that no other applied
 *                 match wrote or stands on; the row is not touched.
 *
 * @param array{state:string,decided_at_set:bool}|null $row
 */
function pr_bag_accept_recovery(?array $row): string
{
    if ($row !== null && $row['state'] === 'applied') {
        return $row['decided_at_set'] ? 'completed' : 'reopen';
    }
    return 'clean';
}

/**
 * The nodes a photo's live applied matches stand on: what each wrote, and the Product and Colorway (with
 * their ancestors) it stands for even when it wrote nothing because they were already there. Accept's
 * recovery and --undo-bag-matches both take this set, so neither removes a node a live match relies on.
 *
 * @param list<array{name_node:int|string|null,colorway_node:int|string,name_written:string,colorway_written:string}> $applied
 * @param callable(int):list<int> $product_nodes a Product leaf and what applying it adds (pr_nodes_to_apply)
 * @param callable(int):list<int> $colorway_nodes a Colorway leaf and its ancestors
 * @return list<int>
 */
function pr_bag_relied_on(array $applied, callable $product_nodes, callable $colorway_nodes): array
{
    $out = [];
    foreach ($applied as $row) {
        $out = array_merge(
            $out, pr_bag_csv_ids((string)$row['name_written']), pr_bag_csv_ids((string)$row['colorway_written']),
            $row['name_node'] === null ? [] : $product_nodes((int)$row['name_node']),
            $colorway_nodes((int)$row['colorway_node'])
        );
    }
    return array_values(array_unique(array_map('intval', $out)));
}

/**
 * Everything an undo must leave on a photo, before ancestors: what the live applied matches rely on
 * (pr_bag_relied_on), each person's seed there (Product and Colorway with ancestors), and every Product a
 * person accepted from the classify suggestions on the photo, at any time. No time filter: a match wrote only
 * nodes that were absent, so protecting more can only keep a tag, never remove one.
 *
 * @param list<array<string,mixed>> $live applied matches that stay
 * @param list<array{name_node:int|string,colorway_node:int|string}> $seeds
 * @param list<int> $accepted_products model_node of accepted product_suggestion rows
 * @param callable(int):list<int> $product_nodes
 * @param callable(int):list<int> $colorway_nodes
 * @return list<int>
 */
function pr_bag_undo_protect(array $live, array $seeds, array $accepted_products, callable $product_nodes, callable $colorway_nodes): array
{
    $out = pr_bag_relied_on($live, $product_nodes, $colorway_nodes);
    foreach ($seeds as $seed) {
        $out = array_merge($out, $product_nodes((int)$seed['name_node']), $colorway_nodes((int)$seed['colorway_node']));
    }
    foreach ($accepted_products as $node) {
        $out = array_merge($out, $product_nodes((int)$node));
    }
    return array_values(array_unique(array_map('intval', $out)));
}

/**
 * Whether the nightly pass may write this run (#37): the setting is on, and the safety report
 * (pr_bag_report, run this night on the reviewed bags) finished without error and met the enable condition.
 * A report that stopped (service down, competitor pool refused over the cap, too few seeds) is a refusal.
 *
 * @param array{error:?string,verdict:array{ok:bool,reasons:list<string>}}|null $report null when it was not run
 * @return string '' when writing may run, else 'off', 'report_error' or 'report_not_met'
 */
function pr_bag_auto_permit(array $cfg, ?array $report): string
{
    if (empty($cfg['auto_apply'])) {
        return 'off';
    }
    if ($report === null || ($report['error'] ?? null) !== null) {
        return 'report_error';
    }
    return !empty($report['verdict']['ok']) ? '' : 'report_not_met';
}

/**
 * Whether one match may be written without a person, on the photo as it is now: its numbers pass the
 * strict gate, and pr_bag_auto_ok holds (photo shape, shoot, the seed's product not withheld).
 *
 * @param array{name_node:int|string|null,similarity:float|string,margin:float|string|null,same_shoot:bool|int|string} $m
 * @param array{products:list<int>,colorways:list<int>,cutouts:int} $photo
 * @param array<int,true> $withheld
 */
function pr_bag_auto_write_ok(array $m, array $photo, int $seed_product, array $cfg, array $withheld = []): bool
{
    $gate = $m['name_node'] === null ? 'colorway' : 'pair';
    return pr_bag_gate_passes($gate, (float)$m['similarity'], $m['margin'] === null ? null : (float)$m['margin'], $cfg)
        && pr_bag_auto_ok($gate, $photo, $seed_product, (bool)(int)$m['same_shoot'], $withheld);
}

/**
 * Dry-run check matching pr_bag_accept_match()'s own auto-apply gates on the photo as it is now,
 * carrying forward tags that earlier dry-run auto-applies on the same photo would already have added.
 *
 * Pure: never writes to the database. Returns whether this match would actually be auto-applied and
 * the updated simulated additions for the photo.
 *
 * @param array{status:string,reason?:string,plan?:?array,photo?:?array{products:list<int>,colorways:list<int>,cutouts:int},seed?:?array{name_node:int|string}} $check pr_bag_pre_write() result
 * @param array{name_node:int|string|null,colorway_node:int|string,similarity:float|string,margin:float|string|null,same_shoot:bool|int|string} $m
 * @param array{products:list<int>,colorways:list<int>} $added nodes earlier dry-run writes would have added to this photo
 * @param array<string,mixed> $cfg
 * @param array<int,true> $withheld
 * @return array{ok:bool,added:array{products:list<int>,colorways:list<int>}}
 */
function pr_bag_dry_auto_check(array $check, array $m, array $added, array $cfg, array $withheld = []): array
{
    $base = [
        'products' => array_values(array_unique(array_map('intval', $added['products'] ?? []))),
        'colorways' => array_values(array_unique(array_map('intval', $added['colorways'] ?? []))),
    ];
    if (($check['status'] ?? '') !== 'ok' || !is_array($check['photo'] ?? null) || !is_array($check['seed'] ?? null)) {
        return ['ok' => false, 'added' => $base];
    }
    $photo = $check['photo'];
    $photo['products'] = array_values(array_unique(array_merge(array_map('intval', $photo['products']), $base['products'])));
    $photo['colorways'] = array_values(array_unique(array_merge(array_map('intval', $photo['colorways']), $base['colorways'])));
    $seed_product = (int)$check['seed']['name_node'];
    $name_node = $m['name_node'] === null ? null : (int)$m['name_node'];
    $colorway_node = (int)$m['colorway_node'];
    $plan = pr_bag_write_plan($photo, $name_node, $colorway_node, $seed_product);
    if ($plan['blocked'] !== '' || !pr_bag_auto_write_ok($m, $photo, $seed_product, $cfg, $withheld)) {
        return ['ok' => false, 'added' => $base];
    }
    $next = $base;
    if ($plan['add_name'] && $name_node !== null && !in_array($name_node, $next['products'], true)) {
        $next['products'][] = $name_node;
    }
    if ($plan['add_colorway'] && !in_array($colorway_node, $next['colorways'], true)) {
        $next['colorways'][] = $colorway_node;
    }
    return ['ok' => true, 'added' => $next];
}

/**
 * --undo-bag-matches for one photo, as a set. Pure; the caller reads the facts under the photo's lock.
 *
 * Candidates: every node the matches being undone wrote, plus what earlier undos on the photo had to keep
 * (their kept remainder, never their original lists: a node a person put back by hand after an undo
 * removed it is not ours any more). A candidate is removed only when it is on the photo now, no live
 * (auto or accepted) match or seed on the photo relies on it ($protect), and it is not an ancestor of a
 * leaf that stays. What is kept is handed back per row, so a later undo checks it again and nothing is
 * orphaned when matches are undone one at a time.
 *
 * Nodes a match wrote were absent from the photo before it wrote them, so a tag a person applied by hand
 * before the match is never a candidate.
 *
 * @param array<int,list<int>> $undoing ref => nodes it wrote (name_written + colorway_written)
 * @param array<int,list<int>> $owed ref => nodes an earlier undo of that row kept
 * @param list<int> $present candidate nodes on the photo now
 * @param list<int> $protect nodes the photo's live matches and seeds rely on
 * @param list<int> $photo_leaves leaf nodes on the photo now
 * @param callable(int):list<int> $ancestors a node and its ancestors
 * @return array{remove:list<int>,kept:array<int,list<int>>,already_gone:list<int>,protected:list<int>}
 *         protected lists only nodes newly kept by this undo (deduplicated across $undoing and excluding
 *         nodes already in $owed from an earlier undo, which stay in kept without being counted again).
 */
function pr_bag_undo_plan(array $undoing, array $owed, array $present, array $protect, array $photo_leaves, callable $ancestors): array
{
    $norm = static fn(array $ids): array => array_values(array_unique(array_map('intval', $ids)));
    $present = $norm($present);
    $by_row = [];
    foreach ($undoing as $ref => $ids) {
        $by_row[(int)$ref] = $norm($ids);
    }
    $owed_ids = [];
    foreach ($owed as $ref => $ids) {
        $norm_ids = $norm($ids);
        $owed_ids = array_merge($owed_ids, $norm_ids);
        $by_row[(int)$ref] = $norm(array_merge($by_row[(int)$ref] ?? [], $norm_ids));
    }
    $owed_ids = $norm($owed_ids);
    $all = $by_row === [] ? [] : $norm(array_merge(...array_values($by_row)));
    $there = array_values(array_intersect($all, $present));
    $guarded = array_values(array_intersect($there, $norm($protect)));
    $remove = array_values(array_diff($there, $guarded));
    # A Product or Colorway that is the parent of a leaf staying on the photo stays too.
    $stay = [];
    foreach (array_diff($norm($photo_leaves), $remove) as $leaf) {
        foreach ($ancestors((int)$leaf) as $node) {
            $stay[(int)$node] = true;
        }
    }
    $parents = array_values(array_filter($remove, static fn(int $n): bool => isset($stay[$n])));
    $remove = array_values(array_diff($remove, $parents));
    $left = array_values(array_diff($there, $remove));
    $kept = [];
    foreach ($by_row as $ref => $ids) {
        $kept[$ref] = array_values(array_intersect($ids, $left));
    }
    return [
        'remove' => $remove,
        'kept' => $kept,
        'already_gone' => array_values(array_diff($all, $present)),
        'protected' => array_values(array_diff($norm(array_merge($guarded, $parents)), $owed_ids)),
    ];
}

/** @return list<int> */
function pr_bag_csv_ids(string $csv): array
{
    $out = [];
    foreach (explode(',', $csv) as $part) {
        if ((int)$part > 0) {
            $out[(int)$part] = (int)$part;
        }
    }
    return array_values($out);
}

/** An --import-bag-tags row must be a JSON object. A number, a string, null or a list is a rejected row. */
function pr_bag_import_row_is_object($row): bool
{
    return is_array($row) && ($row === [] || !array_is_list($row));
}

/**
 * The keys the import (and its store step) read, in the type they are read as: resource, region_index and user
 * integers (a digit string is fine), name, colorway and file_checksum strings, bbox a list of four numbers.
 * Nothing else is looked at before this passes, so a row of the wrong shape is a rejected row, never a notice
 * or a TypeError halfway through a run.
 *
 * @param bool $metadata_seed the caller is --seed-bag-tags-from-metadata: user may be PR_BAG_METADATA_SEED_USER (an imported file's -1 is rejected)
 * @return string '' when the row has the right shape, else the reason
 */
function pr_bag_import_row_shape(array $row, bool $metadata_seed = false): string
{
    $int = static fn($v): bool => (is_int($v) && $v >= 0) || (is_string($v) && preg_match('/^\d+$/', $v) === 1);
    if (!$int($row['resource'] ?? null) || (int)$row['resource'] <= 0) {
        return 'no_resource';
    }
    foreach (['name', 'colorway', 'file_checksum'] as $key) {
        if (!is_string($row[$key] ?? null)) {
            return $key === 'file_checksum' ? 'checksum' : ($key === 'name' ? 'no_product' : 'no_colorway');
        }
    }
    if (!$int($row['region_index'] ?? null)) {
        return 'no_region_index';
    }
    $box = $row['bbox'] ?? null;
    if (!is_array($box) || !array_is_list($box) || count($box) !== 4 || count(array_filter($box, static fn($v): bool => is_int($v) || is_float($v))) !== 4) {
        return 'bbox';
    }
    if (array_key_exists('user', $row) && !$int($row['user']) && !($metadata_seed && $row['user'] === PR_BAG_METADATA_SEED_USER)) {
        return 'user';
    }
    return '';
}

/**
 * Validate one --import-bag-tags row against the photo as it is now. Pure: the labels are
 * already resolved to node ids (null = unknown label).
 *
 * @param array<string,mixed> $row           resource, region_index, file_checksum, bbox, name, colorway
 * @param array{file_checksum:string,bboxes:array<int,array<int,float|int>>}|null $current null = no such resource
 * @return array{ok:bool,reason:string}
 */
function pr_bag_import_check(array $row, ?array $current, ?int $name_node, ?int $colorway_node, bool $metadata_seed = false): array
{
    $fail = static fn(string $why): array => ['ok' => false, 'reason' => $why];
    $shape = pr_bag_import_row_shape($row, $metadata_seed);
    if ($shape !== '') {
        return $fail($shape);
    }
    if (trim((string)($row['name'] ?? '')) === '') {
        return $fail('no_product');
    }
    if (trim((string)($row['colorway'] ?? '')) === '') {
        return $fail('no_colorway');
    }
    if ($current === null) {
        return $fail('no_resource');
    }
    if ((string)($row['file_checksum'] ?? '') === '' || (string)$row['file_checksum'] !== (string)$current['file_checksum']) {
        return $fail('checksum');
    }
    $index = (int)$row['region_index'];
    if (!isset($current['bboxes'][$index])) {
        return $fail('no_cutout');
    }
    if (pr_bag_bbox_iou((array)($row['bbox'] ?? []), (array)$current['bboxes'][$index]) < PR_BAG_REBIND_IOU) {
        return $fail('bbox');
    }
    if ($name_node === null) {
        return $fail('unknown_name');
    }
    if ($colorway_node === null) {
        return $fail('unknown_colorway');
    }
    return ['ok' => true, 'reason' => ''];
}

/**
 * Report halves: a shoot is held out when its checksum is odd. Deterministic and independent of
 * how many shoots there are, so adding seeds does not move an old shoot between halves.
 */
function pr_bag_report_held_out(string $shoot_key): bool
{
    return (crc32($shoot_key) & 1) === 1;
}

/**
 * Report queries in chunks of about $size that never split a photo. The service's near-copy rule
 * looks at every seed cutout of the query's photo, and only sees the ones in the same request.
 *
 * @param list<array<string,mixed>> $seeds
 * @return list<list<array<string,mixed>>>
 */
function pr_bag_report_chunks(array $seeds, int $size = 200): array
{
    $by_photo = [];
    foreach ($seeds as $seed) {
        $by_photo[(int)$seed['resource']][] = $seed;
    }
    $chunks = [];
    $chunk = [];
    foreach ($by_photo as $group) {
        if ($chunk !== [] && count($chunk) + count($group) > $size) {
            $chunks[] = $chunk;
            $chunk = [];
        }
        $chunk = array_merge($chunk, $group);
    }
    if ($chunk !== []) {
        $chunks[] = $chunk;
    }
    return $chunks;
}

/**
 * Score one report query for one gate and mode.
 *
 * In the hidden-colorway mode a query with no winner or no margin cannot be tested against the gate
 * at all: it is 'unmeasured', counted apart and never as safe.
 *
 * @param array{key:string,similarity:float,margin:?float,ref:int}|null $result pr_bag_pool_result
 * @return string 'right'|'wrong'|'none' (nothing passed the gate)|'unmeasured' (hidden mode, no margin)
 */
function pr_bag_report_outcome(string $gate, ?array $result, string $truth_key, array $cfg, bool $hidden = false): string
{
    if ($hidden && ($result === null || $result['margin'] === null)) {
        return 'unmeasured';
    }
    if ($result === null || !pr_bag_gate_passes($gate, $result['similarity'], $result['margin'], $cfg)) {
        return 'none';
    }
    return $result['key'] === $truth_key ? 'right' : 'wrong';
}

/**
 * The enable condition for auto-apply, from held-out-half tallies:
 * zero wrong among hidden-colorway cutouts, at least $min_hidden of those measurable (they had a
 * margin), and at least 98% right among leave-one-out cutouts that were tagged. A tally with
 * nothing tagged is no evidence, so it does not pass.
 *
 * @param array<string,array{right:int,wrong:int,none:int,unmeasured?:int}> $tally keys "loo:<gate>" and "hidden:<gate>"
 * @return array{ok:bool,reasons:list<string>}
 */
function pr_bag_report_verdict(array $tally, int $min_hidden = 50): array
{
    $reasons = [];
    foreach (['colorway', 'pair'] as $gate) {
        $loo = $tally["loo:$gate"] ?? ['right' => 0, 'wrong' => 0, 'none' => 0];
        $hidden = $tally["hidden:$gate"] ?? ['right' => 0, 'wrong' => 0, 'none' => 0];
        $tagged = $loo['right'] + $loo['wrong'];
        if ($tagged === 0) {
            $reasons[] = "$gate: nothing tagged in leave-one-out, no evidence";
        } elseif ($loo['right'] / $tagged < 0.98) {
            $reasons[] = sprintf('%s: %d of %d right in leave-one-out (%.1f%%), below 98%%',
                $gate, $loo['right'], $tagged, 100 * $loo['right'] / $tagged);
        }
        if ($hidden['right'] + $hidden['wrong'] > 0) {
            $reasons[] = sprintf('%s: %d tagged with the true colorway hidden (every one is wrong)',
                $gate, $hidden['right'] + $hidden['wrong']);
        }
        $measured = $hidden['right'] + $hidden['wrong'] + $hidden['none'];
        if ($measured < $min_hidden) {
            $reasons[] = sprintf('%s: only %d measurable hidden-colorway queries (%d had no margin), need %d',
                $gate, $measured, (int)($hidden['unmeasured'] ?? 0), $min_hidden);
        }
    }
    return ['ok' => $reasons === [], 'reasons' => $reasons];
}

/**
 * What to tell a person (or the log) when the service did not give a usable answer. status is
 * pr_bag_post_json's: 0 no answer, 4xx the service rejected the request, anything else it failed.
 */
function pr_bag_service_problem(int $status): string
{
    global $lang;
    if ($status === 0) {
        return (string)($lang['product_recognition_bag_service_no_answer'] ?? 'the service did not answer');
    }
    $key = $status >= 400 && $status < 500 ? 'product_recognition_bag_service_rejected' : 'product_recognition_bag_service_failed';
    $fallback = $key === 'product_recognition_bag_service_rejected'
        ? 'the service rejected the request (HTTP %d)' : 'the service failed (HTTP %d); see its log';
    return sprintf((string)($lang[$key] ?? $fallback), $status);
}

/**
 * Memory budget for the competitor pool. Each candidate is about 230 bytes of JSON on the wire and about
 * 7.7 KB in the service (a 768-float vector and a 1152-float histogram, float32), and the service keeps the
 * last two candidate lists, so 30,000 competitors is about 7 MB per request and about 460 MB held there.
 * Below the cap nothing changes. Above it, a competitor is kept when it can still move a score:
 *  - colorway gate (service pool 1): its product is one of the query photo's products (a seed's product, in
 *    practice), or it has no product (product 0), which the service counts as a rival colorway for any query;
 *  - pair gate (service pool 2): it sits on a non-empty shoot. The service ranks every candidate on the query's
 *    shoot as a rival for the pair margin whatever its product or colorway, and queries (every current
 *    cutout) can be on any shoot, so only competitors with no shoot are cut by this rule;
 *  - it shares a colorway with a seed (a rival colorway for that seed's product).
 * If the pool is still over the cap after that, nothing is dropped: dropping a rival raises a margin and can
 * pass a false match, so the pass is refused (pr_bag_trim_competitors returns null) and writes nothing.
 */
const PR_BAG_COMPETITOR_CAP = 30000;

/**
 * The refusal text: how many competitors can still move a score, and the cap.
 */
function pr_bag_pool_problem(int $size, int $cap): string
{
    global $lang;
    return sprintf((string)($lang['product_recognition_bag_pool_too_large']
        ?? 'too many competitor photos can affect the scores (%1$d, the limit is %2$d); the run was stopped and nothing was written'), $size, $cap);
}

/**
 * Bound the competitor pool. At or under the cap it is returned unchanged. Over it, competitors that cannot
 * move any score are cut (see the budget above); if more than the cap remain, null is returned and $note says
 * why, so the caller stops the pass instead of scoring against a partial pool.
 *
 * @param list<array<string,mixed>> $competitors
 * @param list<array<string,mixed>> $seeds usable seeds; [] skips the relevance cut
 * @param string|null $note set to the refusal text when null is returned, null otherwise
 * @return list<array<string,mixed>>|null
 */
function pr_bag_trim_competitors(array $competitors, array $seeds = [], int $cap = PR_BAG_COMPETITOR_CAP, ?string &$note = null): ?array
{
    $note = null;
    if (count($competitors) <= $cap) {
        return $competitors;
    }
    if ($seeds !== []) {
        $products = [];
        $colorways = [];
        foreach ($seeds as $seed) {
            $products[(int)$seed['product']] = true;
            $colorways[(int)$seed['colorway']] = true;
        }
        $competitors = array_values(array_filter($competitors, static fn(array $c): bool => (int)$c['product'] === 0 || (string)($c['shoot'] ?? '') !== '' || isset($products[(int)$c['product']]) || isset($colorways[(int)$c['colorway']])));
    }
    if (count($competitors) > $cap) {
        $note = pr_bag_pool_problem(count($competitors), $cap);
        return null;
    }
    return $competitors;
}
