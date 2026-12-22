<?php
declare(strict_types=1);

require __DIR__ . '/../../tools/cleanup.php';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

$source = file_get_contents(__DIR__ . '/../../assets/js/modules/products.js');
check(is_string($source) && preg_match('/export const cats = \[(.*?)\n\];/s', $source, $match) === 1,
    'static storefront category list is present');
preg_match_all("~'images/([^']+)'~", $match[1], $paths);
check(!empty($paths[1]) && !array_diff($paths[1], cleanup_static_category_covers()),
    'cleanup preserves every storefront category cover');

$dir = sys_get_temp_dir() . '/sz-mail-fixture-' . bin2hex(random_bytes(8));
check(mkdir($dir, 0700), 'disposable mail test directory created');
try {
    file_put_contents("$dir/fixture.eml", 'synthetic log');
    file_put_contents("$dir/retained.txt", 'synthetic data to retain');
    $link = PHP_OS_FAMILY !== 'Windows' && symlink("$dir/retained.txt", "$dir/linked.eml");
    check(cleanup_mail_logs(false, 0, $dir) === 1, 'only ordinary mail log is counted');
    check(cleanup_mail_logs(true, 0, $dir) === 1, 'only ordinary mail log is removed');
    check(is_file("$dir/retained.txt") && (!$link || is_link("$dir/linked.eml")), 'linked and unrelated files remain');
} finally {
    foreach (['fixture.eml', 'linked.eml', 'retained.txt'] as $entry) {
        $path = "$dir/$entry";
        if (is_link($path) || is_file($path)) unlink($path);
    }
    rmdir($dir);
}
