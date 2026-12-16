<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Package;

use DOMDocument;
use RuntimeException;
use SimpleXMLElement;

/** Track extension boundaries separately from the shared tree used by JED rules. */
final class Inventory
{
    public const RULES = [
        'package.manifest', 'package.empty', 'package.path', 'package.missing',
        'package.duplicate', 'package.id', 'package.type', 'package.group',
    ];

    private array $extensions = [];
    private array $findings = [];
    private array $visited = [];
    private int $members = 0;

    /** @param array<string, string> $archives original ZIP names => expanded directories */
    public function __construct(private readonly string $root, private readonly array $archives)
    {
    }

    /** @return array{list<array{path:string, name:string, type:string, version:string}>, list<array>} */
    public function collect(): array
    {
        $this->visit('');

        return [$this->extensions, $this->findings];
    }

    /** Shared by the installer inventory and JED rules. No DTD fetching, entity substitution or XInclude. */
    public static function readManifest(string $file): ?SimpleXMLElement
    {
        if (is_link($file) || !is_file($file) || filesize($file) > Stager::MAX_XML_BYTES) {
            return null;
        }
        $document = new DOMDocument();
        $data = @file_get_contents($file);
        if (!$data || !$document->loadXML($data, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT)
            || $document->doctype?->entities->length > 0
            || !in_array($document->documentElement?->nodeName, ['extension', 'install'], true)) {
            return null;
        }

        return simplexml_import_dom($document);
    }

    /**
     * Recognise Joomla manifests by XML root, ignoring adjacent form/config XML.
     * Two matches suffice to diagnose an ambiguous installation directory.
     *
     * @return array<string, SimpleXMLElement>
     */
    public static function manifests(string $dir): array
    {
        $found = [];
        $entries = @scandir($dir);
        if ($entries === false) {
            throw new RuntimeException('Cannot list a package directory.');
        }
        foreach ($entries as $name) {
            if (!str_ends_with(strtolower($name), '.xml')) {
                continue;
            }
            $manifest = self::readManifest($dir . '/' . $name);
            if ($manifest === null) {
                continue;
            }
            $found[$name] = $manifest;
            if (count($found) === 2) {
                break;
            }
        }

        return $found;
    }

    private function visit(string $path, ?SimpleXMLElement $reference = null, bool $allowWrapper = true): void
    {
        if (isset($this->visited[$path])) {
            $this->error('duplicate', $path, 'The package declares the same extension more than once.');
            return;
        }
        $this->visited[$path] = true;
        $directory = $this->root . ($path === '' ? '' : '/' . $path);
        $manifests = self::manifests($directory);
        if (!$manifests && $allowWrapper) {
            // Joomla accepts an archive containing one enclosing directory.
            $entries = array_values(array_diff(scandir($directory), ['.', '..', '.DS_Store', '__MACOSX']));
            $child = ($path === '' ? '' : $path . '/') . ($entries[0] ?? '');
            if (count($entries) === 1 && is_dir($directory . '/' . $entries[0])
                && !in_array($child, $this->archives, true)) {
                $this->visit($child, $reference, false);
                return;
            }
        }
        if (!$manifests) {
            $this->error('manifest', $path ?: '.', 'Missing or invalid Joomla extension manifest.');
            return;
        }

        $prefix = $path === '' ? '' : $path . '/';
        $file = $prefix . array_key_first($manifests);
        if (count($manifests) > 1) {
            $this->error('manifest', $file, 'Multiple Joomla manifests in one installation directory.');
        }

        $xml = reset($manifests);
        $type = trim((string) $xml['type']);
        $name = trim((string) $xml->name);
        $this->extensions[] = [
            'path' => $path,
            'name' => $name !== '' ? $name : pathinfo($file, PATHINFO_FILENAME),
            'type' => $type,
            'version' => trim((string) $xml->version),
        ];

        if ($name === '' || $type === '') {
            $this->error('manifest', $file, 'The manifest must specify the extension name and type.');
        }
        if ($reference !== null) {
            if ((string) $reference['type'] !== $type) {
                $this->error('type', $file, 'The extension type differs from the package declaration.');
            }
            if ($type === 'plugin' && (string) $reference['group'] !== (string) $xml['group']) {
                $this->error('group', $file, 'The plugin group differs from the package declaration.');
            }
        }
        if ($type === 'package') {
            $this->members($xml, $file, $prefix);
        }
    }

    private function members(SimpleXMLElement $xml, string $file, string $prefix): void
    {
        if (!isset($xml->files->file)) {
            $this->error('empty', $file, 'The package declares no extensions.');
            return;
        }
        $folder = trim((string) $xml->files['folder']);
        if (str_starts_with($folder, '/')) {
            $this->error('path', $file, 'Invalid package folder path.');
            return;
        }
        $folder = rtrim($folder, '/');
        foreach ($xml->files->file as $child) {
            if (++$this->members > 1000) {
                throw new RuntimeException('The package declares too many members.');
            }
            $relative = ($folder === '' || $folder === '.' ? '' : $folder . '/') . trim((string) $child);
            if (!Stager::validPath($relative)) {
                $this->error('path', $file, 'Invalid package member path.');
                continue;
            }
            $member = $prefix . $relative;
            $target = $this->archives[$member] ?? $member;
            if (!is_dir($this->root . '/' . $target) || (!isset($this->archives[$member])
                && in_array($member, $this->archives, true))) {
                $this->error('missing', $file, 'Missing package member: ' . $relative);
                continue;
            }
            if (trim((string) $child['id']) === '') {
                $this->error('id', $file, 'Missing package member ID for ' . $relative);
            }
            $this->visit($target, $child);
        }
    }

    private function error(string $id, string $file, string $message): void
    {
        $this->findings[] = [
            'rule' => 'package.' . $id,
            'severity' => 'error',
            'file' => $file,
            'line' => null,
            'message' => $message,
        ];
    }
}
