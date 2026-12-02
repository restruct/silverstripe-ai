<?php

namespace Restruct\AI\Dev;

use SilverStripe\Control\HTTPApplication;
use SilverStripe\Control\HTTPRequestBuilder;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\CoreKernel;
use SilverStripe\Core\Injector\Injector;

/**
 * Boots a Silverstripe project for a command-line script in a module's bin/ directory, on SS5 and SS6: finds the
 * project root, loads Composer's autoloader, boots the kernel the way a web request would (database, config,
 * injector) and runs the script's task inside it. Shared by bin/ai-compare.php and the scripts of modules built on
 * this one, so each script holds only its own options and output (2026-12-02).
 *
 * Why scripts and not BuildTasks: one BuildTask class cannot serve both SS5 and SS6 (docs/en/comparing.md).
 *
 * A script requires this file by path, BEFORE any autoloader exists (finding the autoloader is part of the job).
 * That is why the class uses no Silverstripe trait: a trait would be autoloaded when the class is declared. The
 * imports above are only resolved inside boot(), after the autoloader is loaded.
 *
 * Extending it:
 * - a module can add boot hooks through config: classes implementing CliBootHook, called after the kernel is up and
 *   before the task runs, with the script's name, e.g. to set a locale or a reading mode for its own scripts:
 *
 *       Restruct\AI\Dev\CliBootstrap:
 *         boot_hooks:
 *           myhook: 'App\Dev\MyCliBootHook'
 *
 * - or subclass it and override a protected method (a script then calls the subclass's run()).
 *
 * @api
 */
class CliBootstrap
{
    /**
     * Exit code for a usage, access or boot error (the scripts use 0 = ok, 1 = a case or variant failed)
     */
    public const EXIT_ERROR = 2;

    /**
     * Classes implementing CliBootHook, keyed by a name so another config fragment can remove or replace one
     *
     * @config
     */
    private static array $boot_hooks = [];

    /**
     * Refuses any SAPI but the command line: a script under vendor/ is outside the webroot, but if a web server is
     * ever pointed at it, it answers 404 and does nothing.
     */
    public static function requireCli(): void
    {
        if (!static::isCli(PHP_SAPI)) {
            http_response_code(404);
            exit(self::EXIT_ERROR);
        }
    }

    public static function isCli(string $sapi): bool
    {
        # phpdbg is a CLI too (coverage runs); everything else (fpm-fcgi, apache2handler, cli-server) is a web SAPI
        return $sapi === 'cli' || $sapi === 'phpdbg';
    }

    /**
     * The project root: the working directory, else the first parent of the script's directory, that has
     * vendor/autoload.php and the framework. The working directory comes first because a module installed through a
     * symlinked path repository has a script path (symlinks resolved) that is not inside the project at all.
     *
     * @param string $cwd the directory the command was typed in
     * @param string $scriptDir the script's own directory (__DIR__)
     */
    public static function findProjectRoot(string $cwd, string $scriptDir): ?string
    {
        foreach (array_merge([$cwd], static::parentDirs($scriptDir)) as $dir) {
            if ($dir !== '' && is_file($dir . '/vendor/autoload.php') && is_dir($dir . '/vendor/silverstripe/framework')) {
                return $dir;
            }
        }
        return null;
    }

    /**
     * @return string[] the directory itself and each parent up to (excluding) the filesystem root
     */
    public static function parentDirs(string $dir): array
    {
        $dirs = [];
        for (; $dir !== '' && $dir !== dirname($dir); $dir = dirname($dir)) {
            $dirs[] = $dir;
        }
        return $dirs;
    }

    /**
     * Makes path options absolute against the directory the command was typed in. Relative paths are the user's;
     * run() changes into the project root before booting, after which they would point elsewhere.
     *
     * @param array $options getopt() result
     * @param string[] $keys options that are always a path (a value that is not a non-empty string, such as false for
     *                       a `--json` without a value, is left alone; an array, from a repeated option, per item)
     * @param string $cwd the directory the command was typed in
     * @param string[] $ifExists options that are a path only when that file exists (they may also hold inline data,
     *                           such as JSON)
     */
    public static function absolutePaths(array $options, array $keys, string $cwd, array $ifExists = []): array
    {
        $absolute = fn($path) => is_string($path) && $path !== '' && $path[0] !== '/' ? $cwd . '/' . $path : $path;
        foreach ($keys as $key) {
            if (isset($options[$key])) {
                $options[$key] = is_array($options[$key]) ? array_map($absolute, $options[$key]) : $absolute($options[$key]);
            }
        }
        foreach ($ifExists as $key) {
            if (isset($options[$key]) && is_string($options[$key]) && $options[$key] !== '' && $options[$key][0] !== '/'
                && is_file($cwd . '/' . $options[$key])) {
                $options[$key] = $absolute($options[$key]);
            }
        }
        return $options;
    }

    /**
     * Finds the project, boots it and runs the task inside it. Returns the exit code for the script to exit() with:
     * the task's own, or EXIT_ERROR when the project is not found or the task throws (the exception's class and
     * message go to STDERR; a script that wants its own handling catches inside the task).
     *
     * @param string $script the script's name, for boot hooks and messages (e.g. 'ai-compare')
     * @param string $scriptDir the script's own directory (__DIR__)
     * @param callable $task fn(): int, run with the project booted
     * @param bool $flush flush the manifests and caches first (the scripts' --flush)
     */
    public static function run(string $script, string $scriptDir, callable $task, bool $flush = false): int
    {
        $root = static::findProjectRoot((string) getcwd(), $scriptDir);
        if ($root === null) {
            fwrite(STDERR, "{$script}: run this from the project root (no vendor/autoload.php found)\n");
            return self::EXIT_ERROR;
        }
        chdir($root);
        require_once $root . '/vendor/autoload.php';
        return static::boot($script, $task, $flush);
    }

    /**
     * Boots the kernel through HTTPApplication, so the database, config and injector are set up exactly as for a
     * request, and runs the boot hooks and then the task inside it.
     */
    protected static function boot(string $script, callable $task, bool $flush): int
    {
        # A request is built from the environment; a CLI has none, so give it the minimum a GET to / would have
        $_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

        $exit = self::EXIT_ERROR;
        $app = new HTTPApplication(new CoreKernel(BASE_PATH));
        $app->execute(HTTPRequestBuilder::createFromEnvironment(), function () use ($script, $task, &$exit) {
            try {
                static::runBootHooks($script);
                $exit = (int) $task();
            } catch (\Throwable $e) {
                fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            }
            return HTTPResponse::create('');
        }, $flush);
        return $exit;
    }

    /**
     * Calls each configured CliBootHook (Injector-built, so a project can replace one) in config order
     */
    protected static function runBootHooks(string $script): void
    {
        foreach (array_filter((array) Config::inst()->get(static::class, 'boot_hooks')) as $class) {
            $hook = Injector::inst()->get($class);
            if (!$hook instanceof CliBootHook) {
                throw new \LogicException("{$class} is configured as a CLI boot hook but does not implement " . CliBootHook::class);
            }
            $hook->onCliBoot($script);
        }
    }
}
