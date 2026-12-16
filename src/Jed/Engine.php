<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Jed;

use Octoleo\JoomChecker\Jed\Upstream\Rule\Rules;

/** Runs the pinned JED rules against one package, preserving its nested extension context. */
final class Engine
{
    public const VERSION = '3.4.0';

    // Explicit registration also works inside PHARs and cannot pick up classes from a scan target.
    public const RULES = [
        'jed.INFO_XML' => Rules\XmlInfoRule::class,
        'jed.PH3' => Rules\XmlLicenseRule::class,
        'jed.MANIFEST' => Rules\XmlManifestRule::class,
        'jed.XMLFILES' => Rules\XmlFilesRule::class,
        'jed.US1' => Rules\XmlUpdateServerRule::class,
        'jed.PH1' => Rules\GplRule::class,
        'jed.PH2' => Rules\JexecRule::class,
        'jed.Framework' => Rules\FrameworkRule::class,
        'jed.PHP' => Rules\PhpRule::class,
        'jed.Security' => Rules\SecurityRule::class,
        'jed.errorreporting' => Rules\ErrorReportingRule::class,
        'jed.encoding' => Rules\EncodingRule::class,
        'jed.Jamss' => Rules\JamssRule::class,
        'jed.LANG' => Rules\LanguageRule::class,
    ];

    /**
     * @param string $root Absolute path to an already staged, symlink-free tree.
     * @return array{findings:list<array>,errors:list<string>,rules:list<string>}
     */
    public function scan(string $root, string $joomla = '6', string $php = '8.4', bool $deep = false): array
    {
        $findings = $errors = $rules = [];
        if (!is_dir($root) || !is_readable($root)) {
            return ['findings' => [], 'errors' => ['Cannot read the staged JED input.'], 'rules' => []];
        }

        $inventory = new Inventory($root, self::version($joomla), self::version($php), $deep);
        foreach (self::RULES as $id => $class) {
            // A failed rule must never masquerade as a passing rule or corrupt JSON on stdout.
            set_error_handler(static function (int $level): bool {
                if (($level & error_reporting()) !== 0) {
                    throw new \RuntimeException('JED rule could not process its input.');
                }
                return true;
            }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);

            try {
                $rule = new $class($root, null, $inventory);
                $rule->getReport()->setBasedir($root);
                $rule->check();

                foreach ($rule->getReport()->getData()['issues'] as $issue) {
                    if ($issue['type'] === 'passed') {
                        continue;
                    }
                    $findings[] = [
                        'rule' => $id,
                        'severity' => $issue['type'],
                        'file' => ltrim(str_replace('\\', '/', $issue['location']), '/') ?: '.',
                        'line' => $issue['line'] > 0 ? $issue['line'] : null,
                        'message' => self::message((string) $issue['text']),
                    ];
                }
                $rules[] = $id;
            } catch (\Throwable $error) {
                $errors[] = sprintf('%s could not complete (%s).', $id, $error::class);
            } finally {
                restore_error_handler();
                unset($rule);
            }
        }

        return compact('findings', 'errors', 'rules');
    }

    private static function version(string $version): string
    {
        return str_contains($version, '.') ? $version : $version . '.0';
    }

    private static function message(string $text): string
    {
        // Upstream embeds highlighted *source lines* in HTML. Only retain the matched API.
        $text = preg_replace_callback('~<pre>(.*?)</pre>~is', static function (array $match): string {
            return preg_match('~<b>([^<]+)</b>~i', $match[1], $name) ? ' ' . $name[1] . ' ' : ' ';
        }, $text) ?? '';
        $text = str_replace(['<br />', '<br>', '<br/>'], ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/[\x00-\x20\x7f]+/', ' ', $text));
    }
}
