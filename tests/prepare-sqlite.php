<?php
declare(strict_types=1);

// Only local fixtures. No application, inventory, network or shared /tmp files.
$script = file_get_contents(dirname(__DIR__).'/roles/datahub-pipeline/files/prepare-sqlite.sh');
function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

// Run the actual schema and validation SQL on every platform.
check(preg_match("/'(CREATE TABLE data\\(.*?;)'/", $script, $schema) === 1, 'Missing bootstrap SQL');
check(preg_match("/'(SELECT id, data .*?; PRAGMA quick_check;)'/", $script, $check) === 1, 'Missing validation SQL');
$db = new SQLite3(':memory:');
$db->enableExceptions(true);
check($db->exec($schema[1]) && $db->exec($check[1]), 'Empty table must be valid');
check($db->querySingle('SELECT count(*) FROM data') === 0, 'No invented links');
$db->exec("INSERT INTO data(id,data) VALUES ('x','{}')");
check($db->exec($check[1]) && $db->querySingle('PRAGMA quick_check') === 'ok', 'Valid table with a link');
$db->exec('ALTER TABLE data RENAME COLUMN id TO wrong_id');
try {
    $db->exec($check[1]);
    throw new RuntimeException('Wrong schema accepted');
} catch (Exception $error) {
    if (!str_contains($error->getMessage(), 'no such column')) throw $error;
}
$db->close();
echo "PASS: empty, populated and invalid lookup schemas.\n";

if (PHP_OS_FAMILY !== 'Linux') {
    echo "SKIP: the staging script requires Linux with Bash and sqlite3.\n";
    exit;
}

$dir = __DIR__.'/sqlite-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$source = "$dir/export.sqlite";
$target = "$dir/import.datahub_record_ids.sqlite";
$run = static function (bool $initial, bool $success = true) use ($dir, $source, $target): void {
    $args = ['/bin/bash', "$dir/prepare.sh", $source, basename($target)];
    if ($initial) $args[] = '--initial';
    $process = proc_open($args, [2=>['pipe', 'w']], $pipes, $dir, ['PATH'=>'/usr/bin:/bin']);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    check((proc_close($process) === 0) === $success, "Unexpected staging result: $error");
};
try {
    file_put_contents("$dir/prepare.sh", str_replace('/tmp/', './', $script));
    $run(true);
    check(!file_exists($source), 'Never create the public export');
    $db = new SQLite3($target);
    check($db->querySingle('SELECT COUNT(*) FROM data') === 0, 'Start with no files');
    $db->exec("INSERT INTO data(id,data) VALUES ('old','{}')");
    $db->close();
    $old = hash_file('sha256', $target);
    $run(true);
    $run(false, false);
    check(hash_file('sha256', $target) === $old, 'Keep a good copy if the source disappears');
    file_put_contents($source, 'broken');
    $run(true);
    $run(false, false);
    check(hash_file('sha256', $target) === $old, 'Keep a good copy if the source is corrupt');
    file_put_contents($target, 'broken');
    $run(true);
    $db = new SQLite3($target, SQLITE3_OPEN_READONLY);
    check($db->querySingle('SELECT COUNT(*) FROM data') === 0, 'Recover from two invalid files');
    $db->close();
    unlink($source);
    $db = new SQLite3($source);
    $db->exec($schema[1]);
    $db->exec("INSERT INTO data(id,data) VALUES ('new','{}')");
    $db->close();
    $run(false);
    $db = new SQLite3($target, SQLITE3_OPEN_READONLY);
    check($db->querySingle('SELECT id FROM data') === 'new', 'Apply the regenerated export');
    $db->close();
    echo "PASS: automatic recovery, mandatory refresh and replacement.\n";
} finally {
    foreach ([$source, $target, "$dir/prepare.sh"] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($dir);
}
