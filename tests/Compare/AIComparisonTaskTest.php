<?php

namespace Restruct\AI\Tests\Compare;

use Psr\Log\LoggerInterface;
use Restruct\AI\Compare\AIComparisonTask;
use Restruct\AI\Dev\MockAIClient;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * AIComparisonTask, the logic of bin/ai-compare.php (2026-12-01): options in, table or JSON out, a budget required
 * for a live run, a dry run that sends nothing. The analyzer is the mocked TestAnalyzer, registered in the Injector
 * so the task picks up that instance.
 */
class AIComparisonTaskTest extends SapphireTest
{
    protected $usesDatabase = true;

    private TestAnalyzer $analyzer;

    private string $dir;

    /** @var resource */
    private $out;

    /** @var resource */
    private $err;

    protected function setUp(): void
    {
        parent::setUp();
        Injector::inst()->registerService(new TestLogger(), LoggerInterface::class);
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-test' => [1, 1]]);
        $this->analyzer = new TestAnalyzer();
        Injector::inst()->registerService($this->analyzer, TestAnalyzer::class);
        $this->dir = sys_get_temp_dir() . '/ai-compare-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->out = fopen('php://memory', 'w+');
        $this->err = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }
        foreach (array_reverse(glob($this->dir . '/*', GLOB_ONLYDIR) ?: []) as $path) {
            rmdir($path);
        }
        is_dir($this->dir) && rmdir($this->dir);
        parent::tearDown();
    }

    private function runTask(array $options): int
    {
        return AIComparisonTask::singleton()->run($options + ['analyzer' => TestAnalyzer::class], $this->out, $this->err);
    }

    private function read($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    public function testDryRunPrintsEstimatesAndSendsNothing(): void
    {
        $this->analyzer->useMockResponses([]);

        $exit = $this->runTask([
            'text' => 'Some content to classify',
            'variant' => ['haiku=anthropic/claude-test-h?max_tokens=500', 'sonnet=anthropic/claude-test-s'],
            'dry-run' => false,
        ]);

        $this->assertSame(AIComparisonTask::EXIT_OK, $exit, $this->read($this->err));
        $this->assertCount(0, $this->analyzer->history);
        $this->assertSame(0, AIUsageLog::get()->count());
        $table = $this->read($this->out);
        $this->assertStringContainsString('| haiku', $table);
        $this->assertStringContainsString('claude-test-h', $table);
        $this->assertStringContainsString('dry-run', $table);
        $this->assertStringContainsString('| 500 ', $table, 'output priced at its max_tokens');
    }

    public function testLiveRunFromAVariantsFileWritesJsonAndOutputs(): void
    {
        $this->analyzer->useMockResponses([
            MockAIClient::anthropicResponse([['type' => 'text', 'text' => '[{"n":1}]']], ['input_tokens' => 100, 'output_tokens' => 10], 'claude-test-h', ['stop_reason' => 'end_turn']),
            MockAIClient::anthropicResponse([['type' => 'text', 'text' => '[]']], ['input_tokens' => 100, 'output_tokens' => 5], 'claude-test-s', ['stop_reason' => 'end_turn']),
        ]);
        file_put_contents($this->dir . '/variants.yml', "variants:\n  haiku: { provider: anthropic, model: claude-test-h }\n  sonnet: { provider: anthropic, model: claude-test-s, max_tokens: 100 }\ncontext:\n  parts: ['FROM FILE']\n");
        file_put_contents($this->dir . '/input.md', 'Input from a file');

        $exit = $this->runTask([
            'file' => [$this->dir . '/input.md'],
            'variants' => $this->dir . '/variants.yml',
            'max-eur' => '0.05',
            'json' => $this->dir . '/result.json',
            'outputs-dir' => $this->dir . '/outputs',
        ]);

        $this->assertSame(AIComparisonTask::EXIT_OK, $exit, $this->read($this->err));
        $sent = $this->analyzer->sentJson();
        $this->assertCount(2, $sent);
        $this->assertSame("Input from a file\nFROM FILE", $sent[0]['messages'][0]['content'], 'file context reaches buildPrompt()');
        $this->assertSame(100, $sent[1]['max_tokens']);

        $json = json_decode($this->read($this->out), true);
        $this->assertSame(TestAnalyzer::class, $json['analyzer']);
        $this->assertSame([['n' => 1]], $json['results']['input.md']['haiku']['proposals']);
        $this->assertSame(2, $json['totals']['rows']);
        $this->assertSame($json, json_decode((string) file_get_contents($this->dir . '/result.json'), true));
        $this->assertSame("[\n    {\n        \"n\": 1\n    }\n]\n", file_get_contents($this->dir . '/outputs/input.md__haiku.txt'));
        $this->assertSame(['haiku', 'sonnet'], AIUsageLog::get()->filter('Feature', 'test_feature.compare')->sort('ID')->column('RequestKey'));
    }

    public function testLiveRunWithoutABudgetIsRefused(): void
    {
        $this->analyzer->useMockResponses([MockAIClient::anthropicText('[]')]);

        $exit = $this->runTask(['text' => 'x', 'variant' => ['a=anthropic/claude-test-h']]);

        $this->assertSame(AIComparisonTask::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--max-eur', $this->read($this->err));
        $this->assertCount(0, $this->analyzer->history);
    }

    public function testFailedVariantGivesExitOne(): void
    {
        $this->analyzer->useMockResponses([new \GuzzleHttp\Psr7\Response(500, [], '{}')]);

        $exit = $this->runTask(['text' => 'x', 'variant' => ['a=anthropic/claude-test-h'], 'max-eur' => '1']);

        $this->assertSame(AIComparisonTask::EXIT_FAILED, $exit);
        $this->assertStringContainsString('| no ', $this->read($this->out));
    }

    public function testUsageErrors(): void
    {
        $this->assertSame(AIComparisonTask::EXIT_USAGE, $this->runTask(['analyzer' => \stdClass::class, 'text' => 'x', 'variant' => ['a=anthropic'], 'dry-run' => false]));
        $this->assertSame(AIComparisonTask::EXIT_USAGE, $this->runTask(['variant' => ['a=anthropic'], 'dry-run' => false]), 'no input');
        $this->assertSame(AIComparisonTask::EXIT_USAGE, $this->runTask(['text' => 'x', 'dry-run' => false]), 'no variants');
        $this->assertSame(AIComparisonTask::EXIT_USAGE, $this->runTask(['text' => 'x', 'variant' => ['a=anthropic?modle=x'], 'dry-run' => false]), 'unknown variant key');
        $this->assertStringContainsString('modle', $this->read($this->err));
    }

    public function testVariantSpecParsing(): void
    {
        $this->assertSame(
            ['h', ['provider' => 'anthropic', 'model' => 'auto:haiku', 'max_tokens' => 2048, 'effort' => 'low', 'temperature' => null]],
            AIComparisonTask::parseVariantSpec('h=anthropic/auto:haiku?max_tokens=2048&effort=low&temperature=null')
        );
        $this->assertSame(['o', ['provider' => 'openai']], AIComparisonTask::parseVariantSpec('o=openai'));
        $this->expectException(\InvalidArgumentException::class);
        AIComparisonTask::parseVariantSpec('no-provider');
    }
}
