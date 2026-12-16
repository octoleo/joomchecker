<?php

declare(strict_types=1);

// Called with a clean application tree by tools/build.sh.
if ($argc !== 3 || !is_dir($argv[1]) || file_exists($argv[2])) {
    fwrite(STDERR, "Usage: php -d phar.readonly=0 tools/build-phar.php APP_DIR NEW.phar\n");
    exit(2);
}

$root = realpath($argv[1]);
$archive = new Phar($argv[2], 0, 'joomchecker.phar');
$archive->startBuffering();
$archive->setSignatureAlgorithm(Phar::SHA256);
$archive->setStub(<<<'STUB'
#!/usr/bin/env php
<?php
Phar::mapPhar('joomchecker.phar');
require 'phar://joomchecker.phar/bin/joomchecker';
__HALT_COMPILER();
STUB);

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$paths = [];
foreach ($files as $file) {
    if ($file->isLink() || !$file->isFile()) {
        throw new RuntimeException('Unexpected build input: ' . $file->getPathname());
    }
    $paths[] = substr($file->getPathname(), strlen($root) + 1);
}

sort($paths, SORT_STRING);
foreach ($paths as $path) {
    $contents = file_get_contents($root . '/' . $path);
    if ($contents === false) {
        throw new RuntimeException('Could not read ' . $path);
    }
    if ($path === 'bin/joomchecker') {
        $contents = preg_replace('/\A#![^\n]*\n/', '', $contents);
    }
    $archive->addFromString($path, $contents);
}

$archive->stopBuffering();
chmod($argv[2], 0755);
