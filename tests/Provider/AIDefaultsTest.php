<?php

namespace Restruct\AI\Tests\Provider;

use GuzzleHttp\Psr7\Response;
use Psr\SimpleCache\CacheInterface;
use Restruct\AI\AISettings;
use Restruct\AI\Provider\AIContentAnalyzer;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The provider defaults of the public release (1.0): no temperature unless configured (issue #5), the current small
 * OpenAI model with max_completion_tokens, and the current Sonnet as the 'auto' fallback. Provider mocked.
 */
class AIDefaultsTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const ANTHROPIC_OK = '{"model":"claude-test-model","content":[{"type":"text","text":"[]"}]}';
    private const OPENAI_OK = '{"model":"gpt-test","choices":[{"message":{"content":"[]"}}]}';

    protected function setUp(): void
    {
        parent::setUp();
        Injector::inst()->get(CacheInterface::class . '.aiModelResolution')->clear();
    }

    protected function tearDown(): void
    {
        # The stub's fake model ids must not outlive the test in the site's real cache
        Injector::inst()->get(CacheInterface::class . '.aiModelResolution')->clear();
        parent::tearDown();
    }

    private function stub(string $body): TestAnalyzer
    {
        return (new TestAnalyzer())->useMockResponses([new Response(200, [], $body)]);
    }

    public function testShippedDefaults(): void
    {
        $this->assertNull(AIContentAnalyzer::config()->get('temperature'));
        $this->assertSame('gpt-6-luna', AIContentAnalyzer::config()->get('openai_model'));
        $this->assertSame('claude-sonnet-5-5', AISettings::config()->get('anthropic_fallback_model'));
    }

    public function testAnthropicCallSendsNoTemperatureByDefault(): void
    {
        $stub = $this->stub(self::ANTHROPIC_OK);
        $stub->sendPrompt('Hello', 'anthropic', ['model' => 'claude-test-model']);
        $this->assertArrayNotHasKey('temperature', $stub->lastSentJson());
    }

    public function testConfiguredOrPassedTemperatureIsSent(): void
    {
        TestAnalyzer::config()->set('temperature', 0.2);
        $stub = $this->stub(self::ANTHROPIC_OK);
        $stub->sendPrompt('Hello', 'anthropic', ['model' => 'claude-test-model']);
        $this->assertSame(0.2, $stub->lastSentJson()['temperature']);

        $stub = $this->stub(self::OPENAI_OK);
        $stub->sendPrompt('Hello', 'openai', ['temperature' => 0.7]);
        $this->assertSame(0.7, $stub->lastSentJson()['temperature']);
    }

    public function testOpenAICallUsesTheCurrentSmallModelAndMaxCompletionTokens(): void
    {
        $stub = $this->stub(self::OPENAI_OK);
        $this->assertSame('[]', $stub->sendPrompt('Hello', 'openai'));
        $sent = $stub->lastSentJson();
        $this->assertSame('gpt-6-luna', $sent['model']);
        $this->assertSame(4096, $sent['max_completion_tokens']);
        $this->assertArrayNotHasKey('max_tokens', $sent);
        $this->assertArrayNotHasKey('temperature', $sent);
    }
}
