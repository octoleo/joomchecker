<?php

/**
 * @package    Joomla.JEDChecker
 *
 * @copyright  Copyright (C) 2021 - 2026 Open Source Matters, Inc. All rights reserved.
 *
 * @license    GNU General Public Licence version 2 or later; see LICENCE.txt
 */

// Adapted for JoomChecker on 2026-12-16. See docs/jed.md.
namespace Octoleo\JoomChecker\Jed\Upstream\Helper;

use Joomla\Filesystem\Folder;
use Octoleo\JoomChecker\Package\Inventory;

/**
 * CheckerHelper provides static utility methods used across JEDChecker rules.
 *
 * @since  3.0.0
 */
abstract class CheckerHelper
{
    public const CLEAN_HTML     = 1;
    public const CLEAN_COMMENTS = 2;
    public const CLEAN_STRINGS  = 4;

    /**
     * cleanPhpCode
     *
     * Removes unnecessary PHP code from a string, based on specified options.
     *
     * @param   string  $content
     * @param   int     $options
     *
     * @return string
     *
     * @since  3.0.0
     */
    public static function cleanPhpCode(string $content, int $options = self::CLEAN_HTML | self::CLEAN_COMMENTS): string
    {
        $isCleanHtml     = $options & self::CLEAN_HTML;
        $isCleanComments = $options & self::CLEAN_COMMENTS;
        $isCleanStrings  = $options & self::CLEAN_STRINGS;

        if (! preg_match('/<\?(?:php\s|\s|=)/i', $content, $match, PREG_OFFSET_CAPTURE)) {
            return $isCleanHtml ? '' : $content;
        }

        $pos          = $match[0][1];
        $code         = substr($content, 0, $pos);
        $cleanContent = $isCleanHtml ? self::removeContent($code) : $code;

        while (preg_match('/[\'"`]|<<<|\/\*|\/\/|#|\?>/', $content, $match, PREG_OFFSET_CAPTURE, $pos)) {
            $foundPos     = (int)$match[0][1];
            $cleanContent .= substr($content, $pos, $foundPos - $pos);
            $pos          = $foundPos;

            switch ($match[0][0]) {
                case '"':
                case "'":
                    $q = $match[0][0];

                    if (! preg_match("/$q(?>[^$q\\\\]+|\\\\.)*$q/As", $content, $match, 0, $pos)) {
                        return $cleanContent . ($isCleanStrings ? $q : substr($content, $pos));
                    }

                    $code         = substr($match[0], 1, -1);
                    $cleanContent .= $q . ($isCleanStrings ? self::removeContent($code, $q === '"') : $code) . $q;
                    $pos += \strlen($match[0]);
                    break;

                case '`':
                    if (! preg_match("/`(?>[^`\\\\]+|\\\\.)*`/As", $content, $match, 0, $pos)) {
                        return $cleanContent . substr($content, $pos);
                    }

                    $code         = $match[0];
                    $cleanContent .= $code;
                    $pos += \strlen($code);
                    break;

                case '<<<':
                    $cleanContent .= '<<<';
                    $pos += 3;

                    // Spaces/tabs are allowed after <<<, and the line may end with \r\n.
                    if (! preg_match('/[ \t]*([a-z_]\w*|\'[a-z_]\w*\'|"[a-z_]\w*")\r?\n/iA', $content, $match, 0, $pos)) {
                        break;
                    }

                    $identifier   = $match[1];
                    $cleanContent .= $match[0];
                    $pos += \strlen($match[0]);

                    // The closing marker is the bare label (no quotes, also for <<<'EOT' and <<<"EOT")
                    // at the start of a line, optionally indented (PHP 7.3+), and not followed by
                    // another identifier character.
                    $label = trim($identifier, '\'"');

                    if (
                        ! preg_match(
                            '/^[ \t]*' . preg_quote($label, '/') . '\b/m',
                            $content,
                            $match,
                            PREG_OFFSET_CAPTURE,
                            $pos
                        )
                    ) {
                        return $cleanContent . ($isCleanStrings ? '' : substr($content, $pos));
                    }

                    $foundPos     = (int)$match[0][1] + \strlen($match[0][0]) - \strlen($label);
                    $code         = substr($content, $pos, $foundPos - $pos);
                    $cleanContent .= ($isCleanStrings ? self::removeContent(
                        $code,
                        $identifier[0] !== "'"
                    ) : $code) . $label;
                    $pos += \strlen($code) + \strlen($label);
                    break;

                case '/*':
                    $cleanContent .= '/*';
                    $pos += 2;

                    $endPos = strpos($content, '*/', $pos);

                    if ($endPos === false) {
                        return $isCleanComments ? $cleanContent : $cleanContent . substr($content, $pos);
                    }

                    $code         = substr($content, $pos, $endPos - $pos);
                    $cleanContent .= $isCleanComments ? self::removeContent($code) : $code;
                    $cleanContent .= '*/';
                    $pos          = $endPos + 2;
                    break;

                case '//':
                case '#':
                    // "#[" opens a PHP 8 attribute, not a comment: keep it and go on scanning
                    // its content (and any code after it on the same line) as code.
                    if ($match[0][0] === '#' && ($content[$pos + 1] ?? '') === '[') {
                        $cleanContent .= '#[';
                        $pos += 2;
                        break;
                    }

                    $commentLen = strcspn($content, "\r\n", $pos);
                    $endPhpPos  = strpos($content, '?>', $pos);

                    if ($endPhpPos !== false && $endPhpPos < $pos + $commentLen) {
                        $commentLen = $endPhpPos - $pos;
                    }

                    if (! $isCleanComments) {
                        $cleanContent .= substr($content, $pos, $commentLen);
                    }

                    $pos += $commentLen;
                    break;

                case '?>':
                    $cleanContent .= '?>';
                    $pos += 2;

                    if (! preg_match('/<\?(?:php\s|\s|=)/i', $content, $match, PREG_OFFSET_CAPTURE, $pos)) {
                        return $cleanContent . ($isCleanHtml ? '' : substr($content, $pos));
                    }

                    $foundPos     = (int)$match[0][1];
                    $code         = substr($content, $pos, $foundPos - $pos);
                    $cleanContent .= $isCleanHtml ? self::removeContent($code) : $code;

                    $phpPreamble  = $match[0][0];
                    $cleanContent .= $phpPreamble;
                    $pos          = $foundPos + \strlen($phpPreamble);
                    break;
            }
        }

        $cleanContent .= substr($content, $pos);

        return $cleanContent;
    }

    /**
     * removeContent
     *
     * Removes unnecessary content from a string, based on specified options.
     *
     * @param   string  $content
     * @param   bool    $parse
     *
     * @return string
     *
     * @since  3.0.0
     */
    protected static function removeContent(string $content, bool $parse = false): string
    {
        if (! $parse) {
            return self::cleanLines($content);
        }

        $pos          = 0;
        $cleanContent = '';

        while (preg_match('/\n|\\\\|\{\$|\$\{/', $content, $match, PREG_OFFSET_CAPTURE, $pos)) {
            $foundPos     = (int)$match[0][1];
            $cleanContent .= self::cleanLines(substr($content, $pos, $foundPos - $pos));
            $pos          = $foundPos;

            switch ($match[0][0]) {
                case "\n":
                    $cleanContent .= "\n";
                    $pos++;
                    break;

                case '\\':
                    $pos++;

                    if ($pos < \strlen($content) && $content[$pos] === "\n") {
                        $cleanContent .= "\\\n";
                    }

                    $pos++;
                    break;

                case '{$':
                case '${':
                    $posx   = $pos + 2;
                    $braces = 1;
                    $strlen = \strlen($content);

                    while ($braces > 0 && $posx < $strlen) {
                        $q = $content[$posx];

                        switch ($q) {
                            case '{':
                                $braces++;
                                break;

                            case '}':
                                $braces--;
                                break;

                            case '"':
                            case "'":
                                if (! preg_match("/$q(?>[^$q\\\\]+|\\\\.)*$q/As", $content, $match, 0, $posx)) {
                                    return $cleanContent . substr($content, $pos);
                                }

                                $posx += \strlen($match[0]);
                                break;

                            case '`':
                                if (! preg_match("/`.*?`/As", $content, $match, 0, $posx)) {
                                    return $cleanContent . substr($content, $pos);
                                }

                                $posx += \strlen($match[0]);
                                break;
                        }

                        $posx++;
                    }

                    $cleanContent .= substr($content, $pos, $posx - $pos);
                    $pos          = $posx;
                    break;
            }
        }

        return $cleanContent;
    }

    /**
     * cleanLines
     *
     * Removes unnecessary line breaks from a string, based on specified options.
     *
     * @param   string  $content
     *
     * @return string
     *
     * @since  3.0.0
     */
    protected static function cleanLines(string $content): string
    {
        return str_repeat("\n", substr_count($content, "\n"));
    }

    /**
     * findManifests
     *
     * Find and return XML manifest files within a given directory.
     *
     * @param   string  $basedir
     *
     * @return array
     *
     * @since 3.0.0
     */
    public static function findManifests(string $basedir, array &$documents): array
    {
        $files = Folder::files($basedir, '\.xml$', true, true);

        $excludeList = [];
        $parsed = [];

        foreach ($files as $file) {
            $xml = Inventory::readManifest($file);

            if ($xml === null) {
                $excludeList[] = $file;
                continue;
            }
            $parsed[$file] = $xml;
            if ((string)$xml['type'] === 'component' && isset($xml->administration->files['folder'])) {
                $excludeList[] = \dirname($file) . '/' . trim($xml->administration->files['folder'], ' /') . '/' . basename(
                    $file
                );
            } elseif ((string)$xml['type'] === 'file' && isset($xml->fileset->files)) {
                foreach ($xml->fileset->files as $child) {
                    if (isset($child['folder'])) {
                        $excludeList[] = \dirname($file) . '/' . trim($child['folder'], ' /') . '/' . basename($file);
                    }
                }
            }
        }

        $files = array_diff($files, $excludeList);
        foreach ($files as $file) {
            $documents[$file] = $parsed[$file];
        }
        usort($files, [__CLASS__, 'sortPathsCmp']);

        return $files;
    }

    /**
     * getElementName
     *
     * Returns the element name from an XML manifest.
     *
     * @param   \SimpleXMLElement  $xml
     *
     * @return string
     *
     * @since  3.0.0
     */
    public static function getElementName(\SimpleXMLElement $xml): string
    {
        $type = (string)$xml['type'];

        if (isset($xml->element)) {
            $extension = (string)$xml->element;
        } else {
            $extension = (string)$xml->name;

            if (isset($xml->files)) {
                foreach ($xml->files->children() as $child) {
                    if (isset($child[$type])) {
                        $extension = (string)$child[$type];
                    }
                }
            }
        }

        $extension = strtolower(ltrim((string) preg_replace('/[^A-Z0-9_.-]/i', '', $extension), '.'));

        if ($type === 'component' && strpos($extension, 'com_') !== 0) {
            $extension = 'com_' . $extension;
        }

        return $extension;
    }

    /**
     * resolveAliases
     *
     * Resolves PHP class aliases in the given content by replacing them with their fully qualified names.
     *
     * @param   string  $content
     *
     * @return string
     *
     * @since  3.0.0
     */
    public static function resolveAliases(string $content): string
    {
        $aliases = [];

        // Single imports: use A\B\C; / use A\B\C as D;
        if (preg_match_all('/\buse\s+([\\\\\w]+)(?:\s+as\s+(\w+))?\s*;/i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                self::addAlias($aliases, $match[1], $match[2] ?? null);
                $content = str_replace($match[0], self::cleanLines($match[0]), $content);
            }
        }

        // Group imports: use A\B\{C, D as E};
        if (preg_match_all('/\buse\s+([\\\\\w]+?)\\\\\{([^}]*)\}\s*;/i', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                foreach (explode(',', $match[2]) as $item) {
                    if (preg_match('/^\s*([\\\\\w]+)(?:\s+as\s+(\w+))?\s*$/i', $item, $itemMatch)) {
                        self::addAlias($aliases, $match[1] . '\\' . $itemMatch[1], $itemMatch[2] ?? null);
                    }
                }

                $content = str_replace($match[0], self::cleanLines($match[0]), $content);
            }
        }

        if (\count($aliases) === 0) {
            return $content;
        }

        // One pass over the content, so a name that was already expanded is never rewritten again.
        // Only bare names are replaced: not a part of a qualified name (preceded by "\"), a variable
        // ("$Name"), or a property/method/constant ("->Name", "?->Name", "::Name").
        $names = array_map(static fn (string $alias): string => preg_quote($alias, '/'), array_keys($aliases));

        return preg_replace_callback(
            '/(?<![\\\\$\w]|->|::)\b(?:' . implode('|', $names) . ')\b/',
            static fn (array $match): string => $aliases[$match[0]],
            $content
        );
    }

    /**
     * addAlias
     *
     * Registers the name under which an imported class is used in the code.
     *
     * @param   array        $aliases  Alias => fully qualified name
     * @param   string       $fqn      The imported name
     * @param   string|null  $alias    The "as" alias, if any
     *
     * @return void
     *
     * @since  3.4.0
     */
    protected static function addAlias(array &$aliases, string $fqn, ?string $alias): void
    {
        if ($alias === null || $alias === '') {
            $path  = explode('\\', $fqn);
            $alias = end($path);
        }

        if ($alias !== '' && $alias !== false) {
            $aliases[$alias] = $fqn;
        }
    }

    /**
     * sortPathsCmp
     *
     * A comparison function for sorting paths by depth.
     *
     * @param   string  $path1
     * @param   string  $path2
     *
     * @return integer
     *
     * @since  3.0.0
     */
    public static function sortPathsCmp(string $path1, string $path2): int
    {
        $depth1 = substr_count($path1, '/');
        $depth2 = substr_count($path2, '/');

        return ($depth1 === $depth2) ? strcmp($path1, $path2) : ($depth1 - $depth2);
    }

    /**
     * splitLines
     *
     * Splits a string into an array of lines, handling different line endings. A line break at the
     * very end does not start another (empty) line, so the result has as many entries as file().
     *
     * @param   string  $content
     *
     * @return array
     *
     * @since  3.0.0
     */
    public static function splitLines(string $content): array
    {
        // Not (?!$) after the line break: without the D modifier "$" also matches before a final
        // "\n", so the last line break(s) were not split ("a\n\n" gave one line, "a\r\nb\r\n" ended
        // with "b\r\n").
        $content = preg_replace("/(?:\r\n|\n|\r)\\z/", '', $content);

        return preg_split("/\r\n|\n|\r/", $content);
    }

    /**
     * isInsidePackage
     *
     * Whether a path taken from a manifest stays inside the package. A manifest entry such as
     * "../../../../etc/passwd" must not be used to probe the server's file system.
     *
     * @param   string  $relativePath  A path relative to the manifest's folder
     *
     * @return  bool
     *
     * @since   3.4.0
     */
    public static function isInsidePackage(string $relativePath): bool
    {
        $path = str_replace('\\', '/', $relativePath);

        if ($path !== '' && ($path[0] === '/' || preg_match('#^[a-zA-Z]:/#', $path) || str_contains($path, '://'))) {
            return false;
        }

        return ! \in_array('..', explode('/', $path), true);
    }

}
