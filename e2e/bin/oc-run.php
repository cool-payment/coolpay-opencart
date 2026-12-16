<?php

/**
 * Test helper: connects to the database of the OpenCart shop given as the first argument (credentials from its
 * config.php) and runs the PHP code read from stdin with $db (mysqli) and $p (table prefix) in scope. The code
 * echoes JSON. Used by the e2e suite to read order state; never shipped in the extension zip.
 */

declare(strict_types=1);

$shop = $argv[1] ?? '';
if ($shop === '' || !is_file($shop . '/config.php')) {
    fwrite(STDERR, "usage: oc-run.php <shop dir> < code.php\n");
    exit(2);
}
require $shop . '/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_init();
// Integers and decimals as PHP numbers, so the JSON the tests read has numbers.
$db->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1);
$db->real_connect(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
$db->set_charset('utf8mb4');
$p = DB_PREFIX;

/** All rows of a query as associative arrays. */
function rows(mysqli $db, string $sql): array
{
    return $db->query($sql)->fetch_all(MYSQLI_ASSOC);
}

/** The first column of the first row, or null. */
function value(mysqli $db, string $sql)
{
    $row = $db->query($sql)->fetch_row();

    return $row === null ? null : $row[0];
}

$code = stream_get_contents(STDIN);
eval($code);
