<?php

namespace Restruct\AI\Tests\Usage;

use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Dev\SapphireTest;

/**
 * AIUsageGuard::estimateUsage() (2026-12-01): one call's usage priced with its own long-prompt test, as a consumer's
 * own log (a site assistant's question log) priced it inline before.
 */
class AIUsageEstimateTest extends SapphireTest
{
    protected function setUp(): void
    {
        parent::setUp();
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-t' => [1, 2, 10, 20]]);
        AIUsageGuard::config()->set('long_prompt_tokens', 1000);
    }

    public function testShortPromptUsesTheNormalRate(): void
    {
        $guard = AIUsageGuard::singleton();
        $usage = ['model' => 'claude-t1', 'input_tokens' => 500, 'output_tokens' => 100, 'cache_read_input_tokens' => 200, 'cache_creation_input_tokens' => 100];
        $this->assertEqualsWithDelta($guard->estimate('claude-t1', 500, 100, 200, 100, false), $guard->estimateUsage($usage), 1e-12);
    }

    public function testLongPromptCountsCacheTokensTowardTheThreshold(): void
    {
        $guard = AIUsageGuard::singleton();
        # 500 + 400 + 200 = 1100 > 1000: the long-prompt pair
        $usage = ['model' => 'claude-t1', 'input_tokens' => 500, 'output_tokens' => 100, 'cache_read_input_tokens' => 400, 'cache_creation_input_tokens' => 200];
        $this->assertEqualsWithDelta($guard->estimate('claude-t1', 500, 100, 400, 200, true), $guard->estimateUsage($usage), 1e-12);
    }

    public function testZeroThresholdMeansNoLongTierAndRawOpenAIUsageIsAccepted(): void
    {
        AIUsageGuard::config()->set('long_prompt_tokens', 0);
        $guard = AIUsageGuard::singleton();
        # Raw OpenAI usage: 2000 prompt tokens of which 500 cached
        $raw = ['prompt_tokens' => 2000, 'completion_tokens' => 10, 'prompt_tokens_details' => ['cached_tokens' => 500]];
        $this->assertEqualsWithDelta($guard->estimate('claude-t1', 1500, 10, 500, 0, false), $guard->estimateUsage($raw, 'claude-t1'), 1e-12);
    }
}
