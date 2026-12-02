<?php

namespace Restruct\AI\Dev;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use SilverStripe\Dev\TestOnly;

/**
 * A Guzzle client for tests of anything that calls an AI provider through AIProviderTrait: canned responses in order,
 * every request recorded, and a canned Anthropic model list for 'auto' model resolution. Give it to the class under
 * test with setHttpClient(), or use MockAIProviderTrait on a TestOnly subclass.
 *
 * Shipped in src/ (not tests/, which is export-ignored) so that consumers' test suites share one mock instead of
 * each copying it (2026-12-01).
 *
 * The model list is answered outside the response queue and outside the history: whether 'auto' was already
 * resolved (and cached) before a test must not shift which canned response answers which call.
 *
 * @api
 */
final class MockAIClient implements TestOnly
{
    /**
     * Model rows for GET /v1/models when the caller passes none: one Haiku-family id, enough for 'auto:haiku'.
     */
    public const DEFAULT_MODELS = [['id' => 'claude-haiku-test', 'created_at' => '2026-01-01T00:00:00Z']];

    /**
     * @param array $responses Guzzle responses or exceptions, one per expected request (MockHandler queue)
     * @param array $history filled by reference with Guzzle's history entries ('request', 'response', ...)
     * @param array|null $models rows for GET /v1/models; null = that request goes to the queue like any other
     */
    public static function create(array $responses, array &$history, ?array $models = self::DEFAULT_MODELS): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        if ($models !== null) {
            # Pushed BEFORE the history middleware: HandlerStack wraps in push order, the first pushed outermost, so
            # the model list is answered before history and queue see the request
            $stack->push(static function (callable $handler) use ($models) {
                return static function (RequestInterface $request, array $options) use ($handler, $models) {
                    if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === '/v1/models') {
                        return Create::promiseFor(new Response(200, [], json_encode(['data' => $models])));
                    }
                    return $handler($request, $options);
                };
            });
        }
        $stack->push(Middleware::history($history));
        return new Client(['handler' => $stack]);
    }

    /**
     * JSON bodies of the recorded requests, in order.
     *
     * @return array<int, array>
     */
    public static function sentJson(array $history): array
    {
        return array_map(
            fn($entry) => json_decode((string) $entry['request']->getBody(), true, 512, JSON_THROW_ON_ERROR),
            $history
        );
    }

    /**
     * URLs of the recorded requests, in order (tells the providers apart).
     *
     * @return string[]
     */
    public static function sentUrls(array $history): array
    {
        return array_map(fn($entry) => (string) $entry['request']->getUri(), $history);
    }

    /**
     * A messages-API (Anthropic) response with the given content blocks.
     */
    public static function anthropicResponse(array $content, array $usage = ['input_tokens' => 100, 'output_tokens' => 20], string $model = 'claude-haiku-test', array $extra = []): Response
    {
        return new Response(200, [], json_encode(['model' => $model, 'content' => $content, 'usage' => $usage] + $extra));
    }

    /**
     * A messages-API response with one text block.
     */
    public static function anthropicText(string $text, array $usage = ['input_tokens' => 100, 'output_tokens' => 20]): Response
    {
        return self::anthropicResponse([['type' => 'text', 'text' => $text]], $usage);
    }

    /**
     * A chat-completions (OpenAI) response; $usage overrides the default counts.
     */
    public static function openAIResponse(?string $content, array $usage = [], ?string $refusal = null, string $finishReason = 'stop', string $model = 'gpt-test'): Response
    {
        return new Response(200, [], json_encode([
            'model' => $model,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content, 'refusal' => $refusal], 'finish_reason' => $finishReason]],
            'usage' => $usage + ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ]));
    }
}
