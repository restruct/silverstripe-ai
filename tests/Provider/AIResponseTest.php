<?php

namespace Restruct\AI\Tests\Provider;

use Restruct\AI\Exception\AIResponseException;
use Restruct\AI\Provider\AIResponse;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Dev\SapphireTest;

/**
 * AIResponse reads both providers' bodies the way consumers and AIUsageGuard::record() did before it existed
 * (2026-12-01): these cases pin that, so the move changed no result.
 */
class AIResponseTest extends SapphireTest
{
    private const ANTHROPIC = [
        'model' => 'claude-x',
        'content' => [['type' => 'thinking', 'thinking' => '...'], ['type' => 'text', 'text' => 'Hel'], ['type' => 'text', 'text' => 'lo']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 2, 'service_tier' => 'standard'],
    ];

    private const OPENAI = [
        'model' => 'gpt-x',
        'choices' => [['message' => ['content' => '{"a":1}', 'refusal' => null], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 40, 'prompt_tokens_details' => ['cached_tokens' => 30], 'completion_tokens_details' => ['reasoning_tokens' => 25]],
    ];

    public function testProviderIsToldFromTheBodyShapeUnlessGiven(): void
    {
        $this->assertSame('anthropic', AIResponse::fromBody(self::ANTHROPIC)->provider());
        $this->assertSame('openai', AIResponse::fromBody(self::OPENAI)->provider());
        $this->assertSame('openai', AIResponse::fromBody([], 'openai')->provider());
    }

    public function testAnthropicTextJoinsTextBlocksOnly(): void
    {
        $response = AIResponse::fromBody(self::ANTHROPIC);
        $this->assertTrue($response->hasText());
        $this->assertSame('Hello', $response->text());
        $this->assertSame('end_turn', $response->stopReason());
        $this->assertFalse($response->isTruncated());
        $this->assertFalse($response->isRefusal());
        $this->assertSame('claude-x', $response->model());
    }

    public function testOpenAITextAndJson(): void
    {
        $response = AIResponse::fromBody(self::OPENAI);
        $this->assertSame('{"a":1}', $response->text());
        $this->assertSame(['a' => 1], $response->json());
        $this->assertSame('stop', $response->stopReason());
    }

    public function testNoTextThrowsTheBoundariesMessages(): void
    {
        $this->assertFalse(AIResponse::fromBody(['content' => [['type' => 'thinking']]])->hasText());
        try {
            AIResponse::fromBody(['content' => [['type' => 'thinking']]])->text();
            $this->fail('no exception');
        } catch (AIResponseException $e) {
            $this->assertSame('Unexpected Anthropic API response format', $e->getMessage());
        }
        try {
            AIResponse::fromBody(['choices' => [['message' => ['content' => '', 'refusal' => 'no'], 'finish_reason' => 'stop']]])->text();
            $this->fail('no exception');
        } catch (AIResponseException $e) {
            $this->assertSame('OpenAI refused the request', $e->getMessage());
        }
        try {
            AIResponse::fromBody(['choices' => [['message' => ['content' => null], 'finish_reason' => 'length']]])->text();
            $this->fail('no exception');
        } catch (AIResponseException $e) {
            $this->assertSame('Unexpected OpenAI API response format (finish_reason: length)', $e->getMessage());
        }
    }

    public function testJsonRejectsNonObjects(): void
    {
        $this->expectException(AIResponseException::class);
        AIResponse::fromBody(['content' => [['type' => 'text', 'text' => '"just a string"']]])->json();
    }

    public function testRefusalAndTruncation(): void
    {
        $refused = AIResponse::fromBody(['stop_reason' => 'refusal', 'stop_details' => ['category' => 'bio'], 'content' => []]);
        $this->assertTrue($refused->isRefusal());
        $this->assertSame('bio', $refused->refusalCategory());
        $this->assertTrue(AIResponse::fromBody(['choices' => [['message' => ['refusal' => 'no']]]])->isRefusal());

        # The same list that logs a call as truncated
        $this->assertTrue(AIResponse::fromBody(['stop_reason' => 'max_tokens', 'content' => []])->isTruncated());
        $this->assertTrue(AIResponse::fromBody(['choices' => [['finish_reason' => 'length']]])->isTruncated());
        AIUsageGuard::config()->set('truncated_stop_reasons', []);
        $this->assertFalse(AIResponse::fromBody(['stop_reason' => 'max_tokens', 'content' => []])->isTruncated());
    }

    public function testNormalisedUsageSplitsOpenAICachedInput(): void
    {
        $this->assertSame(
            ['input_tokens' => 70, 'output_tokens' => 40, 'cache_read_input_tokens' => 30, 'cache_creation_input_tokens' => 0, 'reasoning_tokens' => 25],
            AIResponse::fromBody(self::OPENAI)->usage()
        );
        $this->assertSame(
            ['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 2, 'reasoning_tokens' => 0],
            AIResponse::fromBody(self::ANTHROPIC)->usage()
        );
        # Idempotent: a normalised array maps onto itself
        $once = AIResponse::fromBody(self::OPENAI)->usage();
        $this->assertSame($once, AIResponse::normaliseUsage($once));
    }

    public function testUsageSummaryIsTheAssistantsPerCallShape(): void
    {
        # Anthropic: model + the usage block as sent, extra keys included (the shape consumers built themselves before)
        $this->assertSame(['model' => 'claude-x'] + self::ANTHROPIC['usage'], AIResponse::fromBody(self::ANTHROPIC)->usageSummary());
        $this->assertSame(
            ['model' => 'gpt-x', 'input_tokens' => 70, 'output_tokens' => 40, 'cache_read_input_tokens' => 30, 'reasoning_tokens' => 25],
            AIResponse::fromBody(self::OPENAI)->usageSummary()
        );
        $this->assertSame(['model' => ''], AIResponse::fromBody([])->usageSummary());
    }
}
