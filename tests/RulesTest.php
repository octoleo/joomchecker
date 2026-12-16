<?php

declare(strict_types=1);

namespace Octoleo\JoomChecker\Tests;

use Octoleo\JoomChecker\Rules\Analyzer;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/joomchecker-rules-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function write(string $file, string $code): void
    {
        $path = $this->root . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $code);
    }

    private function scan(bool $jcb = true, array $children = []): array
    {
        $extensions = array_map(static fn ($path) => [
            'path' => $path, 'name' => 'demo', 'type' => 'component', 'version' => '1.0',
        ], ['', ...$children]);

        return (new Analyzer())->scan($this->root, $extensions, $jcb);
    }

    public function testSyntaxCheckDoesNotExecuteFilesOrWaiveErrorsForJcb(): void
    {
        $this->write('loaded.php', "<?php file_put_contents(__DIR__ . '/ran', 'ran');");
        $this->write('broken.php', "<?php // Built with JCB\nfunction x( {");
        $report = $this->scan(false);
        self::assertFileDoesNotExist($this->root . '/ran');
        self::assertSame(['' => 'jcb'], $report['generators']);
        self::assertSame(['octoleo.php.syntax'], array_column($report['findings'], 'rule'));
        self::assertSame(2, $report['findings'][0]['line']);
        self::assertSame('broken.php', $report['findings'][0]['file']);
    }

    public function testUnresolvedReferencesIgnoreStringsCommentsAndCompilerTemplates(): void
    {
        $this->write('admin/controller.php', <<<'CODE'
<?php
// Joomla___abc___Power::go();
echo 'Super___a_b___Power';
new Super___a_b___Power();
Joomla___aaaa___Power::run();
CODE);
        $this->write('admin/compiler/joomla_6/ADMIN_HELPER.php', <<<'CODE'
<?php
defined('_JCB_TEMPLATE') or die;
?>
###BOM###
try { ?>
<?php new Super___template___Power(); } finally {} ?>
CODE);
        $this->write('admin/compiler/joomla_3/default.php', <<<'CODE'
<?php defined('_JEXEC') or die('Restricted access'); ?>
###BOM###
<?php echo 'COM_###COMPONENT###_TITLE'; ?>
CODE);
        $report = $this->scan();
        self::assertSame(['jcb.power.unresolved', 'jcb.power.unresolved'], array_column($report['findings'], 'rule'));
        self::assertSame([4, 5], array_column($report['findings'], 'line'));
        self::assertSame([], $this->scan(false)['findings']);
    }

    public function testPowerIndexMatchesLoaderAndScopesReferencesPerExtension(): void
    {
        $this->write('com_demo/usage.php', <<<'CODE'
<?php
namespace Demo;
use VDM\Example\Missing as MissingPower;
use VDM\Example\Valid;
new MissingPower();
new Valid();
new \VDM\Example\External\SuppliedElsewhere();
CODE);
        $this->write('com_demo/admin/src/Helper/PowerloaderHelper.php', <<<'CODE'
<?php
spl_autoload_register(function ($class) {
    $search = [
        'libraries/custom/VDM.Example.External' => 'VDM\\Example\\External',
        'libraries/custom/VDM.Example' => 'VDM\\Example',
    ];
});
CODE);
        $this->write('com_demo/libraries/custom/VDM.Example/src/Valid.php', '<?php namespace VDM\Example; class Valid {}');
        $this->write('com_demo/libraries/custom/VDM.Example/src/Bad.php', '<?php namespace VDM\Wrong; class Bad {}');
        $this->write('mod_demo/entry.php', '<?php new \VDM\Example\NotOurPower();');
        $report = $this->scan(true, ['com_demo', 'mod_demo']);
        self::assertSame(['com_demo' => 'jcb'], $report['generators']);
        self::assertSame(['jcb.power.namespace', 'jcb.power.missing'], array_column($report['findings'], 'rule'));
        self::assertStringContainsString('VDM\Example\Bad', $report['findings'][0]['message']);
        self::assertStringContainsString('VDM\Example\Missing', $report['findings'][1]['message']);
        self::assertSame(5, $report['findings'][1]['line']);
    }

    public function testCompilerKeysInPhpAndManifest(): void
    {
        $this->write('mod_demo/mod_demo.xml', "<extension><!-- ###BOM### -->\n<name>MOD_###COMPONENT###</name></extension>");
        $this->write('mod_demo/entry.php', "<?php\n// ###BOM### is an example\n###POWER_AUTOLOADER###\necho '[[[Component]]]';");
        $report = $this->scan(true, ['mod_demo']);
        $lines = array_column($report['findings'], 'line');
        sort($lines);
        self::assertSame([2, 3, 4], $lines);
        self::assertSame(['jcb.placeholder'], array_unique(array_column($report['findings'], 'rule')));
    }

    public function testDefaultPowerTreeAndRepeatableFirstUse(): void
    {
        $this->write('libraries/jcb_powers/Example.Library/src/Power.php', '<?php namespace Example\Library; class Power {}');
        $this->write('z.php', '<?php new \Example\Library\Missing();');
        $this->write('a.php', '<?php new \Example\Library\Power(); new \Example\Library\Missing();');
        $report = $this->scan();
        self::assertSame(['' => 'jcb'], $report['generators']);
        self::assertSame(['jcb.power.missing'], array_column($report['findings'], 'rule'));
        self::assertSame('a.php', $report['findings'][0]['file']);
        self::assertSame(Analyzer::RULES, $report['rules']);
    }

    public function testAssetTypeAndNameAreAPair(): void
    {
        $this->write('media/joomla.asset.json', <<<'JSON'
{"assets":[{"type":"script","name":"demo"},{"type":"style","name":"demo"},{"type":"Script","name":"demo"},{"type":"style"}]}
JSON);
        $report = $this->scan(false);
        self::assertSame(['warning', 'error'], array_column($report['findings'], 'severity'));
        $this->write('media/joomla.asset.json', '{"assets":');
        self::assertSame('octoleo.asset.manifest', $this->scan()['findings'][0]['rule']);
    }

    public function testOversizedSourceTriggersIncompleteAnalysis(): void
    {
        $this->write('large.php', '<?php //' . str_repeat(' ', 4 * 1024 * 1024));
        self::assertCount(1, $this->scan()['errors']);
    }
}
