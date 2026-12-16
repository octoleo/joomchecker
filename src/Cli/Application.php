<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Cli;

use InvalidArgumentException;
use JsonException;
use Octoleo\JoomChecker\Checker;
use Octoleo\JoomChecker\Report\Renderer;
use Octoleo\JoomChecker\Transport\Transport;
use RuntimeException;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

final class Application
{
    private const OPTIONS = [
        'profile' => 'jed, recommended (default), strict, jcb or custom',
        'config' => 'Trusted JSON policy file',
        'fail-on' => 'error (default), warning (strict default), notice or never',
        'joomla' => 'Joomla target, e.g. 5.4 or 6 (default)',
        'php' => 'PHP compatibility target, 8.0–8.5 (default 8.4)',
        'format' => 'json (default), markdown or sarif',
        'output' => 'Write the primary report to this file instead of stdout',
        'summary' => 'Also write a Markdown report to this file',
        'sarif' => 'Also write a SARIF 2.1.0 report to this file',
        'report-url' => 'Post JSON to this HTTPS endpoint',
        'email' => 'Email JSON to these comma-separated recipients',
    ];

    public function run(array $argv): int
    {
        $definition = new InputDefinition([
            new InputArgument('command', InputArgument::OPTIONAL),
            new InputArgument('sources', InputArgument::IS_ARRAY),
            new InputOption('help', 'h', InputOption::VALUE_NONE, 'Show command help'),
            new InputOption('version', 'V', InputOption::VALUE_NONE, 'Show version'),
            new InputOption('recursive', 'r', InputOption::VALUE_NONE, 'Discover extensions in subdirectories'),
            new InputOption('deep', null, InputOption::VALUE_NONE, 'Use JED deep analysis'),
        ]);
        foreach (self::OPTIONS as $name => $description) {
            $definition->addOption(new InputOption($name, null, InputOption::VALUE_REQUIRED, $description));
        }

        try {
            $input = new ArgvInput($argv, $definition);
            if ($input->getOption('version')) {
                echo 'JoomChecker ' . Checker::version() . "\n";
                return 0;
            }
            if (count($argv) === 1 || $input->getOption('help') || $input->getArgument('command') === 'help') {
                echo "JoomChecker " . Checker::version() . "\n\nUsage: joomchecker check [options] SOURCE...\n";
                echo "SOURCE can be an extension directory, ZIP, quoted glob or HTTPS URL.\n\n";
                foreach ($definition->getOptions() as $option) {
                    printf("  %-24s %s\n", '--' . $option->getName() . ($option->acceptValue() ? '=VALUE' : ''), $option->getDescription());
                }
                return 0;
            }
            if ($input->getArgument('command') !== 'check') {
                throw new InvalidArgumentException('Expected the check command. See joomchecker --help.');
            }
            $format = $input->getOption('format') ?? 'json';
            if (!in_array($format, ['json', 'markdown', 'sarif'], true)) {
                throw new InvalidArgumentException('Expected json, markdown or sarif format.');
            }
            $options = $this->policy($input);
            $sources = $input->getArgument('sources');
            $outputs = [];
            foreach (['output' => $format, 'summary' => 'markdown', 'sarif' => 'sarif'] as $key => $type) {
                $path = $input->getOption($key);
                if ($path !== null) {
                    if ($path === '' || str_contains($path, '://')) {
                        throw new InvalidArgumentException('Expected a local output path.');
                    }
                    $directory = realpath(dirname($path));
                    $target = $directory . DIRECTORY_SEPARATOR . basename($path);
                    if (!$directory || !is_dir($directory) || isset($outputs[$target])
                        || is_link($path) || (file_exists($path) && !is_file($path))) {
                        throw new InvalidArgumentException('Use distinct local report paths in existing directories.');
                    }
                    if (is_file($target)) {
                        $this->protectInputs($target, $sources, $input->getOption('config'));
                    }
                    $outputs[$target] = $type;
                }
            }
            $report = (new Checker())->check($sources, $options);
        } catch (ExceptionInterface) {
            return self::diagnostic('Invalid command arguments. See joomchecker --help.', 2);
        } catch (InvalidArgumentException|JsonException $e) {
            return self::diagnostic($e->getMessage(), 2);
        } catch (Throwable $e) {
            return self::diagnostic('Could not complete the scan (' . $e::class . ').', 4);
        }

        $json = Renderer::json($report);
        $render = static fn (string $type) => match ($type) {
            'json' => $json, 'markdown' => Renderer::markdown($report), 'sarif' => Renderer::sarif($report),
        };
        $failed = false;
        if ($input->getOption('output') === null) {
            echo $render($format);
        }
        foreach ($outputs as $path => $type) {
            $contents = $render($type);
            $tmp = @tempnam(dirname($path), '.joomchecker-');
            if (!$tmp || @file_put_contents($tmp, $contents) !== strlen($contents) || !@rename($tmp, $path)) {
                if ($tmp) {
                    @unlink($tmp);
                }
                self::diagnostic("Unable to write $type report.", 5);
                $failed = true;
            }
        }

        $transport = new Transport();
        foreach (['report-url' => 'post', 'email' => 'email'] as $option => $method) {
            if (($destination = $input->getOption($option)) !== null) {
                try {
                    $transport->$method($destination, $json);
                } catch (RuntimeException $e) {
                    self::diagnostic($e->getMessage(), 5);
                    $failed = true;
                } catch (Throwable) {
                    self::diagnostic('Unable to deliver the report.', 5);
                    $failed = true;
                }
            }
        }

        if ($report['errors']) {
            return in_array('rule', array_column($report['errors'], 'stage'), true) ? 4 : 3;
        }

        return $failed ? 5 : (int) ($report['status'] === 'failed');
    }

    private function protectInputs(string $target, array $sources, ?string $config): void
    {
        if (($config !== null && realpath($config) === $target) || strtolower(pathinfo($target, PATHINFO_EXTENSION)) === 'zip') {
            throw new InvalidArgumentException('A report would overwrite a policy or package.');
        }
        foreach ($sources as $source) {
            if (!str_contains($source, '://') && (realpath($source) === $target
                || (!file_exists($source) && in_array($target, array_map('realpath', glob($source) ?: []), true)))) {
                throw new InvalidArgumentException('A report would overwrite an input file.');
            }
        }
    }

    private function policy(ArgvInput $input): array
    {
        $options = [];
        if (($path = $input->getOption('config')) !== null) {
            if (str_contains($path, '://') || !is_file($path) || filesize($path) > 65536
                || ($config = @file_get_contents($path)) === false) {
                throw new InvalidArgumentException('Cannot read local policy file (maximum 64 KiB).');
            }
            $options = json_decode($config, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($options) || !str_starts_with(ltrim($config), '{')) {
                throw new InvalidArgumentException('Expected a JSON policy object.');
            }
        }
        foreach (['profile', 'fail-on', 'joomla', 'php', 'deep', 'recursive'] as $key) {
            if (($value = $input->getOption($key)) !== null && $value !== false) {
                $options[$key] = $value;
            }
        }

        return $options;
    }

    private static function diagnostic(string $message, int $code): int
    {
        fwrite(STDERR, 'JoomChecker: ' . $message . "\n");
        return $code;
    }
}
