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

$tab = getval('tab', '') === 'bags' ? 'bags' : '';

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
            $pin_node = pr_bind_catalog_model($pin_model, $leaves);
            if ($pin_model !== '' || $pin_cw !== '') {
                pr_apply_catalog_pick($resource, $pin_model, $pin_cw, (int)$userref, pr_catalog_picker_rows(), '', $pin_region);
            }
            $pin_res = $pin_node !== null ? pr_operator_pin($resource, (int)$pin_node, (int)$userref, $pin_region) : 'none';
            if ($pin_cw !== '' && $pin_cs !== '' && $pin_box !== '' && pr_bag_enabled()) {
                $status = 'seed_' . pr_bag_save_tag($resource, $pin_region, $pin_model, $pin_cw, (int)$userref, $pin_cs, $pin_box);
            } else {
                $pin_map = [
                    'pinned' => 'ref_pinned',
                    'kept' => 'ref_kept',
                    'need_cutout' => 'ref_need_cutout',
                    'none' => 'ref_need_model',
                ];
                $status = $pin_map[$pin_res] ?? 'ref_failed';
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
$suggestions = $tab === 'bags' ? [] : pr_open_suggestions(100, $band_min, $band_max);
$by_resource = [];
foreach ($suggestions as $s) {
    $by_resource[(int)$s['resource']][] = $s;
}
$resource_ids = array_keys($by_resource);
$cutouts_by_res = ($tab !== 'bags' && $resource_ids !== []) ? pr_bag_current_cutouts($resource_ids) : [];
$bad_by_res = ($tab !== 'bags' && $resource_ids !== []) ? pr_cutout_bad_map($resource_ids) : [];
$bag_ready = $tab !== 'bags' && pr_bag_enabled();
$facet_catalog = $tab === 'bags' ? [] : pr_facet_catalog();
$colorway_field = (int)($product_recognition_colorway_field ?? 0);
$colorway_leaves = ($tab === 'bags' || $colorway_field <= 0) ? [] : array_values(pr_field_leaves($colorway_field));
$family_options = ($tab !== 'bags' && pr_load_identity_grammar() && function_exists('product_family_values'))
    ? product_family_values()
    : ($tab === 'bags' ? [] : array_values(pr_leaf_models()));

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
    <?php if ($tab === 'bags') { ?>
    <a href="<?php echo escape(generateURL($filter_url)); ?>"><?php echo escape($lang["product_recognition_review"]); ?></a>
    | <strong><?php echo escape($lang["product_recognition_bag_tab"]); ?></strong>
    <?php } else { ?>
    <strong><?php echo escape($lang["product_recognition_review"]); ?></strong>
    | <a href="<?php echo escape(generateURL($filter_url, ['tab' => 'bags'])); ?>"><?php echo escape($lang["product_recognition_bag_tab"]); ?></a>
    <?php } ?>
</p>
<?php if ($tab === 'bags') {
    pr_bag_render_review();
} else { ?>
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
<?php } else {
    $first = true;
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
        foreach ($by_cutout as $rkey => $cut_rows) {
            if (!$first) {
                echo "<hr />";
            }
            $first = false;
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
            ?>
        <div class="ListviewStyle" style="padding:8px 0;">
        <div style="display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap;">
            <div>
                <a href="<?php echo escape($view_url); ?>" onclick="return ModalLoad(this, true);">
                    <img src="<?php echo escape($preview); ?>"
                         data-pr-review-thumb="<?php echo (int)$resource_ref; ?>"
                         data-pr-review-region="<?php echo $thumb_region !== null ? (int)$thumb_region : ''; ?>"
                         style="max-height:120px;max-width:140px;display:block;" alt="" loading="lazy" />
                </a>
                <a href="<?php echo escape($view_url); ?>" onclick="return ModalLoad(this, true);" style="font-size:12px;">
                    <?php echo escape($lang['product_recognition_recut_fix']); ?>
                </a>
            </div>
            <div style="flex:1;min-width:260px;">
        <?php
            $bad_shown = false;
            foreach ($cut_rows as $s) {
                $ridx = $s['region_index'] !== null ? (int)$s['region_index'] : null;
                ?>
        <div style="margin-bottom:4px;">
        <form method="post" style="display:inline-block; margin-right:0.8em;">
            <?php generateFormToken("pr_review"); ?>
            <input type="hidden" name="band" value="<?php echo escape($band); ?>" />
            <input type="hidden" name="min_confidence" value="<?php echo (int)$min_percent; ?>" />
            <input type="hidden" name="suggestion" value="<?php echo (int)$s['ref']; ?>" />
            <?php if ($ridx !== null) { ?>
            <strong><?php echo escape(pr_region_label($ridx)); ?></strong>
            <?php } ?>
            <span><?php echo escape($s['model_name']); ?></span>
            <span>&nbsp;<?php echo escape($lang["product_recognition_confidence"]); ?>
                  <?php echo sprintf('%.0f%%', 100 * (float)$s['confidence']); ?></span>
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
        <form method="post" id="<?php echo escape($picker_id); ?>" class="pr-review-picker" style="margin-top:0.5em;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <?php generateFormToken("pr_review"); ?>
            <input type="hidden" name="band" value="<?php echo escape($band); ?>" />
            <input type="hidden" name="min_confidence" value="<?php echo (int)$min_percent; ?>" />
            <input type="hidden" name="resource" value="<?php echo (int)$resource_ref; ?>" />
            <input type="hidden" name="region" value="<?php echo (int)$seed_region; ?>" />
            <input type="hidden" name="model_text" value="" />
            <?php if ($can_seed_here) { ?>
            <input type="hidden" name="file_checksum" value="<?php echo escape($res_checksum); ?>" />
            <input type="hidden" name="bbox" value="<?php echo escape(json_encode($seed_box)); ?>" />
            <?php } ?>
            <select name="family" style="max-width:11em;">
                <option value=""><?php echo escape($lang["product_recognition_pick_family"]); ?></option>
                <?php foreach ($family_options as $fam) { ?>
                <option value="<?php echo escape($fam); ?>"><?php echo escape($fam); ?></option>
                <?php } ?>
            </select>
            <select name="subclass" style="max-width:11em;">
                <option value=""><?php echo escape($lang["product_recognition_pick_subclass"]); ?></option>
            </select>
            <select name="subclass2" style="max-width:11em;">
                <option value=""><?php echo escape($lang["product_recognition_pick_subclass2"]); ?></option>
            </select>
            <select name="colorway_text" style="max-width:12em;">
                <option value=""><?php echo escape($lang["product_recognition_pick_colorway"]); ?></option>
            </select>
            <button type="submit" name="action" value="catalog_apply"><?php echo escape($lang["product_recognition_apply"]); ?></button>
            <button type="submit" name="action" value="bag_save" title="<?php echo escape($lang["product_recognition_bag_save_help"]); ?>"><?php echo escape($lang["product_recognition_pin"]); ?></button>
        </form>
                <?php
            }
            ?>
            </div>
        </div>
        </div>
            <?php
        }
    }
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

    function fillFacets(form, resetSub) {
        var fam = form.querySelector('[name=family]');
        var sub = form.querySelector('[name=subclass]');
        var sub2 = form.querySelector('[name=subclass2]');
        if (!fam || !sub) { return; }
        var subs = [], sub2s = [], hasBase = false;
        facetCatalog.forEach(function (row) {
            if (row.family !== fam.value) { return; }
            if (row.subclass) { subs.push(row.subclass); }
            else if (!row.subclass2) { hasBase = true; }
            if (!resetSub && sub.value !== '' && row.subclass !== (sub.value === BASE ? '' : sub.value)) { return; }
            if (row.subclass2) { sub2s.push(row.subclass2); }
        });
        fillSelect(sub, blankSub, subs, resetSub ? '' : sub.value, hasBase ? baseLabel : '');
        fillSelect(sub2, blankSub2, sub2s, resetSub ? '' : (sub2 ? sub2.value : ''), '');
        syncModel(form);
    }

    document.querySelectorAll('form.pr-review-picker').forEach(function (form) {
        var cwSel = form.querySelector('[name=colorway_text]');
        if (cwSel) {
            colorways.forEach(function (c) {
                var o = document.createElement('option');
                o.value = c;
                o.textContent = c;
                cwSel.appendChild(o);
            });
        }
        var fam = form.querySelector('[name=family]');
        var sub = form.querySelector('[name=subclass]');
        var sub2 = form.querySelector('[name=subclass2]');
        if (fam) { fam.addEventListener('change', function () { fillFacets(form, true); }); }
        if (sub) { sub.addEventListener('change', function () { fillFacets(form, false); }); }
        if (sub2) { sub2.addEventListener('change', function () { syncModel(form); }); }
    });
})();
</script>
        <?php
    }
}
} ?>
</div>
<?php include "../../../include/footer.php";
