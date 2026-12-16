<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Package;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class Inspector
{
    /**
     * A manifest at the requested root takes precedence over ZIPs in that directory.
     * This preserves package context when scanning a checkout or an unpacked package.
     *
     * @return list<string> Absolute paths, sorted and deduplicated.
     */
    public function resolve(string $source, bool $recursive = false): array
    {
        if ($source === '' || str_contains($source, "\0") || str_contains($source, '://')) {
            throw new RuntimeException('Expected a local file, directory or glob.');
        }

        $matches = file_exists($source) ? [$source] : glob($source, GLOB_ERR | GLOB_NOSORT);
        if (!$matches) {
            throw new RuntimeException('No files matched the package source.');
        }

        $paths = [];
        foreach ($matches as $match) {
            $path = realpath($match);
            if ($path === false || is_link(rtrim($match, '/\\')) || !is_readable($path)) {
                throw new RuntimeException('A package source is unreadable or a symbolic link.');
            }
            if (is_file($path)) {
                $paths[$path] = true;
            } elseif (is_dir($path)) {
                $found = $this->discover($path, $recursive);
                if (!$found) {
                    // Inspect even a malformed extension to report its missing manifest.
                    $found[] = $path;
                }
                foreach ($found as $item) {
                    $paths[$item] = true;
                }
            } else {
                throw new RuntimeException('Expected a regular file or directory.');
            }
        }
        ksort($paths, SORT_STRING);

        return array_keys($paths);
    }

    /** @return list<string> */
    private function discover(string $path, bool $recursive): array
    {
        if (Inventory::manifests($path) !== []) {
            return [$path];
        }

        $found = [];
        foreach (new FilesystemIterator($path) as $item) {
            if ($item->isLink()) {
                continue;
            }
            // A broken package manifest must not silently turn its children
            // into standalone inputs and leave the parent unchecked.
            if ($item->isFile() && preg_match('/^pkg_.+\.xml$/iD', $item->getFilename())) {
                return [$path];
            }
            if ($item->isFile() && strtolower($item->getExtension()) === 'zip') {
                $found[] = $item->getPathname();
            } elseif ($recursive && $item->isDir() && !in_array($item->getFilename(), Stager::VCS, true)) {
                array_push($found, ...$this->discover($item->getPathname(), true));
            }
        }

        return $found;
    }

    /**
     * Invoke the consumer with a private working copy. All paths in the inventory
     * and findings are relative to that copy and use forward slashes.
     *
     * @template T
     * @param callable(string, array, array): T $consume
     * @return T
     */
    public function inspect(string $path, callable $consume): mixed
    {
        $source = realpath($path);
        if ($source === false || is_link(rtrim($path, '/\\')) || (!is_dir($source) && !is_file($source))) {
            throw new RuntimeException('The package source is not a local directory or regular file.');
        }

        $root = sys_get_temp_dir() . '/joomchecker-' . bin2hex(random_bytes(16));
        if (!@mkdir($root, 0700)) {
            throw new RuntimeException('Cannot create a private package directory.');
        }
        try {
            $archives = (new Stager($root))->stage($source);
            [$extensions, $findings] = (new Inventory($root, $archives))->collect();

            return $consume($root, $extensions, $findings);
        } finally {
            $entries = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                if ($item->isLink() || !$item->isDir()) {
                    unlink($item->getPathname());
                } else {
                    rmdir($item->getPathname());
                }
            }
            rmdir($root);
        }
    }
}
