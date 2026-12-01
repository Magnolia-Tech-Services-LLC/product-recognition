<?php
/**
 * Certain-queue (100% open suggestions) assertions (#6). Pure logic + wiring; no database, no
 * ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_certain_queue.php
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
include_once dirname(__DIR__) . '/include/product_recognition_certain_queue.php';

# --- open review-queue predicate: never pre-hide unaccepted 100% rows ---------------------------
$cq_where = pr_open_suggestions_where_sql();
pr_check('open queue sql: keeps open rows, hides whole-image tagged rows, keeps crop rows, one placeholder',
         str_contains($cq_where, "s.state = 'open'")
         && str_contains($cq_where, 's.region_index IS NOT NULL')
         && str_contains($cq_where, 'mn.resource_type_field = ?')
         && substr_count($cq_where, '?') === 1);
pr_check('open queue sql: does not pre-hide 100% rows by confidence before they are accepted',
         !str_contains($cq_where, '0.995') && !str_contains($cq_where, 'confidence'));

# --- happy path: accepted, tagged, kept, gone, below-100%, never-auto-apply ---------------------
$cq_rows = [
    ['ref' => 1, 'model_node' => 10, 'confidence' => 1.0],     # accepted
    ['ref' => 2, 'model_node' => 10, 'confidence' => 0.995],   # rounds to 100% -> tagged
    ['ref' => 3, 'model_node' => 10, 'confidence' => 0.994],   # rounds to 99% -> ignored
    ['ref' => 4, 'model_node' => 20, 'confidence' => 1.0],     # never-auto-apply -> skipped_never
    ['ref' => 5, 'model_node' => 10, 'confidence' => 1.0],     # already tagged -> keep
    ['ref' => 6, 'model_node' => 10, 'confidence' => 1.0],     # already decided -> gone
];
$cq_outcomes = [1 => 'accepted', 2 => 'tagged', 5 => 'keep', 6 => 'gone'];
$cq_called = [];
$cq_progress = 0;
$cq_ok = pr_certain_run(
    $cq_rows,
    static fn(int $node): bool => true,
    [20 => true],
    false,
    static fn(): int => 7,
    static function (int $ref, int $user) use ($cq_outcomes, &$cq_called): string {
        $cq_called[] = [$ref, $user];
        return $cq_outcomes[$ref];
    },
    static function (int $done) use (&$cq_progress): void {
        $cq_progress = $done;
    }
);
pr_check('certain run: clean pass counts accepted, tagged, kept, gone, skipped_never with zero failures',
         $cq_ok['accepted'] === 1 && $cq_ok['tagged'] === 1 && $cq_ok['kept'] === 1 && $cq_ok['gone'] === 1
         && $cq_ok['skipped_never'] === 1 && $cq_ok['skipped_non_leaf'] === 0 && $cq_ok['no_super_admin'] === 0
         && $cq_ok['denied'] === 0 && $cq_ok['failed'] === 0 && $cq_ok['other'] === 0 && $cq_ok['user'] === 7
         && $cq_called === [[1, 7], [2, 7], [5, 7], [6, 7]] && $cq_progress === 4
         && pr_certain_failed_count($cq_ok) === 0 && pr_certain_failure_note($cq_ok) === null);

# --- no Super Admin user found ------------------------------------------------------------------
$cq_accept_ran = false;
$cq_no_admin = pr_certain_run(
    [
        ['ref' => 11, 'model_node' => 10, 'confidence' => 1.0],
        ['ref' => 12, 'model_node' => 10, 'confidence' => 0.996],
        ['ref' => 13, 'model_node' => 20, 'confidence' => 1.0],
    ],
    static fn(int $node): bool => true,
    [20 => true],
    false,
    static fn(): int => 0,
    static function () use (&$cq_accept_ran): string {
        $cq_accept_ran = true;
        return 'accepted';
    }
);
$cq_no_admin_note = pr_certain_failure_note($cq_no_admin);
pr_check('no Super Admin: never calls accept, counts every eligible row as no_super_admin, logs a note',
         !$cq_accept_ran && $cq_no_admin['user'] === 0 && $cq_no_admin['no_super_admin'] === 2
         && $cq_no_admin['accepted'] === 0 && $cq_no_admin['skipped_never'] === 1
         && pr_certain_failed_count($cq_no_admin) === 2
         && is_string($cq_no_admin_note)
         && str_contains($cq_no_admin_note, 'left 2 100%')
         && str_contains($cq_no_admin_note, 'no Super Admin user found'));

# --- denied, failed, non-leaf, unexpected status + queue visibility invariant -------------------
$cq_queue = [
    101 => ['ref' => 101, 'model_node' => 10, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false],
    102 => ['ref' => 102, 'model_node' => 10, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false],
    103 => ['ref' => 103, 'model_node' => 10, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false],
    104 => ['ref' => 104, 'model_node' => 99, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false], # non-leaf
    105 => ['ref' => 105, 'model_node' => 20, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false], # never-list
    106 => ['ref' => 106, 'model_node' => 10, 'confidence' => 1.0, 'state' => 'open', 'tagged' => false], # unexpected
];
$cq_mix_outcomes = [101 => 'accepted', 102 => 'denied', 103 => 'failed', 106 => 'weird'];
$cq_mix = pr_certain_run(
    array_values($cq_queue),
    static fn(int $node): bool => $node !== 99,
    [20 => true],
    false,
    static fn(): int => 3,
    static function (int $ref) use (&$cq_queue, $cq_mix_outcomes): string {
        $status = $cq_mix_outcomes[$ref];
        if ($status === 'accepted' || $status === 'tagged') {
            $cq_queue[$ref]['state'] = 'accepted';
            $cq_queue[$ref]['tagged'] = true;
        }
        return $status;
    }
);
$cq_visible = array_keys(array_filter(
    $cq_queue,
    static fn(array $r): bool => $r['state'] === 'open' && !$r['tagged']
));
$cq_mix_note = pr_certain_failure_note($cq_mix);
pr_check('mixed pass: only accepted rows leave the queue; denied, failed, non-leaf, never, unexpected stay visible',
         $cq_mix['accepted'] === 1 && $cq_mix['denied'] === 1 && $cq_mix['failed'] === 1
         && $cq_mix['skipped_non_leaf'] === 1 && $cq_mix['skipped_never'] === 1 && $cq_mix['other'] === 1
         && $cq_visible === [102, 103, 104, 105, 106]
         && pr_certain_failed_count($cq_mix) === 4
         && is_string($cq_mix_note)
         && str_contains($cq_mix_note, '1 denied edit access')
         && str_contains($cq_mix_note, '1 failed')
         && str_contains($cq_mix_note, '1 skipped (not a leaf model)')
         && str_contains($cq_mix_note, '1 unexpected status'));

# --- dry-run and empty-todo passes never look up Super Admin or call accept ---------------------
$cq_touched = false;
$cq_dry = pr_certain_run(
    [
        ['ref' => 201, 'model_node' => 10, 'confidence' => 1.0],
        ['ref' => 202, 'model_node' => 99, 'confidence' => 1.0],
        ['ref' => 203, 'model_node' => 20, 'confidence' => 1.0],
    ],
    static fn(int $node): bool => $node !== 99,
    [20 => true],
    true,
    static function () use (&$cq_touched): int { $cq_touched = true; return 1; },
    static function () use (&$cq_touched): string { $cq_touched = true; return 'accepted'; }
);
pr_check('dry-run: previews accepted count and skips, never looks up Super Admin or writes',
         !$cq_touched && $cq_dry['accepted'] === 1 && $cq_dry['skipped_non_leaf'] === 1
         && $cq_dry['skipped_never'] === 1 && $cq_dry['no_super_admin'] === 0);

$cq_only_non_leaf = pr_certain_run(
    [['ref' => 204, 'model_node' => 99, 'confidence' => 1.0]],
    static fn(int $node): bool => false,
    [],
    false,
    static function () use (&$cq_touched): int { $cq_touched = true; return 0; },
    static function () use (&$cq_touched): string { $cq_touched = true; return 'accepted'; }
);
pr_check('non-leaf only: does not look up Super Admin, still counts and reports the skipped non-leaf',
         !$cq_touched && $cq_only_non_leaf['skipped_non_leaf'] === 1 && $cq_only_non_leaf['no_super_admin'] === 0
         && pr_certain_failed_count($cq_only_non_leaf) === 1
         && str_contains((string)pr_certain_failure_note($cq_only_non_leaf), 'not a leaf model'));

# --- wiring checks in functions.php and cli.php -------------------------------------------------
$cq_fn_src = (string)file_get_contents(dirname(__DIR__) . '/include/product_recognition_functions.php');
$cq_open_pos = strpos($cq_fn_src, 'function pr_open_suggestions(');
$cq_open_end = $cq_open_pos === false ? false : strpos($cq_fn_src, 'function pr_resource_model_leaves(', $cq_open_pos);
$cq_open_body = ($cq_open_pos !== false && $cq_open_end !== false)
    ? substr($cq_fn_src, $cq_open_pos, $cq_open_end - $cq_open_pos)
    : '';
pr_check('wiring: pr_open_suggestions uses pr_open_suggestions_where_sql and has no confidence >= 0.995 exclusion',
         $cq_open_body !== ''
         && str_contains($cq_open_body, 'pr_open_suggestions_where_sql()')
         && !str_contains($cq_open_body, '0.995')
         && !str_contains($cq_open_body, '$certain_sql'));

$cq_accept_pos = strpos($cq_fn_src, 'function pr_accept_certain_open_suggestions(');
$cq_accept_end = $cq_accept_pos === false ? false : strpos($cq_fn_src, 'function pr_classify(', $cq_accept_pos);
$cq_accept_body = ($cq_accept_pos !== false && $cq_accept_end !== false)
    ? substr($cq_fn_src, $cq_accept_pos, $cq_accept_end - $cq_accept_pos)
    : '';
pr_check('wiring: pr_accept_certain_open_suggestions uses pr_certain_run and reports failures when not dry-run',
         $cq_accept_body !== ''
         && str_contains($cq_accept_body, 'pr_certain_run(')
         && str_contains($cq_accept_body, 'pr_report_certain_failures($stats)'));

$cq_cli_src = (string)file_get_contents(dirname(__DIR__) . '/scripts/product_recognition_cli.php');
pr_check('wiring: pr_classify and CLI summaries surface certain accept failures',
         str_contains($cq_fn_src, "'certain_failed' => pr_certain_failed_count(\$certain)")
         && str_contains($cq_cli_src, "certain failed")
         && str_contains($cq_cli_src, "no Super Admin")
         && str_contains($cq_cli_src, "skipped non-leaf"));
