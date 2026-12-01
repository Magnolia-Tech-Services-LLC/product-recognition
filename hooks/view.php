<?php
/**
 * The inside of one Fix cutout block: the preview with a drawing layer, the buttons and a status line.
 * region -1 is the photo-level "add a missing cutout" block (no Bad toggle, no current box).
 *
 * @param array<int,float> $box the cutout box the person is looking at (empty when adding)
 */
if (!function_exists('pr_view_fix_controls')) {
    function pr_view_fix_controls(int $region, string $pre_url, array $box, string $checksum, int $ref, array $lang, bool $can_bad, bool $can_delete = false, string $thumb_url = ''): void
    {
        ?>
        <form class="pr-fix-form" onsubmit="return false;">
            <?php generateFormToken('pr_cutout_edit'); ?>
            <input type="hidden" name="resource" value="<?php echo $ref; ?>" />
            <input type="hidden" name="region" value="<?php echo $region; ?>" />
            <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
            <input type="hidden" name="bbox" value="<?php echo escape(json_encode($box)); ?>" />
            <p><?php echo escape($lang['product_recognition_recut_help']); ?></p>
            <div class="pr-fix-modes" style="margin:4px 0 6px;display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="pr-fix-mode" data-mode="include" aria-pressed="true" style="font-weight:bold;border:2px solid #1a9d3c;">
                    <?php echo escape($lang['product_recognition_recut_mode_include']); ?>
                </button>
                <button type="button" class="pr-fix-mode" data-mode="exclude" aria-pressed="false" style="border:1px solid #999;">
                    <?php echo escape($lang['product_recognition_recut_mode_exclude']); ?>
                </button>
            </div>
            <div style="display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;">
                <div class="pr-fix-stage" style="position:relative;display:inline-block;max-width:100%;">
                    <img class="pr-fix-img" src="<?php echo escape($pre_url); ?>" alt="" draggable="false"
                         style="display:block;max-width:100%;height:auto;user-select:none;-webkit-user-select:none;" />
                    <canvas class="pr-fix-canvas" tabindex="-1"
                            style="position:absolute;left:0;top:0;width:100%;height:100%;touch-action:none;cursor:crosshair;"></canvas>
                </div>
                <?php if ($region >= 0 && $thumb_url !== '') { ?>
                <div style="min-width:110px;max-width:180px;">
                    <div style="font-size:11px;opacity:0.8;margin-bottom:4px;"><?php echo escape($lang['product_recognition_recut_preview_label']); ?></div>
                    <img class="pr-fix-result" src="<?php echo escape($thumb_url); ?>" alt=""
                         style="display:block;max-width:160px;max-height:180px;height:auto;background:repeating-conic-gradient(#ddd 0% 25%, #fff 0% 50%) 50% / 12px 12px;border:1px solid #ccc;" />
                </div>
                <?php } ?>
            </div>
            <div style="margin-top:6px;">
                <button type="button" class="pr-fix-go"><?php echo escape($lang['product_recognition_recut_go']); ?></button>
                <button type="button" class="pr-fix-clear"><?php echo escape($lang['product_recognition_recut_clear']); ?></button>
                <?php if ($can_delete) { ?>
                <button type="button" class="pr-fix-delete"><?php echo escape($lang['product_recognition_recut_delete']); ?></button>
                <?php } elseif ($can_bad) { ?>
                <button type="button" class="pr-fix-bad"><?php echo escape($lang['product_recognition_recut_delete']); ?></button>
                <?php } ?>
            </div>
            <div class="pr-fix-msg" role="status" aria-live="polite"></div>
        </form>
        <?php
    }
}

/**
 * Faces-style panel on view.php: a masked cutout when we have a region, otherwise
 * the preview plus Model / Colorway / Collaboration pickers.
 *
 * @return bool false so later custom panels still render
 */
function HookProduct_recognitionViewCustompanels()
{
    global $lang, $ref, $baseurl, $k, $product_recognition_colorway_field, $modal;

    include_once dirname(__FILE__, 2) . '/include/product_recognition_functions.php';
    $product_recognition_field = pr_product_field();

    if (!pr_is_configured()) {
        return false;
    }

    $rows = pr_view_product_rows((int)$ref);
    if ($rows === []) {
        return false;
    }

    $resource = get_resource_data($ref);
    if ($resource === false) {
        return false;
    }
    $checksum = (string)$resource['file_checksum'];
    $in_modal = !empty($modal) || IsModal();
    $post_js = $in_modal ? 'ModalPost' : 'CentralSpacePost';

    $can_decide = checkperm('product_recognition_accept') && empty($k);
    $review = $baseurl . '/plugins/product_recognition/pages/review.php';
    $apply = $baseurl . '/plugins/product_recognition/pages/apply.php';
    $pin = $baseurl . '/plugins/product_recognition/pages/pin.php';
    $find = $baseurl . '/plugins/product_recognition/pages/find.php';
    # The seed form and the match buttons only for a photo that is live (not deleted, not pending): its
    # cutouts are then known to pr_bag_current_cutouts, which leaves any other state out.
    $bag_cuts = ($can_decide && pr_bag_enabled()) ? (pr_bag_current_cutouts([(int)$ref])[(int)$ref] ?? null) : null;
    $bag_live = $bag_cuts !== null;
    $bag_panel = $bag_live ? pr_bag_panel_state((int)$ref, $checksum) : [];
    $bag_boxes = $bag_cuts['bboxes'] ?? [];
    $bag_status = getval('pr_bag', '');
    # Fix cutout needs only the accept permission and a live photo with stored regions (not the bag feature).
    $fix_cuts = $can_decide ? (pr_bag_current_cutouts([(int)$ref])[(int)$ref] ?? null) : null;
    # pr_bag_current_cutouts gives bboxes=[] both for "no region row / stale stamp" and for a real row of zero
    # boxes. A recut needs the row (pr_cutout_edit_live answers "changed" without it), so the Fix and Add
    # controls show only for a photo with a current-stamp row. A current row of zero boxes keeps the Add
    # control (nothing found is exactly when a person adds the missing cutout) and shows no per-cutout fix.
    $fix_live = $fix_cuts !== null && pr_region_row_is_current(
        ps_query('SELECT bbox, checksum FROM product_region WHERE resource = ?', ['i', (int)$ref]),
        $checksum
    );
    $fix_boxes = $fix_cuts['bboxes'] ?? [];
    $bad_idx = $fix_live ? (pr_cutout_bad_map([(int)$ref])[(int)$ref] ?? []) : [];
    $fix_prompts = [];
    $fix_added = [];
    if ($fix_live) {
        $fix_edits = pr_cutout_edits_load((int)$ref, $checksum, false);
        foreach (pr_cutout_edit_bind($fix_edits, $fix_boxes) as $fix_e => $fix_r) {
            if ($fix_edits[$fix_e]['origin_bbox'] === null) {
                $fix_added[$fix_r] = true;
            }
            $fix_p = ($fix_edits[$fix_e]['prompt'] ?? null) !== null ? json_decode((string)$fix_edits[$fix_e]['prompt'], true) : null;
            if (is_array($fix_p)) {
                $fix_prompts[$fix_r] = $fix_p;
            }
        }
    }
    $fix_url = $baseurl . '/plugins/product_recognition/pages/recut.php';
    $fix_pre = get_resource_path((int)$ref, false, 'pre', false, 'jpg');
    $catalog = $can_decide ? pr_catalog_picker_rows() : [];
    $catalog_empty = $can_decide && $catalog === [];
    # Model options = field leaves (native vocabulary), not sheet-literal catalog strings.
    $model_names = $can_decide ? array_values(pr_leaf_models()) : [];
    natcasesort($model_names);
    $model_names = array_values($model_names);
    $family_options = ($can_decide && pr_load_identity_grammar() && function_exists('product_family_values'))
        ? product_family_values()
        : $model_names;
    $colorway_field = (int)($product_recognition_colorway_field ?? 0);
    $colorway_leaves = ($can_decide && $colorway_field > 0)
        ? array_values(pr_field_leaves($colorway_field))
        : [];
    natcasesort($colorway_leaves);
    $colorway_leaves = array_values($colorway_leaves);
    $tagged_model = implode(', ', pr_field_leaf_names((int)$ref, (int)$product_recognition_field));
    $tagged_colorway = $colorway_field > 0
        ? implode(', ', pr_field_leaf_names((int)$ref, $colorway_field))
        : '';
    $ref_row = pr_reference_row((int)$ref);
    $ref_status = $ref_row['status'] ?? '';
    $region_count = count($rows);
    $can_pin_cutout = $region_count === 1 && empty($rows[0]['fallback']);
    $apply_status = getval('pr_apply', '');
    $find_status = getval('pr_find', '');
    $review_status = getval('pr_review', '');
    $ref_action_status = getval('pr_ref', '');
    ?>
    <div class="RecordBox pr-panel" data-pr-resource="<?php echo (int)$ref; ?>"
         data-pr-view-url="<?php echo escape(generateURL($baseurl . '/pages/view.php', ['ref' => (int)$ref])); ?>"
         data-pr-in-modal="<?php echo $in_modal ? '1' : '0'; ?>">
        <div class="RecordPanel">
            <div class="Title"><?php echo escape($lang['product_recognition_detected']); ?></div>
            <?php
            $notices = [
                'applied' => 'product_recognition_apply_applied',
                'model' => 'product_recognition_apply_model',
                'colorway' => 'product_recognition_apply_colorway',
                'collab' => 'product_recognition_apply_collab',
                'family' => 'product_recognition_apply_family',
                'family_applied' => 'product_recognition_apply_family_applied',
                'nomatch' => 'product_recognition_apply_nomatch',
                'nomatch_applied' => 'product_recognition_apply_nomatch_applied',
                'kept' => 'product_recognition_apply_kept',
                'none' => 'product_recognition_apply_none',
                'multi' => 'product_recognition_apply_multi',
            ];
            $review_notices = [
                'accepted' => 'product_recognition_review_accepted',
                'rejected' => 'product_recognition_review_rejected',
                'tagged' => 'product_recognition_review_tagged',
                'keep' => 'product_recognition_review_keep',
                'denied' => 'product_recognition_review_denied',
                'gone' => 'product_recognition_review_gone',
                'failed' => 'product_recognition_review_failed',
                'bag_applied' => 'product_recognition_bag_applied',
                'bag_applied_identity' => 'product_recognition_bag_applied_identity',
                'bag_rejected' => 'product_recognition_bag_rejected',
                'bag_blocked' => 'product_recognition_bag_blocked',
                'bag_denied' => 'product_recognition_review_denied',
                'bag_gone' => 'product_recognition_review_gone',
                'bag_failed' => 'product_recognition_review_failed',
            ];
            $bag_notices = [
                'saved' => 'product_recognition_bag_saved',
                'denied' => 'product_recognition_review_denied',
                'need_product' => 'product_recognition_bag_need_product',
                'need_colorway' => 'product_recognition_bag_need_colorway',
                'need_cutout' => 'product_recognition_bag_need_cutout',
                'bad_cutout' => 'product_recognition_bag_bad_cutout',
                'no_tables' => 'product_recognition_bag_no_tables',
                'failed' => 'product_recognition_ref_failed',
            ];
            $ref_notices = [
                'pinned' => 'product_recognition_ref_pinned_ok',
                'kept' => 'product_recognition_ref_kept',
                'excluded' => 'product_recognition_ref_excluded_ok',
                'unpinned' => 'product_recognition_ref_unpinned_ok',
                'need_cutout' => 'product_recognition_ref_need_cutout',
                'need_model' => 'product_recognition_ref_need_model',
                'denied' => 'product_recognition_ref_denied',
                'gone' => 'product_recognition_ref_gone',
                'failed' => 'product_recognition_ref_failed',
            ];
            if (isset($notices[$apply_status])) {
                echo '<p>' . escape($lang[$notices[$apply_status]]) . '</p>';
            }
            if (isset($review_notices[$review_status])) {
                echo '<p>' . escape($lang[$review_notices[$review_status]]) . '</p>';
            }
            if (isset($bag_notices[$bag_status])) {
                echo '<p>' . escape($lang[$bag_notices[$bag_status]]) . '</p>';
            }
            if (isset($ref_notices[$ref_action_status])) {
                echo '<p>' . escape($lang[$ref_notices[$ref_action_status]]) . '</p>';
            }
            if ($find_status === 'empty') {
                echo '<p>' . escape($lang['product_recognition_find_empty']) . '</p>';
            }
            if ($catalog_empty) {
                echo '<p>' . escape($lang['product_recognition_catalog_empty']) . '</p>';
            }
            $ref_name = '';
            if ($ref_row !== null) {
                $ref_name = (string)ps_value(
                    "SELECT name AS value FROM node WHERE ref = ?",
                    array("i", (int)$ref_row['model_node']),
                    ''
                );
            }
            $ref_label = match ($ref_status) {
                'pinned' => $ref_name !== ''
                    ? sprintf($lang['product_recognition_ref_pinned_as'], $ref_name)
                    : $lang['product_recognition_ref_pinned'],
                'derived' => $ref_name !== ''
                    ? sprintf($lang['product_recognition_ref_derived_as'], $ref_name)
                    : $lang['product_recognition_ref_derived'],
                'excluded' => $lang['product_recognition_ref_excluded'],
                'orphaned' => $lang['product_recognition_ref_orphaned'],
                default => $lang['product_recognition_ref_none'],
            };
            echo '<p><strong>' . escape($lang['product_recognition_ref_status']) . ':</strong> '
                . escape($ref_label) . '</p>';
            ?>
            <div class="Listview">
                <table class="ListviewStyle">
                    <tr>
                        <th><?php echo escape($lang['product_recognition_detected_product']); ?></th>
                        <th><?php echo escape($lang['product_recognition_family']); ?></th>
                        <th><?php echo escape($lang['product_recognition_subclass']); ?></th>
                        <th><?php echo escape($lang['product_recognition_subclass2']); ?></th>
                    </tr>
                    <?php $deleted_rows = [];
                    foreach ($rows as $row) {
                        $mask = pr_mask_file((int)$ref, $checksum, (int)$row['region']);
                        $has_mask = file_exists($mask);
                        if (!$has_mask && empty($row['fallback'])) {
                            continue;
                        }
                        if ($has_mask) {
                            $mask_params = [
                                'ref' => (int)$ref,
                                'i' => (int)$row['region'],
                                'c' => substr($checksum, 0, 12),
                                'v' => (int)pr_quiet_read(static fn() => filemtime($mask)),
                            ];
                            if (!empty($k)) {
                                $mask_params['k'] = $k;
                            }
                            $thumb_url = generateURL(
                                $baseurl . '/plugins/product_recognition/pages/mask.php',
                                $mask_params
                            );
                        } else {
                            $thumb_url = get_resource_path((int)$ref, false, 'pre', false, 'jpg');
                        }
                        # Unresolved: the vote settled a family only. No Name to post.
                        $row_model_text = ($row['name_resolved'] ?? true) ? (string)$row['model_name'] : '';
                        $pre = pr_picker_preselect(
                            $row_model_text,
                            (string)$row['colorway'] !== '' ? (string)$row['colorway'] : $tagged_colorway,
                            $catalog
                        );
                        if ($pre['colorway_text'] === '' && $tagged_colorway !== '') {
                            $pre['colorway_text'] = $tagged_colorway;
                        }
                        # Prefer a colorway leaf when tagged is comma-joined.
                        if (str_contains($pre['colorway_text'], ',')) {
                            $cw_parts = preg_split('/\s*,\s*/', $pre['colorway_text']) ?: [];
                            $pre['colorway_text'] = (string)($cw_parts[0] ?? '');
                        }
                        # On a photo with several cutouts the photo-level product and colorway belong to no one bag. The seed
                        # form starts from this cutout's seed, else what was detected for
                        # it. The Apply form, its facets and the picker's colorway select stay as they were (that default is not this feature's).
                        $bag_pre = $pre;
                        if ($region_count > 1 && $bag_live && empty($row['fallback'])) {
                            $bag_seed_here = ($bag_panel[(int)$row['region']] ?? ['seed' => null])['seed'];
                            $bag_pre = $bag_seed_here !== null
                                ? ['sku' => '', 'model_text' => (string)$bag_seed_here['product'], 'colorway_text' => (string)$bag_seed_here['colorway']]
                                : pr_picker_preselect($row_model_text, (string)$row['colorway'], $catalog);
                            if (str_contains((string)$bag_pre['colorway_text'], ',')) {
                                $bag_pre['colorway_text'] = (string)(preg_split('/\s*,\s*/', (string)$bag_pre['colorway_text'])[0] ?? '');
                            }
                        }
                        $picker_id = 'pr-picker-' . (int)$ref . '-' . (int)$row['region'];
                        $is_bad = in_array((int)$row['region'], $bad_idx, true);
                        if ($is_bad && empty($row['fallback'])) {
                            $deleted_rows[] = [
                                'region' => (int)$row['region'],
                                'thumb_url' => $thumb_url,
                                'box' => $fix_boxes[(int)$row['region']] ?? [],
                            ];
                            continue;
                        }
                        $confidence_html = $row['confidence'] !== null
                            ? escape(sprintf('%.0f%%', 100 * (float)$row['confidence']))
                            : escape($lang['product_recognition_from_tag']);
                        $facet_identity = pr_identity_for_reference_label((string)$row['model_name']);
                        $facets = $facet_identity !== null
                            ? pr_facets_from_identity($facet_identity)
                            : [
                                'family' => (string)($row['family'] ?? ''),
                                'subclass' => (string)($row['subclass'] ?? ''),
                                'subclass2' => (string)($row['subclass2'] ?? ''),
                                'category' => '',
                            ];
                        if ($facets['family'] === '' && !empty($row['family'])) {
                            $facets['family'] = (string)$row['family'];
                            $facets['subclass'] = (string)($row['subclass'] ?? '');
                            $facets['subclass2'] = (string)($row['subclass2'] ?? '');
                        }
                    ?>
                    <tr>
                        <td rowspan="2">
                            <img src="<?php echo escape($thumb_url); ?>" data-pr-thumb="<?php echo (int)$row['region']; ?>"
                                 alt="<?php echo escape($row['product']); ?>"
                                 style="max-width:200px;max-height:200px;display:block;" />
                            <?php if ($facets['category'] !== '') { ?>
                            <div><?php echo escape($facets['category']); ?></div>
                            <?php } ?>
                        </td>
                        <?php if ($can_decide && $model_names !== []) { ?>
                        <td>
                            <form id="<?php echo escape($picker_id); ?>" method="post"
                                  action="<?php echo escape($apply); ?>" class="pr-picker"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_catalog_apply'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo (int)$row['region']; ?>" />
                                <input type="hidden" name="model_text"
                                       value="<?php echo escape($row_model_text); ?>"
                                       data-initial="<?php echo escape($row_model_text); ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <select name="family" style="max-width:12em;"
                                        title="<?php echo escape($lang['product_recognition_family']); ?>">
                                    <option value=""><?php echo escape($lang['product_recognition_pick_family']); ?></option>
                                    <?php foreach ($family_options as $family_name) { ?>
                                    <option value="<?php echo escape($family_name); ?>"
                                        <?php echo pr_fold_label($facets['family']) === pr_fold_label($family_name) ? ' selected' : ''; ?>>
                                        <?php echo escape($family_name); ?>
                                    </option>
                                    <?php } ?>
                                </select>
                            </form>
                        </td>
                        <td>
                            <select form="<?php echo escape($picker_id); ?>" name="subclass" style="max-width:12em;"
                                    <?php echo ($row_model_text !== '' && $facets['family'] !== '' && $facets['subclass'] === '' && $facets['subclass2'] === '') ? 'data-base="1"' : ''; ?>
                                    title="<?php echo escape($lang['product_recognition_subclass']); ?>">
                                <option value=""><?php echo escape($lang['product_recognition_pick_subclass']); ?></option>
                                <?php if ($facets['subclass'] !== '') { ?>
                                <option value="<?php echo escape($facets['subclass']); ?>" selected>
                                    <?php echo escape($facets['subclass']); ?>
                                </option>
                                <?php } ?>
                            </select>
                        </td>
                        <td>
                            <select form="<?php echo escape($picker_id); ?>" name="subclass2" style="max-width:12em;"
                                    title="<?php echo escape($lang['product_recognition_subclass2']); ?>">
                                <option value=""><?php echo escape($lang['product_recognition_pick_subclass2']); ?></option>
                                <?php if ($facets['subclass2'] !== '') { ?>
                                <option value="<?php echo escape($facets['subclass2']); ?>" selected>
                                    <?php echo escape($facets['subclass2']); ?>
                                </option>
                                <?php } ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <select form="<?php echo escape($picker_id); ?>" name="colorway_text"
                                    data-initial="<?php echo escape($pre['colorway_text']); ?>"
                                    style="max-width:12em;"
                                    title="<?php echo escape($lang['product_recognition_colorway']); ?>">
                                <option value=""><?php echo escape($lang['product_recognition_pick_colorway']); ?></option>
                                <?php
                                $seen_cw = [];
                                foreach ($colorway_leaves as $cw_name) {
                                    $cw_name = trim((string)$cw_name);
                                    if ($cw_name === '' || isset($seen_cw[$cw_name])) {
                                        continue;
                                    }
                                    $seen_cw[$cw_name] = true;
                                    ?>
                                <option value="<?php echo escape($cw_name); ?>"
                                    <?php echo $pre['colorway_text'] === $cw_name ? ' selected' : ''; ?>>
                                    <?php echo escape($cw_name); ?>
                                </option>
                                    <?php
                                }
                                if ($pre['colorway_text'] !== '' && !isset($seen_cw[$pre['colorway_text']])) {
                                    ?>
                                <option value="<?php echo escape($pre['colorway_text']); ?>" selected>
                                    <?php echo escape($pre['colorway_text']); ?>
                                </option>
                                    <?php
                                }
                                ?>
                            </select>
                        </td>
                        <td><?php echo $confidence_html; ?></td>
                        <td>
                            <button form="<?php echo escape($picker_id); ?>" type="submit">
                                <?php echo escape($lang['product_recognition_apply']); ?>
                            </button>
                            <?php
                            $bag_here = (empty($row['fallback']) && $bag_live && !$is_bad)
                                ? ($bag_panel[(int)$row['region']] ?? ['seed' => null, 'match' => null])
                                : ['seed' => null, 'match' => null];
                            $can_seed_pin = empty($row['fallback']) && $bag_live && !$is_bad;
                            if ($can_pin_cutout || $can_seed_pin) { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" class="pr-pin"
                                  data-region="<?php echo (int)$row['region']; ?>"
                                  style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo (int)$row['region']; ?>" />
                                <input type="hidden" name="pr_action" value="pin" />
                                <?php if ($can_seed_pin) { ?>
                                <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
                                <input type="hidden" name="bbox" value="<?php echo escape(json_encode($bag_boxes[(int)$row['region']] ?? [])); ?>" />
                                <?php } ?>
                                <input type="hidden" name="model_text"
                                       id="<?php echo escape($picker_id); ?>-pin-model"
                                       <?php echo $region_count > 1 ? 'data-keep-seed="1"' : ''; ?>
                                       value="<?php echo escape($can_seed_pin ? $bag_pre['model_text'] : ($pre['model_text'] !== '' ? $pre['model_text'] : $tagged_model)); ?>" />
                                <input type="hidden" name="colorway_text"
                                       id="<?php echo escape($picker_id); ?>-pin-colorway"
                                       value="<?php echo escape($can_seed_pin ? $bag_pre['colorway_text'] : $pre['colorway_text']); ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit" title="<?php echo escape($lang['product_recognition_bag_save_help']); ?>"><?php echo escape($lang['product_recognition_pin']); ?></button>
                            </form>
                            <?php } ?>
                            <?php if ($ref_status === 'pinned' || $bag_here['seed'] !== null) { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" class="pr-unpin" data-region="<?php echo (int)$row['region']; ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo (int)$row['region']; ?>" />
                                <input type="hidden" name="pr_action" value="unpin" />
                                <?php if ($can_seed_pin) { ?>
                                <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
                                <input type="hidden" name="bbox" value="<?php echo escape(json_encode($bag_boxes[(int)$row['region']] ?? [])); ?>" />
                                <?php } ?>
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_unpin']); ?></button>
                            </form>
                            <?php } ?>
                            <?php if ($ref_status === 'pinned' || $ref_status === 'derived') { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="pr_action" value="exclude" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_exclude']); ?></button>
                            </form>
                            <?php } ?>
                            <form method="get" action="<?php echo escape($find); ?>" class="pr-find"
                                  style="display:inline;">
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="family"
                                       value="<?php echo escape($facets['family']); ?>" />
                                <input type="hidden" name="subclass"
                                       value="<?php echo escape($facets['subclass']); ?>" />
                                <input type="hidden" name="subclass2"
                                       value="<?php echo escape($facets['subclass2']); ?>" />
                                <input type="hidden" name="colorway_text"
                                       value="<?php echo escape($pre['colorway_text']); ?>" />
                                <input type="hidden" name="model_text"
                                       id="<?php echo escape($picker_id); ?>-find-model"
                                       value="<?php echo escape($pre['model_text']); ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_find_other']); ?></button>
                            </form>
                            <span class="pr-bag-ui" data-region="<?php echo (int)$row['region']; ?>">
                            <?php if (empty($row['fallback']) && $bag_live && !$is_bad) { ?>
                            <?php if ($bag_here['seed'] !== null) { ?>
                            <div><?php echo escape(sprintf($lang['product_recognition_bag_is_seed'],
                                $bag_here['seed']['product'], $bag_here['seed']['colorway'])); ?></div>
                            <?php } ?>
                            <?php if ($bag_here['match'] !== null) { ?>
                            <span><?php echo escape(sprintf($lang['product_recognition_bag_found'],
                                $bag_here['match']['product'] !== '' ? $bag_here['match']['product'] : $lang['product_recognition_bag_product_on_photo'],
                                $bag_here['match']['colorway'],
                                sprintf('%.0f%%', 100 * $bag_here['match']['similarity']))); ?></span>
                            <?php /* One form per button, the action in a hidden field: the AJAX post serializes the form, which never includes the clicked button. */
                            if ($bag_here['match']['blocked'] !== '') { ?>
                            <div><?php echo escape($lang['product_recognition_bag_blocked_' . $bag_here['match']['blocked']] ?? $lang['product_recognition_bag_blocked']); ?></div>
                            <?php }
                            foreach (['bag_accept' => 'product_recognition_accept', 'bag_reject' => 'product_recognition_reject'] as $bag_action => $bag_label) {
                                if ($bag_action === 'bag_accept' && $bag_here['match']['blocked'] !== '') {
                                    continue;
                                } ?>
                            <form method="post" action="<?php echo escape($review); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_bag_review'); ?>
                                <input type="hidden" name="pr_action" value="<?php echo escape($bag_action); ?>" />
                                <input type="hidden" name="match" value="<?php echo (int)$bag_here['match']['ref']; ?>" />
                                <input type="hidden" name="from" value="view" />
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang[$bag_label]); ?></button>
                            </form>
                            <?php } ?>
                            <?php } ?>
                            <?php } ?>
                            </span>
                            <?php if (empty($row['fallback']) && pr_bag_disabled_reason() === 'tables') { ?>
                            <div><?php echo escape($lang['product_recognition_bag_no_tables']); ?></div>
                            <?php } ?>
                            <?php if ($row['suggestion'] > 0) { ?>
                            <?php /* One form per button, the action in a hidden field: the AJAX post serializes the form, which never includes the clicked button. */
                            foreach (['accept' => 'product_recognition_accept', 'reject' => 'product_recognition_reject'] as $pr_action => $pr_label) { ?>
                            <form method="post" action="<?php echo escape($review); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_review'); ?>
                                <input type="hidden" name="pr_action" value="<?php echo escape($pr_action); ?>" />
                                <input type="hidden" name="suggestion" value="<?php echo (int)$row['suggestion']; ?>" />
                                <input type="hidden" name="from" value="view" />
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang[$pr_label]); ?></button>
                            </form>
                            <?php } ?>
                            <?php } ?>
                            <?php if ($fix_live && empty($row['fallback']) && isset($fix_boxes[(int)$row['region']])) {
                                $del_r = (int)$row['region'];
                                $del_do = !empty($fix_added[$del_r]) ? 'delete' : 'bad'; ?>
                            <form class="pr-row-delete-form" onsubmit="return false;" style="display:inline;" data-region="<?php echo $del_r; ?>" data-do="<?php echo escape($del_do); ?>">
                                <?php generateFormToken('pr_cutout_edit'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo $del_r; ?>" />
                                <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
                                <input type="hidden" name="bbox" value="<?php echo escape(json_encode($fix_boxes[$del_r])); ?>" />
                                <button type="button" class="pr-row-delete-btn"><?php echo escape($lang['product_recognition_recut_delete']); ?></button>
                            </form>
                            <?php } ?>
                        </td>
                    </tr>
                        <?php } else { ?>
                        <td><?php echo escape($facets['family']); ?></td>
                        <td><?php echo escape($facets['subclass']); ?></td>
                        <td><?php echo escape($facets['subclass2']); ?></td>
                    </tr>
                    <tr>
                        <td><?php echo escape($row['colorway'] !== '' ? $row['colorway'] : $tagged_colorway); ?></td>
                        <td><?php echo $confidence_html; ?></td>
                        <td>
                            <?php if ($can_decide) { ?>
                            <?php if ($can_pin_cutout && ($pre['model_text'] !== '' || $tagged_model !== '')) { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo (int)$row['region']; ?>" />
                                <input type="hidden" name="pr_action" value="pin" />
                                <input type="hidden" name="model_text"
                                       value="<?php echo escape($pre['model_text'] !== '' ? $pre['model_text'] : $tagged_model); ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_pin']); ?></button>
                            </form>
                            <?php } ?>
                            <?php if ($ref_status === 'pinned') { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="pr_action" value="unpin" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_unpin']); ?></button>
                            </form>
                            <?php } ?>
                            <?php if ($ref_status === 'pinned' || $ref_status === 'derived') { ?>
                            <form method="post" action="<?php echo escape($pin); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_reference'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="pr_action" value="exclude" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang['product_recognition_exclude']); ?></button>
                            </form>
                            <?php } ?>
                            <?php } ?>
                            <?php if ($can_decide && $row['suggestion'] > 0) { ?>
                            <?php /* One form per button, the action in a hidden field: the AJAX post serializes the form, which never includes the clicked button. */
                            foreach (['accept' => 'product_recognition_accept', 'reject' => 'product_recognition_reject'] as $pr_action => $pr_label) { ?>
                            <form method="post" action="<?php echo escape($review); ?>" style="display:inline;"
                                  onsubmit="return <?php echo $post_js; ?>(this, true);">
                                <?php generateFormToken('pr_review'); ?>
                                <input type="hidden" name="pr_action" value="<?php echo escape($pr_action); ?>" />
                                <input type="hidden" name="suggestion" value="<?php echo (int)$row['suggestion']; ?>" />
                                <input type="hidden" name="from" value="view" />
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <?php if ($in_modal) { ?>
                                <input type="hidden" name="modal" value="true" />
                                <?php } ?>
                                <button type="submit"><?php echo escape($lang[$pr_label]); ?></button>
                            </form>
                            <?php } ?>
                            <?php } ?>
                            <?php if ($fix_live && empty($row['fallback']) && isset($fix_boxes[(int)$row['region']])) {
                                $del_r = (int)$row['region'];
                                $del_do = !empty($fix_added[$del_r]) ? 'delete' : 'bad'; ?>
                            <form class="pr-row-delete-form" onsubmit="return false;" style="display:inline;" data-region="<?php echo $del_r; ?>" data-do="<?php echo escape($del_do); ?>">
                                <?php generateFormToken('pr_cutout_edit'); ?>
                                <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                                <input type="hidden" name="region" value="<?php echo $del_r; ?>" />
                                <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
                                <input type="hidden" name="bbox" value="<?php echo escape(json_encode($fix_boxes[$del_r])); ?>" />
                                <button type="button" class="pr-row-delete-btn"><?php echo escape($lang['product_recognition_recut_delete']); ?></button>
                            </form>
                            <?php } ?>
                        </td>
                    </tr>
                        <?php } ?>
                    <?php
                        if ($fix_live && empty($row['fallback']) && isset($fix_boxes[(int)$row['region']])) {
                            $fix_i = (int)$row['region'];
                            $fix_box = $fix_boxes[$fix_i];
                            $fix_init = $fix_prompts[$fix_i] ?? ['v' => 1, 'box' => $fix_box, 'points' => []];
                    ?>
                    <tr class="pr-fix-row">
                        <td colspan="4">
                            <div class="pr-fix-badge" data-region="<?php echo $fix_i; ?>"
                                 <?php echo $is_bad ? '' : 'hidden'; ?>><strong><?php echo escape($lang['product_recognition_recut_bad_badge']); ?></strong></div>
                            <details class="pr-fix" data-region="<?php echo $fix_i; ?>"
                                     data-bad="<?php echo $is_bad ? '1' : '0'; ?>"
                                     data-cutbox="<?php echo escape(json_encode($fix_box)); ?>"
                                     data-prompt="<?php echo escape(json_encode($fix_init)); ?>">
                                <summary><?php echo escape($lang['product_recognition_recut_fix']); ?></summary>
                                <?php pr_view_fix_controls($fix_i, $fix_pre, $fix_box, $checksum, (int)$ref, $lang, true, !empty($fix_added[$fix_i]), $thumb_url); ?>
                            </details>
                        </td>
                    </tr>
                    <?php } ?>
                    <?php } ?>
                </table>
                <?php if ($fix_live) { ?>
                <details class="pr-fix" data-region="-1" data-bad="0" data-cutbox="null" data-prompt="null">
                    <summary><?php echo escape($lang['product_recognition_recut_add']); ?></summary>
                    <p><?php echo escape($lang['product_recognition_recut_add_help']); ?></p>
                    <?php pr_view_fix_controls(-1, $fix_pre, [], $checksum, (int)$ref, $lang, false); ?>
                </details>
                <?php if ($deleted_rows !== []) { ?>
                <details class="pr-deleted-list" style="margin-top:8px;">
                    <summary><?php echo escape(sprintf($lang['product_recognition_recut_deleted_list'], count($deleted_rows))); ?></summary>
                    <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:6px;">
                        <?php foreach ($deleted_rows as $dr) { ?>
                        <form class="pr-restore-form" onsubmit="return false;" style="display:flex;align-items:center;gap:6px;border:1px solid #ccc;padding:4px 8px;">
                            <?php generateFormToken('pr_cutout_edit'); ?>
                            <input type="hidden" name="resource" value="<?php echo (int)$ref; ?>" />
                            <input type="hidden" name="region" value="<?php echo (int)$dr['region']; ?>" />
                            <input type="hidden" name="file_checksum" value="<?php echo escape($checksum); ?>" />
                            <input type="hidden" name="bbox" value="<?php echo escape(json_encode($dr['box'])); ?>" />
                            <img src="<?php echo escape($dr['thumb_url']); ?>" alt="" style="max-height:48px;max-width:48px;" />
                            <button type="button" class="pr-restore-btn"><?php echo escape($lang['product_recognition_recut_restore']); ?></button>
                        </form>
                        <?php } ?>
                    </div>
                </details>
                <?php } ?>
                <?php } ?>
            </div>
        </div>
    </div>
    <?php if ($can_decide && $model_names !== []) { ?>
    <script type="application/json" id="pr-colorway-json"><?php
        echo json_encode($colorway_leaves, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
    ?></script>
    <script type="application/json" id="pr-facet-json"><?php
        echo json_encode(pr_facet_catalog(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
    ?></script>
    <script>
    (function () {
        var cwEl = document.getElementById('pr-colorway-json');
        var fieldColorways = cwEl ? JSON.parse(cwEl.textContent) : [];
        var facetEl = document.getElementById('pr-facet-json');
        var facetCatalog = facetEl ? JSON.parse(facetEl.textContent) : [];
        function facetSelect(form, name) {
            return document.querySelector('select[name="' + name + '"][form="' + form.id + '"]');
        }
        // Posted by the sub-class select to mean the family's base Name (a catalog row
        // with no sub-class). The empty default stays family-only.
        var BASE = '__base__';
        function fillSelect(sel, blankLabel, values, keep, baseLabel) {
            if (!sel) {
                return;
            }
            sel.innerHTML = '';
            var blank = document.createElement('option');
            blank.value = '';
            blank.textContent = blankLabel;
            sel.appendChild(blank);
            var seen = {};
            if (baseLabel) {
                var b = document.createElement('option');
                b.value = BASE;
                b.textContent = baseLabel;
                sel.appendChild(b);
                seen[BASE] = true;
            }
            values.forEach(function (value) {
                if (!value || seen[value]) {
                    return;
                }
                seen[value] = true;
                var o = document.createElement('option');
                o.value = value;
                o.textContent = value;
                sel.appendChild(o);
            });
            if (keep && seen[keep]) {
                sel.value = keep;
            }
        }
        function syncModel(form) {
            var family = form.querySelector('[name=family]');
            var sub = facetSelect(form, 'subclass');
            var sub2 = facetSelect(form, 'subclass2');
            var hidden = form.querySelector('[name=model_text]');
            if (!family || !hidden) {
                return;
            }
            var familyValue = family.value;
            var picked = sub ? sub.value : '';
            var subValue = picked === BASE ? '' : picked;
            var sub2Value = sub2 ? sub2.value : '';
            var match = null;
            facetCatalog.forEach(function (row) {
                if (match || row.family !== familyValue) {
                    return;
                }
                if ((row.subclass || '') !== subValue || (row.subclass2 || '') !== sub2Value) {
                    return;
                }
                match = row;
            });
            if (picked === '' && sub2Value === '') {
                // Family-only: Name stays blank. Loma and Ryder are also base Names,
                // so the family string must never post as Name (#5).
                hidden.value = '';
            } else if (match) {
                hidden.value = match.name;
            } else {
                hidden.value = '';
            }
        }
        // onLoad fills the lists around the detected values and leaves model_text alone,
        // so Apply on an untouched row still posts the detected product.
        function fillFacets(form, resetSub, onLoad) {
            var family = form.querySelector('[name=family]');
            var sub = facetSelect(form, 'subclass');
            var sub2 = facetSelect(form, 'subclass2');
            if (!family || !sub) {
                return;
            }
            var subs = onLoad && sub.value && sub.value !== BASE ? [sub.value] : [];
            var hasBase = false;
            var sub2s = onLoad && sub2 && sub2.value ? [sub2.value] : [];
            facetCatalog.forEach(function (row) {
                if (row.family !== family.value) {
                    return;
                }
                if (row.subclass) {
                    subs.push(row.subclass);
                } else if (!row.subclass2) {
                    hasBase = true;
                }
                if (!resetSub && sub.value !== '' && row.subclass !== (sub.value === BASE ? '' : sub.value)) {
                    return;
                }
                if (row.subclass2) {
                    sub2s.push(row.subclass2);
                }
            });
            // On load a detected base Name shows as "Base model", matching the posted model_text.
            var keepSub = resetSub ? '' : ((onLoad && hasBase && sub.getAttribute('data-base') === '1') ? BASE : sub.value);
            fillSelect(sub, <?php echo json_encode($lang['product_recognition_pick_subclass']); ?>, subs, keepSub,
                hasBase ? <?php echo json_encode($lang['product_recognition_base_model']); ?> : '');
            fillSelect(sub2, <?php echo json_encode($lang['product_recognition_pick_subclass2']); ?>, sub2s, resetSub ? '' : (sub2 ? sub2.value : ''));
            if (!onLoad) {
                syncModel(form);
            }
        }
        function addColorway(sel, seen, name) {
            if (!name || seen[name]) {
                return;
            }
            seen[name] = true;
            var o = document.createElement('option');
            o.value = name;
            o.textContent = name;
            sel.appendChild(o);
        }
        function colorSelectFor(form) {
            return document.querySelector('select[name=colorway_text][form="' + form.id + '"]')
                || form.querySelector('[name=colorway_text]');
        }
        function fillColorway(form) {
            var colorSel = colorSelectFor(form);
            if (!colorSel) {
                return;
            }
            var keep = colorSel.value;
            colorSel.innerHTML = '';
            var blank = document.createElement('option');
            blank.value = '';
            blank.textContent = <?php echo json_encode($lang['product_recognition_pick_colorway']); ?>;
            colorSel.appendChild(blank);
            var seen = {};
            var names = fieldColorways.slice();
            if (keep && names.indexOf(keep) === -1) {
                names.push(keep);
            }
            names.sort(function (a, b) {
                return a.localeCompare(b, undefined, {sensitivity: 'base'});
            });
            names.forEach(function (name) {
                addColorway(colorSel, seen, name);
            });
            if (keep !== '' && seen[keep]) {
                colorSel.value = keep;
            }
        }
        document.querySelectorAll('form.pr-picker').forEach(function (form) {
            var familySel = form.querySelector('[name=family]');
            if (familySel) {
                familySel.addEventListener('change', function () {
                    fillFacets(form, true);
                    fillColorway(form);
                });
            }
            var subSel = facetSelect(form, 'subclass');
            if (subSel) {
                subSel.addEventListener('change', function () {
                    fillFacets(form, false);
                });
            }
            var sub2Sel = facetSelect(form, 'subclass2');
            if (sub2Sel) {
                sub2Sel.addEventListener('change', function () {
                    syncModel(form);
                });
            }
            fillFacets(form, false, true);
            fillColorway(form);
        });
        // Sync external form="..." selects into hidden inputs inside the picker form before
        // jQuery(form).serialize() runs in ModalPost/CentralSpacePost, and keep __base__ off the wire.
        document.querySelectorAll('form.pr-picker').forEach(function (form) {
            form.addEventListener('submit', function () {
                var sub = facetSelect(form, 'subclass');
                var sub2 = facetSelect(form, 'subclass2');
                var cw = colorSelectFor(form);
                var pairs = [
                    ['subclass', sub && sub.value !== BASE ? sub.value : ''],
                    ['subclass2', sub2 ? sub2.value : ''],
                    ['colorway_text', cw ? cw.value : '']
                ];
                pairs.forEach(function (p) {
                    var inp = form.querySelector('input[type=hidden][name="' + p[0] + '"]');
                    if (!inp) {
                        inp = document.createElement('input');
                        inp.type = 'hidden';
                        inp.name = p[0];
                        form.appendChild(inp);
                    }
                    inp.value = p[1];
                });
                [sub, sub2, cw].forEach(function (el) {
                    if (el && !form.contains(el)) {
                        el.disabled = true;
                        setTimeout(function () { el.disabled = false; }, 0);
                    }
                });
            }, true);
        });
        document.querySelectorAll('form.pr-find').forEach(function (form) {
            form.addEventListener('submit', function () {
                var hidden = form.querySelector('[name=model_text]');
                if (!hidden || !hidden.id) {
                    return;
                }
                var pickerId = hidden.id.replace(/-find-model$/, '');
                var picker = document.getElementById(pickerId);
                var model = picker ? picker.querySelector('[name=model_text]') : null;
                if (model) {
                    hidden.value = model.value;
                }
                ['family', 'subclass', 'subclass2', 'colorway_text'].forEach(function (name) {
                    var src = picker ? picker.querySelector('[name="' + name + '"]') : null;
                    if (!src) {
                        src = document.querySelector('[name="' + name + '"][form="' + pickerId + '"]');
                    }
                    var dst = form.querySelector('[name="' + name + '"]');
                    if (src && dst) {
                        dst.value = src.value;
                    }
                });
            });
        });
        // Capture phase: the form's inline onsubmit serializes at once, and it was registered
        // first, so a bubble listener would copy the pickers after the post had gone out.
        document.querySelectorAll('form.pr-pin').forEach(function (form) {
            form.addEventListener('submit', function () {
                var hidden = form.querySelector('[name=model_text]');
                if (!hidden || !hidden.id) {
                    return;
                }
                var pickerId = hidden.id.replace(/-pin-model$/, '');
                var picker = document.getElementById(pickerId);
                var model = picker ? picker.querySelector('[name=model_text]') : null;
                if (model && (!hidden.hasAttribute('data-keep-seed') || model.value !== model.getAttribute('data-initial'))) {
                    hidden.value = model.value;
                }
                var color = document.querySelector('select[name=colorway_text][form="' + pickerId + '"]');
                var colorHidden = form.querySelector('[name=colorway_text]');
                if (color && colorHidden && (!hidden.hasAttribute('data-keep-seed') || color.value !== color.getAttribute('data-initial'))) {
                    colorHidden.value = color.value;
                }
            }, true);
        });
    })();
    </script>
    <?php } ?>
    <?php if ($fix_live) { ?>
    <script type="application/json" id="pr-fix-json"><?php
        echo json_encode([
            'url' => $fix_url,
            'text' => [
                'go' => $lang['product_recognition_recut_go'],
                'working' => $lang['product_recognition_recut_working'],
                'need_mark' => $lang['product_recognition_recut_need_mark'],
                'saved' => $lang['product_recognition_recut_saved'],
                'deleted' => $lang['product_recognition_recut_deleted'],
                'reload' => $lang['product_recognition_recut_reload'],
                'mark_bad' => $lang['product_recognition_recut_mark_bad'],
                'unmark_bad' => $lang['product_recognition_recut_unmark_bad'],
                'marked' => $lang['product_recognition_recut_marked'],
                'unmarked' => $lang['product_recognition_recut_unmarked'],
                'failed' => $lang['product_recognition_recut_failed'],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
    ?></script>
    <script>
    (function () {
        // pr-fix-pure-begin (no DOM here: exercised headless with node)
        var MIN_SIDE = 0.01, MAX_POINTS = 32, DRAG_PX = 5;
        function clamp01(n) { return n < 0 ? 0 : (n > 1 ? 1 : n); }
        function round4(n) { return Math.round(n * 10000) / 10000; }
        function toFrac(clientX, clientY, rect) {
            if (!rect || rect.width <= 0 || rect.height <= 0) { return null; }
            return {x: clamp01((clientX - rect.left) / rect.width), y: clamp01((clientY - rect.top) / rect.height)};
        }
        function isDrag(dxPx, dyPx) { return Math.abs(dxPx) >= DRAG_PX || Math.abs(dyPx) >= DRAG_PX; }
        function boxFromDrag(a, b) {
            var box = [Math.min(a.x, b.x), Math.min(a.y, b.y), Math.max(a.x, b.x), Math.max(a.y, b.y)];
            return (box[2] - box[0] < MIN_SIDE || box[3] - box[1] < MIN_SIDE) ? null : box;
        }
        // state: {box: [x1,y1,x2,y2]|null, points: [{x,y,label}]}; label 1 includes, 0 excludes.
        function addPoint(state, p, label) {
            if (state.points.length >= MAX_POINTS) { return false; }
            state.points.push({x: p.x, y: p.y, label: label});
            return true;
        }
        function buildPrompt(state) {
            var box = state.box ? state.box.map(function (n) { return round4(clamp01(n)); }) : null;
            var points = state.points.map(function (p) {
                return {x: round4(clamp01(p.x)), y: round4(clamp01(p.y)), label: p.label ? 1 : 0};
            });
            var hasInclude = points.some(function (p) { return p.label === 1; });
            if (!box && !hasInclude) { return null; }
            return {v: 1, box: box, points: points};
        }
        function stateFromPrompt(prompt, cutBox) {
            var src = prompt && prompt.v === 1 ? prompt : {box: cutBox || null, points: []};
            return {
                box: src.box && src.box.length === 4 ? src.box.slice() : null,
                points: (src.points || []).map(function (p) { return {x: p.x, y: p.y, label: p.label ? 1 : 0}; })
            };
        }
        // pr-fix-pure-end
        var cfgEl = document.getElementById('pr-fix-json');
        if (!cfgEl) { return; }
        var cfg = JSON.parse(cfgEl.textContent);
        var T = cfg.text;

        function bind(root) {
            if (root.getAttribute('data-bound') === '1') { return; }
            root.setAttribute('data-bound', '1');
            var region = parseInt(root.getAttribute('data-region'), 10);
            // Every lookup below stays inside this photo's panel: a modal and the central page can each hold one.
            var panel = root.closest('.pr-panel') || root.parentNode;
            var form = root.querySelector('form.pr-fix-form');
            var img = root.querySelector('.pr-fix-img');
            var canvas = root.querySelector('.pr-fix-canvas');
            var msg = root.querySelector('.pr-fix-msg');
            var goBtn = root.querySelector('.pr-fix-go');
            var clearBtn = root.querySelector('.pr-fix-clear');
            var badBtn = root.querySelector('.pr-fix-bad');
            var delBtn = root.querySelector('.pr-fix-delete');
            var resultImg = root.querySelector('.pr-fix-result');
            var modeBtns = root.querySelectorAll('.pr-fix-mode');
            var clickMode = 'include';
            var cutBox = null, prompt = null;
            try { cutBox = JSON.parse(root.getAttribute('data-cutbox')); } catch (e) {}
            try { prompt = JSON.parse(root.getAttribute('data-prompt')); } catch (e) {}
            var state = stateFromPrompt(prompt, cutBox);
            var drag = null, busy = false;

            function reloadView() {
                var viewUrl = panel && panel.getAttribute ? panel.getAttribute('data-pr-view-url') : '';
                var inModal = panel && panel.getAttribute && panel.getAttribute('data-pr-in-modal') === '1';
                if (viewUrl && inModal && typeof ModalLoad === 'function') {
                    var a = document.createElement('a');
                    a.href = viewUrl;
                    ModalLoad(a, true);
                } else if (viewUrl && typeof CentralSpaceLoad === 'function') {
                    CentralSpaceLoad(viewUrl, true);
                } else {
                    window.location.reload();
                }
            }
            function setMode(m) {
                clickMode = m === 'exclude' ? 'exclude' : 'include';
                modeBtns.forEach(function (b) {
                    var on = b.getAttribute('data-mode') === clickMode;
                    b.setAttribute('aria-pressed', on ? 'true' : 'false');
                    b.style.fontWeight = on ? 'bold' : '';
                    b.style.border = on ? ('2px solid ' + (clickMode === 'exclude' ? '#d6282b' : '#1a9d3c')) : '1px solid #999';
                });
            }
            modeBtns.forEach(function (b) {
                b.addEventListener('click', function () { setMode(b.getAttribute('data-mode')); });
            });

            function say(text, bad) {
                msg.textContent = text || '';
                msg.style.color = bad ? '#b00020' : '';
            }
            function layout() {
                var w = img.clientWidth, h = img.clientHeight;
                if (!w || !h) { return; }
                var dpr = window.devicePixelRatio || 1;
                canvas.width = Math.round(w * dpr);
                canvas.height = Math.round(h * dpr);
                draw();
            }
            function rectPx(box, w, h) { return [box[0] * w, box[1] * h, (box[2] - box[0]) * w, (box[3] - box[1]) * h]; }
            function draw() {
                var ctx = canvas.getContext('2d');
                var w = canvas.width, h = canvas.height, s = w / (img.clientWidth || 1);
                ctx.clearRect(0, 0, w, h);
                var r;
                if (cutBox) {
                    r = rectPx(cutBox, w, h);
                    ctx.setLineDash([6 * s, 4 * s]); ctx.lineWidth = 2 * s; ctx.strokeStyle = '#1e6fd9';
                    ctx.strokeRect(r[0], r[1], r[2], r[3]);
                }
                ctx.setLineDash([]);
                var shown = drag && drag.moved ? boxFromDrag(drag.a, drag.b) : state.box;
                if (shown) {
                    r = rectPx(shown, w, h);
                    ctx.lineWidth = 2 * s; ctx.strokeStyle = '#f08c00';
                    ctx.strokeRect(r[0], r[1], r[2], r[3]);
                }
                state.points.forEach(function (p) {
                    ctx.beginPath();
                    ctx.arc(p.x * w, p.y * h, 6 * s, 0, 2 * Math.PI);
                    ctx.fillStyle = p.label ? '#1a9d3c' : '#d6282b';
                    ctx.fill();
                    ctx.lineWidth = 2 * s; ctx.strokeStyle = '#fff'; ctx.stroke();
                });
            }
            function frac(e) { return toFrac(e.clientX, e.clientY, canvas.getBoundingClientRect()); }

            canvas.addEventListener('contextmenu', function (e) {
                e.preventDefault();
                if (busy) { return; }
                var p = frac(e);
                if (p && addPoint(state, p, 0)) { say(''); draw(); }
            });
            canvas.addEventListener('pointerdown', function (e) {
                if (e.button !== 0 || e.ctrlKey || busy) { return; }
                var p = frac(e);
                if (!p) { return; }
                drag = {a: p, b: p, x0: e.clientX, y0: e.clientY, moved: false, shift: e.shiftKey};
                try { canvas.setPointerCapture(e.pointerId); } catch (err) {}
                e.preventDefault();
            });
            canvas.addEventListener('pointermove', function (e) {
                if (!drag) { return; }
                if (!drag.moved && isDrag(e.clientX - drag.x0, e.clientY - drag.y0)) { drag.moved = true; }
                if (drag.moved) { drag.b = frac(e) || drag.b; draw(); }
            });
            canvas.addEventListener('pointerup', function (e) {
                if (!drag) { return; }
                var d = drag;
                drag = null;
                try { canvas.releasePointerCapture(e.pointerId); } catch (err) {}
                if (d.moved) {
                    var box = boxFromDrag(d.a, frac(e) || d.b);
                    if (box) { state.box = box; say(''); }
                } else if (addPoint(state, d.a, (d.shift || clickMode === 'exclude') ? 0 : 1)) {
                    say('');
                }
                draw();
            });
            canvas.addEventListener('pointercancel', function () { drag = null; draw(); });

            clearBtn.addEventListener('click', function () {
                state.box = null; state.points = []; say(''); draw();
            });

            function post(fields) {
                var fd = new FormData(form);
                Object.keys(fields).forEach(function (k) { fd.set(k, fields[k]); });
                return fetch(cfg.url, {method: 'POST', body: fd, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                    .then(function (res) { return res.text(); })
                    .then(function (text) {
                        try { return JSON.parse(text); } catch (e) { return {ok: false, error: T.failed}; }
                    }, function () { return {ok: false, error: T.failed}; });
            }
            var isBad = root.getAttribute('data-bad') === '1';
            var badge = panel.querySelector('.pr-fix-badge[data-region="' + region + '"]');
            function syncBad() {
                if (!badBtn) { return; }
                badBtn.textContent = isBad ? T.unmark_bad : T.mark_bad;
                if (badge) { badge.hidden = !isBad; }
                panel.querySelectorAll('.pr-bag-ui[data-region="' + region + '"]').forEach(function (el) { el.hidden = isBad; });
            }
            function setBusy(on) {
                busy = on;
                goBtn.disabled = on; clearBtn.disabled = on;
                if (badBtn) { badBtn.disabled = on; }
                if (delBtn) { delBtn.disabled = on; }
                goBtn.textContent = on ? T.working : T.go;
            }

            goBtn.addEventListener('click', function () {
                var p = buildPrompt(state);
                if (!p) { say(T.need_mark, true); return; }
                say(''); setBusy(true);
                post({'do': 'recut', prompt: JSON.stringify(p)}).then(function (r) {
                    if (!r.ok) { setBusy(false); say(r.error || T.failed, true); return; }
                    if (region >= 0) {
                        setBusy(false);
                        // The server clears a bad mark on a recut: show the cutout as good again.
                        if (isBad) { isBad = false; syncBad(); }
                        var thumb = panel.querySelector('img[data-pr-thumb="' + region + '"]');
                        if (thumb && r.mask_url) { thumb.src = r.mask_url; }
                        if (resultImg && r.mask_url) { resultImg.src = r.mask_url; }
                        var resId = panel && panel.getAttribute ? panel.getAttribute('data-pr-resource') : '';
                        if (resId && r.mask_url) {
                            document.querySelectorAll('img[data-pr-review-thumb="' + resId + '"][data-pr-review-region="' + region + '"], img[data-pr-review-thumb="' + resId + '"][data-pr-review-region=""]').forEach(function (im) {
                                im.src = r.mask_url;
                            });
                        }
                        cutBox = r.bbox;
                        form.querySelector('[name=bbox]').value = JSON.stringify(r.bbox);
                        // The seed form of this cutout posts the box it was drawn with: keep it on the new box.
                        panel.querySelectorAll('form.pr-pin[data-region="' + region + '"] input[name=bbox], form.pr-unpin[data-region="' + region + '"] input[name=bbox], form.pr-row-delete-form[data-region="' + region + '"] input[name=bbox]').forEach(function (el) {
                            el.value = JSON.stringify(r.bbox);
                        });
                        if (r.detected && r.detected.model_name) {
                            var pct = r.detected.confidence != null ? ' (' + Math.round(r.detected.confidence * 100) + '%)' : '';
                            say(T.saved + ' ' + r.detected.model_name + pct + '. ' + T.reload);
                        } else {
                            say(T.saved);
                        }
                        draw();
                    } else {
                        var addResId = panel && panel.getAttribute ? panel.getAttribute('data-pr-resource') : '';
                        if (addResId && r.mask_url) {
                            document.querySelectorAll('img[data-pr-review-thumb="' + addResId + '"][data-pr-review-region=""]').forEach(function (im) {
                                im.src = r.mask_url;
                            });
                        }
                        // Keep controls disabled while auto-reloading so a second click cannot add a duplicate cutout.
                        say(T.saved);
                        reloadView();
                    }
                });
            });

            if (badBtn) {
                badBtn.addEventListener('click', function () {
                    setBusy(true);
                    post({'do': 'bad'}).then(function (r) {
                        if (!r.ok) { setBusy(false); say(r.error || T.failed, true); return; }
                        say(T.deleted);
                        reloadView();
                    });
                });
            }

            if (delBtn) {
                delBtn.addEventListener('click', function () {
                    setBusy(true);
                    post({'do': 'delete'}).then(function (r) {
                        if (!r.ok) { setBusy(false); say(r.error || T.failed, true); return; }
                        say(T.deleted);
                        reloadView();
                    });
                });
            }

            img.addEventListener('load', layout);
            root.addEventListener('toggle', layout);
            window.addEventListener('resize', layout);
            if (window.ResizeObserver) { new ResizeObserver(layout).observe(img); }
            layout();
        }
        document.querySelectorAll('details.pr-fix').forEach(bind);
        document.querySelectorAll('form.pr-row-delete-form').forEach(function (df) {
            if (df.getAttribute('data-bound') === '1') { return; }
            df.setAttribute('data-bound', '1');
            var btn = df.querySelector('.pr-row-delete-btn');
            if (!btn) { return; }
            btn.addEventListener('click', function () {
                btn.disabled = true;
                var fd = new FormData(df);
                fd.set('do', df.getAttribute('data-do') || 'bad');
                fetch(cfg.url, {method: 'POST', body: fd, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                    .then(function (res) { return res.json(); })
                    .then(function (r) {
                        if (!r || !r.ok) { btn.disabled = false; return; }
                        var p = df.closest('.pr-panel');
                        var viewUrl = p && p.getAttribute ? p.getAttribute('data-pr-view-url') : '';
                        var inModal = p && p.getAttribute && p.getAttribute('data-pr-in-modal') === '1';
                        if (viewUrl && inModal && typeof ModalLoad === 'function') {
                            var a = document.createElement('a'); a.href = viewUrl; ModalLoad(a, true);
                        } else if (viewUrl && typeof CentralSpaceLoad === 'function') {
                            CentralSpaceLoad(viewUrl, true);
                        } else {
                            window.location.reload();
                        }
                    }, function () { btn.disabled = false; });
            });
        });
        document.querySelectorAll('form.pr-restore-form').forEach(function (rf) {
            if (rf.getAttribute('data-bound') === '1') { return; }
            rf.setAttribute('data-bound', '1');
            var btn = rf.querySelector('.pr-restore-btn');
            if (!btn) { return; }
            btn.addEventListener('click', function () {
                btn.disabled = true;
                var fd = new FormData(rf);
                fd.set('do', 'unbad');
                fetch(cfg.url, {method: 'POST', body: fd, credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                    .then(function (res) { return res.json(); })
                    .then(function (r) {
                        if (!r || !r.ok) { btn.disabled = false; return; }
                        var p = rf.closest('.pr-panel');
                        var viewUrl = p && p.getAttribute ? p.getAttribute('data-pr-view-url') : '';
                        var inModal = p && p.getAttribute && p.getAttribute('data-pr-in-modal') === '1';
                        if (viewUrl && inModal && typeof ModalLoad === 'function') {
                            var a = document.createElement('a'); a.href = viewUrl; ModalLoad(a, true);
                        } else if (viewUrl && typeof CentralSpaceLoad === 'function') {
                            CentralSpaceLoad(viewUrl, true);
                        } else {
                            window.location.reload();
                        }
                    }, function () { btn.disabled = false; });
            });
        });
    })();
    </script>
    <?php } ?>
    <?php
    return false;
}
