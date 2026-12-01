<?php
/**
 * Unified Pin, Remove pin, or Exclude from the resource view panel.
 * Pin saves the Product Name reference (when eligible) and, when a Colorway and live cutout
 * are provided, also saves the seed bag (product_bag_tag) and fills missing metadata (add-only).
 */
include "../../../include/boot.php";
include "../../../include/authenticate.php";
include_once dirname(__FILE__, 2) . "/include/product_recognition_functions.php";

if (!checkperm('product_recognition_accept')) {
    exit($lang["error-permissiondenied"]);
}

$resource = (int)getval("resource", 0);
if ($resource <= 0 || !get_edit_access($resource)) {
    exit($lang["error-permissiondenied"]);
}

$status = "failed";
$bag_status = "";
if (enforcePostRequest(false)) {
    $action = trim((string)getval("pr_action", getval("action", "")));
    $region = (int)getval("region", 0);
    if ($action === "exclude") {
        $status = pr_operator_exclude($resource, (int)$userref);
    } elseif ($action === "unpin") {
        $status = pr_operator_unpin($resource, (int)$userref);
        if (pr_bag_tables_exist()) {
            $posted_cs = (string)getval("file_checksum", "");
            $posted_box = (string)getval("bbox", "");
            $seeds = ps_query(
                "SELECT ref, file_checksum, bbox, region_index FROM product_bag_tag WHERE resource = ?",
                ['i', $resource]
            );
            $to_remove = [];
            if ($posted_cs !== '' && $posted_box !== '') {
                $current = pr_bag_current_cutouts([$resource])[$resource] ?? null;
                $bound_region = pr_bag_bind_row(['region_index' => $region, 'file_checksum' => $posted_cs, 'bbox' => $posted_box], $current);
                if ($bound_region !== null && $current !== null) {
                    $same_cs = array_values(array_filter($seeds, static fn(array $s): bool => (string)$s['file_checksum'] === (string)$current['file_checksum']));
                    $to_remove = pr_cutout_edit_seeds_on($same_cs, (string)$current['file_checksum'], $current['bboxes'], $bound_region);
                }
            } else {
                $to_remove = array_map(static fn(array $s): int => (int)$s['ref'], $seeds);
            }
            foreach ($to_remove as $seed_ref) {
                ps_query("DELETE FROM product_bag_tag WHERE ref = ?", ['i', $seed_ref]);
                ps_query(
                    "UPDATE product_bag_match SET state = 'superseded', decided_at = NOW()
                      WHERE seed_ref = ? AND state = 'open'",
                    ['i', $seed_ref]
                );
            }
            if ($to_remove !== []) {
                pr_bag_forget_cutouts($resource);
                if ($status !== 'unpinned') {
                    $status = 'unpinned';
                }
            }
        }
    } elseif ($action === "pin") {
        $model_text = trim((string)getval("model_text", ""));
        $colorway_text = trim((string)getval("colorway_text", ""));
        $posted_cs = (string)getval("file_checksum", "");
        $posted_box = (string)getval("bbox", "");
        $leaves = pr_leaf_models();
        $bind_text = pr_product_field_is_flat() ? pr_reference_label($model_text) : $model_text;
        $model_node = pr_bind_catalog_model($bind_text, $leaves);
        if ($model_node === null) {
            $tagged = pr_resource_model_leaves($resource);
            $model_node = count($tagged) === 1 ? $tagged[0] : 0;
        }
        $bag_model = $model_text !== '' ? $model_text : ($model_node > 0 && isset($leaves[$model_node]) ? (string)$leaves[$model_node] : '');
        $status = pr_operator_pin($resource, (int)$model_node, (int)$userref, $region);
        if ($colorway_text !== '' && $posted_cs !== '' && $posted_box !== '' && pr_bag_enabled()) {
            $bag_status = pr_bag_save_tag($resource, $region, $bag_model, $colorway_text, (int)$userref, $posted_cs, $posted_box);
        }
        if (($status === 'pinned' || $status === 'kept' || $bag_status === 'saved') && ($bag_model !== '' || $colorway_text !== '')) {
            pr_apply_catalog_pick($resource, $bag_model, $colorway_text, (int)$userref, pr_catalog_picker_rows(), '', $region);
            if ($model_node > 0) {
                pr_close_open_suggestions_for_region($resource, $region, (int)$userref, (int)$model_node);
            }
        }
    }
}

$view_params = ["ref" => $resource];
if ($bag_status !== '') {
    $view_params["pr_bag"] = $bag_status;
    if ($status === 'pinned') {
        $view_params["pr_ref"] = $status;
    }
} else {
    $view_params["pr_ref"] = $status;
}
if (getval("modal", "") === "true") {
    $view_params["modal"] = "true";
}
redirect(generateURL($baseurl . "/pages/view.php", $view_params));
