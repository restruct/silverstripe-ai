<?php

namespace Restruct\AI\Tests\Provider;

use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use Restruct\AI\Dev\MockAIClient;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * AIContentAnalyzer::compareVariants() (2026-12-01): N named variants over one content, each with its own provider,
 * model, settings, prompt and config, results with usage, cost and latency, calls logged under <feature>.compare.
 * The eight cases of the public-release plan (§4) first, then the edges. Provider mocked, no network.
 */
class AIComparisonTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        # Refusals and failures are logged; keep them out of the site's real log
        Injector::inst()->registerService(new TestLogger(), LoggerInterface::class);
        # A known rate so costs are exact: 1 euro per million tokens in and out
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-test' => [1, 1], 'gpt-test' => [1, 1]]);
    }

    private function anthropic(string $text = '[{"n":1}]', string $model = 'claude-test-a', array $usage = ['input_tokens' => 1000, 'output_tokens' => 200], string $stop = 'end_turn'): Response
    {
        return MockAIClient::anthropicResponse([['type' => 'text', 'text' => $text]], $usage, $model, ['stop_reason' => $stop]);
    }

    /**
     * 1. No variants: one entry per available provider, keyed by provider, with today's keys (BC).
     */
    public function testNoVariantsRunsOnePerAvailableProviderWithTheOldKeys(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), MockAIClient::openAIResponse('[{"n":2}]')]);

        $results = $stub->analyzeComparison('Some content', ['code' => 'X']);

        $this->assertSame(['anthropic', 'openai'], array_keys($results));
        foreach ($results as $result) {
            $this->assertTrue($result['success']);
            $this->assertArrayHasKey('proposals', $result);
            $this->assertArrayHasKey('error', $result);
        }
        $this->assertSame([['n' => 1]], $results['anthropic']['proposals']);
        $this->assertSame([['n' => 2]], $results['openai']['proposals']);
        $this->assertSame(['https://api.anthropic.com/v1/messages', 'https://api.openai.com/v1/chat/completions'], $stub->sentUrls());
    }

    /**
     * 2. Two variants with different models: each request carries its own model; each result carries the model the
     *    provider reported, usage, cost and latency.
     */
    public function testEachVariantSendsItsOwnModelAndReportsUsageCostAndLatency(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            $this->anthropic('[]', 'claude-test-a-20261201'),
            $this->anthropic('[{"n":1},{"n":2}]', 'claude-test-b-20261201', ['input_tokens' => 2000, 'output_tokens' => 500], 'max_tokens'),
        ]);

        $results = $stub->compareVariants('Some content', [
            'a' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
            'b' => ['provider' => 'anthropic', 'model' => 'claude-test-b', 'max_tokens' => 500],
        ]);

        $sent = $stub->sentJson();
        $this->assertSame('claude-test-a', $sent[0]['model']);
        $this->assertSame('claude-test-b', $sent[1]['model']);
        $this->assertSame(500, $sent[1]['max_tokens']);

        $this->assertSame('claude-test-a-20261201', $results['a']['model'], 'the id the provider reported');
        $this->assertSame('b', $results['b']['variant']);
        $this->assertSame(2000, $results['b']['usage']['input_tokens']);
        $this->assertSame(500, $results['b']['usage']['output_tokens']);
        $this->assertEqualsWithDelta(0.0025, $results['b']['cost'], 1e-9);
        $this->assertIsInt($results['b']['latency_ms']);
        $this->assertSame('max_tokens', $results['b']['stop_reason']);
        $this->assertTrue($results['b']['truncated']);
        $this->assertFalse($results['a']['truncated']);
        $this->assertCount(2, $results['b']['proposals']);
        $this->assertSame('[{"n":1},{"n":2}]', $results['b']['raw']);
        $this->assertFalse($results['b']['estimated']);
    }

    /**
     * 3. A variant's config override is visible inside its call and gone afterwards: for the next variant and for
     *    static::config() after the comparison.
     */
    public function testConfigOverrideAppliesToItsVariantOnly(): void
    {
        TestAnalyzer::config()->set('max_tokens', 1111);
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), $this->anthropic()]);

        $stub->compareVariants('Some content', [
            'overridden' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'config' => ['max_tokens' => 2222]],
            'plain' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
        ]);

        $sent = $stub->sentJson();
        $this->assertSame(2222, $sent[0]['max_tokens'], 'override visible inside its call');
        $this->assertSame(1111, $sent[1]['max_tokens'], 'not leaked to the next variant');
        $this->assertSame(1111, TestAnalyzer::config()->get('max_tokens'), 'not leaked past the comparison');
    }

    /**
     * 4. A variant's context is merged over the shared context and reaches buildPrompt().
     */
    public function testContextOverrideReachesBuildPrompt(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), $this->anthropic()]);

        $stub->compareVariants('Some content', [
            'shared' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
            'own' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'context' => ['parts' => ['VARIANT PART']]],
        ], ['parts' => ['SHARED PART']]);

        $sent = $stub->sentJson();
        $this->assertSame("Some content\nSHARED PART", $sent[0]['messages'][0]['content']);
        $this->assertSame("Some content\nVARIANT PART", $sent[1]['messages'][0]['content']);
    }

    /**
     * 5. A variant whose call fails (provider error) gets success false and the error; the others still run.
     */
    public function testAFailingVariantDoesNotStopTheOthers(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            new Response(500, [], '{"error":{"message":"overloaded"}}'),
            $this->anthropic(),
        ]);

        $results = $stub->compareVariants('Some content', [
            'broken' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
            'fine' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
        ]);

        $this->assertFalse($results['broken']['success']);
        $this->assertStringContainsString('500', (string) $results['broken']['error']);
        $this->assertSame([], $results['broken']['proposals']);
        $this->assertFalse($results['broken']['refused']);
        $this->assertTrue($results['fine']['success']);
        $this->assertNull($results['fine']['error']);
    }

    /**
     * 6. A variant over its feature's cap is refused before anything is sent for it.
     */
    public function testVariantOverItsCapIsRefusedWithoutSending(): void
    {
        AIUsageGuard::config()->set('features', ['capped_compare' => ['monthly_cap' => 0]]);
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic()]);

        $results = $stub->compareVariants('Some content', [
            'capped' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'feature' => 'capped_compare'],
            'free' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
        ]);

        $this->assertTrue($results['capped']['refused']);
        $this->assertFalse($results['capped']['success']);
        $this->assertStringContainsString('monthly cap', (string) $results['capped']['error']);
        $this->assertTrue($results['free']['success']);
        $this->assertCount(1, $stub->history, 'only the uncapped variant reached the network');
    }

    /**
     * 7. Calls are logged under <feature>.compare, with the variant label as RequestKey.
     */
    public function testUsageIsLoggedUnderTheComparisonFeatureWithTheLabel(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), $this->anthropic()]);

        $stub->compareVariants('Some content', [
            'first' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
            'second' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
        ]);

        $rows = AIUsageLog::get()->filter('Feature', 'test_feature.compare')->sort('ID');
        $this->assertSame(['first', 'second'], $rows->column('RequestKey'));
        $this->assertSame(0, AIUsageLog::get()->filter('Feature', 'test_feature')->count(), 'the production feature is untouched');
    }

    /**
     * 8. temperature null is not in the payload, even when the analyzer's config sets one; unset, config applies.
     */
    public function testTemperatureNullIsNotSent(): void
    {
        TestAnalyzer::config()->set('temperature', 0.3);
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), $this->anthropic()]);

        $stub->compareVariants('Some content', [
            'none' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'temperature' => null],
            'config' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
        ]);

        $sent = $stub->sentJson();
        $this->assertArrayNotHasKey('temperature', $sent[0]);
        $this->assertSame(0.3, $sent[1]['temperature']);
        $this->assertSame(0.3, TestAnalyzer::config()->get('temperature'));
    }

    public function testEffortThinkingAndOpenAIReasoningEffortReachThePayload(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), MockAIClient::openAIResponse('[]')]);

        $stub->compareVariants('Some content', [
            'claude' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'effort' => 'low', 'thinking' => 'disabled'],
            'gpt' => ['provider' => 'openai', 'model' => 'gpt-test', 'effort' => 'minimal', 'max_tokens' => 300],
        ]);

        [$claude, $gpt] = $stub->sentJson();
        $this->assertSame(['effort' => 'low'], $claude['output_config']);
        $this->assertSame(['type' => 'disabled'], $claude['thinking']);
        $this->assertSame('minimal', $gpt['reasoning_effort']);
        $this->assertSame(300, $gpt['max_completion_tokens']);
        $this->assertArrayNotHasKey('thinking', $gpt, 'thinking is Anthropic only');
    }

    public function testPromptTemplateReplacesBuildPrompt(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic(), $this->anthropic()]);

        $stub->compareVariants('Some content', [
            'filled' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'prompt' => 'Code {{code}}: {{content}} (end)'],
            'appended' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'prompt' => 'Summarise.'],
        ], ['code' => 'K1']);

        $sent = $stub->sentJson();
        $this->assertSame('Code K1: Some content (end)', $sent[0]['messages'][0]['content']);
        $this->assertSame("Summarise.\n\nSome content", $sent[1]['messages'][0]['content']);
    }

    public function testUnknownVariantKeyIsRefusedBeforeAnythingIsSent(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic()]);
        try {
            $stub->compareVariants('Some content', [
                'ok' => ['provider' => 'anthropic', 'model' => 'claude-test-a'],
                'typo' => ['provider' => 'anthropic', 'modle' => 'claude-test-b'],
            ]);
            $this->fail('a misspelt key must not run');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('modle', $e->getMessage());
        }
        $this->assertCount(0, $stub->history);
    }

    public function testDryRunSendsNothingAndPricesAnUpperBound(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([]);

        $results = $stub->compareVariants(str_repeat('abcd', 250), [
            'a' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'max_tokens' => 1000],
        ], [], ['dry_run' => true]);

        $this->assertCount(0, $stub->history);
        $this->assertTrue($results['a']['estimated']);
        $this->assertSame(1000, $results['a']['usage']['output_tokens']);
        # 1000 characters + the newline buildPrompt() adds = 1001 characters / 4, rounded up
        $this->assertSame(251, $results['a']['usage']['input_tokens']);
        $this->assertEqualsWithDelta(0.001251, $results['a']['cost'], 1e-9);
        $this->assertSame(0, AIUsageLog::get()->count(), 'nothing logged');
    }

    public function testMaxEurRefusesAVariantThatCouldCrossIt(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic()]);

        # Upper bound per variant: ~3 input tokens + 1000 output tokens = about EUR 0.001
        $results = $stub->compareVariants('Some content', [
            'first' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'max_tokens' => 1000],
            'second' => ['provider' => 'anthropic', 'model' => 'claude-test-a', 'max_tokens' => 1000],
        ], [], ['max_eur' => 0.0015]);

        $this->assertTrue($results['first']['success'], 'first fits: 0 spent + ~0.001');
        $this->assertTrue($results['second']['refused'], '0.0012 spent + ~0.001 > 0.0015');
        $this->assertStringContainsString('max_eur', (string) $results['second']['error']);
        $this->assertCount(1, $stub->history);
    }

    public function testProviderRefusalIsFlaggedAndStillPriced(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            MockAIClient::anthropicResponse([], ['input_tokens' => 1000, 'output_tokens' => 0], 'claude-test-a', ['stop_reason' => 'refusal']),
        ]);

        $results = $stub->compareVariants('Some content', ['a' => ['provider' => 'anthropic', 'model' => 'claude-test-a']]);

        $this->assertTrue($results['a']['refused']);
        $this->assertFalse($results['a']['success']);
        $this->assertNotNull($results['a']['error']);
        $this->assertEqualsWithDelta(0.001, $results['a']['cost'], 1e-9, 'billed, so priced');
    }

    public function testConfiguredDefaultVariantsAndOnResultCallback(): void
    {
        TestAnalyzer::config()->set('comparison_variants', ['cheap' => ['provider' => 'anthropic', 'model' => 'claude-test-a']]);
        $stub = (new TestAnalyzer())->useMockResponses([$this->anthropic()]);
        $seen = [];

        $results = $stub->compareVariants('Some content', [], [], ['on_result' => function (array $r) use (&$seen) {
            $seen[] = $r['variant'];
        }]);

        $this->assertSame(['cheap'], array_keys($results));
        $this->assertSame(['cheap'], $seen);
    }

    public function testEmptyContentSendsNothing(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([]);

        $results = $stub->compareVariants('   ', ['a' => ['provider' => 'anthropic', 'model' => 'claude-test-a']]);

        $this->assertTrue($results['a']['success']);
        $this->assertSame([], $results['a']['proposals']);
        $this->assertCount(0, $stub->history);
    }
}
