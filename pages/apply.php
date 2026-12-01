<?php
/**
 * Panel apply. Replaces Name, colorway, and collaboration when she picks a different value.
 * Family-only (no Name) records the Family and leaves Name blank.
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
$status = "none";
if (enforcePostRequest(false)) {
    $model_text = trim(getval("model_text", ""));
    $family_text = trim(getval("family", ""));
    $colorway_text = trim(getval("colorway_text", ""));
    $collab_text = trim(getval("collab_text", ""));
    $subclass_text = trim(getval("subclass", ""));
    $subclass2_text = trim(getval("subclass2", ""));
    if ($subclass_text === PR_BASE_SUBCLASS) {
        $subclass_text = "";
    }
    if ($model_text === "" && ($subclass_text !== "" || $subclass2_text !== "") && $colorway_text === "" && $collab_text === "") {
        # A sub-class was chosen but no catalog row matches it. Do not fall back to a family write.
        $view_params = ["ref" => $resource, "pr_apply" => "nomatch"];
        if (getval("modal", "") === "true") {
            $view_params["modal"] = "true";
        }
        redirect(generateURL($baseurl . "/pages/view.php", $view_params));
    }
    if ($model_text === "" && ($subclass_text !== "" || $subclass2_text !== "")) {
        # Colorway or collab still applies; the unmatched sub-class must not become a family-only write.
        $family_text = "";
    }
    $plan = pr_apply_catalog_pick(
        $resource,
        $model_text,
        $colorway_text,
        (int)$userref,
        pr_catalog_picker_rows(),
        $collab_text,
        (int)getval("region", 0),
        $family_text
    );
    $model_changed = $plan["add_model"] || $plan["replace_model"];
    $color_changed = $plan["add_colorway"] || $plan["replace_colorway"];
    $collab_changed = $plan["add_collab"] || $plan["replace_collab"];
    if ($model_changed) {
        $status = ($color_changed || $collab_changed) ? "applied" : "model";
    } elseif (($plan["family"] ?? "") === "wrote" && ($color_changed || $collab_changed)) {
        $status = "family_applied";
    } elseif ($color_changed && $collab_changed) {
        $status = "applied";
    } elseif ($color_changed) {
        $status = "colorway";
    } elseif ($collab_changed) {
        $status = "collab";
    } elseif (($plan["family"] ?? "") === "wrote") {
        $status = "family";
    } elseif ($model_text === "" && $family_text === "" && $colorway_text === "" && $collab_text === "") {
        $status = "none";
    } else {
        $status = "kept";
    }
}

$view_params = ["ref" => $resource, "pr_apply" => $status];
if (getval("modal", "") === "true") {
    $view_params["modal"] = "true";
}
redirect(generateURL($baseurl . "/pages/view.php", $view_params));
