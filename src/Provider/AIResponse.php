<?php

namespace Restruct\AI\Provider;

use Restruct\AI\Exception\AIResponseException;
use Restruct\AI\Usage\AIUsageGuard;

/**
 * One provider reply, read the same way for Anthropic (messages API) and OpenAI (chat completions): its text, why the
 * model stopped, whether it refused, and its token usage in one normalised shape.
 *
 * Returned by AIProviderTrait::sendRequest(); fromBody() wraps a body from the raw boundaries
 * (anthropicMessagesRequest() / openAIChatRequest()). Exists so callers stop reading the two providers' body shapes
 * themselves: before 2026-12-01 a consumer (a site assistant) mapped usage, refusals and "has text" on its own,
 * next to AIUsageGuard::record() mapping the same usage for the log.
 *
 * Immutable; the raw body stays available through body() for provider features this class does not model
 * (e.g. Anthropic citations).
 *
 * @api
 */
final class AIResponse
{
    /**
     * @param string $provider AIProviderTrait::PROVIDER_ANTHROPIC or PROVIDER_OPENAI
     * @param array $body the decoded response body as the provider sent it
     * @param int|null $durationMs wall time of the request as sendRequest() measured it (null when not measured)
     */
    public function __construct(
        private readonly string $provider,
        private readonly array $body,
        private readonly ?int $durationMs = null
    ) {
    }

    /**
     * Wrap a decoded response body. Without $provider it is told from the body's shape: a chat-completions body has
     * `choices`, a messages body does not (the test consumers used before this class existed).
     *
     * @api
     */
    public static function fromBody(array $body, ?string $provider = null, ?int $durationMs = null): self
    {
        $provider ??= isset($body['choices']) ? AIContentAnalyzer::PROVIDER_OPENAI : AIContentAnalyzer::PROVIDER_ANTHROPIC;
        return new self($provider, $body, $durationMs);
    }

    /**
     * The usage block of either provider in one shape, with Anthropic's key names: input_tokens (UNCACHED input),
     * output_tokens (reasoning included), cache_read_input_tokens, cache_creation_input_tokens, reasoning_tokens.
     * The 1h-TTL part of the cache write is not in this shape (kept as it was): cacheWrite1hTokens() reads it.
     *
     * OpenAI's prompt_tokens INCLUDE the cached part (prompt_tokens_details.cached_tokens); it is split out as a cache
     * read, so cached input is priced the same way for both providers. An already normalised array comes back
     * unchanged (its input_tokens key wins), so the call is safe to repeat.
     *
     * @api
     * @return array{input_tokens: int, output_tokens: int, cache_read_input_tokens: int, cache_creation_input_tokens: int, reasoning_tokens: int}
     */
    public static function normaliseUsage(array $usage): array
    {
        $openAICached = (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? 0);
        return [
            # The same mapping AIUsageGuard::record() used inline until 2026-12-01 (it now calls this method)
            'input_tokens' => isset($usage['input_tokens']) ? (int) $usage['input_tokens'] : max(0, (int) ($usage['prompt_tokens'] ?? 0) - $openAICached),
            'output_tokens' => (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0),
            'cache_read_input_tokens' => (int) ($usage['cache_read_input_tokens'] ?? $openAICached),
            'cache_creation_input_tokens' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
            # Part of output_tokens, not on top of it (OpenAI reasoning models; Anthropic reports none separately)
            'reasoning_tokens' => (int) ($usage['reasoning_tokens'] ?? $usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
        ];
    }

    /**
     * The part of a usage block's cache write that was written with the 1-hour TTL (Anthropic's
     * usage.cache_creation.ephemeral_1h_input_tokens), priced at 2x the input rate instead of 1.25x; 0 when the block
     * has no breakdown (OpenAI, the 5-minute TTL, a normalised array). Never more than cache_creation_input_tokens.
     * Since 1.1.0.
     *
     * @api
     */
    public static function cacheWrite1hTokens(array $usage): int
    {
        $total = (int) ($usage['cache_creation_input_tokens'] ?? 0);
        return min($total, max(0, (int) ($usage['cache_creation']['ephemeral_1h_input_tokens'] ?? 0)));
    }

    /**
     * @api
     */
    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * The decoded body as the provider sent it.
     *
     * @api
     */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * The model id the provider reports (the resolved one, not 'auto'); '' when the body has none.
     *
     * @api
     */
    public function model(): string
    {
        return (string) ($this->body['model'] ?? '');
    }

    /**
     * @api
     */
    public function durationMs(): ?int
    {
        return $this->durationMs;
    }

    /**
     * Whether the reply holds any visible text (Anthropic text blocks, OpenAI message content).
     *
     * @api
     */
    public function hasText(): bool
    {
        if ($this->isOpenAI()) {
            $content = $this->body['choices'][0]['message']['content'] ?? null;
            return is_string($content) && $content !== '';
        }
        foreach ((array) ($this->body['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text' && (string) ($block['text'] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * All text of the reply. Anthropic: every text block joined, because newer models may emit NON-text blocks
     * (e.g. thinking) before or between them, so `content[0]['text']` is not guaranteed. OpenAI: the first choice's
     * message content.
     *
     * @api
     * @throws AIResponseException when there is no text: a refusal, or a reply cut off before any visible output (a
     *                             reasoning model can spend its whole output budget on reasoning)
     */
    public function text(): string
    {
        if ($this->isOpenAI()) {
            $message = (array) ($this->body['choices'][0]['message'] ?? []);
            $content = $message['content'] ?? null;
            if (is_string($content) && $content !== '') {
                return $content;
            }
            if (!empty($message['refusal'])) {
                # The refusal text is the model's, not the user's; it is not passed on (could echo the input)
                throw new AIResponseException('OpenAI refused the request');
            }
            throw new AIResponseException('Unexpected OpenAI API response format (finish_reason: ' . (string) ($this->body['choices'][0]['finish_reason'] ?? 'none') . ')');
        }
        $text = '';
        foreach ((array) ($this->body['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text' && isset($block['text'])) {
                $text .= $block['text'];
            }
        }
        if ($text === '') {
            throw new AIResponseException('Unexpected Anthropic API response format');
        }
        return $text;
    }

    /**
     * The reply text decoded as a JSON object: the read side of AIProviderTrait::jsonSchemaPayload(). Structured
     * output guarantees the shape, so anything else is a provider error, not something to repair.
     *
     * @api
     * @throws AIResponseException on a reply without text, invalid JSON, or JSON that is not an object/array
     */
    public function json(int $depth = 512): array
    {
        try {
            $data = json_decode($this->text(), true, $depth, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new AIResponseException('AI reply is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data)) {
            throw new AIResponseException('AI reply is JSON but not an object');
        }
        return $data;
    }

    /**
     * Whether the provider's safety layer declined: Anthropic stop_reason "refusal" (HTTP 200 with empty or partial
     * content), OpenAI message.refusal.
     *
     * @api
     */
    public function isRefusal(): bool
    {
        return $this->isOpenAI()
            ? !empty($this->body['choices'][0]['message']['refusal'])
            : ($this->body['stop_reason'] ?? null) === 'refusal';
    }

    /**
     * Anthropic's refusal category (stop_details.category), '' when there is none. Safe to log: a category, never
     * the user's text.
     *
     * @api
     */
    public function refusalCategory(): string
    {
        return (string) ($this->body['stop_details']['category'] ?? '');
    }

    /**
     * Why the model stopped, as the provider reports it (Anthropic stop_reason, OpenAI finish_reason), or null.
     *
     * @api
     */
    public function stopReason(): ?string
    {
        $stop = $this->isOpenAI() ? ($this->body['choices'][0]['finish_reason'] ?? null) : ($this->body['stop_reason'] ?? null);
        return is_string($stop) ? $stop : null;
    }

    /**
     * Whether the reply was cut off before the model finished (AIUsageGuard.truncated_stop_reasons: the same test
     * that logs the call as truncated).
     *
     * @api
     */
    public function isTruncated(): bool
    {
        $stop = $this->stopReason();
        return $stop !== null && in_array($stop, (array) AIUsageGuard::config()->get('truncated_stop_reasons'), true);
    }

    /**
     * Normalised token usage of this reply (normaliseUsage()).
     *
     * @api
     */
    public function usage(): array
    {
        return self::normaliseUsage((array) ($this->body['usage'] ?? []));
    }

    /**
     * Model plus token counts in Anthropic's key names for both providers: the per-call shape a consumer such as a
     * site assistant keeps in its result and its own log (moved here from that consumer, unchanged). For Anthropic
     * it is the provider's usage block as sent (extra keys included); for OpenAI the mapped counts incl. reasoning_tokens.
     * AIUsageGuard::estimateUsage() prices either.
     *
     * @api
     */
    public function usageSummary(): array
    {
        if ($this->isOpenAI()) {
            $usage = $this->usage();
            return [
                'model' => $this->model(),
                'input_tokens' => $usage['input_tokens'],
                'output_tokens' => $usage['output_tokens'],
                'cache_read_input_tokens' => $usage['cache_read_input_tokens'],
                'reasoning_tokens' => $usage['reasoning_tokens'],
            ];
        }
        return ['model' => $this->model()] + (array) ($this->body['usage'] ?? []);
    }

    private function isOpenAI(): bool
    {
        return $this->provider === AIContentAnalyzer::PROVIDER_OPENAI;
    }
}
