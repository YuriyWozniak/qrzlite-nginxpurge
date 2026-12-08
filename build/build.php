<?php

/**
 * Builds the installable plugin: dist/plg_system_qrzlitenginxpurge-<version>.zip
 *
 *   php build/build.php
 *
 * The version comes from src/qrzlitenginxpurge.xml. The zip is repeatable: sorted entries, fixed times.
 */

$root     = \dirname(__DIR__);
$src      = $root . '/src';
$dist     = $root . '/dist';
$manifest = simplexml_load_file($src . '/qrzlitenginxpurge.xml');

if ($manifest === false || !preg_match('/^\d+\.\d+\.\d+$/', (string) $manifest->version)) {
    fwrite(STDERR, "No version in src/qrzlitenginxpurge.xml\n");
    exit(1);
}

$version = (string) $manifest->version;
$entries = [];
$files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if ($file->isFile()) {
        $entries[str_replace('\\', '/', substr($file->getPathname(), \strlen($src) + 1))] = $file->getPathname();
    }
}

$entries['LICENSE'] = $root . '/LICENSE';
ksort($entries, SORT_STRING);

if (!is_dir($dist) && !mkdir($dist, 0755, true)) {
    fwrite(STDERR, "Cannot create $dist\n");
    exit(1);
}

$target  = $dist . '/plg_system_qrzlitenginxpurge-' . $version . '.zip';
$archive = new ZipArchive();

if ($archive->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create $target\n");
    exit(1);
}

foreach ($entries as $name => $path) {
    $archive->addFile($path, $name);
    $archive->setMtimeName($name, 1767225600); // 2026-01-01, for repeatable builds
}

$archive->close();

echo $target, ' (', filesize($target), ' bytes, sha256 ', hash_file('sha256', $target), ")\n";
