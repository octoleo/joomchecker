<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Report;

use Octoleo\JoomChecker\Checker;
use Octoleo\JoomChecker\Jed\Engine;
use Octoleo\JoomChecker\Policy;

/** Aggregate once per scan. Each finding belongs to exactly one extension or its container. */
final class Report
{
    private array $packages = [];
    private array $errors = [];
    private bool $failed = false;
    private array $summary = [
        'packages' => 0, 'extensions' => 0, 'errors' => 0, 'warnings' => 0,
        'notices' => 0, 'compatibility' => 0, 'info' => 0, 'incomplete_rules' => 0,
    ];

    public function __construct(private readonly Policy $policy)
    {
    }

    public function error(string $stage, string $source, string $message): void
    {
        $this->errors[] = compact('stage', 'source', 'message');
        if ($stage === 'rule') {
            ++$this->summary['incomplete_rules'];
        }
    }

    public function package(
        string $source,
        ?string $sha256,
        array $extensions,
        array $issues,
        array $rules,
        array $generators,
        array $errors,
    ): void {
        ++$this->summary['packages'];
        $owners = [];
        foreach ($extensions as $i => $extension) {
            if ($extension['type'] !== 'package') {
                ++$this->summary['extensions'];
            }
            $owners[$extension['path']] = $i;
            $extensions[$i] += [
                'generator' => $generators[$extension['path']] ?? 'unknown',
                'status' => $errors ? 'incomplete' : 'passed',
                'findings' => [],
            ];
        }
        $status = $errors ? 'incomplete' : 'passed';
        foreach ($errors as $message) {
            $this->error('rule', $source, $message);
        }
        $findings = [];
        usort($issues, static fn ($a, $b) =>
            [$a['file'], $a['line'], $a['rule'], $a['message']] <=> [$b['file'], $b['line'], $b['rule'], $b['message']]);
        foreach ($issues as $item) {
            if (($issue = $this->policy->apply($item)) === null) {
                continue;
            }
            $dir = dirname($issue['file']);
            while ($dir !== '.' && $dir !== '/' && !isset($owners[$dir])) {
                $dir = dirname($dir);
            }
            $owner = $owners[$dir] ?? $owners[''] ?? null;
            $key = match ($issue['severity']) {
                'error' => 'errors', 'warning' => 'warnings', 'notice' => 'notices',
                default => $issue['severity'],
            };
            ++$this->summary[$key];
            if ($this->policy->fails($issue['severity'])) {
                $this->failed = true;
                if (!$errors) {
                    $status = 'failed';
                    if ($owner !== null) {
                        $extensions[$owner]['status'] = 'failed';
                    }
                }
            }
            if ($owner === null) {
                $findings[] = $issue;
            } else {
                $extensions[$owner]['findings'][] = $issue;
            }
        }
        $this->packages[] = compact('source', 'sha256', 'status', 'rules', 'findings', 'extensions');
    }

    public function result(): array
    {
        $version = Checker::version();
        $status = $this->errors ? 'incomplete' : ($this->failed ? 'failed' : 'passed');

        return [
            'schema_version' => '1.0',
            'checker' => ['name' => 'joomchecker', 'version' => $version, 'ruleset' => $version, 'jed_reference' => Engine::VERSION],
            'policy' => [
                'profile' => $this->policy->profile, 'fail_on' => $this->policy->threshold, 'joomla' => $this->policy->joomla,
                'php' => $this->policy->php, 'deep' => $this->policy->deep, 'rules' => (object) $this->policy->rules,
            ],
            'status' => $status,
            'summary' => $this->summary,
            'packages' => $this->packages,
            'errors' => $this->errors,
        ];
    }
}
