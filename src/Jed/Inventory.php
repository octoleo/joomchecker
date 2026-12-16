<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Jed;

use Joomla\Filesystem\Folder;
use Octoleo\JoomChecker\Jed\Upstream\Helper\CheckerHelper;

/** Shared only by the rules checking one staged, read-only package. */
final class Inventory
{
    private ?array $phpFiles = null;
    private ?array $manifests = null;
    /** @var array<string, \SimpleXMLElement> */
    private array $documents = [];

    public function __construct(
        private readonly string $root,
        public readonly string $joomla = '6.0',
        public readonly string $php = '8.4',
        public readonly bool $deep = false,
    ) {
    }

    /** @return list<string> */
    public function phpFiles(): array
    {
        return $this->phpFiles ??= Folder::files($this->root, '\.php$', true, true);
    }

    /** @return list<string> */
    public function manifests(): array
    {
        return $this->manifests ??= CheckerHelper::findManifests($this->root, $this->documents);
    }

    public function xml(string $file): \SimpleXMLElement
    {
        return $this->documents[$file];
    }

    /** @return array<string, true> */
    public function languageKeys(): array
    {
        $major = (int) $this->joomla;
        $keys = file(__DIR__ . "/../../resources/jed/joomla-$major.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$keys) {
            throw new \RuntimeException('Missing Joomla language data.');
        }

        return array_fill_keys($keys, true);
    }
}
