<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Tests;

use Octoleo\JoomChecker\Jed\Engine;
use PHPUnit\Framework\TestCase;

final class JedEngineTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jed-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testAllRuleFamiliesRunAndProduceTranslatedFindings(): void
    {
        file_put_contents($this->dir . '/foo.xml', <<<'XML'
            <extension type="module">
              <name>Example</name>
              <files><filename module="mod_example">missing.php</filename></files>
            </extension>
            XML);
        file_put_contents($this->dir . '/extra.sh', "#!/bin/sh\n");
        file_put_contents($this->dir . '/foo.php', <<<'CODE'
            <?php
            echo Text::_('JSUBMIT');
            echo Text::_('COM_EXAMPLE_MISSING');
            error_reporting(0);
            echo base64_encode('never-include-this-source-line');
            echo create_function('example', 'never-include-this-source-line');
            echo JFactory::getConfig();
            CODE);

        $result = (new Engine())->scan($this->dir, deep: true);
        self::assertSame([], $result['errors']);
        self::assertSame(array_keys(Engine::RULES), $result['rules']);
        self::assertCount(14, $result['rules']);
        self::assertEqualsCanonicalizing($result['rules'], array_unique(array_column($result['findings'], 'rule')));

        $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($this->dir, $json);
        self::assertStringNotContainsString('never-include-this-source-line', $json);
        self::assertStringNotContainsString('JSUBMIT', $json);
        self::assertStringNotContainsString('COM_JEDCHECKER_', $json);
        self::assertStringContainsString('COM_EXAMPLE_MISSING', $json);
        self::assertStringContainsString('missing.php', $json);
        self::assertStringContainsString('JEXEC', $json);
        self::assertStringContainsString('create_function', $json);
        self::assertStringNotContainsString('<pre>', $json);

        $encoding = array_values(array_filter($result['findings'], fn ($row) => $row['rule'] === 'jed.encoding'));
        self::assertSame('foo.php', $encoding[0]['file']);
        self::assertSame(5, $encoding[0]['line']);
        self::assertSame('warning', $encoding[0]['severity']);
    }

    public function testPackageUpdateServerCoversChildren(): void
    {
        mkdir($this->dir . '/mod_example');
        file_put_contents($this->dir . '/pkg_example.xml', <<<'XML'
            <extension type="package" method="upgrade">
                <name>Example</name>
                <packagename>example</packagename>
                <files><file type="module" id="mod_example" client="site">mod_example.zip</file></files>
                <updateservers><server type="extension" name="Example">https://example.org/updates.xml</server></updateservers>
            </extension>
            XML);
        file_put_contents($this->dir . '/mod_example/mod_example.xml', <<<'XML'
            <extension type="module" client="site"><name>Example</name></extension>
            XML);

        $result = (new Engine())->scan($this->dir);
        self::assertSame([], $result['errors']);
        self::assertNotContains('jed.US1', array_column($result['findings'], 'rule'));
        self::assertContains('mod_example/mod_example.xml', array_column($result['findings'], 'file'));
    }

    public function testTargetsAndDeepScanAreIsolatedAcrossRuns(): void
    {
        file_put_contents($this->dir . '/check.php', <<<'CODE'
            <?php
            $value = lcg_value();
            echo base64_encode($value);
            echo File::exists($file);
            CODE);
        $engine = new Engine();
        $old = $engine->scan($this->dir, '5.4', '8.2');
        $new = $engine->scan($this->dir, '6', '8.4', true);
        self::assertSame([], $old['errors']);
        self::assertSame([], $new['errors']);
        self::assertNotContains('jed.PHP', array_column($old['findings'], 'rule'));
        self::assertNotContains('jed.Jamss', array_column($old['findings'], 'rule'));
        self::assertContains('jed.PHP', array_column($new['findings'], 'rule'));
        self::assertContains('jed.Jamss', array_column($new['findings'], 'rule'));
        self::assertStringNotContainsString('removed in Joomla! 6', json_encode($old, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('removed in Joomla! 6', json_encode($new, JSON_THROW_ON_ERROR));
        self::assertSame($old, $engine->scan($this->dir, '5.4', '8.2'));
    }

    public function testUnavailableLanguageDataCausesAnIncompleteScan(): void
    {
        $result = (new Engine())->scan($this->dir, '99');
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('jed.LANG', $result['errors'][0]);
        self::assertNotContains('jed.LANG', $result['rules']);
        self::assertCount(13, $result['rules']);
    }

    public function testManifestCannotImportOutsideLanguageKeysOrResolveEntities(): void
    {
        $stage = $this->dir . '/staged';
        mkdir($stage);
        file_put_contents($this->dir . '/mod_example.sys.ini', 'MOD_EXAMPLE="Outside marker"');
        file_put_contents($stage . '/mod_example.xml', <<<'XML'
            <extension type="module" client="site">
              <name>MOD_EXAMPLE</name>
              <languages folder=".."><language tag="en-GB">mod_example.sys.ini</language></languages>
            </extension>
            XML);
        file_put_contents($stage . '/other.xml', <<<'XML'
            <!DOCTYPE extension [<!ENTITY marker "Do not expand">]>
            <extension type="module" client="site"><name>&marker;</name></extension>
            XML);
        $result = (new Engine())->scan($stage);
        self::assertSame([], $result['errors']);
        $messages = implode("\n", array_column($result['findings'], 'message'));
        self::assertStringContainsString('MOD_EXAMPLE', $messages);
        self::assertStringNotContainsString('Outside marker', $messages);
        self::assertStringNotContainsString('Do not expand', $messages);
        self::assertNotContains('other.xml', array_column($result['findings'], 'file'));
    }
}
