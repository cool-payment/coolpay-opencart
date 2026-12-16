<?php

/**
 * Zips the contents of one folder (entry names relative to it, no top folder), with ZipArchive (no zip binary
 * needed). OpenCart's installer expects install.json, admin/, catalog/, ... at the root of the .ocmod.zip.
 *
 * Usage: php make-zip.php <folder> <out.zip>
 */

declare(strict_types=1);

[, $folder, $out] = $argv + [null, null, null];
if ($folder === null || !is_dir($folder) || $out === null) {
    fwrite(STDERR, "usage: make-zip.php <folder> <out.zip>\n");
    exit(2);
}
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "cannot write $out\n");
    exit(1);
}
$root = (string) realpath($folder);
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
$paths = [];
foreach ($files as $file) {
    $paths[] = $file->getPathname();
}
sort($paths);
foreach ($paths as $path) {
    $name = substr($path, strlen($root) + 1);
    if (is_dir($path)) {
        $zip->addEmptyDir($name);
    } else {
        $zip->addFile($path, $name);
    }
}
$zip->close();
