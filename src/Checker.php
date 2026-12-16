<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker;

use InvalidArgumentException;
use Octoleo\JoomChecker\Jed\Engine;
use Octoleo\JoomChecker\Package\Inspector;
use Octoleo\JoomChecker\Package\Inventory;
use Octoleo\JoomChecker\Report\Report;
use Octoleo\JoomChecker\Rules\Analyzer;
use Octoleo\JoomChecker\Transport\Transport;
use RuntimeException;
use Throwable;

/** Public library entry point. No global output, delivery or process exit. */
final class Checker
{
    public function __construct(
        private readonly Inspector $inspector = new Inspector(),
        private readonly Engine $jed = new Engine(),
        private readonly Analyzer $analyzer = new Analyzer(),
        private readonly Transport $transport = new Transport(),
    ) {
    }

    public static function version(): string
    {
        return trim(file_get_contents(dirname(__DIR__) . '/VERSION'));
    }

    /**
     * @param string|list<string> $sources Local paths, glob expressions or HTTPS URLs.
     * @return array The complete versioned JSON report as PHP data.
     */
    public function check(string|array $sources, array $options = []): array
    {
        $policy = new Policy($options);
        $report = new Report($policy);
        $seen = [];
        if (!$sources) {
            throw new InvalidArgumentException('Supply at least one extension or package.');
        }
        foreach ((array) $sources as $source) {
            if (!is_string($source) || trim($source) === '') {
                throw new InvalidArgumentException('Each source must be a non-empty string.');
            }
            // Do not record the URL, even its path can carry an access token.
            $remote = str_contains($source, '://');
            $label = $remote ? 'download-' . (count($seen) + 1) . '.zip' : basename($source);
            try {
                if ($remote) {
                    if (!isset($seen[$source])) {
                        $seen[$source] = true;
                        $this->transport->download($source, fn (string $file) => $this->scan($file, $label, $policy, $report));
                    }
                    continue;
                }
                foreach ($this->inspector->resolve($source, $policy->recursive) as $file) {
                    if (!isset($seen[$file])) {
                        $seen[$file] = true;
                        $this->scan($file, basename($file), $policy, $report);
                    }
                }
            } catch (RuntimeException $e) {
                $report->error('input', $label, $e->getMessage());
            }
        }

        return $report->result();
    }

    private function scan(string $file, string $name, Policy $policy, Report $report): void
    {
        try {
            $this->inspector->inspect($file, function (string $root, array $extensions, array $findings) use ($policy, $name, $report, $file) {
                try {
                    $jed = $this->jed->scan($root, $policy->joomla, $policy->php, $policy->deep);
                    $extra = $policy->profile === 'jed' ? [] : $this->analyzer->scan(
                        $root, $extensions, in_array($policy->profile, ['jcb', 'custom'], true), $policy->php
                    );
                    $report->package(
                        $name,
                        is_file($file) ? hash_file('sha256', $file) : null,
                        $extensions,
                        array_merge($findings, $jed['findings'], $extra['findings'] ?? []),
                        array_merge(Inventory::RULES, $jed['rules'], $extra['rules'] ?? []),
                        $extra['generators'] ?? [],
                        array_merge($jed['errors'], $extra['errors'] ?? []),
                    );
                } catch (Throwable $error) {
                    $report->error('rule', $name, 'Unable to finish analysis (' . $error::class . ').');
                }
            });
        } catch (RuntimeException $error) {
            $report->error('input', $name, $error->getMessage());
        }
    }
}
