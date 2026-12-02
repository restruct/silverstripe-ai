<?php

namespace Restruct\AI\Tests\Dev;

use Restruct\AI\Dev\CliBootHook;
use Restruct\AI\Dev\CliBootstrap;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;

/**
 * CliBootstrap, the shared start of the bin/ scripts (2026-12-02): the parts that decide something before the kernel
 * boots (SAPI check, project root, path options) and the boot hooks. Booting itself is covered by running the scripts
 * (docs/en/comparing.md, "Your own command-line script").
 */
class CliBootstrapTest extends SapphireTest
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/ai-cli-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dir = (string) realpath($this->dir);
        CliBootstrapTestHook::$calls = [];
    }

    protected function tearDown(): void
    {
        # Depth-first removal of the fixture tree
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /** A directory that looks like a Silverstripe project root */
    private function makeProject(string $dir): string
    {
        mkdir($dir . '/vendor/silverstripe/framework', 0777, true);
        touch($dir . '/vendor/autoload.php');
        return $dir;
    }

    public function testIsCli(): void
    {
        $this->assertTrue(CliBootstrap::isCli('cli'));
        $this->assertTrue(CliBootstrap::isCli('phpdbg'));
        $this->assertFalse(CliBootstrap::isCli('fpm-fcgi'));
        $this->assertFalse(CliBootstrap::isCli('apache2handler'));
        $this->assertFalse(CliBootstrap::isCli('cli-server'));
    }

    public function testParentDirs(): void
    {
        $this->assertSame(['/a/b/c', '/a/b', '/a'], CliBootstrap::parentDirs('/a/b/c'));
        $this->assertSame([], CliBootstrap::parentDirs('/'));
    }

    public function testProjectRootIsTheWorkingDirectoryFirst(): void
    {
        $project = $this->makeProject($this->dir . '/project');
        # The script lives in another project (a symlinked path repository resolves outside the project)
        $other = $this->makeProject($this->dir . '/other');
        mkdir($other . '/vendor/restruct/module/bin', 0777, true);

        $this->assertSame($project, CliBootstrap::findProjectRoot($project, $other . '/vendor/restruct/module/bin'));
    }

    public function testProjectRootFallsBackToAParentOfTheScript(): void
    {
        $project = $this->makeProject($this->dir . '/project');
        mkdir($project . '/vendor/restruct/module/bin', 0777, true);
        mkdir($this->dir . '/elsewhere');

        $this->assertSame($project, CliBootstrap::findProjectRoot($this->dir . '/elsewhere', $project . '/vendor/restruct/module/bin'));
    }

    public function testProjectRootNeedsTheFramework(): void
    {
        # An autoloader alone (any Composer project) is not a Silverstripe project
        mkdir($this->dir . '/plain/vendor', 0777, true);
        touch($this->dir . '/plain/vendor/autoload.php');
        mkdir($this->dir . '/plain/bin');

        $this->assertNull(CliBootstrap::findProjectRoot($this->dir . '/plain', $this->dir . '/plain/bin'));
    }

    public function testAbsolutePaths(): void
    {
        $cwd = $this->dir;
        touch($cwd . '/context.json');
        $options = [
            'file' => ['a.md', '/abs/b.md'],
            'variants' => 'conf/v.yml',
            'json' => false,
            'outputs-dir' => '',
            'text' => 'not/a/path',
            'context' => 'context.json',
        ];

        $result = CliBootstrap::absolutePaths($options, ['file', 'variants', 'json', 'outputs-dir', 'missing'], $cwd, ['context']);

        $this->assertSame([$cwd . '/a.md', '/abs/b.md'], $result['file']);
        $this->assertSame($cwd . '/conf/v.yml', $result['variants']);
        # --json without a value (false) and an empty value stay as they are; unlisted options are untouched
        $this->assertFalse($result['json']);
        $this->assertSame('', $result['outputs-dir']);
        $this->assertSame('not/a/path', $result['text']);
        $this->assertArrayNotHasKey('missing', $result);
        # An if-exists option: a path only because the file exists
        $this->assertSame($cwd . '/context.json', $result['context']);
    }

    public function testIfExistsOptionStaysWhenNoSuchFile(): void
    {
        $result = CliBootstrap::absolutePaths(['context' => '{"code":"X1"}'], [], $this->dir, ['context']);

        $this->assertSame('{"code":"X1"}', $result['context']);
    }

    public function testBootHooksRunWithTheScriptName(): void
    {
        Config::modify()->set(CliBootstrap::class, 'boot_hooks', ['test' => CliBootstrapTestHook::class, 'removed' => null]);

        CliBootstrapTestBootstrap::callHooks('ai-compare');

        $this->assertSame(['ai-compare'], CliBootstrapTestHook::$calls);
    }

    public function testABootHookMustImplementTheInterface(): void
    {
        Config::modify()->set(CliBootstrap::class, 'boot_hooks', ['wrong' => \stdClass::class]);

        $this->expectException(\LogicException::class);
        CliBootstrapTestBootstrap::callHooks('ai-compare');
    }
}

/** Exposes the protected hook runner */
class CliBootstrapTestBootstrap extends CliBootstrap implements TestOnly
{
    public static function callHooks(string $script): void
    {
        static::runBootHooks($script);
    }
}

class CliBootstrapTestHook implements CliBootHook, TestOnly
{
    public static array $calls = [];

    public function onCliBoot(string $script): void
    {
        self::$calls[] = $script;
    }
}
