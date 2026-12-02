<?php

namespace Restruct\AI\Tests\Usage;

use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIConfigurationException;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Usage\AIUsageGuard;
use Restruct\AI\Usage\AIUsageReport;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

class AIUsageGuardTest extends SapphireTest
{
    protected $usesDatabase = true;

    private TestLogger $logger;

    private const OK = '{"model":"claude-test-model-20261001","content":[{"type":"text","text":"[]"}],"usage":{"input_tokens":1000000,"output_tokens":200000,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new TestLogger();
        Injector::inst()->registerService($this->logger, LoggerInterface::class);
        AIUsageGuard::config()->set('family_rates_per_mtok', [
            'claude-test' => [1, 1],
            # Longest prefix wins
            'claude-test-model' => [2, 10],
        ]);
        DBDatetime::set_mock_now('2026-11-15 12:00:00');
        # 1.0.1: these tests are about the MONTHLY cap, which they use up within one (mocked) day. The daily cap and
        # the threshold alerts that 1.0.1 adds by default would refuse or log first; AIUsageDailyCapTest covers them
        AIUsageGuard::config()->set('default_daily_cap_fraction', null);
        AIUsageGuard::config()->set('alert_thresholds', []);
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    /**
     * Fresh Response objects: a body stream is consumed when read, so one instance cannot serve two calls.
     */
    private function okResponses(int $n): array
    {
        return array_map(fn() => new Response(200, [], self::OK), range(1, $n));
    }

    private function call(int $times = 1): TestAnalyzer
    {
        $stub = (new TestAnalyzer())->useMockResponses($this->okResponses($times));
        for ($i = 0; $i < $times; $i++) {
            $stub->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model']);
        }
        return $stub;
    }

    public function testSuccessfulCallIsLoggedWithTokens(): void
    {
        $this->call();

        $log = AIUsageLog::get()->first();
        $this->assertSame('test_feature', $log->Feature);
        $this->assertSame('anthropic', $log->Provider);
        # The model the provider reports, not the requested alias
        $this->assertSame('claude-test-model-20261001', $log->Model);
        $this->assertSame(1000000, (int) $log->InputTokens);
        $this->assertSame(200000, (int) $log->OutputTokens);
        $this->assertSame(AIUsageLog::STATUS_OK, $log->Status);
        $this->assertFalse(AIUsageLog::singleton()->hasField('CostEUR'), 'no money in the log');
    }

    public function testCoarseEstimate(): void
    {
        $guard = AIUsageGuard::singleton();
        # (1M x 2 + 0.2M x 10) / 1M = 4; longest prefix wins over 'claude-test'
        $this->assertEqualsWithDelta(4.0, $guard->estimate('claude-test-model-x', 1000000, 200000), 0.000001);
        # Cache read at 0.1x the input rate, cache write at 1.25x (list prices, 5-minute cache)
        $this->assertEqualsWithDelta(0.2 + 2.5, $guard->estimate('claude-test-model-x', 0, 0, 1000000, 1000000), 0.000001);
        # No prefix matches: the default (highest) rate, never zero
        $this->assertSame([10.0, 50.0], $guard->rateFor('gpt-unknown'));
    }

    public function testShippedRatesCoverEveryClaudeFamily(): void
    {
        # The table as shipped (setUp overrides the config for the other tests)
        $shipped = (new \ReflectionProperty(AIUsageGuard::class, 'family_rates_per_mtok'))->getDefaultValue();
        foreach (['claude-haiku', 'claude-sonnet', 'claude-opus', 'claude-fable'] as $family) {
            $this->assertArrayHasKey($family, $shipped);
            [$in, $out] = $shipped[$family];
            $this->assertGreaterThan(0, $in, $family);
            $this->assertGreaterThanOrEqual($in, $out, $family);
        }
        # The fallback is at least as high as any family, so an unknown model never under-counts
        [$defIn, $defOut] = (new \ReflectionProperty(AIUsageGuard::class, 'default_rate_per_mtok'))->getDefaultValue();
        foreach ($shipped as [$in, $out]) {
            $this->assertGreaterThanOrEqual($in, $defIn);
            $this->assertGreaterThanOrEqual($out, $defOut);
        }
    }

    public function testShippedRatesCoverTheShippedDefaultModels(): void
    {
        # The shipped defaults, read from the code: a default model the rate table does not know is priced at the
        # highest rate, so the estimate and the cap would quietly run many times too high on a fresh install
        $shipped = (new \ReflectionProperty(AIUsageGuard::class, 'family_rates_per_mtok'))->getDefaultValue();
        $defaults = [
            (new \ReflectionProperty(\Restruct\AI\Provider\AIContentAnalyzer::class, 'openai_model'))->getDefaultValue(),
            (new \ReflectionProperty(\Restruct\AI\AISettings::class, 'anthropic_fallback_model'))->getDefaultValue(),
        ];
        foreach ($defaults as $model) {
            $prefixes = array_filter(array_keys($shipped), fn($prefix) => str_starts_with($model, (string) $prefix));
            $this->assertNotEmpty($prefixes, "no shipped rate covers the default model {$model}");
        }
        # 'auto' resolves within a Claude family (sonnet unless 'auto:<family>'): each family the docs name has a rate
        foreach (['haiku', 'sonnet', 'opus'] as $family) {
            $this->assertArrayHasKey('claude-' . $family, $shipped);
        }
    }

    public function testOpenAICachedInputIsLoggedAsCacheRead(): void
    {
        AIUsageGuard::singleton()->record('test_feature', 'openai', 'gpt-x', [
            'prompt_tokens' => 1000, 'completion_tokens' => 10, 'prompt_tokens_details' => ['cached_tokens' => 400],
        ], microtime(true));
        $log = AIUsageLog::get()->first();
        # prompt_tokens includes the cached part: 600 uncached + 400 cache read
        $this->assertSame(600, (int) $log->InputTokens);
        $this->assertSame(400, (int) $log->CacheReadTokens);
        $this->assertSame(10, (int) $log->OutputTokens);
    }

    public function testLongPromptTierAppliesPerCall(): void
    {
        $guard = AIUsageGuard::singleton();
        AIUsageGuard::config()->merge('family_rates_per_mtok', ['claude-tiered' => [1, 2, 5, 10]]);
        $this->assertSame([1.0, 2.0], $guard->rateFor('claude-tiered-x'));
        $this->assertSame([5.0, 10.0], $guard->rateFor('claude-tiered-x', true));
        # A row without a long pair prices both tiers the same
        $this->assertSame([2.0, 10.0], $guard->rateFor('claude-test-model-x', true));

        # Two logged calls on one model: one small prompt, one over the threshold. A monthly SUM would put both
        # in one tier; the guard must price each at its own
        AIUsageGuard::config()->set('long_prompt_tokens', 100000);
        AIUsageGuard::config()->set('features', ['tiered' => ['monthly_cap' => 1000]]);
        AIUsageLog::create(['Feature' => 'tiered', 'Model' => 'claude-tiered-x', 'InputTokens' => 50000, 'OutputTokens' => 1000, 'Status' => AIUsageLog::STATUS_OK])->write();
        AIUsageLog::create(['Feature' => 'tiered', 'Model' => 'claude-tiered-x', 'InputTokens' => 150000, 'OutputTokens' => 1000, 'Status' => AIUsageLog::STATUS_OK])->write();
        $expected = (50000 * 1 + 1000 * 2) / 1e6 + (150000 * 5 + 1000 * 10) / 1e6;
        $this->assertEqualsWithDelta($expected, $guard->spentThisMonth('tiered'), 0.000001);
        $report = AIUsageReport::create()->rows(1);
        $this->assertEqualsWithDelta(round($expected, 2), $report[0]['Estimate'], 0.000001);
    }

    public function testCapGroupSharesOneBudget(): void
    {
        AIUsageGuard::config()->set('features', [
            'step_one' => ['cap_group' => 'pipeline', 'monthly_cap' => 1000],
            'step_two' => ['cap_group' => 'pipeline'],
        ]);
        AIUsageGuard::config()->set('cap_groups', ['pipeline' => ['label' => 'Pipeline', 'monthly_cap' => 7]]);
        $guard = AIUsageGuard::singleton();
        # The group cap wins over a member's own monthly_cap
        $this->assertSame(7.0, $guard->capFor('step_one'));
        $this->assertSame(['step_one', 'step_two'], $guard->featuresSharingCap('step_two'));

        # 4 per call (setUp rates): one call on each member = 8, so the next call on EITHER member is refused
        $stub = (new TestAnalyzer())->useMockResponses($this->okResponses(3));
        $stub->sendPrompt('a', 'anthropic', ['model' => 'claude-test-model', 'feature' => 'step_one']);
        $stub->sendPrompt('b', 'anthropic', ['model' => 'claude-test-model', 'feature' => 'step_two']);
        $this->expectException(AIBudgetExceededException::class);
        $stub->sendPrompt('c', 'anthropic', ['model' => 'claude-test-model', 'feature' => 'step_one']);
    }

    public function testUndefinedCapGroupFallsBackToOwnCap(): void
    {
        AIUsageGuard::config()->set('features', ['typo' => ['cap_group' => 'no_such_group', 'monthly_cap' => 3]]);
        AIUsageGuard::config()->set('cap_groups', []);
        $guard = AIUsageGuard::singleton();
        $this->assertNull($guard->capGroupFor('typo'));
        $this->assertSame(3.0, $guard->capFor('typo'));
        $this->assertSame(['typo'], $guard->featuresSharingCap('typo'));
    }

    public function testPerCallFeatureOverridesClassDefault(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([new Response(200, [], self::OK)]);
        $stub->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model', 'feature' => 'other_feature']);
        $this->assertSame('other_feature', AIUsageLog::get()->first()->Feature);
    }

    public function testUncappedFeatureIsNeverRefused(): void
    {
        $this->call(3);
        $this->assertSame(3, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_OK)->count());
    }

    public function testCapRefusesBeforeSendingAndLogsAtErrorLevel(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['label' => 'Test', 'monthly_cap' => 7]]);
        # 4 per call: call 1 -> 4, call 2 -> 8 (allowed, under cap when it started), call 3 refused
        $stub = (new TestAnalyzer())->useMockResponses($this->okResponses(3));
        $stub->sendPrompt('a', 'anthropic', ['model' => 'claude-test-model']);
        $stub->sendPrompt('b', 'anthropic', ['model' => 'claude-test-model']);

        try {
            $stub->sendPrompt('c', 'anthropic', ['model' => 'claude-test-model']);
            $this->fail('expected AIBudgetExceededException');
        } catch (AIBudgetExceededException $e) {
            $this->assertInstanceOf(\Exception::class, $e);
        }

        $this->assertCount(2, $stub->history, 'the refused call never reached the network');
        $this->assertSame(1, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_REFUSED)->count());
        $errors = $this->logger->messagesAt(LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString("'test_feature' reached its monthly cap", $errors[0]);
    }

    public function testCapCountsOnlyTheCurrentMonth(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 7]]);
        DBDatetime::set_mock_now('2026-10-31 23:00:00');
        $this->call(2);

        DBDatetime::set_mock_now('2026-11-01 00:30:00');
        $this->call(1);
        $this->assertSame(0, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_REFUSED)->count());
    }

    public function testDefaultCapAppliesToUnlistedFeatures(): void
    {
        AIUsageGuard::config()->set('default_monthly_cap', 1);
        $this->call();
        $this->expectException(AIBudgetExceededException::class);
        $this->call();
    }

    public function testMonthlyReport(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['label' => 'Test feature', 'monthly_cap' => 7]]);
        DBDatetime::set_mock_now('2026-10-10 10:00:00');
        $this->call();
        DBDatetime::set_mock_now('2026-11-15 12:00:00');
        $stub = (new TestAnalyzer())->useMockResponses($this->okResponses(2));
        $stub->sendPrompt('a', 'anthropic', ['model' => 'claude-test-model']);
        $stub->sendPrompt('b', 'anthropic', ['model' => 'claude-test-model']);
        try {
            $stub->sendPrompt('c', 'anthropic', ['model' => 'claude-test-model']);
        } catch (AIBudgetExceededException $e) {
            # expected: makes November's cap hit visible in the report
        }

        $rows = AIUsageReport::singleton()->rows();
        $this->assertCount(2, $rows);
        [$nov, $oct] = $rows;
        $this->assertSame(['2026-11', 'Test feature', 2, 1, true], [$nov['Month'], $nov['Label'], $nov['Calls'], $nov['Refused'], $nov['CapHit']]);
        $this->assertSame([2000000, 400000], [$nov['InputTokens'], $nov['OutputTokens']]);
        $this->assertEqualsWithDelta(8.0, $nov['Estimate'], 0.001);
        $this->assertSame('claude-test-model-20261001', $nov['Models'], 'a refused call names no model that ran');
        $this->assertSame(['2026-10', 1, false], [$oct['Month'], $oct['Calls'], $oct['CapHit']]);
        $this->assertSame(7.0, $oct['Cap']);

    }

    public function testOverlongFeatureKeyIsRefusedBeforeSending(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses($this->okResponses(1));
        $this->expectException(AIConfigurationException::class);
        try {
            $stub->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model', 'feature' => str_repeat('f', 101)]);
        } finally {
            $this->assertCount(0, $stub->history);
            $this->assertCount(1, $this->logger->messagesAt(LogLevel::ERROR));
        }
    }

    public function testLostLogRowOnACappedFeatureIsAnError(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 100]]);
        AIUsageLog::add_extension(\Restruct\AI\Tests\Stub\FailingWriteExtension::class);
        try {
            $answer = (new TestAnalyzer())->useMockResponses($this->okResponses(1))
                ->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model']);
        } finally {
            AIUsageLog::remove_extension(\Restruct\AI\Tests\Stub\FailingWriteExtension::class);
        }
        $this->assertSame('[]', $answer, 'the answer still comes back');
        $errors = $this->logger->messagesAt(LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('NOT counted toward the cap', $errors[0]);
    }
}
