<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Tests;

use FilesystemIterator;
use Octoleo\JoomChecker\Package\Inspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

final class PackageInspectorTest extends TestCase
{
    private const MODULE = '<extension type="module"><name>mod_test</name><version>1.2.3</version></extension>';

    private string $dir;
    private Inspector $inspector;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/package-test-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->inspector = new Inspector();
    }

    protected function tearDown(): void
    {
        $files = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file->isLink() || !$file->isDir()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->dir);
    }

    private function zip(string $name, array $entries): string
    {
        $path = $this->dir . '/' . $name;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();

        return $path;
    }

    public function testPackageTracksNestedZipAndFolderChildrenAndRemovesTemporaryFiles(): void
    {
        $module = $this->zip('mod_test.zip', ['mod_test.xml' => self::MODULE, 'config.xml' => '<config/>']);
        $inner = $this->zip('inner.zip', [
            'pkg_inner.xml' => '<extension type="package"><name>pkg_inner</name><files>'
                . '<file type="module" id="mod_test">mod_test.zip</file></files></extension>',
            'mod_test.zip' => file_get_contents($module),
        ]);
        $outer = $this->zip('outer.zip', [
            'pkg_outer.xml' => '<extension type="package"><name>pkg_outer</name><files folder="parts">'
                . '<file type="package" id="pkg_inner">inner.zip</file>'
                . '<file type="plugin" id="test" group="system">plugin</file></files></extension>',
            'parts/inner.zip' => file_get_contents($inner),
            'parts/plugin/test.xml' => '<extension type="plugin" group="system"><name>plg_test</name></extension>',
        ]);

        $root = $this->inspector->inspect($outer, function (string $root, array $extensions, array $findings) {
            self::assertSame([], $findings);
            self::assertSame(['', 'parts/inner', 'parts/inner/mod_test', 'parts/plugin'], array_column($extensions, 'path'));
            self::assertSame(['package', 'package', 'module', 'plugin'], array_column($extensions, 'type'));
            self::assertSame('1.2.3', $extensions[2]['version']);
            self::assertFileExists($root . '/parts/inner/mod_test/mod_test.xml');
            self::assertFileDoesNotExist($root . '/parts/inner.zip');

            return $root;
        });
        self::assertDirectoryDoesNotExist($root);
        self::assertFileExists($outer);
    }

    public function testSourcePatternsAreStableAndManifestPreventsSplittingThePackage(): void
    {
        $b = $this->zip('b.zip', ['mod_test.xml' => self::MODULE]);
        $a = $this->zip('a.zip', ['mod_test.xml' => self::MODULE]);
        mkdir($this->dir . '/src');
        file_put_contents($this->dir . '/src/mod_test.xml', self::MODULE);
        self::assertSame([$a, $b], $this->inspector->resolve($this->dir));
        self::assertSame([$a, $b], $this->inspector->resolve($this->dir . '/*.zip'));
        self::assertSame([$a, $b, $this->dir . '/src'], $this->inspector->resolve($this->dir, true));
        file_put_contents($this->dir . '/pkg_test.xml', '<extension type="package"><name>pkg</name></extension>');
        self::assertSame([$this->dir], $this->inspector->resolve($this->dir, true));
        file_put_contents($this->dir . '/pkg_test.xml', '<extension type="package">');
        self::assertSame([$this->dir], $this->inspector->resolve($this->dir, true));
    }

    public function testOversizedSourceFileIsRejectedBeforeRulesRun(): void
    {
        $file = fopen($this->dir . '/large.php', 'wb');
        ftruncate($file, 8 * 1024 * 1024 + 1);
        fclose($file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('size limit');
        $this->inspector->inspect($this->dir, fn () => self::fail());
    }

    public function testStagingDoesNotModifyCheckoutEvenWhenConsumerThrows(): void
    {
        file_put_contents($this->dir . '/mod_test.xml', self::MODULE);
        $this->zip('inner.zip', ['data.txt' => 'contents']);
        $staging = '';
        try {
            $this->inspector->inspect($this->dir, function (string $root) use (&$staging) {
                $staging = $root;
                self::assertFileExists($root . '/inner/data.txt');
                throw new RuntimeException('consumer error');
            });
            self::fail('Expected consumer exception');
        } catch (RuntimeException $e) {
            self::assertSame('consumer error', $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($staging);
        self::assertFileExists($this->dir . '/inner.zip');
        self::assertDirectoryDoesNotExist($this->dir . '/inner');
    }

    public function testInvalidMemberReferencesAreFindings(): void
    {
        $zip = $this->zip('invalid.zip', [
            'pkg.xml' => '<extension type="package"><name>pkg</name><files>'
                . '<file type="module" id="missing">missing.zip</file>'
                . '<file type="module" id="invalid">../outside.zip</file>'
                . '<file type="component" id="wrong">module</file>'
                . '<file type="module" id="duplicate">module</file></files></extension>',
            'module/mod_test.xml' => self::MODULE,
        ]);
        $this->inspector->inspect($zip, function ($root, $extensions, $findings) {
            self::assertCount(2, $extensions);
            self::assertSame(
                ['package.missing', 'package.path', 'package.type', 'package.duplicate'],
                array_column($findings, 'rule')
            );
        });
    }

    public function testInvalidManifestIsNotASuccessfulEmptyScan(): void
    {
        foreach (['<extension', '<config/>', '<!DOCTYPE extension [<!ENTITY n "x">]><extension/>'] as $xml) {
            $zip = $this->zip('invalid.zip', ['malformed.xml' => $xml]);
            $this->inspector->inspect($zip, function ($root, $extensions, $findings) {
                self::assertSame([], $extensions);
                self::assertSame('package.manifest', $findings[0]['rule']);
                self::assertSame('error', $findings[0]['severity']);
            });
        }
    }

    public function testSingleArchiveWrapperFolder(): void
    {
        $zip = $this->zip('download', ['release/mod_test.xml' => self::MODULE]);
        $this->inspector->inspect($zip, function ($root, $extensions, $findings) {
            self::assertSame([], $findings);
            self::assertSame('release', $extensions[0]['path']);
        });
    }

    public static function invalidEntries(): iterable
    {
        yield 'traversal' => [['../escape.php' => 'x']];
        yield 'absolute' => [['/absolute' => 'x']];
        yield 'drive' => [['C:/absolute' => 'x']];
        yield 'backslash' => [['folder\\other' => 'x']];
        yield 'case collision' => [['F.php' => 'a', 'f.php' => 'b']];
        yield 'file and folder' => [['member' => 'a', 'member/file' => 'b']];
        yield 'archive collision' => [['member.zip' => 'data', 'member/file' => 'b']];
        yield 'corrupt nested ZIP' => [['inner.zip' => 'data']];
    }

    #[DataProvider('invalidEntries')]
    public function testMalformedArchiveIsRejectedBeforeRulesRun(array $entries): void
    {
        $zip = $this->zip('invalid.zip', $entries);
        $this->expectException(RuntimeException::class);
        $this->inspector->inspect($zip, fn () => self::fail('Processor reached unsafe archive'));
    }

    public function testZipSymbolicLinksAreRejected(): void
    {
        $file = $this->zip('link.zip', ['link' => 'other']);
        $zip = new ZipArchive();
        $zip->open($file);
        $zip->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        $this->inspector->inspect($file, fn () => self::fail());
    }

    public function testDirectorySymbolicLinksAreRejected(): void
    {
        symlink($this->dir, $this->dir . '/loop');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        $this->inspector->inspect($this->dir, fn () => self::fail());
    }

    public function testNestedZipDepthLimitIsCumulative(): void
    {
        $zip = $this->zip('test.zip', ['mod_test.xml' => self::MODULE]);
        for ($i = 0; $i < 6; ++$i) {
            $zip = $this->zip('test.zip', ['inner.zip' => file_get_contents($zip)]);
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nesting');
        $this->inspector->inspect($zip, fn () => self::fail());
    }
}
