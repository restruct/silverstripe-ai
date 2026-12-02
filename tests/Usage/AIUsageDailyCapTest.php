<?php

namespace Restruct\AI\Tests\Usage;

use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Security review 2026-12-02: the daily cap under the monthly one and the threshold alerts (M1), and the refusal
 * log that no longer writes an error per request once a cap is reached (L2).
 */
class AIUsageDailyCapTest extends SapphireTest
{
    protected $usesDatabase = true;

    private TestLogger $logger;

    # 1M in / 200K out at [1, 1] per Mtok = EUR 1.20 per call
    private const OK = '{"model":"claude-test-20261001","content":[{"type":"text","text":"[]"}],"usage":{"input_tokens":1000000,"output_tokens":200000}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new TestLogger();
        Injector::inst()->registerService($this->logger, LoggerInterface::class);
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-test' => [1, 1]]);
        DBDatetime::set_mock_now('2026-11-15 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    private function analyzer(int $responses): TestAnalyzer
    {
        return (new TestAnalyzer())->useMockResponses(array_map(fn() => new Response(200, [], self::OK), range(1, $responses)));
    }

    private function send(TestAnalyzer $analyzer): void
    {
        $analyzer->sendPrompt('hello', 'anthropic', ['model' => 'claude-test']);
    }

    public function testM1DefaultDailyCapIsATenthOfTheMonthlyCap(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 20]]);
        $guard = AIUsageGuard::singleton();
        $this->assertEqualsWithDelta(2.0, $guard->dailyCapFor('test_feature'), 0.000001);

        # 1.20 per call: call 1 -> 1.20, call 2 starts under 2.00 -> 2.40, call 3 is refused by the DAILY cap
        $analyzer = $this->analyzer(3);
        $this->send($analyzer);
        $this->send($analyzer);
        try {
            $this->send($analyzer);
            $this->fail('expected the daily cap to refuse');
        } catch (AIBudgetExceededException $e) {
            $this->assertStringContainsString("'test_feature' reached its daily cap", $e->getMessage());
        }
        $this->assertCount(2, $analyzer->history, 'the refused call never reached the network');

        # The next day the feature answers again, although the month has spent more than a day's share
        DBDatetime::set_mock_now('2026-11-16 00:05:00');
        $this->send($this->analyzer(1));
        $this->assertSame(3, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_OK)->count());
    }

    public function testM1ExplicitDailyCapWinsAndNullSwitchesItOff(): void
    {
        AIUsageGuard::config()->set('features', [
            'own' => ['monthly_cap' => 100, 'daily_cap' => 5],
            'off' => ['monthly_cap' => 100, 'daily_cap' => null],
            'grouped' => ['cap_group' => 'g'],
            'uncapped' => [],
        ]);
        AIUsageGuard::config()->set('cap_groups', ['g' => ['monthly_cap' => 50, 'daily_cap' => 3]]);
        $guard = AIUsageGuard::singleton();
        $this->assertSame(5.0, $guard->dailyCapFor('own'));
        $this->assertNull($guard->dailyCapFor('off'));
        $this->assertSame(3.0, $guard->dailyCapFor('grouped'), "the group's daily cap");
        $this->assertNull($guard->dailyCapFor('uncapped'), 'no monthly cap, no daily default');

        # The fraction itself switched off: only explicit daily caps remain
        AIUsageGuard::config()->set('default_daily_cap_fraction', null);
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 20]]);
        $this->assertNull($guard->dailyCapFor('test_feature'));
    }

    public function testM1AlertsOnceAtEachThresholdPerPeriod(): void
    {
        # Monthly 10, daily off: alerts at 5 (warning) and 8 (error)
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 10, 'daily_cap' => null]]);
        $analyzer = $this->analyzer(8);
        # 1.20 per call: 4 calls = 4.80 (under 50%), call 5 = 6.00 (crosses 50%), call 7 = 8.40 (crosses 80%), call 8
        # = 9.60 (no new line)
        for ($i = 1; $i <= 4; $i++) {
            $this->send($analyzer);
        }
        $this->assertSame([], $this->logger->messagesAt(LogLevel::WARNING));

        $this->send($analyzer);
        $warnings = $this->logger->messagesAt(LogLevel::WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("AI feature 'test_feature' passed 50% of its monthly cap", $warnings[0]);

        $this->send($analyzer);
        $this->send($analyzer);
        $this->send($analyzer);
        $this->assertCount(1, $this->logger->messagesAt(LogLevel::WARNING), 'not repeated per request');
        $errors = $this->logger->messagesAt(LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('passed 80% of its monthly cap', $errors[0]);
    }

    public function testM1DailyCapAlertsToo(): void
    {
        AIUsageGuard::config()->set('cap_groups', ['g' => ['monthly_cap' => 1000, 'daily_cap' => 2]]);
        AIUsageGuard::config()->set('features', ['test_feature' => ['cap_group' => 'g']]);
        # Call 1 = 1.20 of 2: crosses 50% of the daily cap (not of the monthly one)
        $this->send($this->analyzer(1));
        $warnings = $this->logger->messagesAt(LogLevel::WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("cap group 'g' passed 50% of its daily cap", $warnings[0]);
    }

    public function testL2RefusalIsAnErrorOncePerIntervalThenInfo(): void
    {
        AIUsageGuard::config()->set('features', ['test_feature' => ['monthly_cap' => 1, 'daily_cap' => null]]);
        AIUsageGuard::config()->set('alert_thresholds', []);
        $analyzer = $this->analyzer(1);
        $this->send($analyzer);
        $refusals = 0;
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->send($analyzer);
            } catch (AIBudgetExceededException $e) {
                $refusals++;
            }
        }
        $this->assertSame(3, $refusals);
        $this->assertCount(1, $this->logger->messagesAt(LogLevel::ERROR), 'one error for the first refusal only');
        $this->assertCount(2, $this->logger->messagesAt(LogLevel::INFO));
        $this->assertSame(3, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_REFUSED)->count(), 'every refusal keeps its row');

        # An hour later the next refusal is an error again
        DBDatetime::set_mock_now('2026-11-15 13:00:01');
        try {
            $this->send($analyzer);
        } catch (AIBudgetExceededException $e) {
            # expected
        }
        $this->assertCount(2, $this->logger->messagesAt(LogLevel::ERROR));

        # 0 = every refusal at error level (1.0.0 behaviour)
        AIUsageGuard::config()->set('refusal_error_interval', 0);
        try {
            $this->send($analyzer);
        } catch (AIBudgetExceededException $e) {
            # expected
        }
        $this->assertCount(3, $this->logger->messagesAt(LogLevel::ERROR));
    }
}
