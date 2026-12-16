<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Report;

use Generator;

final class Renderer
{
    public static function json(array $report): string
    {
        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    public static function markdown(array $report): string
    {
        $summary = $report['summary'];
        $text = "## JoomChecker · " . strtoupper($report['status']) . "\n\n";
        $text .= sprintf(
            "%d input(s), %d extension(s), %d error(s), %d warning(s), %d compatibility finding(s), %d notice(s).\n\n",
            $summary['packages'], $summary['extensions'], $summary['errors'], $summary['warnings'],
            $summary['compatibility'], $summary['notices']
        );
        $text .= sprintf(
            "Profile **%s** · Joomla %s · PHP %s · JED Checker %s\n\n",
            $report['policy']['profile'], $report['policy']['joomla'], $report['policy']['php'], $report['checker']['jed_reference']
        );
        foreach ($report['errors'] as $error) {
            $text .= '- **Incomplete** ' . self::literal($error['source'] . ' — ' . $error['message']) . "\n";
        }
        foreach ($report['packages'] as $package) {
            $text .= "\n### " . self::literal($package['source']) . ' · ' . $package['status'] . "\n\n";
            foreach ($package['extensions'] as $extension) {
                $text .= '- ' . self::literal(trim($extension['type'] . ' ' . $extension['name'] . ' ' . $extension['version']))
                    . ' · ' . $extension['status'] . "\n";
            }
            $text .= "\n";
            foreach (self::issues($package) as $issue) {
                $location = $issue['file'] . ($issue['line'] ? '#' . $issue['line'] : '');
                $text .= '- **' . $issue['severity'] . '** ' . self::literal($issue['rule'] . ' · ' . $location)
                    . ' — ' . self::literal($issue['message']) . "\n";
            }
        }

        return $text;
    }

    /** Keep package-controlled text inert in GitHub step summaries. */
    private static function literal(string $value): string
    {
        return '<code>' . htmlspecialchars(preg_replace('/[\x00-\x1F\x7F]/', ' ', $value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
    }

    public static function sarif(array $report): string
    {
        $results = [];
        foreach ($report['packages'] as $package) {
            foreach (self::issues($package) as $issue) {
                $path = array_map('rawurlencode', explode('/', $issue['file']));
                $location = ['artifactLocation' => ['uri' => rawurlencode($package['source']) . '/' . implode('/', $path)]];
                if ($issue['line'] !== null) {
                    $location['region'] = ['startLine' => $issue['line']];
                }
                $results[] = [
                    'ruleId' => $issue['rule'],
                    'level' => match ($issue['severity']) {
                        'error' => 'error', 'warning', 'compatibility' => 'warning', default => 'note',
                    },
                    'message' => ['text' => $issue['message'] ?: $issue['rule']],
                    'locations' => [['physicalLocation' => $location]],
                ];
            }
        }
        $notifications = array_map(static fn ($error) => [
            'level' => 'error', 'message' => ['text' => $error['source'] . ' — ' . $error['message']],
        ], $report['errors']);

        return self::json([
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'JoomChecker', 'version' => $report['checker']['version'],
                    'informationUri' => 'https://github.com/octoleo/joomchecker',
                ]],
                'invocations' => [[
                    'executionSuccessful' => !$report['errors'],
                    'toolExecutionNotifications' => $notifications,
                ]],
                'results' => $results,
            ]],
        ]);
    }

    private static function issues(array $package): Generator
    {
        yield from $package['findings'];
        foreach ($package['extensions'] as $extension) {
            yield from $extension['findings'];
        }
    }
}
