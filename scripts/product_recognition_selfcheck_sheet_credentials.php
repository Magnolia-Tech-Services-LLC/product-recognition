<?php
/**
 * Google Sheets service-account credential loading from PR_GOOGLE_SA_JSON (#7).
 * Pure functions only: no database, no ResourceSpace, no network, no real keys.
 * Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_sheet_credentials.php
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
include_once dirname(__DIR__) . '/include/product_recognition_sheet.php';

$pr_sa_prev = getenv(PR_SHEET_SA_JSON_ENV);
$pr_sa_canary = 'CANARY-SECRET-NEVER-ECHO-9f8e7d6c';
$pr_sa_fake_pem = "-----BEGIN PRIVATE KEY-----\n" . $pr_sa_canary . "\n-----END PRIVATE KEY-----\n";

try {
    # 1. Valid service-account JSON in PR_GOOGLE_SA_JSON is parsed in memory.
    $valid_json = json_encode([
        'type' => 'service_account',
        'client_email' => 'sheets-reader@example.iam.gserviceaccount.com',
        'private_key' => $pr_sa_fake_pem,
    ]);
    putenv(PR_SHEET_SA_JSON_ENV . '=  ' . $valid_json . "\n");
    $loaded = pr_sheet_credential_from_env();
    pr_check("env var: valid PR_GOOGLE_SA_JSON parses in memory with default token_uri",
             $loaded['error'] === null
             && is_array($loaded['cred'])
             && $loaded['cred']['type'] === 'service_account'
             && $loaded['cred']['client_email'] === 'sheets-reader@example.iam.gserviceaccount.com'
             && $loaded['cred']['private_key'] === trim($pr_sa_fake_pem)
             && $loaded['cred']['token_uri'] === 'https://oauth2.googleapis.com/token');

    $custom_uri = 'https://oauth2.googleapis.com/token?custom=1';
    putenv(PR_SHEET_SA_JSON_ENV . '=' . json_encode([
        'type' => 'service_account',
        'client_email' => 'sheets-reader@example.iam.gserviceaccount.com',
        'private_key' => $pr_sa_fake_pem,
        'token_uri' => $custom_uri,
    ]));
    $loaded_custom = pr_sheet_credential_from_env();
    pr_check("env var: custom token_uri is honoured when present",
             $loaded_custom['error'] === null
             && ($loaded_custom['cred']['token_uri'] ?? '') === $custom_uri);

    # 2. Missing / empty / whitespace-only env var gives a clean error without network calls.
    putenv(PR_SHEET_SA_JSON_ENV);
    $unset_env = pr_sheet_credential_from_env();
    $unset_fetch = pr_fetch_master_sheet();
    pr_check("missing env var returns clean 'no sheet credential' error",
             $unset_env['error'] === 'no sheet credential' && $unset_env['cred'] === null
             && $unset_fetch['error'] === 'no sheet credential' && $unset_fetch['rows'] === []);

    foreach (['', "   \t\n  "] as $blank) {
        putenv(PR_SHEET_SA_JSON_ENV . '=' . $blank);
        $blank_env = pr_sheet_credential_from_env();
        pr_check("blank env var returns clean 'no sheet credential' error",
                 $blank_env['error'] === 'no sheet credential' && $blank_env['cred'] === null);
    }

    # 3. Bad JSON values (including file paths and truncated secrets) return a clean error
    #    and never echo the value.
    $bad_json_cases = [
        'malformed JSON with secret' => '{"type":"service_account","private_key":"' . $pr_sa_canary,
        'file path instead of JSON' => '/opt/rs-defaults/google-sheets.json#' . $pr_sa_canary,
        'JSON string scalar' => json_encode($pr_sa_canary),
        'JSON number scalar' => '42',
    ];
    foreach ($bad_json_cases as $label => $raw_value) {
        putenv(PR_SHEET_SA_JSON_ENV . '=' . $raw_value);
        $res_env = pr_sheet_credential_from_env();
        $res_fetch = pr_fetch_master_sheet();
        pr_check("bad JSON ($label) fails cleanly without echoing value",
                 $res_env['error'] === 'sheet credential is not valid JSON'
                 && $res_env['cred'] === null
                 && $res_fetch['error'] === 'sheet credential is not valid JSON'
                 && !str_contains($res_env['error'], $pr_sa_canary)
                 && !str_contains($res_env['error'], 'google-sheets.json')
                 && !str_contains($res_fetch['error'], $pr_sa_canary));
    }

    # 4. Valid JSON that is not a usable service account fails cleanly and never echoes secrets.
    $bad_sa_cases = [
        'wrong type' => ['type' => 'authorized_user', 'client_email' => $pr_sa_canary, 'private_key' => $pr_sa_fake_pem],
        'missing private_key' => ['type' => 'service_account', 'client_email' => $pr_sa_canary],
        'missing client_email' => ['type' => 'service_account', 'private_key' => $pr_sa_fake_pem],
        'blank client_email' => ['type' => 'service_account', 'client_email' => '   ', 'private_key' => $pr_sa_fake_pem],
        'file:// private_key' => ['type' => 'service_account', 'client_email' => 'a@b', 'private_key' => 'file:///tmp/' . $pr_sa_canary],
        'non-string private_key' => ['type' => 'service_account', 'client_email' => 'a@b', 'private_key' => [$pr_sa_canary]],
        'JSON list' => [$pr_sa_canary],
    ];
    foreach ($bad_sa_cases as $label => $payload) {
        putenv(PR_SHEET_SA_JSON_ENV . '=' . json_encode($payload));
        $res_env = pr_sheet_credential_from_env();
        $res_fetch = pr_fetch_master_sheet();
        pr_check("non-service-account JSON ($label) fails cleanly without echoing value",
                 $res_env['error'] === 'sheet credential is not a service account'
                 && $res_env['cred'] === null
                 && $res_fetch['error'] === 'sheet credential is not a service account'
                 && !str_contains($res_env['error'], $pr_sa_canary)
                 && !str_contains($res_fetch['error'], $pr_sa_canary));
    }

    # 5. Unsignable PEM fails cleanly in memory with no PHP warning and no secret echoed.
    putenv(PR_SHEET_SA_JSON_ENV . '=' . $valid_json);
    $warned = false;
    set_error_handler(static function () use (&$warned): bool {
        $warned = true;
        return true;
    });
    $sign_fetch = pr_fetch_master_sheet();
    restore_error_handler();
    pr_check("unsignable private_key fails cleanly without warning or echoing key",
             !$warned
             && $sign_fetch['error'] === 'sheet credential could not be signed'
             && $sign_fetch['rows'] === []
             && !str_contains($sign_fetch['error'], $pr_sa_canary));

    # 6. --values-file path works with no credential set (and even with a bad env var).
    $mpl_fixture = __DIR__ . '/fixtures/mpl-batchget-trimmed.json';
    putenv(PR_SHEET_SA_JSON_ENV);
    $offline_unset = pr_sheet_rows_from_file($mpl_fixture);
    putenv(PR_SHEET_SA_JSON_ENV . '=not-json-' . $pr_sa_canary);
    $offline_bad = pr_sheet_rows_from_file($mpl_fixture);
    pr_check("--values-file source works with PR_GOOGLE_SA_JSON unset or invalid",
             $offline_unset['error'] === null && $offline_unset['sellable'] === 18 && $offline_unset['smu'] === 2
             && $offline_bad['error'] === null && $offline_bad['hash'] === $offline_unset['hash']);

    # 7. Source and documentation invariants: env-only, no file path, no temp files.
    $sheet_src = (string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_sheet.php');
    $cli_src = (string)file_get_contents(__DIR__ . '/product_recognition_cli.php');
    $install_src = (string)file_get_contents(dirname(__DIR__) . '/install.txt');
    $config_src = (string)file_get_contents(dirname(__DIR__) . '/config/config.php');
    $lang_src = (string)file_get_contents(dirname(__DIR__) . '/languages/en.php');

    pr_check("sheet loader drops file-path credentials and never writes temp files",
             str_contains($sheet_src, "PR_SHEET_SA_JSON_ENV = 'PR_GOOGLE_SA_JSON'")
             && !str_contains($sheet_src, 'pr_sheet_credential_path')
             && !str_contains($sheet_src, 'google-sheets.json')
             && !str_contains($sheet_src, 'PRODUCT_RECOGNITION_SHEET_JSON')
             && !str_contains($sheet_src, 'product_recognition_sheet_credentials')
             && !str_contains($sheet_src, 'tempnam')
             && !str_contains($sheet_src, 'tmpfile')
             && !str_contains($sheet_src, 'file_put_contents'));

    pr_check("pr_import_master_sheet and CLI --sheet route --values-file without reading credentials",
             str_contains($sheet_src, '$values_file !== null ? pr_sheet_rows_from_file($values_file) : pr_fetch_master_sheet()')
             && str_contains($cli_src, 'pr_import_master_sheet($dry_run, $values_file)'));

    pr_check("install.txt, config.php, and languages/en.php document PR_GOOGLE_SA_JSON and drop google-sheets.json",
             str_contains($install_src, 'PR_GOOGLE_SA_JSON')
             && !str_contains($install_src, 'google-sheets.json')
             && str_contains($config_src, 'PR_GOOGLE_SA_JSON')
             && !str_contains($config_src, 'google-sheets.json')
             && !str_contains($config_src, 'PRODUCT_RECOGNITION_SHEET_JSON')
             && str_contains($lang_src, 'PR_GOOGLE_SA_JSON')
             && !str_contains($lang_src, 'google-sheets.json'));
} finally {
    if ($pr_sa_prev === false) {
        putenv(PR_SHEET_SA_JSON_ENV);
    } else {
        putenv(PR_SHEET_SA_JSON_ENV . '=' . $pr_sa_prev);
    }
}
