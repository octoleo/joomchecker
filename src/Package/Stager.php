<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Package;

use FilesystemIterator;
use RuntimeException;
use ZipArchive;

/** One budget per package, including every nested ZIP and every local file. */
final class Stager
{
    public const VCS = ['.git', '.svn', '.hg'];
    public const MAX_XML_BYTES = 8 * 1024 * 1024;
    private const MAX_BYTES = 500 * 1024 * 1024;
    private const MAX_ENTRIES = 50000;
    private const MAX_ARCHIVES = 200;
    private const MAX_DEPTH = 5;

    private int $remaining = self::MAX_BYTES;
    /** @var array<string, string> case-folded path => original path */
    private array $seen = [];
    /** @var list<array{string, int}> */
    private array $pending = [];

    public function __construct(private readonly string $root)
    {
    }

    /** @return array<string, string> original ZIP names => expanded directories */
    public function stage(string $source): array
    {
        if (is_dir($source)) {
            $this->copyDirectory($source, '');
        } else {
            $this->unpack($source, '', 0);
        }

        // Drain a queue so an archive cannot overwrite an existing file or
        // directory and expansion depth does not depend on traversal order.
        $archives = [];
        for ($i = 0; isset($this->pending[$i]); ++$i) {
            [$relative, $depth] = $this->pending[$i];
            $target = substr($relative, 0, -4);
            if (isset($this->seen[mb_strtolower($target, 'UTF-8')])) {
                throw new RuntimeException('A nested ZIP conflicts with another package entry.');
            }
            $this->prepare($target, true);
            $this->unpack($this->root . '/' . $relative, $target . '/', $depth);
            $archives[$relative] = $target;
            unlink($this->root . '/' . $relative);
        }

        return $archives;
    }

    private function copyDirectory(string $dir, string $prefix): void
    {
        foreach (new FilesystemIterator($dir) as $item) {
            if (in_array($item->getFilename(), self::VCS, true) || $item->getPathname() === $this->root) {
                continue;
            }
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())) {
                throw new RuntimeException('The package contains a symbolic link or special file.');
            }
            $relative = $prefix . $item->getFilename();
            $this->prepare($relative, $item->isDir());
            if ($item->isDir()) {
                $this->copyDirectory($item->getPathname(), $relative . '/');
            } else {
                $this->write($relative, @fopen($item->getPathname(), 'rb'), $item->getSize(), 0);
            }
        }
    }

    private function unpack(string $file, string $prefix, int $depth): void
    {
        $zip = new ZipArchive();
        if (filesize($file) > self::MAX_BYTES || @$zip->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid or oversized ZIP archive.');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES - count($this->seen)) {
                throw new RuntimeException('The package contains too many entries.');
            }
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $stat = $zip->statIndex($index);
                if (!$stat || !$zip->getExternalAttributesIndex($index, $os, $attributes)) {
                    throw new RuntimeException('Cannot read ZIP entry metadata.');
                }
                $directory = str_ends_with($stat['name'], '/');
                $mode = ($attributes >> 16) & 0170000;
                if ($os === ZipArchive::OPSYS_UNIX && $mode !== 0 && $mode !== ($directory ? 0040000 : 0100000)) {
                    throw new RuntimeException('The ZIP contains a symbolic link or special file.');
                }
                if ($stat['encryption_method'] !== 0 || ($directory && $stat['size'] !== 0)) {
                    throw new RuntimeException('Encrypted or malformed ZIP entry.');
                }
                $relative = $prefix . ($directory ? substr($stat['name'], 0, -1) : $stat['name']);
                $this->prepare($relative, $directory);
                if (!$directory) {
                    $this->write($relative, @$zip->getStreamIndex($index), $stat['size'], $depth, $stat['crc']);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** Permit only unambiguous, portable relative paths in private staging. */
    public static function validPath(string $path): bool
    {
        if (strlen($path) > 2048 || substr_count($path, '/') >= 64
            || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\\\\:\x00-\x1f\x7f]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strlen($part) > 255) {
                return false;
            }
        }

        return true;
    }

    private function prepare(string $relative, bool $directory): void
    {
        if (!self::validPath($relative)) {
            throw new RuntimeException('Unsafe or excessively long package path.');
        }
        $path = '';
        foreach (explode('/', $relative) as $part) {
            $path .= ($path === '' ? '' : '/') . $part;
            $key = mb_strtolower($path, 'UTF-8');
            $destination = $this->root . '/' . $path;
            $isDir = $path !== $relative || $directory;
            if (isset($this->seen[$key])) {
                if (!$isDir || $this->seen[$key] !== $path || !is_dir($destination)) {
                    throw new RuntimeException('Conflicting package paths.');
                }
            } else {
                // Count implicit directories too. A single entry can create many.
                if (count($this->seen) >= self::MAX_ENTRIES) {
                    throw new RuntimeException('The package contains too many entries.');
                }
                $this->seen[$key] = $path;
                if ($isDir && !@mkdir($destination, 0700)) {
                    throw new RuntimeException('Cannot create a package directory.');
                }
            }
        }
    }

    /** @param resource|false $input */
    private function write(string $path, mixed $input, int $size, int $depth, ?int $crc = null): void
    {
        if ($input === false) {
            throw new RuntimeException('Cannot open a package entry.');
        }
        $destination = $this->root . '/' . $path;
        try {
            $suffix = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $limit = match ($suffix) {
                'xml' => self::MAX_XML_BYTES,
                'php', 'php3', 'php4', 'php5', 'phps', 'phtml', 'inc', 'html', 'htaccess', 'gif' => 8 * 1024 * 1024,
                'js', 'css', 'ini' => 32 * 1024 * 1024,
                default => self::MAX_BYTES,
            };
            if ($size < 0 || $size > min($limit, $this->remaining)) {
                throw new RuntimeException('The package exceeds the extraction size limit.');
            }

            $output = @fopen($destination, 'xb');
            if ($output === false) {
                throw new RuntimeException('Cannot create a staged file.');
            }
            try {
                // Bound the actual stream too, even for incorrect archive metadata.
                if (@stream_copy_to_stream($input, $output, $size + 1) !== $size || !fflush($output)) {
                    throw new RuntimeException('Incomplete or corrupt package entry.');
                }
            } finally {
                fclose($output);
            }
            if ($crc !== null && hash_file('crc32b', $destination) !== sprintf('%08x', $crc)) {
                throw new RuntimeException('Corrupt ZIP entry checksum.');
            }
            $this->remaining -= $size;
            if ($suffix === 'zip') {
                if ($depth >= self::MAX_DEPTH || count($this->pending) >= self::MAX_ARCHIVES) {
                    throw new RuntimeException('Too many nested ZIP archives or nesting levels.');
                }
                $this->pending[] = [$path, $depth + 1];
            }
        } finally {
            fclose($input);
        }
    }
}
