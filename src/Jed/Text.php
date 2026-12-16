<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Jed;

/** Resolve JED messages from the pinned English catalogue, independent of any host CMS. */
final class Text
{
    public static function _(string $key): string
    {
        static $messages = null;
        $messages ??= parse_ini_file(__DIR__ . '/../../resources/jed/en-GB.ini', false, INI_SCANNER_RAW);
        if (!$messages) {
            throw new \RuntimeException('JED messages are unavailable.');
        }

        return $messages[strtoupper($key)] ?? $key;
    }

    public static function sprintf(string $key, mixed ...$arguments): string
    {
        return vsprintf(self::_($key), $arguments);
    }
}
