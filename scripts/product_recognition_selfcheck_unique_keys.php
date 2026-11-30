<?php
/**
 * UNIQUE key assertions (#38). No database, no ResourceSpace. Runs on its own:
 *
 *   php scripts/product_recognition_selfcheck_unique_keys.php
 *
 * ResourceSpace's check_db_structs reads dbstruct/index_*.txt but ignores the Non_unique column
 * (it always runs CREATE INDEX), so a table it creates has a plain KEY wherever dbstruct says unique.
 * So a table whose code relies on a unique key (ON DUPLICATE KEY UPDATE) must declare that key in
 * dbstruct AND have a runtime ensure (pr_ensure_unique_key) or its own CREATE TABLE with the UNIQUE KEY.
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

$root = dirname(__DIR__);
$sources = array_merge(glob("$root/include/*.php") ?: [], glob("$root/pages/*.php") ?: [], glob("$root/hooks/*.php") ?: [], glob("$root/scripts/*.php") ?: []);
$sources = array_values(array_filter($sources, static fn(string $f): bool => !str_contains($f, 'selfcheck')));

# Tables whose statements say ON DUPLICATE KEY (the INSERT INTO nearest before it).
$uk_tables = [];
$uk_all_src = '';
foreach ($sources as $uk_file) {
    $uk_src = (string)file_get_contents($uk_file);
    $uk_all_src .= $uk_src . "\n";
    preg_match_all('/INSERT\s+INTO\s+(\w+)(?:(?!INSERT\s+INTO)[^;])*?ON\s+DUPLICATE\s+KEY\s+UPDATE/is', $uk_src, $uk_m);
    foreach ($uk_m[1] as $uk_t) {
        $uk_tables[$uk_t] = true;
    }
}
$uk_tables = array_keys($uk_tables);
sort($uk_tables);
pr_check('scan: finds the tables that use ON DUPLICATE KEY (' . implode(', ', $uk_tables) . ')',
         $uk_tables === ['product_region', 'product_sheet_row', 'product_threshold']);

/** @return array{pk:list<string>,unique:array<string,list<string>>} */
$uk_declared = static function (string $table) use ($root): array {
    $pk = [];
    $table_file = "$root/dbstruct/table_$table.txt";
    if (is_file($table_file)) {
        foreach (file($table_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $c = explode(',', $line);
            if (($c[3] ?? '') === 'PRI') {
                $pk[] = $c[0];
            }
        }
    }
    $unique = [];
    $index_file = "$root/dbstruct/index_$table.txt";
    if (is_file($index_file)) {
        $by = [];
        foreach (file($index_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $c = explode(',', $line);
            $by[$c[2]]['non_unique'] = (int)$c[1];
            $by[$c[2]]['cols'][(int)$c[3]] = $c[4];
        }
        foreach ($by as $name => $ix) {
            if ($ix['non_unique'] === 0) {
                ksort($ix['cols']);
                $unique[$name] = array_values($ix['cols']);
            }
        }
    }
    return ['pk' => $pk, 'unique' => $unique];
};

foreach ($uk_tables as $uk_table) {
    $uk_d = $uk_declared($uk_table);
    pr_check("$uk_table: dbstruct declares a primary or unique key for its ON DUPLICATE KEY", $uk_d['pk'] !== [] || $uk_d['unique'] !== []);
    # A PRIMARY KEY is built by ResourceSpace; a unique INDEX is not, so it needs the runtime ensure. A
    # table with a single-column primary key that is not auto_increment is keyed by that column.
    $uk_pk_ok = $uk_d['pk'] !== [] && !str_contains((string)file_get_contents("$root/dbstruct/table_$uk_table.txt"), 'auto_increment');
    if ($uk_pk_ok) {
        pr_check("$uk_table: the key is its natural PRIMARY KEY (" . implode(', ', $uk_d['pk']) . '), which ResourceSpace creates', true);
    } else {
        pr_check("$uk_table: its unique index is not left to ResourceSpace (pr_ensure_unique_key)",
                 $uk_d['unique'] !== [] && preg_match("/pr_ensure_unique_key\\(\\s*'$uk_table'/", $uk_all_src) === 1);
    }
}

# Every unique index dbstruct declares has a runtime ensure or a CREATE TABLE UNIQUE KEY of its own.
foreach (glob("$root/dbstruct/index_*.txt") ?: [] as $uk_index_file) {
    $uk_table = substr(basename($uk_index_file, '.txt'), strlen('index_'));
    foreach ($uk_declared($uk_table)['unique'] as $uk_name => $uk_cols) {
        $uk_covered = preg_match("/pr_ensure_unique_key\\(\\s*'$uk_table'/", $uk_all_src) === 1
            || str_contains($uk_all_src, "UNIQUE KEY $uk_name (" . implode(', ', $uk_cols) . ')')
            || str_contains($uk_all_src, "'$uk_table' => ['name' => '$uk_name'");
        pr_check("$uk_table: unique index $uk_name (" . implode(', ', $uk_cols) . ') is created unique or repaired at run time', $uk_covered);
    }
}
