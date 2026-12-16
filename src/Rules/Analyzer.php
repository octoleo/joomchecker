<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Rules;

use FilesystemIterator;
use PhpParser\Error;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Additional checks over the staged package. Never include or autoload package files. */
final class Analyzer
{
    private const GENERAL_RULES = ['octoleo.php.syntax', 'octoleo.asset.manifest'];
    public const RULES = [...self::GENERAL_RULES, 'jcb.placeholder', ...PowerIndex::RULES];

    // A PHP syntax tree can consume many times the size of the source.
    private const MAX_SOURCE_BYTES = 4 * 1024 * 1024;

    /**
     * @param list<array{path:string, name:string, type:string, version:string}> $extensions
     * @return array{findings:list<array>, rules:list<string>, generators:array<string,string>, errors:list<string>}
     */
    public function scan(string $root, array $extensions, bool $jcb = false, string $php = '8.4'): array
    {
        $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString($php));
        $rules = $jcb ? self::RULES : self::GENERAL_RULES;
        $findings = $generators = $errors = [];
        $owners = array_fill_keys(array_column($extensions, 'path'), true);
        $powers = new PowerIndex();

        foreach ($this->sources($root, $owners, $jcb) as $file => $kind) {
            $data = @file_get_contents($root . '/' . $file, false, null, 0, self::MAX_SOURCE_BYTES + 1);
            if ($data === false || strlen($data) > self::MAX_SOURCE_BYTES) {
                $errors[] = "Could not analyze $file (unreadable or larger than 4 MiB).";
                continue;
            }
            if ($kind === 'asset') {
                array_push($findings, ...$this->assets($file, $data));
                continue;
            }
            if ($kind === 'manifest') {
                if (preg_match('/<extension\b/i', $data)) {
                    $xml = preg_replace_callback('/<!--.*?-->/s', static fn ($m) => str_repeat("\n", substr_count($m[0], "\n")), $data);
                    $this->placeholder($findings, $file, $xml ?? $data, 1);
                }
                continue;
            }

            $owner = $this->owner($file, $owners);
            $local = $owner === '' ? $file : substr($file, strlen($owner) + 1);
            // Before compilation the guard is PHP, but the text after ###BOM###
            // can have PHP blocks that only balance after placeholder expansion.
            if (preg_match('~^(?:admin/)?compiler/joomla_\d+/~', $local)
                && preg_match('~defined\([\'"]_JCB_TEMPLATE[\'"]\)\s+or\s+die;\s*\?>\s*(?=###BOM###)~', $data, $guard, PREG_OFFSET_CAPTURE)) {
                $data = substr($data, 0, $guard[0][1] + strlen($guard[0][0]));
            }
            if (preg_match('~(?:generated|built|compiled|created)\s+(?:by|with|using)\s+(?:Joomla Component Builder|JCB)\b~i', substr($data, 0, 2048))
                || str_contains($data, 'The power autoloader for this project (JPATH_')
                || preg_match('~^libraries/(?:jcb_powers|vendor_jcb)/[^/]+/src/~', $local)
            ) {
                $generators[$owner] = 'jcb';
            }

            try {
                $nodes = $parser->parse($data);
                if ($jcb && $nodes !== null) {
                    $powers->inspect($nodes, $owner, $file);

                    // A raw ###KEY### is a PHP line comment. Ignore explanatory comments.
                    foreach ($parser->getTokens() as $token) {
                        if (($token->id === T_COMMENT && str_starts_with($token->text, '###'))
                            || $token->id === T_CONSTANT_ENCAPSED_STRING) {
                            $this->placeholder($findings, $file, $token->text, $token->line);
                        }
                    }
                }
            } catch (Error $e) {
                $findings[] = [
                    'rule' => 'octoleo.php.syntax',
                    'severity' => 'error',
                    'file' => $file,
                    'line' => max(1, $e->getStartLine()),
                    'message' => $e->getRawMessage(),
                ];
            } finally {
                unset($nodes);
            }
        }
        if ($jcb) {
            array_push($findings, ...$powers->findings());
            $generators += $powers->generators();
        }

        return compact('findings', 'rules', 'generators', 'errors');
    }

    /** File order determines the first reported use of a missing Power. */
    private function sources(string $root, array $owners, bool $jcb): array
    {
        $sources = [];
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator($directory);
        foreach ($files as $entry) {
            if ($entry->isLink() || !$entry->isFile()) {
                continue;
            }
            $file = str_replace(DIRECTORY_SEPARATOR, '/', $files->getSubPathname());
            $extension = strtolower($entry->getExtension());
            if ($entry->getFilename() === 'joomla.asset.json') {
                $sources[$file] = 'asset';
            } elseif ($jcb && $extension === 'xml' && isset($owners[str_replace(DIRECTORY_SEPARATOR, '/', $files->getSubPath())])) {
                $sources[$file] = 'manifest';
            } elseif (in_array($extension, ['php', 'phtml', 'php5', 'inc'], true)) {
                $sources[$file] = 'php';
            }
        }
        ksort($sources, SORT_STRING);

        return $sources;
    }

    /** Match the nearest extension root, including nested Joomla packages. */
    private function owner(string $file, array $owners): string
    {
        $dir = dirname($file);
        while ($dir !== '.' && !isset($owners[$dir])) {
            $dir = dirname($dir);
        }

        return $dir === '.' ? '' : $dir;
    }

    private function placeholder(array &$findings, string $file, string $source, int $line): void
    {
        // Only known compiler keys. Brackets and hashes are also common in template engines.
        $keys = 'component(?:_name|namespace)?|namespaceprefix|actualversion|xmlversion|'
            . 'power_autoloader|bom|builddate|langprefix|view|views|administrator';
        $pattern = '/###(?:' . $keys . ')###|\[\[\[(?:' . $keys . ')\]\]\]/i';
        if (preg_match($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
            [$key, $offset] = $matches[0];
            $findings[] = [
                'rule' => 'jcb.placeholder',
                'severity' => 'warning',
                'file' => $file,
                'line' => $line + substr_count($source, "\n", 0, $offset),
                'message' => "Possible unresolved JCB compiler placeholder $key.",
            ];
        }
    }

    private function assets(string $file, string $data): array
    {
        $issue = static fn (string $message, string $severity = 'error'): array => [
            'rule' => 'octoleo.asset.manifest',
            'severity' => $severity,
            'file' => $file,
            'line' => null,
            'message' => $message,
        ];

        try {
            $registry = json_decode($data, false, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return [$issue('Invalid Joomla web asset JSON. ' . $error->getMessage())];
        }

        if (!is_array($registry->assets ?? null)) {
            return [$issue('The Joomla web asset registry requires an assets array.')];
        }

        $seen = $findings = [];
        foreach ($registry->assets as $i => $asset) {
            if (!is_string($asset->name ?? null) || trim($asset->name) === ''
                || !is_string($asset->type ?? null) || trim($asset->type) === '') {
                $findings[] = $issue("Asset at index $i requires a name and type.");
                continue;
            }

            $type = strtolower($asset->type);
            if (isset($seen[$type][$asset->name])) {
                $findings[] = $issue("Asset at index $i repeats a name and type in this registry.", 'warning');
            }
            $seen[$type][$asset->name] = true;
        }

        return $findings;
    }
}
