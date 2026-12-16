<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker;

use InvalidArgumentException;
use Octoleo\JoomChecker\Jed\Engine;
use Octoleo\JoomChecker\Rules\Analyzer;

/** Local configuration is data only. It can never set network destinations or load plugins. */
final readonly class Policy
{
    private const WEIGHTS = ['info' => 0, 'notice' => 1, 'compatibility' => 2, 'warning' => 2, 'error' => 3, 'never' => 4];

    public string $profile;
    public string $threshold;
    public string $joomla;
    public string $php;
    public bool $deep;
    public bool $recursive;
    public array $rules;

    public function __construct(array $options = [])
    {
        if (in_array(null, $options, true)
            || array_diff(array_keys($options), ['profile', 'fail-on', 'php', 'joomla', 'deep', 'recursive', 'rules'])) {
            throw new InvalidArgumentException('Unsupported configuration key.');
        }
        $profile = $options['profile'] ?? 'recommended';
        $threshold = $options['fail-on'] ?? ($profile === 'strict' ? 'warning' : 'error');
        $joomla = $options['joomla'] ?? '6';
        $php = $options['php'] ?? '8.4';
        if (!in_array($profile, ['jed', 'recommended', 'strict', 'jcb', 'custom'], true)
            || !in_array($threshold, ['error', 'warning', 'notice', 'never'], true)) {
            throw new InvalidArgumentException('Invalid profile or fail-on threshold.');
        }
        if (!is_string($joomla) || !preg_match('/^[456](?:\.\d+)?$/D', $joomla)
            || !is_string($php) || !preg_match('/^8\.[0-5]$/D', $php)) {
            throw new InvalidArgumentException('Use a Joomla 4, 5 or 6 target and a PHP 8.0 to 8.5 target as strings.');
        }
        if (!is_bool($options['recursive'] ?? false) || !is_bool($options['deep'] ?? false)
            || !is_array($options['rules'] ?? [])) {
            throw new InvalidArgumentException('Expected boolean flags and a rules object.');
        }
        $this->profile = $profile;
        $this->threshold = $threshold;
        $this->joomla = $joomla;
        $this->php = $php;
        $this->deep = $options['deep'] ?? false;
        $this->recursive = $options['recursive'] ?? false;
        $this->rules = $options['rules'] ?? [];
        if (($profile === 'custom') !== (bool) $this->rules) {
            throw new InvalidArgumentException('Only the custom profile accepts and requires rule overrides.');
        }
        foreach ($this->rules as $id => $action) {
            if ((!isset(Engine::RULES[$id]) && !in_array($id, Analyzer::RULES, true))
                || !in_array($action, ['off', 'info', 'notice', 'warning', 'error'], true)) {
                throw new InvalidArgumentException('Unknown rule ID or severity in custom profile.');
            }
        }
    }

    public function apply(array $issue): ?array
    {
        $issue['severity'] = $this->rules[$issue['rule']] ?? $issue['severity'];

        return $issue['severity'] === 'off' ? null : $issue;
    }

    public function fails(string $severity): bool
    {
        return self::WEIGHTS[$severity] >= self::WEIGHTS[$this->threshold];
    }
}
