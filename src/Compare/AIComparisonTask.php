<?php

namespace Restruct\AI\Compare;

use Restruct\AI\Markdown\PageMarkdown;
use Restruct\AI\Provider\AIContentAnalyzer;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Permission;
use Symfony\Component\Yaml\Yaml;

/**
 * Compare variants of an analyzer from the command line: run an AIContentAnalyzer subclass over one or more inputs
 * against variants from a YAML/JSON file or the command line, and print the AIComparisonTable (or JSON).
 *
 * The logic of bin/ai-compare.php, kept in a class so it is testable and callable from a project's own task. A
 * script and not a BuildTask: one BuildTask class cannot serve both SS5 and SS6
 * (docs/en/comparing.md). Command line, or a member with ADMIN when called from code.
 *
 * Options (getopt-style array; a repeated option is an array):
 *   analyzer   FQCN of a concrete AIContentAnalyzer subclass (required)
 *   file       path of a text/Markdown input (repeatable)
 *   page       ID of a published page, rendered as Markdown by PageMarkdown (needs silverstripe/cms; repeatable)
 *   text       literal input text
 *   variants   YAML or JSON file: label => variant (AIContentAnalyzer::compareVariants()), or {variants: ...,
 *              context: ...} to pass a context as well
 *   variant    command-line variant 'label=provider/model?max_tokens=2048&effort=low' (repeatable); the query part
 *              takes any variant key with a scalar value
 *   context    JSON object, or a YAML/JSON file, merged into every variant's context
 *   max-eur    estimated euros the whole run may spend (required for a live run: no budget, no calls)
 *   dry-run    build every prompt and price it, send nothing
 *   json       print JSON instead of the table; with a value: also write the JSON to that file
 * Flags (dry-run, output, json without a value) count when present, whatever their value (getopt() gives false).
 *   output     print each variant's reply after the table
 *   outputs-dir write each reply to <dir>/<input>__<variant>.txt (normalised, for diff)
 *
 * Exit code: 0 every variant ok, 1 a variant failed or was refused, 2 usage or access error (nothing sent).
 *
 * @api
 */
class AIComparisonTask
{
    use Injectable;

    public const EXIT_OK = 0;
    public const EXIT_FAILED = 1;
    public const EXIT_USAGE = 2;

    /**
     * @param array $options see the class docblock
     * @param resource|null $out where the table goes (default STDOUT)
     * @param resource|null $err where errors and progress go (default STDERR)
     */
    public function run(array $options, $out = null, $err = null): int
    {
        $out ??= STDOUT;
        $err ??= STDERR;

        # Spends money and reads any page: the command line, or an administrator calling it from code
        if (!Director::is_cli() && !Permission::check('ADMIN')) {
            fwrite($err, "Command line or ADMIN only\n");
            return self::EXIT_USAGE;
        }

        try {
            $analyzer = $this->analyzer((string) ($options['analyzer'] ?? ''));
            $inputs = $this->inputs($options);
            [$variants, $context] = $this->variants($options);
        } catch (\InvalidArgumentException $e) {
            fwrite($err, $e->getMessage() . "\n");
            return self::EXIT_USAGE;
        }

        # Flags as getopt() returns them: present (value false) or absent; a true from code counts too
        $dryRun = array_key_exists('dry-run', $options) && $options['dry-run'] !== null;
        $maxEur = isset($options['max-eur']) && is_numeric($options['max-eur']) ? (float) $options['max-eur'] : null;
        if (!$dryRun && ($maxEur === null || $maxEur <= 0)) {
            # A comparison multiplies calls (inputs x variants): never run one without a ceiling
            fwrite($err, "Refusing a live run without a budget: pass --max-eur=<euros> (or --dry-run to estimate)\n");
            return self::EXIT_USAGE;
        }

        $table = new AIComparisonTable();
        $spent = 0.0;
        foreach ($inputs as $label => $content) {
            try {
                $results = $analyzer->compareVariants($content, $variants, $context, [
                    'dry_run' => $dryRun,
                    # What is left of the run's budget after the inputs before this one
                    'max_eur' => $maxEur === null ? null : max(0.0, $maxEur - $spent),
                    'on_result' => fn(array $r) => fwrite($err, sprintf(
                        "%s / %s: %s\n",
                        $label,
                        $r['variant'],
                        $r['estimated'] ? 'estimated' : ($r['success'] ? 'ok' : ($r['refused'] ? 'refused' : 'failed'))
                    )),
                ]);
            } catch (\InvalidArgumentException $e) {
                fwrite($err, $e->getMessage() . "\n");
                return self::EXIT_USAGE;
            }
            $spent += array_sum(array_column($results, 'cost'));
            $table->add($label, $results);
        }

        if (!empty($options['outputs-dir'])) {
            $this->writeOutputs($table, (string) $options['outputs-dir']);
        }

        $json = $options['json'] ?? null;
        if ($json !== null) {
            $encoded = json_encode([
                'analyzer' => get_class($analyzer),
                'dry_run' => $dryRun,
                'results' => $table->results(),
                'totals' => $table->totals(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($json) && $json !== '') {
                file_put_contents($json, $encoded);
            }
            fwrite($out, $encoded . "\n");
        } else {
            fwrite($out, $table->toMarkdown(array_key_exists('output', $options) && $options['output'] !== null));
        }

        return $table->totals()['failed'] > 0 ? self::EXIT_FAILED : self::EXIT_OK;
    }

    /**
     * @throws \InvalidArgumentException
     */
    protected function analyzer(string $class): AIContentAnalyzer
    {
        if ($class === '' || !class_exists($class) || !is_subclass_of($class, AIContentAnalyzer::class)
            || (new \ReflectionClass($class))->isAbstract()
        ) {
            throw new \InvalidArgumentException("--analyzer must name a concrete AIContentAnalyzer subclass, got '$class'");
        }
        # Through the Injector, so a project's replacement (or a test's mocked instance) is the one that runs
        return Injector::inst()->get($class);
    }

    /**
     * Input label => content, in the order file, page, text.
     *
     * @throws \InvalidArgumentException
     */
    protected function inputs(array $options): array
    {
        $inputs = [];
        foreach ((array) ($options['file'] ?? []) as $path) {
            $path = (string) $path;
            if (!is_file($path) || !is_readable($path)) {
                throw new \InvalidArgumentException("Input file not readable: $path");
            }
            $inputs[basename($path)] = (string) file_get_contents($path);
        }
        foreach ((array) ($options['page'] ?? []) as $id) {
            $inputs['page-' . (int) $id] = $this->pageMarkdown((int) $id);
        }
        if (isset($options['text']) && is_string($options['text'])) {
            $inputs['text'] = $options['text'];
        }
        if (!$inputs) {
            throw new \InvalidArgumentException('Give at least one input: --file=<path>, --page=<ID> or --text=<text>');
        }
        return $inputs;
    }

    /**
     * A published page as the Markdown the module serves for it (PageMarkdown), read as an anonymous visitor.
     *
     * @throws \InvalidArgumentException
     */
    protected function pageMarkdown(int $id): string
    {
        if (!class_exists(SiteTree::class)) {
            throw new \InvalidArgumentException('--page needs silverstripe/cms');
        }
        $markdown = PageMarkdown::singleton();
        # Live and anonymous, as for the .md output: a draft or protected page is not an input
        $page = $markdown->asAnonymousLive(function () use ($id) {
            $page = SiteTree::get()->byID($id);
            return $page && $page->canView() ? $page : null;
        });
        if (!$page) {
            throw new \InvalidArgumentException("No published, publicly viewable page with ID $id");
        }
        return $markdown->markdownFor($page);
    }

    /**
     * [variants, context] from --variants (file) and --variant (command line), plus --context.
     *
     * @throws \InvalidArgumentException
     */
    protected function variants(array $options): array
    {
        $variants = [];
        $context = [];
        if (!empty($options['variants'])) {
            $data = $this->readStructured((string) $options['variants']);
            if (isset($data['variants']) && is_array($data['variants'])) {
                $context = (array) ($data['context'] ?? []);
                $data = $data['variants'];
            }
            foreach ($data as $label => $variant) {
                if (!is_array($variant)) {
                    throw new \InvalidArgumentException("Variant '$label' in {$options['variants']} is not a map");
                }
                $variants[(string) $label] = $variant;
            }
        }
        foreach ((array) ($options['variant'] ?? []) as $spec) {
            [$label, $variant] = self::parseVariantSpec((string) $spec);
            $variants[$label] = $variant;
        }
        if (!$variants) {
            throw new \InvalidArgumentException('Give variants: --variants=<file.yml|json> and/or --variant=label=provider/model');
        }
        if (!empty($options['context'])) {
            $raw = (string) $options['context'];
            $extra = is_file($raw) ? $this->readStructured($raw) : json_decode($raw, true);
            if (!is_array($extra)) {
                throw new \InvalidArgumentException('--context must be a JSON object or a YAML/JSON file');
            }
            $context = array_replace($context, $extra);
        }
        return [$variants, $context];
    }

    /**
     * 'label=provider/model?key=value&key=value' as [label, variant]. The model may contain a colon ('auto:haiku');
     * numeric query values become numbers, 'null' becomes null (e.g. temperature=null).
     *
     * @throws \InvalidArgumentException
     */
    public static function parseVariantSpec(string $spec): array
    {
        if (!preg_match('/^([^=]+)=([a-z]+)(?:\/([^?]+))?(?:\?(.*))?$/', trim($spec), $m)) {
            throw new \InvalidArgumentException("Variant '$spec' is not label=provider[/model][?key=value&...]");
        }
        $variant = ['provider' => $m[2]];
        if (($m[3] ?? '') !== '') {
            $variant['model'] = $m[3];
        }
        if (($m[4] ?? '') !== '') {
            parse_str($m[4], $query);
            foreach ($query as $key => $value) {
                $variant[(string) $key] = match (true) {
                    $value === 'null' => null,
                    is_string($value) && is_numeric($value) => $value + 0,
                    default => $value,
                };
            }
        }
        return [trim($m[1]), $variant];
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function readStructured(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("File not readable: $path");
        }
        $raw = (string) file_get_contents($path);
        try {
            $data = preg_match('/\.json$/i', $path)
                ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR)
                : Yaml::parse($raw);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("Cannot parse $path: " . $e->getMessage());
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException("$path holds no map");
        }
        return $data;
    }

    private function writeOutputs(AIComparisonTable $table, string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        foreach ($table->results() as $input => $results) {
            foreach ($results as $label => $r) {
                # File names from labels: keep them to safe characters, so a label cannot point outside $dir
                $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $input . '__' . $label) . '.txt';
                file_put_contents($dir . '/' . $name, AIComparisonTable::normaliseOutput((string) ($r['raw'] ?? '')) . "\n");
            }
        }
    }
}
