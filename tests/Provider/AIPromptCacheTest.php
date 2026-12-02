<?php

namespace Restruct\AI\Tests\Provider;

use Psr\Log\LoggerInterface;
use Restruct\AI\AISettings;
use Restruct\AI\Dev\MockAIClient;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Provider\AIContentAnalyzer;
use Restruct\AI\Provider\AIResponse;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * Prompt caching (1.1.0): where the cache_control markers go per mode, that 'off' sends none, that the cached prefix
 * holds only the system prompt (everything per request comes after it), and that cache reads and writes are logged
 * and priced.
 */
class AIPromptCacheTest extends SapphireTest
{
    protected $usesDatabase = true;

    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = Environment::getVariables();
        Environment::setEnv('AI_INTEGRATION_ENABLED', '1');
        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', 'sk-ant-test');
        Injector::inst()->registerService(new TestLogger(), LoggerInterface::class);
        # No caps: these tests are about the payload and the log, not the budget
        AIUsageGuard::config()->set('default_monthly_cap', null);
        AIUsageGuard::config()->set('features', []);
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->env);
        parent::tearDown();
    }

    /**
     * A caller-built payload: a static system prompt, then a user message with per-request content.
     */
    private function payload(): array
    {
        return [
            'model' => 'claude-test-model',
            'max_tokens' => 100,
            'system' => 'You answer questions about the site.',
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Page text that differs per request'],
                ['type' => 'text', 'text' => '<question>When?</question>'],
            ]]],
        ];
    }

    /**
     * Every cache_control in a payload, as path => marker.
     */
    private function markers(array $value, string $path = ''): array
    {
        $found = [];
        foreach ($value as $key => $item) {
            $here = $path === '' ? (string) $key : $path . '.' . $key;
            if ($key === 'cache_control') {
                $found[$here] = $item;
            } elseif (is_array($item)) {
                $found += $this->markers($item, $here);
            }
        }
        return $found;
    }

    public function testShippedDefaultIsSystemWithTheFiveMinuteTtl(): void
    {
        $this->assertSame('system', (new \ReflectionProperty(AISettings::class, 'prompt_cache'))->getDefaultValue());
        $this->assertSame('5m', (new \ReflectionProperty(AISettings::class, 'prompt_cache_ttl'))->getDefaultValue());
        $this->assertSame(['mode' => 'system', 'ttl' => '5m'], AISettings::promptCache('any_feature'));
    }

    public function testSystemModePutsTheBreakpointOnTheLastSystemBlockOnly(): void
    {
        $out = AIContentAnalyzer::withPromptCache($this->payload(), 'system', '5m');

        # The same text, now one block, with the marker
        $this->assertSame([[
            'type' => 'text',
            'text' => 'You answer questions about the site.',
            'cache_control' => ['type' => 'ephemeral'],
        ]], $out['system']);
        # The only marker: the per-request content (messages) comes after the breakpoint and carries none
        $this->assertSame(['system.0.cache_control' => ['type' => 'ephemeral']], $this->markers($out));
        $this->assertArrayNotHasKey('cache_control', $out, 'no automatic caching in system mode');
        $this->assertSame($this->payload()['messages'], $out['messages'], 'messages untouched');
    }

    public function testSystemModeKeepsACallerBreakpointAndAddsOneAtTheEnd(): void
    {
        $payload = $this->payload();
        # A caller marks the end of the static part of its system prompt (as a site assistant does)
        $payload['system'] = [
            ['type' => 'text', 'text' => 'Static instructions.', 'cache_control' => ['type' => 'ephemeral']],
            ['type' => 'text', 'text' => "\n\nA section for this request only."],
        ];
        $out = AIContentAnalyzer::withPromptCache($payload, 'system', '5m');

        $this->assertSame(['type' => 'ephemeral'], $out['system'][0]['cache_control']);
        $this->assertSame(['type' => 'ephemeral'], $out['system'][1]['cache_control']);
        $this->assertCount(2, $this->markers($out));
        # Text unchanged
        $this->assertSame('Static instructions.', $out['system'][0]['text']);
        $this->assertSame("\n\nA section for this request only.", $out['system'][1]['text']);
    }

    public function testSystemModeAddsNoBreakpointBeyondFour(): void
    {
        $payload = $this->payload();
        $payload['system'] = [];
        for ($i = 0; $i < 5; $i++) {
            $payload['system'][] = ['type' => 'text', 'text' => "Block $i"] + ($i < 4 ? ['cache_control' => ['type' => 'ephemeral']] : []);
        }
        $out = AIContentAnalyzer::withPromptCache($payload, 'system', '5m');
        $this->assertCount(4, $this->markers($out), 'the API refuses a fifth breakpoint');
        $this->assertArrayNotHasKey('cache_control', $out['system'][4]);
    }

    public function testSystemModeLeavesARequestWithoutSystemPromptAlone(): void
    {
        $payload = $this->payload();
        unset($payload['system']);
        $this->assertSame($payload, AIContentAnalyzer::withPromptCache($payload, 'system', '5m'));
        $payload['system'] = '  ';
        $this->assertSame($payload, AIContentAnalyzer::withPromptCache($payload, 'system', '5m'), 'an empty system prompt stays a string');
    }

    public function testOffRemovesEveryMarkerIncludingTheCallers(): void
    {
        $payload = $this->payload();
        $payload['system'] = [['type' => 'text', 'text' => 'Static.', 'cache_control' => ['type' => 'ephemeral']]];
        $payload['messages'][0]['content'][0]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '1h'];
        $payload['cache_control'] = ['type' => 'ephemeral'];

        $out = AIContentAnalyzer::withPromptCache($payload, 'off');

        $this->assertSame([], $this->markers($out));
        $this->assertStringNotContainsString('cache_control', json_encode($out));
        # The plain request (a string system prompt, as before 1.1.0) goes out unchanged
        $this->assertSame($this->payload(), AIContentAnalyzer::withPromptCache($this->payload(), 'off'));
    }

    public function testUnknownModeCountsAsOff(): void
    {
        $this->assertSame($this->payload(), AIContentAnalyzer::withPromptCache($this->payload(), 'everything'));

        AISettings::config()->set('prompt_cache', 'everything');
        $this->assertSame('off', AISettings::promptCache('x')['mode']);
    }

    public function testAutoModeSetsTheTopLevelMarkerAndLeavesTheSystemPrompt(): void
    {
        $out = AIContentAnalyzer::withPromptCache($this->payload(), 'auto', '5m');
        $this->assertSame(['type' => 'ephemeral'], $out['cache_control']);
        $this->assertSame('You answer questions about the site.', $out['system'], 'system stays a string');
        $this->assertSame(['cache_control' => ['type' => 'ephemeral']], $this->markers($out));
    }

    public function testOneHourTtlAppliesToEveryMarker(): void
    {
        $payload = $this->payload();
        $payload['system'] = [
            # A caller marker without a TTL would be a 5m entry BEFORE the 1h one: a 400. It gets the configured TTL
            ['type' => 'text', 'text' => 'Static.', 'cache_control' => ['type' => 'ephemeral']],
            ['type' => 'text', 'text' => "\n\nRest."],
        ];
        $out = AIContentAnalyzer::withPromptCache($payload, 'system', '1h');
        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $out['system'][0]['cache_control']);
        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $out['system'][1]['cache_control']);

        $auto = AIContentAnalyzer::withPromptCache($payload, 'auto', '1h');
        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $auto['cache_control']);
        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $auto['system'][0]['cache_control']);
    }

    public function testAToolSchemaPropertyNamedCacheControlIsNotAMarker(): void
    {
        $payload = $this->payload();
        $payload['tools'] = [['name' => 't', 'input_schema' => ['type' => 'object', 'properties' => ['cache_control' => ['type' => 'string']]]]];
        $out = AIContentAnalyzer::withPromptCache($payload, 'off');
        $this->assertSame(['type' => 'string'], $out['tools'][0]['input_schema']['properties']['cache_control']);
    }

    public function testFeatureSettingsOverrideTheGlobalOnes(): void
    {
        AISettings::config()->set('prompt_cache_features', [
            'quiet' => ['prompt_cache' => 'off'],
            'slow' => ['prompt_cache_ttl' => '1h'],
        ]);
        $this->assertSame(['mode' => 'off', 'ttl' => '5m'], AISettings::promptCache('quiet'));
        $this->assertSame(['mode' => 'system', 'ttl' => '1h'], AISettings::promptCache('slow'));
        $this->assertSame(['mode' => 'system', 'ttl' => '5m'], AISettings::promptCache('other'));
        # An unknown TTL counts as the default
        AISettings::config()->set('prompt_cache_ttl', '24h');
        $this->assertSame('5m', AISettings::promptCache('other')['ttl']);
    }

    public function testTheBoundarySendsTheMarkerPerFeature(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([MockAIClient::anthropicText('ok'), MockAIClient::anthropicText('ok')]);

        # Default ('system'): the breakpoint on the system prompt as sent over the wire
        $stub->sendRequest('anthropic', $this->payload(), ['feature' => 'cached_feature']);
        $sent = $stub->lastSentJson();
        $this->assertSame(['type' => 'ephemeral'], $sent['system'][0]['cache_control']);
        $this->assertSame(['system.0.cache_control' => ['type' => 'ephemeral']], $this->markers($sent));

        # The feature switched off: no cache_control anywhere, system as the caller built it
        AISettings::config()->set('prompt_cache_features', ['uncached_feature' => ['prompt_cache' => 'off']]);
        $stub->sendRequest('anthropic', $this->payload(), ['feature' => 'uncached_feature']);
        $sent = $stub->lastSentJson();
        $this->assertStringNotContainsString('cache_control', json_encode($sent));
        $this->assertSame('You answer questions about the site.', $sent['system']);
    }

    public function testAOnePromptCallWithoutSystemPromptIsSentAsBefore(): void
    {
        # callAnthropic() sends no system prompt: nothing to cache, so the payload is exactly as in 1.0.x
        $stub = (new TestAnalyzer())->useMockResponses([MockAIClient::anthropicText('[]')]);
        $stub->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model']);
        $this->assertStringNotContainsString('cache_control', json_encode($stub->lastSentJson()));
    }

    public function testCacheReadsAndWritesAreLoggedFromTheResponseUsage(): void
    {
        $usage = [
            'input_tokens' => 40,
            'output_tokens' => 20,
            'cache_read_input_tokens' => 3000,
            'cache_creation_input_tokens' => 500,
            'cache_creation' => ['ephemeral_5m_input_tokens' => 300, 'ephemeral_1h_input_tokens' => 200],
        ];
        $stub = (new TestAnalyzer())->useMockResponses([MockAIClient::anthropicResponse([['type' => 'text', 'text' => 'ok']], $usage)]);
        $stub->sendRequest('anthropic', $this->payload(), ['feature' => 'cached_feature']);

        $log = AIUsageLog::get()->filter('Feature', 'cached_feature')->first();
        $this->assertSame(40, (int) $log->InputTokens);
        $this->assertSame(3000, (int) $log->CacheReadTokens);
        $this->assertSame(500, (int) $log->CacheWriteTokens);
        $this->assertSame(200, (int) $log->CacheWrite1hTokens);
    }

    public function testCacheWrite1hTokens(): void
    {
        $this->assertSame(0, AIResponse::cacheWrite1hTokens(['cache_creation_input_tokens' => 500]));
        $this->assertSame(200, AIResponse::cacheWrite1hTokens(['cache_creation_input_tokens' => 500, 'cache_creation' => ['ephemeral_1h_input_tokens' => 200]]));
        # Never more than the whole write
        $this->assertSame(500, AIResponse::cacheWrite1hTokens(['cache_creation_input_tokens' => 500, 'cache_creation' => ['ephemeral_1h_input_tokens' => 900]]));
        # OpenAI: no writes
        $this->assertSame(0, AIResponse::cacheWrite1hTokens(['prompt_tokens' => 10, 'prompt_tokens_details' => ['cached_tokens' => 5]]));
    }

    public function testEstimatePricesCacheTokensPerModelAndTtl(): void
    {
        $guard = AIUsageGuard::singleton();
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-sonnet' => [2, 10], 'claude-haiku' => [0.1, 0.5]]);

        # Sonnet 5.5 reads at 0.05x: 1M read tokens = 0.05 x 2 = 0.10
        $this->assertEqualsWithDelta(0.10, $guard->estimate('claude-sonnet-5-5', 0, 0, 1000000), 1e-9);
        # Haiku 5.5 at the standard 0.1x: 1M read = 0.01
        $this->assertEqualsWithDelta(0.01, $guard->estimate('claude-haiku-5-5', 0, 0, 1000000), 1e-9);
        $this->assertSame(0.1, $guard->cacheReadFactorFor('claude-haiku-5-5'));
        $this->assertSame(0.05, $guard->cacheReadFactorFor('claude-opus-5-5'));

        # Writes: 5m at 1.25x, the 1h part at 2x. 1M written of which 0.4M with 1h: (0.6 x 1.25 + 0.4 x 2) x 2 = 3.10
        $this->assertEqualsWithDelta(3.10, $guard->estimate('claude-sonnet-5-5', 0, 0, 0, 1000000, false, 400000), 1e-9);
        # Without the 1h part: every write at 1.25x, as before 1.1.0
        $this->assertEqualsWithDelta(2.50, $guard->estimate('claude-sonnet-5-5', 0, 0, 0, 1000000), 1e-9);

        # A raw usage block is priced with its own breakdown
        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 1000000,
            'cache_creation' => ['ephemeral_1h_input_tokens' => 1000000]];
        $this->assertEqualsWithDelta(4.0, $guard->estimateUsage($usage, 'claude-sonnet-5-5'), 1e-9);
    }

    public function testTheMonthlySpendIncludesCacheTokens(): void
    {
        AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-sonnet' => [2, 10]]);
        AIUsageGuard::singleton()->record('cached_feature', 'anthropic', 'claude-sonnet-5-5', [
            'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 1000000, 'cache_creation_input_tokens' => 1000000,
            'cache_creation' => ['ephemeral_1h_input_tokens' => 1000000],
        ], microtime(true));
        # 1M read at 0.05 x 2 = 0.10, plus 1M written with 1h at 2 x 2 = 4.00
        $this->assertEqualsWithDelta(4.10, AIUsageGuard::singleton()->spentThisMonth('cached_feature'), 1e-6);
    }
}
