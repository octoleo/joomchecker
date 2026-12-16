<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Tests;

use InvalidArgumentException;
use Octoleo\JoomChecker\Checker;
use Octoleo\JoomChecker\Report\Renderer;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class CheckerTest extends TestCase
{
    private const MODULE = __DIR__ . '/fixtures/mod_sample';
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/jc-test-' . bin2hex(random_bytes(8));
        mkdir($this->work, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->work . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->work);
    }

    public function testPackageRelationshipsAndRepeatableJson(): void
    {
        $module = new ZipArchive();
        $module->open($this->work . '/module.zip', ZipArchive::CREATE);
        $module->addFile(self::MODULE . '/mod_sample.xml', 'mod_sample.xml');
        $module->addFromString('mod_sample.php', <<<'CODE'
            <?php
            /** Built with JCB */
            defined('_JEXEC') or die;
            new Super___12345678_1234_1234_1234_123456789abc___Power();
            CODE);
        $module->close();
        $zip = new ZipArchive();
        $file = $this->work . '/bundle.zip';
        $zip->open($file, ZipArchive::CREATE);
        $zip->addFromString('pkg_bundle.xml', <<<'XML'
            <extension type="package" method="upgrade">
              <name>Bundle</name><packagename>bundle</packagename>
              <version>1.0.0</version>
              <files folder="parts"><file type="module" id="mod_sample" client="site">module.zip</file></files>
              <updateservers><server type="extension" name="Bundle">https://example.org/update.xml</server></updateservers>
            </extension>
            XML);
        $zip->addFile($this->work . '/module.zip', 'parts/module.zip');
        $zip->close();
        $checker = new Checker();
        $one = $checker->check([$file, $file], ['profile' => 'jcb']);
        $two = $checker->check($file, ['profile' => 'jcb']);
        self::assertSame(Renderer::json($one), Renderer::json($two));
        self::assertSame('failed', $one['status']);
        self::assertSame(1, $one['summary']['packages']);
        self::assertSame(1, $one['summary']['extensions']);
        self::assertSame([], $one['errors']);
        self::assertSame(hash_file('sha256', $file), $one['packages'][0]['sha256']);
        [$parent, $child] = $one['packages'][0]['extensions'];
        self::assertSame('package', $parent['type']);
        self::assertSame('jcb', $child['generator']);
        self::assertContains('jcb.power.unresolved', array_column($child['findings'], 'rule'));
        self::assertNotContains('jcb.power.unresolved', array_column($parent['findings'], 'rule'));
    }

    public function testSourceFailurePreservesOtherResultsWithoutLeakingSignedUrl(): void
    {
        $report = (new Checker())->check(['http://example.org/path/api-key?token=private', self::MODULE], ['fail-on' => 'never']);
        self::assertSame('incomplete', $report['status']);
        self::assertSame(1, $report['summary']['extensions']);
        self::assertSame('input', $report['errors'][0]['stage']);
        self::assertStringNotContainsString('private', Renderer::json($report));
        self::assertStringNotContainsString('api-key', Renderer::json($report));
        self::assertFalse(json_decode(Renderer::sarif($report), true)['runs'][0]['invocations'][0]['executionSuccessful']);
    }

    public function testCustomSeverityAndThresholdAreIndependent(): void
    {
        $checker = new Checker();
        $options = ['profile' => 'custom', 'rules' => ['jed.INFO_XML' => 'warning', 'jed.MANIFEST' => 'off']];
        $report = $checker->check(self::MODULE, $options);
        self::assertSame('passed', $report['status']);
        self::assertGreaterThan(0, $report['summary']['warnings']);
        self::assertSame(0, $report['summary']['notices']);
        $options['fail-on'] = 'warning';
        self::assertSame('failed', $checker->check(self::MODULE, $options)['status']);
        $this->expectException(InvalidArgumentException::class);
        $checker->check(self::MODULE, ['profile' => 'custom', 'rules' => ['jed.typo' => 'off']]);
    }

    public function testMarkdownCannotInjectHtmlOrLinks(): void
    {
        $report = (new Checker())->check(self::MODULE);
        $report['packages'][0]['source'] = "</code>\n<img src='https://example.org' />";
        $output = Renderer::markdown($report);
        self::assertStringNotContainsString('<img', $output);
        self::assertStringContainsString('&lt;img', $output);
    }

    public function testCommandWritesReportsBeforeFailing(): void
    {
        $config = $this->work . '/policy.json';
        file_put_contents($config, '{"profile":"custom","rules":{"jed.MANIFEST":"error"}}');
        $out = $this->work . '/result';
        $exit = $this->runCli(["--output=$out.json", "--summary=$out.md", "--sarif=$out.sarif", "--config=$config", '--', self::MODULE]);
        self::assertSame(1, $exit);
        self::assertSame('failed', json_decode(file_get_contents("$out.json"), true)['status']);
        self::assertStringContainsString('FAILED', file_get_contents("$out.md"));
        self::assertSame('2.1.0', json_decode(file_get_contents("$out.sarif"), true)['version']);
        self::assertSame(2, $this->runCli(['--profile=bogus', self::MODULE]));
        self::assertSame(3, $this->runCli([$this->work . '/absent.zip']));
        self::assertSame(5, $this->runCli(['--report-url=http://example.org', self::MODULE]));
        self::assertSame(0, $this->runCli(['--fail-on=never', self::MODULE]));
    }

    public function testReportCannotOverwriteTheInputArchive(): void
    {
        $archive = $this->work . '/input.zip';
        file_put_contents($archive, 'original');
        self::assertSame(2, $this->runCli(["--output=$archive", $archive]));
        self::assertSame('original', file_get_contents($archive));
    }

    private function runCli(array $args): int
    {
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/bin/joomchecker', 'check', ...$args];
        $process = proc_open($cmd, [1 => ['file', $this->work . '/stdout', 'w'], 2 => ['file', $this->work . '/stderr', 'w']], $pipes);
        return proc_close($process);
    }
}
