<?php
/**
 * Fix cutout (#67): recut one cutout from a box and clicks, add a missing cutout, or mark a cutout
 * bad. POST only, JSON out: {ok, error, mask_url, bbox, bad}. Never HTML, never a redirect.
 */
include "../../../include/boot.php";
# JSON endpoint: a lapsed session must answer with an error status, not redirect the fetch to the login page
# (the standard ResourceSpace $ajax flag; no other page of this plugin answers JSON).
$ajax = true;
include "../../../include/authenticate.php";
include_once dirname(__FILE__, 2) . "/include/product_recognition_functions.php";

function pr_recut_reply(array $body, int $status = 200): void
{
    $body += ['ok' => false, 'error' => '', 'mask_url' => null, 'bbox' => null, 'bad' => null];
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body);
    exit;
}

$resource = (int)getval("resource", 0);
if (!checkperm('product_recognition_accept') || !empty($k) || $resource <= 0 || !get_edit_access($resource)) {
    pr_recut_reply(['error' => $lang["error-permissiondenied"]], 403);
}
# POST only; the CSRF token rides in the form (generateFormToken('pr_cutout_edit')) and core checks it.
enforcePostRequest(true);

$do = (string)getval("do", "");
$region = (int)getval("region", -1);
$checksum = (string)getval("file_checksum", "");
$seen = pr_cutout_edit_box((string)getval("bbox", ""));

$errors = [
    'changed' => pr_recut_text('product_recognition_recut_changed', 'This photo changed. Reload the page.'),
    'busy' => pr_recut_text('product_recognition_recut_busy', 'service busy, try again'),
    'invalid' => pr_recut_text('product_recognition_recut_invalid', 'That cutout could not be saved.'),
    'write' => pr_recut_text('product_recognition_recut_failed', 'Nothing was saved. Try again.'),
];
$explain = static fn(string $code): string => $errors[$code] ?? $errors['write'];

$mask_url = static function (int $index) use ($resource, $checksum, $baseurl): string {
    $mask = pr_mask_file($resource, $checksum, $index);
    clearstatcache(true, $mask);
    $mtime = pr_quiet_read(static fn() => filemtime($mask));
    # mtime has one-second resolution; the size tells two recuts in the same second apart.
    $stamp = $mtime === false ? (string)time() : $mtime . '-' . (int)pr_quiet_read(static fn() => filesize($mask));
    return generateURL($baseurl . '/plugins/product_recognition/pages/mask.php', [
        'ref' => $resource,
        'i' => $index,
        'c' => substr($checksum, 0, 12),
        'v' => $stamp,
    ]);
};

if ($do === 'recut') {
    $add = $region === -1;
    if ($region < -1 || ($seen === null && !$add)) {
        pr_recut_reply(['error' => $explain('changed')]);
    }
    $prompt = pr_recut_parse_prompt((string)getval("prompt", ""));
    if ($prompt === null) {
        pr_recut_reply(['error' => $explain('invalid')], 422);
    }
    $live = pr_cutout_edit_live($resource, $checksum);
    if ($live['error'] !== '') {
        pr_recut_reply(['error' => $explain($live['error'])]);
    }
    $error = null;
    $cut = pr_recut_request($resource, $prompt, $error);
    if ($cut === null) {
        pr_recut_reply(['error' => (string)$error]);
    }
    $saved = pr_cutout_edit_save($resource, $checksum, $region, $cut['bbox'], $prompt, $cut['png'], $cut['model'], (int)$userref, $seen ?? []);
    if (!$saved['ok']) {
        pr_recut_reply(['error' => $explain($saved['error'])]);
    }
    $detected = pr_cutout_auto_detect($resource, $checksum, (int)$saved['index']);
    pr_recut_reply([
        'ok' => true,
        'index' => $saved['index'],
        'mask_url' => $mask_url((int)$saved['index']),
        'bbox' => $cut['bbox'],
        'detected' => $detected,
    ]);
}

if ($do === 'bad' || $do === 'unbad') {
    if ($region < 0 || $seen === null) {
        pr_recut_reply(['error' => $explain('changed')]);
    }
    $set = pr_cutout_edit_set_bad($resource, $checksum, $region, $do === 'bad', (int)$userref, $seen);
    if (!$set['ok']) {
        pr_recut_reply(['error' => $explain($set['error'])]);
    }
    pr_recut_reply(['ok' => true, 'bad' => (bool)$set['bad']]);
}

if ($do === 'delete') {
    if ($region < 0 || $seen === null) {
        pr_recut_reply(['error' => $explain('changed')]);
    }
    $del = pr_cutout_edit_delete($resource, $checksum, $region, $seen);
    if (!$del['ok']) {
        pr_recut_reply(['error' => $explain($del['error'])]);
    }
    pr_recut_reply(['ok' => true, 'deleted' => true]);
}

pr_recut_reply(['error' => $explain('invalid')], 400);
