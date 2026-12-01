<?php
include "../../../include/boot.php";
include "../../../include/authenticate.php";
include_once dirname(__FILE__, 2) . "/include/product_recognition_functions.php";

if (!checkperm('product_recognition_accept')) {
    exit($lang["error-permissiondenied"]);
}

$action = getval('pr_action', getval('action', ''));
$suggestion = (int)getval('suggestion', 0);
$band = pr_review_parse_band(getval('band', ''));
$bands = pr_review_confidence_bands();
$min_confidence = pr_review_min_confidence(getval('min_confidence', ''));
$min_percent = (int)round($min_confidence * 100);

$raw_tab = getval('tab', '');
$tab = in_array($raw_tab, ['bags', 'history'], true) ? $raw_tab : '';
$raw_state = getval('state', 'all');
$history_state = in_array($raw_state, ['all', 'accepted', 'rejected'], true) ? $raw_state : 'all';

if ($action !== '' && enforcePostRequest(false)) {
    $status = 'failed';
    $resource = (int)getval('resource', 0);
    if ($action === 'bag_accept') {
        $identity_failed = false;
        $status = 'bag_' . pr_bag_accept_match((int)getval('match', 0), (int)$userref, $identity_failed);
        if ($identity_failed) {
            $status = 'bag_applied_identity';
        }
    } elseif ($action === 'bag_reject') {
        $status = 'bag_' . pr_bag_reject_match((int)getval('match', 0), (int)$userref);
    } elseif ($action === 'accept') {
        $status = pr_accept_suggestion($suggestion, $userref);
    } elseif ($action === 'reject') {
        $status = pr_reject_suggestion($suggestion, $userref);
    } elseif ($action === 'pick') {
        $status = pr_apply_review_pick(
            $resource,
            (int)getval('model_node', 0),
            (int)$userref
        );
    } elseif ($action === 'catalog_apply') {
        if ($resource <= 0 || !get_edit_access($resource)) {
            $status = 'denied';
        } else {
            $model_text = trim(getval('model_text', ''));
            $family_text = trim(getval('family', ''));
            $colorway_text = trim(getval('colorway_text', ''));
            $subclass_text = trim(getval('subclass', ''));
            $subclass2_text = trim(getval('subclass2', ''));
            if ($subclass_text === PR_BASE_SUBCLASS) {
                $subclass_text = '';
            }
            $nomatch = $model_text === '' && ($subclass_text !== '' || $subclass2_text !== '');
            if ($nomatch) {
                $family_text = '';
            }
            $plan = pr_apply_catalog_pick(
                $resource,
                $model_text,
                $colorway_text,
                (int)$userref,
                pr_catalog_picker_rows(),
                '',
                (int)getval('region', 0),
                $family_text
            );
            if ($model_text !== '' && !$nomatch) {
                $bind_text = pr_product_field_is_flat() ? pr_reference_label($model_text) : $model_text;
                $applied_node = pr_bind_catalog_model($bind_text, pr_leaf_models());
                if ($applied_node !== null) {
                    $raw_sr = getval('sugg_region', '');
                    $close_region = $raw_sr === '' ? null : (int)$raw_sr;
                    pr_close_open_suggestions_for_region($resource, $close_region, (int)$userref, $applied_node);
                }
            }
            $model_changed = $plan['add_model'] || $plan['replace_model'];
            $color_changed = $plan['add_colorway'] || $plan['replace_colorway'];
            if ($model_changed) {
                $status = $color_changed ? 'apply_applied' : 'apply_model';
            } elseif (($plan['family'] ?? '') === 'wrote' && $color_changed) {
                $status = 'apply_family_applied';
            } elseif (($plan['family'] ?? '') === 'wrote') {
                $status = 'apply_family';
            } elseif ($color_changed) {
                $status = $nomatch ? 'apply_nomatch_applied' : 'apply_colorway';
            } elseif ($nomatch) {
                $status = 'apply_nomatch';
            } elseif ($model_text === '' && $family_text === '' && $colorway_text === '') {
                $status = 'apply_none';
            } else {
                $status = 'apply_kept';
            }
        }
    } elseif ($action === 'bag_save') {
        if ($resource <= 0 || !get_edit_access($resource)) {
            $status = 'denied';
        } else {
            $pin_region = (int)getval('region', 0);
            $pin_model = trim((string)getval('model_text', ''));
            $pin_cw = trim((string)getval('colorway_text', ''));
            $pin_cs = (string)getval('file_checksum', '');
            $pin_box = (string)getval('bbox', '');
            $leaves = pr_leaf_models();
            $pin_bind = pr_product_field_is_flat() ? pr_reference_label($pin_model) : $pin_model;
            $pin_node = pr_bind_catalog_model($pin_bind, $leaves);
            $pin_res = $pin_node !== null ? pr_operator_pin($resource, (int)$pin_node, (int)$userref, $pin_region) : 'none';
            $bag_saved = false;
            if ($pin_cw !== '' && $pin_cs !== '' && $pin_box !== '' && pr_bag_enabled()) {
                $bag_res = pr_bag_save_tag($resource, $pin_region, $pin_model, $pin_cw, (int)$userref, $pin_cs, $pin_box);
                $bag_saved = $bag_res === 'saved';
                $status = 'seed_' . $bag_res;
            } else {
                $pin_map = [
                    'pinned' => 'ref_pinned',
                    'kept' => 'ref_kept',
                    'need_cutout' => 'ref_need_cutout',
                    'none' => 'ref_need_model',
                ];
                $status = $pin_map[$pin_res] ?? 'ref_failed';
            }
            if (($pin_res === 'pinned' || $pin_res === 'kept' || $bag_saved) && ($pin_model !== '' || $pin_cw !== '')) {
                pr_apply_catalog_pick($resource, $pin_model, $pin_cw, (int)$userref, pr_catalog_picker_rows(), '', $pin_region);
                if ($pin_node !== null && $pin_node > 0) {
                    $raw_sr = getval('sugg_region', '');
                    $close_region = $raw_sr === '' ? null : (int)$raw_sr;
                    pr_close_open_suggestions_for_region($resource, $close_region, (int)$userref, (int)$pin_node);
                }
            }
        }
    } elseif ($action === 'cutout_bad') {
        if ($resource <= 0 || !get_edit_access($resource)) {
            $status = 'denied';
        } else {
            $seen = pr_cutout_edit_box((string)getval('bbox', ''));
            $region = (int)getval('region', -1);
            $checksum = (string)getval('file_checksum', '');
            if ($region < 0 || $seen === null || $checksum === '') {
                $status = 'cutout_changed';
            } else {
                $set = pr_cutout_edit_set_bad($resource, $checksum, $region, true, (int)$userref, $seen);
                $status = $set['ok']
                    ? 'cutout_deleted'
                    : (($set['error'] ?? '') === 'changed' ? 'cutout_changed' : 'failed');
            }
        }
    }
    $from = getval('from', '');
    if ($from === 'view' && $resource > 0) {
        $view_params = [
            'ref' => $resource,
            'pr_review' => $status,
        ];
        if (getval('modal', '') === 'true') {
            $view_params['modal'] = 'true';
        }
        redirect(generateURL($baseurl . '/pages/view.php', $view_params));
    }
    $review_params = ['pr_review' => $status];
    if (str_starts_with($status, 'bag_')) {
        $review_params['tab'] = 'bags';
        if ((int)getval('bagpage', 1) > 1) {
            $review_params['bagpage'] = (int)getval('bagpage', 1);
        }
    }
    if ($band !== 'all') {
        $review_params['band'] = $band;
    } elseif ($min_percent > 0) {
        $review_params['min_confidence'] = (string)$min_percent;
    }
    redirect(generateURL($baseurl . '/plugins/product_recognition/pages/review.php', $review_params));
}

include "../../../include/header.php";

$band_min = $bands[$band]['min'];
$band_max = $bands[$band]['max'];
if ($band === 'all' && $min_percent > 0) {
    $band_min = $min_confidence;
}
$suggestions = $tab !== '' ? [] : pr_open_suggestions(100, $band_min, $band_max);
$history_rows = $tab === 'history' ? pr_decided_suggestions(100, $history_state) : [];
$by_resource = [];
foreach ($suggestions as $s) {
    $by_resource[(int)$s['resource']][] = $s;
}
$resource_ids = array_keys($by_resource);
$history_res_ids = $tab === 'history'
    ? array_values(array_unique(array_map(static fn(array $r): int => (int)$r['resource'], $history_rows)))
    : [];
$cutout_ids = $tab === 'history' ? $history_res_ids : $resource_ids;
$cutouts_by_res = ($tab !== 'bags' && $cutout_ids !== []) ? pr_bag_current_cutouts($cutout_ids) : [];
$bad_by_res = ($tab === '' && $resource_ids !== []) ? pr_cutout_bad_map($resource_ids) : [];
$bag_ready = $tab === '' && pr_bag_enabled();
$facet_catalog = $tab === '' ? pr_facet_catalog() : [];
$colorway_field = (int)($product_recognition_colorway_field ?? 0);
$colorway_leaves = ($tab !== '' || $colorway_field <= 0) ? [] : array_values(pr_field_leaves($colorway_field));
$colorway_by_res = [];
if ($tab === '' && $resource_ids !== [] && $colorway_field > 0) {
    $ph = ps_param_insert(count($resource_ids));
    $cw_rows = ps_query(
        "SELECT rn.resource, n.name FROM resource_node rn JOIN node n ON n.ref = rn.node WHERE rn.resource IN ($ph) AND n.resource_type_field = ? AND NOT EXISTS (SELECT 1 FROM node ch WHERE ch.parent = n.ref) ORDER BY n.ref ASC",
        array_merge(ps_param_fill($resource_ids, 'i'), ['i', $colorway_field])
    );
    foreach ($cw_rows as $cwr) {
        $rid = (int)$cwr['resource'];
        if (!isset($colorway_by_res[$rid])) {
            $colorway_by_res[$rid] = trim((string)$cwr['name']);
        }
    }
}
$family_options = ($tab === '' && pr_load_identity_grammar() && function_exists('product_family_values'))
    ? product_family_values()
    : ($tab !== '' ? [] : array_values(pr_leaf_models()));

$filter_url = $baseurl . '/plugins/product_recognition/pages/review.php';
$review_status = getval('pr_review', '');
$review_notices = [
    'accepted' => 'product_recognition_review_accepted',
    'rejected' => 'product_recognition_review_rejected',
    'tagged' => 'product_recognition_review_tagged',
    'keep' => 'product_recognition_review_keep',
    'denied' => 'product_recognition_review_denied',
    'none' => 'product_recognition_review_none',
    'gone' => 'product_recognition_review_gone',
    'failed' => 'product_recognition_review_failed',
    'bag_applied' => 'product_recognition_bag_applied',
    'bag_applied_identity' => 'product_recognition_bag_applied_identity',
    'bag_rejected' => 'product_recognition_bag_rejected',
    'bag_blocked' => 'product_recognition_bag_blocked',
    'bag_denied' => 'product_recognition_review_denied',
    'bag_gone' => 'product_recognition_review_gone',
    'bag_failed' => 'product_recognition_review_failed',
    'apply_applied' => 'product_recognition_apply_applied',
    'apply_model' => 'product_recognition_apply_model',
    'apply_colorway' => 'product_recognition_apply_colorway',
    'apply_family_applied' => 'product_recognition_apply_family_applied',
    'apply_family' => 'product_recognition_apply_family',
    'apply_nomatch_applied' => 'product_recognition_apply_nomatch_applied',
    'apply_nomatch' => 'product_recognition_apply_nomatch',
    'apply_kept' => 'product_recognition_apply_kept',
    'apply_none' => 'product_recognition_apply_none',
    'seed_saved' => 'product_recognition_bag_saved',
    'seed_need_product' => 'product_recognition_bag_need_product',
    'seed_need_colorway' => 'product_recognition_bag_need_colorway',
    'seed_need_cutout' => 'product_recognition_bag_need_cutout',
    'seed_bad_cutout' => 'product_recognition_bag_bad_cutout',
    'seed_failed' => 'product_recognition_review_failed',
    'ref_pinned' => 'product_recognition_ref_pinned_ok',
    'ref_kept' => 'product_recognition_ref_kept',
    'ref_need_cutout' => 'product_recognition_ref_need_cutout',
    'ref_need_model' => 'product_recognition_ref_need_model',
    'ref_failed' => 'product_recognition_ref_failed',
    'cutout_deleted' => 'product_recognition_recut_deleted',
    'cutout_changed' => 'product_recognition_recut_changed',
];
$band_labels = [
    'all' => $lang['product_recognition_band_all'],
    'lt50' => $lang['product_recognition_band_lt50'],
    '50_80' => $lang['product_recognition_band_50_80'],
    '80_99' => $lang['product_recognition_band_80_99'],
    '100' => $lang['product_recognition_band_100'],
];
?>
<div class="BasicsBox">
<h1><?php echo escape($lang["product_recognition_review"]); ?></h1>
<p><a href="<?php echo escape(generateURL($baseurl . "/plugins/product_recognition/pages/catalog.php")); ?>"><?php echo escape($lang["product_recognition_catalog"]); ?></a></p>
<?php
if (isset($review_notices[$review_status]) && isset($lang[$review_notices[$review_status]])) {
    echo "<p><strong>" . escape($lang[$review_notices[$review_status]]) . "</strong></p>";
}
?>
<p>
    <?php if ($tab === '') { ?>
    <strong><?php echo escape($lang["product_recognition_review"]); ?></strong>
    <?php } else { ?>
    <a href="<?php echo escape(generateURL($filter_url)); ?>"><?php echo escape($lang["product_recognition_review"]); ?></a>
    <?php } ?>
    |
    <?php if ($tab === 'history') { ?>
    <strong><?php echo escape($lang["product_recognition_history_tab"]); ?></strong>
    <?php } else { ?>
    <a href="<?php echo escape(generateURL($filter_url, ['tab' => 'history'])); ?>"><?php echo escape($lang["product_recognition_history_tab"]); ?></a>
    <?php } ?>
    |
    <?php if ($tab === 'bags') { ?>
    <strong><?php echo escape($lang["product_recognition_bag_tab"]); ?></strong>
    <?php } else { ?>
    <a href="<?php echo escape(generateURL($filter_url, ['tab' => 'bags'])); ?>"><?php echo escape($lang["product_recognition_bag_tab"]); ?></a>
    <?php } ?>
</p>
<?php if ($tab === 'bags') {
    pr_bag_render_review();
} elseif ($tab === 'history') {
    $history_labels = [
        'all' => $lang['product_recognition_history_all'],
        'accepted' => $lang['product_recognition_history_accepted'],
        'rejected' => $lang['product_recognition_history_rejected'],
    ];
    ?>
<form method="get" action="<?php echo escape(generateURL($filter_url)); ?>" style="margin:1em 0;">
    <input type="hidden" name="tab" value="history" />
    <label><?php echo escape($lang["product_recognition_history_filter"]); ?>:
        <select name="state" onchange="this.form.submit()">
            <?php foreach ($history_labels as $skey => $slabel) { ?>
            <option value="<?php echo escape($skey); ?>"<?php echo $history_state === $skey ? ' selected' : ''; ?>>
                <?php echo escape($slabel); ?>
            </option>
            <?php } ?>
        </select>
    </label>
    <input type="submit" value="<?php echo escape($lang["product_recognition_filter"]); ?>" />
</form>
<?php if ($history_rows === []) { ?>
    <p><?php echo escape($lang["product_recognition_history_empty"]); ?></p>
<?php } else { ?>
<style>
.pr-rev-list { display:flex; flex-direction:column; gap:10px; margin-top:12px; }
.pr-rev-card { display:flex; gap:16px; align-items:center; flex-wrap:wrap; padding:10px 14px; border:1px solid rgba(128,128,128,0.28); border-radius:8px; background:rgba(128,128,128,0.05); }
.pr-rev-thumb-box { width:96px; height:86px; flex:0 0 96px; display:flex; align-items:center; justify-content:center; border-radius:6px; border:1px solid rgba(128,128,128,0.22); background:rgba(128,128,128,0.09); overflow:hidden; }
.pr-rev-thumb-box img { max-height:82px; max-width:92px; object-fit:contain; display:block; }
.pr-rev-badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:12px; font-weight:600; background:rgba(128,128,128,0.18); }
.pr-rev-badge-acc { background:rgba(46,160,67,0.2); color:#2ea043; }
.pr-rev-badge-rej { background:rgba(218,54,51,0.18); color:#cf222e; }
</style>
<div class="pr-rev-list">
<?php foreach ($history_rows as $hr) {
    $hres = (int)$hr['resource'];
    $hridx = $hr['region_index'] !== null ? (int)$hr['region_index'] : null;
    $hcut = $cutouts_by_res[$hres] ?? null;
    $hcs = $hcut !== null ? (string)$hcut['file_checksum'] : '';
    $hpreview = get_resource_path($hres, false, 'thm', false, 'jpg', true);
    if ($hridx !== null && $hcs !== '') {
        $hmask = pr_mask_file($hres, $hcs, $hridx);
        if (is_file($hmask)) {
            $hpreview = generateURL($baseurl . '/plugins/product_recognition/pages/mask.php', [
                'ref' => $hres,
                'i' => $hridx,
                'c' => substr($hcs, 0, 12),
                'v' => (int)pr_quiet_read(static fn() => filemtime($hmask)),
            ]);
        }
    }
    $hurl = generateURL($baseurl . '/pages/view.php', ['ref' => $hres]);
    $is_acc = (string)$hr['state'] === 'accepted';
    $who = trim((string)($hr['decided_fullname'] ?? '')) !== ''
        ? (string)$hr['decided_fullname']
        : (string)($hr['decided_username'] ?? '');
    $when = (string)($hr['decided_at'] ?? '');
    $conf_pct = (int)round(100 * (float)$hr['confidence']);
    ?>
    <div class="pr-rev-card">
        <a href="<?php echo escape($hurl); ?>" onclick="return ModalLoad(this, true);" class="pr-rev-thumb-box">
            <img src="<?php echo escape($hpreview); ?>" alt="" loading="lazy" />
        </a>
        <div style="flex:1;min-width:220px;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <a href="<?php echo escape($hurl); ?>" onclick="return ModalLoad(this, true);">#<?php echo $hres; ?></a>
                <?php if ($hridx !== null) { ?>
                <strong><?php echo escape(pr_region_label($hridx)); ?></strong>
                <?php } ?>
                <span style="font-weight:600;"><?php echo escape((string)$hr['model_name']); ?></span>
                <span class="pr-rev-badge"><?php echo $conf_pct; ?>%</span>
                <span class="pr-rev-badge <?php echo $is_acc ? 'pr-rev-badge-acc' : 'pr-rev-badge-rej'; ?>">
                    <?php echo escape($is_acc ? $lang['product_recognition_history_accepted'] : $lang['product_recognition_history_rejected']); ?>
                </span>
            </div>
            <div style="font-size:12px;opacity:0.75;">
                <?php echo escape($who !== '' && $when !== '' ? ($who . ' · ' . $when) : ($when !== '' ? $when : $who)); ?>
            </div>
        </div>
    </div>
<?php } ?>
</div>
<?php } ?>
<?php } else { ?>
<form method="get" action="<?php echo escape(generateURL($filter_url)); ?>" style="margin:1em 0;">
    <label><?php echo escape($lang["product_recognition_band_label"]); ?>:
        <select name="band" onchange="this.form.submit()">
            <?php foreach ($band_labels as $bkey => $blabel) { ?>
            <option value="<?php echo escape($bkey); ?>"<?php echo $band === $bkey ? ' selected' : ''; ?>>
                <?php echo escape($blabel); ?>
            </option>
            <?php } ?>
        </select>
    </label>
    <input type="submit" value="<?php echo escape($lang["product_recognition_filter"]); ?>" />
</form>
<?php if ($by_resource === []) { ?>
    <p><?php echo escape($lang["product_recognition_no_suggestions"]); ?></p>
<?php } else { ?>
<style>
.pr-rev-list { display:flex; flex-direction:column; gap:12px; margin-top:12px; }
.pr-rev-card { display:flex; gap:16px; align-items:flex-start; flex-wrap:wrap; padding:12px 14px; border:1px solid rgba(128,128,128,0.28); border-radius:8px; background:rgba(128,128,128,0.05); }
.pr-rev-thumb-col { width:132px; flex:0 0 132px; text-align:center; }
.pr-rev-thumb-box { width:132px; height:120px; display:flex; align-items:center; justify-content:center; border-radius:6px; border:1px solid rgba(128,128,128,0.22); background:rgba(128,128,128,0.09); overflow:hidden; margin-bottom:5px; }
.pr-rev-thumb-box img { max-height:116px; max-width:128px; object-fit:contain; display:block; }
.pr-rev-thumb-meta { font-size:12px; display:flex; justify-content:space-between; align-items:center; gap:6px; opacity:0.85; }
.pr-rev-body { flex:1; min-width:280px; display:flex; flex-direction:column; gap:8px; }
.pr-rev-sugg-row { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; }
.pr-rev-sugg-main { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.pr-rev-badge { display:inline-block; padding:2px 7px; border-radius:999px; font-size:12px; font-weight:600; background:rgba(128,128,128,0.18); }
.pr-rev-badge-hi { background:rgba(46,160,67,0.2); color:#2ea043; }
.pr-rev-badge-mid { background:rgba(210,153,34,0.22); color:#b07d10; }
.pr-rev-picker-row { display:flex; gap:8px; flex-wrap:wrap; align-items:flex-end; padding-top:8px; border-top:1px solid rgba(128,128,128,0.18); }
.pr-rev-field { display:flex; flex-direction:column; gap:2px; font-size:11px; }
.pr-rev-field span { opacity:0.75; }
.pr-rev-field select { max-width:12.5em; }
.pr-rev-picker-btns { display:flex; gap:6px; align-items:center; }
</style>
<div class="pr-rev-list">
<?php
    foreach ($by_resource as $resource_ref => $rows) {
        $cut_info = $cutouts_by_res[$resource_ref] ?? null;
        $res_checksum = $cut_info !== null ? (string)$cut_info['file_checksum'] : '';
        $res_boxes = $cut_info !== null ? ($cut_info['bboxes'] ?? []) : [];
        $res_bad = $bad_by_res[$resource_ref] ?? [];
        $live_idxs = [];
        foreach ($res_boxes as $idx => $b) {
            if (!in_array((int)$idx, $res_bad, true)) {
                $live_idxs[] = (int)$idx;
            }
        }
        $by_cutout = [];
        foreach ($rows as $s) {
            $rkey = $s['region_index'] !== null ? (string)(int)$s['region_index'] : 'whole';
            $by_cutout[$rkey][] = $s;
        }
        $view_url = generateURL($baseurl . '/pages/view.php', ['ref' => (int)$resource_ref]);
        $cur_cw = count($live_idxs) <= 1 ? ($colorway_by_res[$resource_ref] ?? '') : '';
        foreach ($by_cutout as $rkey => $cut_rows) {
            $row_region = $rkey === 'whole' ? null : (int)$rkey;
            $thumb_region = ($row_region !== null && isset($res_boxes[$row_region]) && !in_array($row_region, $res_bad, true))
                ? $row_region
                : ($row_region === null && count($live_idxs) === 1 ? $live_idxs[0] : null);
            $preview = get_resource_path($resource_ref, false, 'thm', false, 'jpg', true);
            if ($thumb_region !== null && $res_checksum !== '') {
                $mask_path = pr_mask_file($resource_ref, $res_checksum, $thumb_region);
                if (is_file($mask_path)) {
                    $preview = generateURL($baseurl . '/plugins/product_recognition/pages/mask.php', [
                        'ref' => $resource_ref,
                        'i' => $thumb_region,
                        'c' => substr($res_checksum, 0, 12),
                        'v' => (int)pr_quiet_read(static fn() => filemtime($mask_path)),
                    ]);
                }
            }
            $picker_id = 'pr-rev-picker-' . (int)$resource_ref . '-' . $rkey;
            $seed_region = $thumb_region ?? ($row_region ?? 0);
            $seed_box = ($thumb_region !== null && isset($res_boxes[$thumb_region])) ? $res_boxes[$thumb_region] : [];
            $can_seed_here = $bag_ready && $thumb_region !== null && $res_checksum !== '' && $seed_box !== [];
            $has_live_box = $thumb_region !== null && $res_checksum !== '' && $seed_box !== [];
            $top_model = trim((string)($cut_rows[0]['model_name'] ?? ''));
            $facet_identity = $top_model !== '' ? pr_identity_for_reference_label($top_model) : null;
            $facets = $facet_identity !== null
                ? pr_facets_from_identity($facet_identity)
                : ['family' => '', 'subclass' => '', 'subclass2' => '', 'category' => ''];
            $is_base_model = $top_model !== '' && $facets['family'] !== '' && $facets['subclass'] === '' && $facets['subclass2'] === '';
            ?>
        <div class="pr-rev-card">
            <div class="pr-rev-thumb-col">
                <a href="<?php echo escape($view_url); ?>" onclick="return ModalLoad(this, true);" class="pr-rev-thumb-box">
                    <img src="<?php echo escape($preview); ?>"
                         data-pr-review-thumb="<?php echo (int)$resource_ref; ?>"
                         data-pr-review-region="<?php echo $thumb_region !== null ? (int)$thumb_region : ''; ?>"
                         alt="" loading="lazy" />
                </a>
                <div class="pr-rev-thumb-meta">
                    <span>#<?php echo (int)$resource_ref; ?></span>
                    <a href="<?php echo escape($view_url); ?>" onclick="return ModalLoad(this, true);">
                        <?php echo escape($lang['product_recognition_recut_fix']); ?>
                    </a>
                </div>
            </div>
            <div class="pr-rev-body">
        <?php
            $bad_shown = false;
            foreach ($cut_rows as $s) {
                $ridx = $s['region_index'] !== null ? (int)$s['region_index'] : null;
                $conf_pct = (int)round(100 * (float)$s['confidence']);
                $badge_cls = $conf_pct >= 80 ? 'pr-rev-badge pr-rev-badge-hi' : ($conf_pct >= 50 ? 'pr-rev-badge pr-rev-badge-mid' : 'pr-rev-badge');
                ?>
        <div class="pr-rev-sugg-row">
            <form method="post" class="pr-rev-sugg-main">
                <?php generateFormToken("pr_review"); ?>
                <input type="hidden" name="band" value="<?php echo escape($band); ?>" />
                <input type="hidden" name="min_confidence" value="<?php echo (int)$min_percent; ?>" />
                <input type="hidden" name="suggestion" value="<?php echo (int)$s['ref']; ?>" />
                <?php if ($ridx !== null) { ?>
                <strong><?php echo escape(pr_region_label($ridx)); ?></strong>
                <?php } ?>
                <span style="font-weight:600;"><?php echo escape($s['model_name']); ?></span>
                <span class="<?php echo $badge_cls; ?>"><?php echo $conf_pct; ?>%</span>
                <button type="submit" name="action" value="accept"><?php echo escape($lang["product_recognition_accept"]); ?></button>
                <button type="submit" name="action" value="reject"><?php echo escape($lang["product_recognition_reject"]); ?></button>
            </form>
                <?php if ($has_live_box && !$bad_shown) {
                    $bad_shown = true; ?>
            <form method="post" style="display:inline-block;">
                <?php generateFormToken("pr_review"); ?>
                <input type="hidden" name="band" value="<?php echo escape($band); ?>" />
                <input type="hidden" name="min_confidence" value="<?php echo (int)$min_percent; ?>" />
                <input type="hidden" name="resource" value="<?php echo (int)$resource_ref; ?>" />
                <input type="hidden" name="region" value="<?php echo (int)$thumb_region; ?>" />
                <input type="hidden" name="file_checksum" value="<?php echo escape($res_checksum); ?>" />
                <input type="hidden" name="bbox" value="<?php echo escape(json_encode($seed_box)); ?>" />
                <button type="submit" name="action" value="cutout_bad"><?php echo escape($lang["product_recognition_recut_delete"]); ?></button>
            </form>
                <?php } ?>
        </div>
                <?php
            }
            if ($family_options !== []) {
                ?>
        <form method="post" id="<?php echo escape($picker_id); ?>" class="pr-review-picker pr-rev-picker-row">
            <?php generateFormToken("pr_review"); ?>
            <input type="hidden" name="band" value="<?php echo escape($band); ?>" />
            <input type="hidden" name="min_confidence" value="<?php echo (int)$min_percent; ?>" />
            <input type="hidden" name="resource" value="<?php echo (int)$resource_ref; ?>" />
            <input type="hidden" name="region" value="<?php echo (int)$seed_region; ?>" />
            <input type="hidden" name="sugg_region" value="<?php echo $row_region !== null ? (int)$row_region : ''; ?>" />
            <input type="hidden" name="model_text" value="<?php echo escape($top_model); ?>" />
            <?php if ($can_seed_here) { ?>
            <input type="hidden" name="file_checksum" value="<?php echo escape($res_checksum); ?>" />
            <input type="hidden" name="bbox" value="<?php echo escape(json_encode($seed_box)); ?>" />
            <?php } ?>
            <label class="pr-rev-field">
                <span><?php echo escape($lang["product_recognition_family"]); ?></span>
                <select name="family">
                    <option value=""><?php echo escape($lang["product_recognition_pick_family"]); ?></option>
                    <?php foreach ($family_options as $fam) { ?>
                    <option value="<?php echo escape($fam); ?>"<?php echo pr_fold_label($facets['family']) === pr_fold_label($fam) ? ' selected' : ''; ?>><?php echo escape($fam); ?></option>
                    <?php } ?>
                </select>
            </label>
            <label class="pr-rev-field">
                <span><?php echo escape($lang["product_recognition_subclass"]); ?></span>
                <select name="subclass"<?php echo $is_base_model ? ' data-base="1"' : ''; ?>>
                    <option value=""><?php echo escape($lang["product_recognition_pick_subclass"]); ?></option>
                    <?php if ($facets['subclass'] !== '') { ?>
                    <option value="<?php echo escape($facets['subclass']); ?>" selected><?php echo escape($facets['subclass']); ?></option>
                    <?php } ?>
                </select>
            </label>
            <label class="pr-rev-field">
                <span><?php echo escape($lang["product_recognition_subclass2"]); ?></span>
                <select name="subclass2">
                    <option value=""><?php echo escape($lang["product_recognition_pick_subclass2"]); ?></option>
                    <?php if ($facets['subclass2'] !== '') { ?>
                    <option value="<?php echo escape($facets['subclass2']); ?>" selected><?php echo escape($facets['subclass2']); ?></option>
                    <?php } ?>
                </select>
            </label>
            <label class="pr-rev-field">
                <span><?php echo escape($lang["product_recognition_colorway"]); ?></span>
                <select name="colorway_text" data-selected="<?php echo escape($cur_cw); ?>">
                    <option value=""><?php echo escape($lang["product_recognition_pick_colorway"]); ?></option>
                </select>
            </label>
            <div class="pr-rev-picker-btns">
                <button type="submit" name="action" value="catalog_apply"><?php echo escape($lang["product_recognition_apply"]); ?></button>
                <button type="submit" name="action" value="bag_save" title="<?php echo escape($lang["product_recognition_bag_save_help"]); ?>"><?php echo escape($lang["product_recognition_pin"]); ?></button>
            </div>
        </form>
                <?php
            }
            ?>
            </div>
        </div>
            <?php
        }
    }
    ?>
</div>
<?php
    if ($family_options !== []) {
        ?>
<script type="application/json" id="pr-review-facet-json"><?php
    echo json_encode($facet_catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
?></script>
<script type="application/json" id="pr-review-colorway-json"><?php
    echo json_encode($colorway_leaves, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
?></script>
<script>
(function () {
    var facetEl = document.getElementById('pr-review-facet-json');
    var facetCatalog = facetEl ? JSON.parse(facetEl.textContent) : [];
    var cwEl = document.getElementById('pr-review-colorway-json');
    var colorways = cwEl ? JSON.parse(cwEl.textContent) : [];
    colorways.sort(function (a, b) { return a.localeCompare(b, undefined, {sensitivity: 'base'}); });
    var BASE = '__base__';
    var blankSub = <?php echo json_encode($lang['product_recognition_pick_subclass']); ?>;
    var blankSub2 = <?php echo json_encode($lang['product_recognition_pick_subclass2']); ?>;
    var baseLabel = <?php echo json_encode($lang['product_recognition_base_model']); ?>;

    function fillSelect(sel, blankLabel, values, keep, baseLbl) {
        if (!sel) { return; }
        sel.innerHTML = '';
        var blank = document.createElement('option');
        blank.value = '';
        blank.textContent = blankLabel;
        sel.appendChild(blank);
        var seen = {};
        if (baseLbl) {
            var b = document.createElement('option');
            b.value = BASE;
            b.textContent = baseLbl;
            sel.appendChild(b);
            seen[BASE] = true;
        }
        values.forEach(function (v) {
            if (!v || seen[v]) { return; }
            seen[v] = true;
            var o = document.createElement('option');
            o.value = v;
            o.textContent = v;
            sel.appendChild(o);
        });
        if (keep && seen[keep]) { sel.value = keep; }
    }

    function syncModel(form) {
        var fam = form.querySelector('[name=family]');
        var sub = form.querySelector('[name=subclass]');
        var sub2 = form.querySelector('[name=subclass2]');
        var hidden = form.querySelector('[name=model_text]');
        if (!fam || !hidden) { return; }
        var fv = fam.value, picked = sub ? sub.value : '';
        var sv = picked === BASE ? '' : picked, s2v = sub2 ? sub2.value : '';
        var match = null;
        facetCatalog.forEach(function (row) {
            if (match || row.family !== fv) { return; }
            if ((row.subclass || '') === sv && (row.subclass2 || '') === s2v) { match = row; }
        });
        hidden.value = (picked === '' && s2v === '') ? '' : (match ? match.name : '');
    }

    function fillFacets(form, resetSub, onLoad) {
        var fam = form.querySelector('[name=family]');
        var sub = form.querySelector('[name=subclass]');
        var sub2 = form.querySelector('[name=subclass2]');
        if (!fam || !sub) { return; }
        var subs = onLoad && sub.value && sub.value !== BASE ? [sub.value] : [];
        var sub2s = onLoad && sub2 && sub2.value ? [sub2.value] : [];
        var hasBase = false;
        facetCatalog.forEach(function (row) {
            if (row.family !== fam.value) { return; }
            if (row.subclass) { subs.push(row.subclass); }
            else if (!row.subclass2) { hasBase = true; }
            if (!resetSub && sub.value !== '' && row.subclass !== (sub.value === BASE ? '' : sub.value)) { return; }
            if (row.subclass2) { sub2s.push(row.subclass2); }
        });
        var keepSub = resetSub ? '' : ((onLoad && hasBase && sub.getAttribute('data-base') === '1') ? BASE : sub.value);
        fillSelect(sub, blankSub, subs, keepSub, hasBase ? baseLabel : '');
        fillSelect(sub2, blankSub2, sub2s, resetSub ? '' : (sub2 ? sub2.value : ''), '');
        if (!onLoad) { syncModel(form); }
    }

    document.querySelectorAll('form.pr-review-picker').forEach(function (form) {
        var cwSel = form.querySelector('[name=colorway_text]');
        if (cwSel) {
            var initCw = cwSel.getAttribute('data-selected') || '';
            var seenCw = {};
            colorways.forEach(function (c) {
                seenCw[c] = true;
                var o = document.createElement('option');
                o.value = c;
                o.textContent = c;
                cwSel.appendChild(o);
            });
            if (initCw && !seenCw[initCw]) {
                var extra = document.createElement('option');
                extra.value = initCw;
                extra.textContent = initCw;
                cwSel.appendChild(extra);
            }
            if (initCw) { cwSel.value = initCw; }
        }
        var fam = form.querySelector('[name=family]');
        var sub = form.querySelector('[name=subclass]');
        var sub2 = form.querySelector('[name=subclass2]');
        if (fam) { fam.addEventListener('change', function () { fillFacets(form, true, false); }); }
        if (sub) { sub.addEventListener('change', function () { fillFacets(form, false, false); }); }
        if (sub2) { sub2.addEventListener('change', function () { syncModel(form); }); }
        fillFacets(form, false, true);
    });
})();
</script>
        <?php
    }
}
} ?>
</div>
<?php include "../../../include/footer.php";
