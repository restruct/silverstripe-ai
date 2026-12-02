<?php

namespace Restruct\AI\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\SimpleCache\CacheInterface;
use Restruct\AI\AISettings;
use Restruct\AI\Exception\AIConfigurationException;
use Restruct\AI\Exception\AIDisabledException;
use Restruct\AI\Exception\AIProviderException;
use Restruct\AI\Exception\AIResponseException;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Injector\Injector;

/**
 * Shared AI provider calling logic for Claude (Anthropic) and OpenAI.
 *
 * Used by a CONFIGURABLE class: model, max_tokens, temperature, provider and feature key are read with
 * static::config()->get() on the consuming class, so each feature picks its own model. Per-call $options win.
 *
 * Anthropic model config supports 'auto' (= newest Sonnet-tier model) or 'auto:<family>' (e.g. 'auto:haiku',
 * 'auto:opus'), resolved against the live /v1/models endpoint and cached for a day. Rationale: hardcoded
 * snapshot ids get RETIRED from the API over time (claude-sonnet-4-20250514 404'ing silently broke every AI
 * feature built on it in jun 2026), and the API offers no '-latest' aliases for the 4.x+ families.
 *
 * Every request passes one of two boundaries - anthropicMessagesRequest() or openAIChatRequest() (callOpenAI() goes
 * through the latter since 2026-11-25) - and those are where the UTF-8 payload contract, the monthly cap
 * (AIUsageGuard, before sending) and the usage log (after) live.
 *
 * Public API (2026-12-01; members tagged @api are signature-stable within a major version): code OUTSIDE a class
 * using this trait, or a module that should not depend on the boundaries' array shapes, goes through
 * sendRequest() (returns an AIResponse), jsonSchemaPayload() for structured output, and setHttpClient() for tests
 * (see Restruct\AI\Dev\MockAIProviderTrait). The protected members tagged @api are the extension surface for a
 * class that uses the trait (caller-built payloads, e.g. a PDF document block).
 */
trait AIProviderTrait
{
    public const PROVIDER_ANTHROPIC = 'anthropic';
    public const PROVIDER_OPENAI = 'openai';

    # Kept as a property so tests can drop in a Guzzle client with a MockHandler
    # (setHttpClient() is the public way since 2026-12-01; the property stays protected for existing subclasses)
    protected ?Client $httpClient = null;

    /**
     * Replace the HTTP client every request of this instance goes through, e.g. a Guzzle client with a MockHandler in
     * a test (Restruct\AI\Dev\MockAIClient builds one). Null goes back to the default client, built on next use.
     *
     * @api
     */
    public function setHttpClient(?Client $client): static
    {
        $this->httpClient = $client;
        return $this;
    }

    /**
     * Get or create HTTP client
     */
    protected function getHttpClient(): Client
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client([
                'timeout' => (int) AISettings::config()->get('http_timeout'),
                'connect_timeout' => (int) AISettings::config()->get('http_connect_timeout'),
            ]);
        }
        return $this->httpClient;
    }

    /**
     * The feature key this class's calls are logged and capped under: config `ai_feature` on the consuming
     * class, falling back to the class name. A class with several features passes $options['feature'].
     */
    protected function getAIFeature(): string
    {
        return (string) (static::config()->get('ai_feature') ?: static::class);
    }

    /**
     * Make the text valid UTF-8 so it survives json_encode() for the API payload.
     * Fast path when the string is already valid (the overwhelmingly common case).
     *
     * Invalid sequences are REPLACED, not dropped (confirmed on PHP 8.3.26, 2026-09-14): the same-charset
     * conversion substitutes mb_substitute_character(), which defaults to 63 i.e. '?'. "Caf\xE9 hygi\xFFne"
     * comes back as "Caf? hygi?ne".
     *
     * Replacement is fine, and arguably better than dropping: the payload is valid UTF-8 either way, and a
     * visible '?' keeps the mangled spot legible to the model instead of silently gluing the neighbouring
     * characters together. mb_substitute_character() is a GLOBAL runtime setting, so the exact replacement
     * char is not ours to promise - only that the result is valid UTF-8.
     *
     * @api
     */
    protected function sanitizeUtf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        # Same-charset conversion rewrites each invalid sequence as mb_substitute_character() ('?')
        return (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }

    /**
     * sanitizeUtf8() applied to every string in a (nested) API payload.
     *
     * The payload contract is ENFORCED here, not assumed: every leaf is a string, int, float, bool or null,
     * or an array of those. Anything else (an object, a resource) is rejected, because it could carry text
     * past this check - a JsonSerializable emits its own bytes at json_encode() time - which would be the
     * same top-level-only gap one level down.
     * Array keys are left alone: in a payload they are our own literals ('model', 'messages', ...), and
     * anything user-derived (codes, names) has already been interpolated into a string value.
     *
     * @throws \InvalidArgumentException on a non-scalar, non-array leaf (a programming error: fail loudly)
     */
    protected function sanitizeUtf8Recursive(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->sanitizeUtf8($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->sanitizeUtf8Recursive($item);
            }
            return $value;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        throw new \InvalidArgumentException(
            'AI API payload may only hold scalars and arrays, got ' . get_debug_type($value)
        );
    }

    /**
     * Check if AI integration is globally enabled (env var names: AISettings.env_enabled)
     *
     * @api
     */
    public function isAIEnabled(): bool
    {
        return AISettings::isEnabled();
    }

    /**
     * Check if a specific provider is enabled (has API key)
     *
     * @api
     */
    public function isProviderEnabled(string $provider): bool
    {
        if (!$this->isAIEnabled()) {
            return false;
        }
        return (bool) $this->getApiKey($provider);
    }

    /**
     * Get available providers
     *
     * @api
     */
    public function getAvailableProviders(): array
    {
        $providers = [];
        if ($this->isProviderEnabled(self::PROVIDER_ANTHROPIC)) {
            $providers[] = self::PROVIDER_ANTHROPIC;
        }
        if ($this->isProviderEnabled(self::PROVIDER_OPENAI)) {
            $providers[] = self::PROVIDER_OPENAI;
        }
        return $providers;
    }

    /**
     * Get the API key for a specific provider (env var names: AISettings.env_keys + env_generic_key)
     */
    protected function getApiKey(string $provider): ?string
    {
        return AISettings::apiKey($provider);
    }

    /**
     * Call AI provider with prompt
     *
     * @param string $prompt The prompt to send
     * @param string $provider Provider name ('anthropic' or 'openai')
     * @param array $options Optional overrides for model, max_tokens, temperature, and 'feature' (usage key)
     * @return string Raw response text from AI
     * @throws \Restruct\AI\Exception\AIException If the call is refused or fails
     * @api
     */
    protected function callProvider(string $prompt, string $provider, array $options = []): string
    {
        if (!$this->isProviderEnabled($provider)) {
            throw new AIDisabledException("Provider '$provider' is not enabled or API key is missing");
        }

        try {
            if ($provider === self::PROVIDER_ANTHROPIC) {
                return $this->callAnthropic($prompt, $options);
            } else {
                return $this->callOpenAI($prompt, $options);
            }
        } catch (GuzzleException $e) {
            # Both boundaries already wrap their own Guzzle errors; this catches anything raised outside them
            throw AIProviderException::fromGuzzle($provider, $e);
        }
    }

    /**
     * Resolve an Anthropic model spec to a concrete model id.
     *
     * 'auto' / 'auto:<family>' → the newest live model of that family (default
     * family: sonnet) via GET /v1/models, cached for 24h. Anything else passes
     * through untouched. Falls back to AISettings.anthropic_fallback_model (and logs) when
     * the lookup fails; failures are NOT cached, so the next call retries.
     *
     * @api
     */
    public function resolveAnthropicModel(string $model): string
    {
        if ($model !== 'auto' && !str_starts_with($model, 'auto:')) {
            return $model; # explicit model id: used as configured
        }
        $family = str_starts_with($model, 'auto:') ? substr($model, 5) : 'sonnet';
        $fallback = (string) AISettings::config()->get('anthropic_fallback_model');

        $cache = Injector::inst()->get(CacheInterface::class . '.aiModelResolution');
        $cacheKey = 'anthropic_' . preg_replace('/[^a-z0-9]/', '', strtolower($family));
        if ($cached = $cache->get($cacheKey)) {
            return (string) $cached;
        }

        try {
            $resolved = static::pickNewestModelId($this->fetchAnthropicModels(), $family);
            if ($resolved !== null) {
                $cache->set($cacheKey, $resolved, 86400);
                return $resolved;
            }
            error_log("AIProviderTrait: no live Anthropic model matches family '{$family}': using fallback " . $fallback);
        } catch (\Throwable $e) {
            error_log('AIProviderTrait: model auto-resolution failed (' . $e->getMessage() . '): using fallback ' . $fallback);
        }
        return $fallback;
    }

    /**
     * The newest model id of a family from a /v1/models payload, or null.
     * Pure/static for unit testing.
     *
     * @param array $models rows shaped ['id' => ..., 'created_at' => ...]
     * @api
     */
    public static function pickNewestModelId(array $models, string $family): ?string
    {
        # Family match on the id prefix; matches both undated aliases
        # (claude-sonnet-5) and dated snapshots (claude-sonnet-4-5-20250929).
        $candidates = array_values(array_filter($models, function ($m) use ($family) {
            return isset($m['id']) && str_starts_with($m['id'], 'claude-' . strtolower($family));
        }));
        if (!$candidates) {
            return null;
        }
        # The endpoint returns newest-first, but don't rely on it: sort by
        # created_at descending ourselves.
        usort($candidates, fn($a, $b) => strtotime($b['created_at'] ?? '0') <=> strtotime($a['created_at'] ?? '0'));
        return (string) $candidates[0]['id'];
    }

    /**
     * Live model list from the Anthropic API (id + created_at per row).
     * Separate method so tests can stub the network call.
     */
    protected function fetchAnthropicModels(): array
    {
        $response = $this->getHttpClient()->get('https://api.anthropic.com/v1/models?limit=100', [
            'headers' => [
                'x-api-key' => $this->getApiKey(self::PROVIDER_ANTHROPIC),
                'anthropic-version' => '2023-06-01',
            ],
        ]);
        $body = json_decode($response->getBody()->getContents(), true);
        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    /**
     * POST to the Anthropic messages endpoint with a self-healing payload:
     * newer models (Sonnet 5+) REJECT the `temperature` param with a 400
     * ("`temperature` is deprecated for this model"); on that specific error
     * we retry once without it and remember the model's aversion for a day, so
     * subsequent calls skip the failed round-trip.
     *
     * This is also the raw seam for caller-built content blocks (e.g. a PDF `document` block next to the
     * prompt text): build the payload yourself and pass it here.
     *
     * @param array $json The messages-API payload (model/max_tokens/messages etc.); an 'auto' model is resolved here
     * @param array $requestOptions Extra Guzzle options (e.g. a longer timeout)
     * @param string|null $feature Usage/cap key; null = this class's getAIFeature()
     * @param bool $retry this request is a second attempt of a call (logged as AIUsageLog.Retry; capped as any call)
     * @return array Decoded response body
     * @throws \Restruct\AI\Exception\AIException|\InvalidArgumentException
     * @api for a class using this trait (signature-stable); from outside, sendRequest()
     */
    protected function anthropicMessagesRequest(array $json, array $requestOptions = [], ?string $feature = null, bool $retry = false): array
    {
        # Neutralise invalid UTF-8 anywhere in the payload BEFORE Guzzle's 'json' option json_encode()s it
        # (one bad byte throws "Malformed UTF-8 characters" and the whole call is lost). This is the single
        # boundary every Anthropic call passes - callAnthropic() and any caller-built payload - so no caller
        # has to remember it, and nested prompt parts are covered too.
        $json = $this->sanitizeUtf8Recursive($json);
        $json['model'] = $this->resolveAnthropicModel((string) ($json['model'] ?? 'auto'));

        $feature = $feature ?? $this->getAIFeature();
        # Prompt caching per feature (AISettings.prompt_cache*, since 1.1.0): here at the one boundary, so every
        # Anthropic call (callAnthropic(), sendRequest(), a caller-built payload) gets the same treatment
        $cacheSettings = AISettings::promptCache($feature);
        $json = static::withPromptCache($json, $cacheSettings['mode'], $cacheSettings['ttl']);
        $guard = AIUsageGuard::singleton();
        # Throws (and logs) before anything is sent when the feature is over its cap
        $guard->assertWithinBudget($feature, self::PROVIDER_ANTHROPIC, $json['model']);
        $startedAt = microtime(true);

        $cache = Injector::inst()->get(CacheInterface::class . '.aiModelResolution');
        $noTempKey = 'notemp_' . preg_replace('/[^a-z0-9]/', '', strtolower((string) ($json['model'] ?? '')));
        if (isset($json['temperature']) && $cache->get($noTempKey)) {
            unset($json['temperature']); # known temperature-averse model
        }

        $doPost = fn(array $payload) => $this->getHttpClient()->post('https://api.anthropic.com/v1/messages', $requestOptions + [
            'headers' => [
                'Content-Type' => 'application/json',
                'x-api-key' => $this->getApiKey(self::PROVIDER_ANTHROPIC),
                'anthropic-version' => '2023-06-01',
            ],
            'json' => $payload,
        ]);

        try {
            try {
                $response = $doPost($json);
            } catch (ClientException $e) {
                $errorBody = (string) $e->getResponse()?->getBody();
                if (isset($json['temperature'])
                    && $e->getResponse()?->getStatusCode() === 400
                    && str_contains($errorBody, 'temperature')
                ) {
                    $cache->set($noTempKey, true, 86400);
                    unset($json['temperature']);
                    $response = $doPost($json); # retry once without temperature
                } else {
                    throw $e;
                }
            }
        } catch (GuzzleException $e) {
            # Typed + editor-safe message (provider, status, provider's error text; never key/headers/body)
            $error = AIProviderException::fromGuzzle(self::PROVIDER_ANTHROPIC, $e);
            $guard->record($feature, self::PROVIDER_ANTHROPIC, $json['model'], [], $startedAt, $error, null, $retry);
            throw $error;
        }

        $body = json_decode($response->getBody()->getContents(), true) ?: [];
        $guard->record(
            $feature,
            self::PROVIDER_ANTHROPIC,
            (string) ($body['model'] ?? $json['model']),
            (array) ($body['usage'] ?? []),
            $startedAt,
            null,
            # A max_tokens stop is logged as truncated, not ok (AIUsageGuard.truncated_stop_reasons)
            isset($body['stop_reason']) ? (string) $body['stop_reason'] : null,
            $retry
        );
        return $body;
    }

    # Anthropic's limit on cache_control breakpoints per request (automatic caching takes one of them too)
    public const PROMPT_CACHE_MAX_BREAKPOINTS = 4;

    /**
     * A messages-API payload with prompt caching applied (since 1.1.0). Pure/static for unit testing; the boundary
     * (anthropicMessagesRequest()) calls it with the feature's AISettings::promptCache() settings.
     *
     * - 'off': every cache_control is removed (block markers and the top-level one), so nothing is cached.
     * - 'system': a string system prompt becomes one text block (same text); the last system block gets a breakpoint
     *   unless it has one. Markers the caller put on earlier blocks stay: that is how a caller sets a breakpoint at
     *   the end of the static part of its system prompt (a site assistant does, before its per-question sections).
     * - 'auto': a top-level cache_control (Anthropic places it on the last cacheable block); the system prompt is left
     *   as it is, caller markers stay.
     * In both caching modes every marker gets the configured TTL, so a request never mixes TTLs (a 1h entry after a
     * 5m one is a 400), and no breakpoint is added once the request has the maximum of four.
     *
     * Nothing volatile may sit in or before the cached prefix: a date, a request id or page text in the system prompt
     * makes every request a cache write that is never read. Put such content in the messages, after the breakpoint.
     *
     * @param string $mode 'off', 'system' or 'auto' (anything else counts as 'off')
     * @param string $ttl '5m' or '1h' (anything else counts as '5m')
     * @api
     */
    public static function withPromptCache(array $payload, string $mode, string $ttl = '5m'): array
    {
        if (!in_array($mode, ['system', 'auto'], true)) {
            # 'off' (and an unknown mode): no marker anywhere, also none the caller put in
            unset($payload['cache_control']);
            return static::mapCacheMarkers($payload, null);
        }
        # The 5-minute TTL is the API's default: sent without a ttl key, as Anthropic's own examples do
        $marker = $ttl === '1h' ? ['type' => 'ephemeral', 'ttl' => '1h'] : ['type' => 'ephemeral'];
        $topLevel = $payload['cache_control'] ?? null;
        unset($payload['cache_control']);
        # Caller markers on blocks get the configured TTL (and are counted toward the limit)
        $count = 0;
        $payload = static::mapCacheMarkers($payload, $marker, $count);

        if ($mode === 'auto') {
            # The top-level marker takes one of the four slots; with all four taken by block markers the API refuses it
            if ($count < self::PROMPT_CACHE_MAX_BREAKPOINTS) {
                $payload['cache_control'] = $marker;
            }
            return $payload;
        }

        # 'system'. A caller's own top-level marker is kept (with the configured TTL) when there is room for it
        if ($topLevel !== null && $count < self::PROMPT_CACHE_MAX_BREAKPOINTS) {
            $payload['cache_control'] = $marker;
            $count++;
        }
        $system = $payload['system'] ?? null;
        if (is_string($system)) {
            if (trim($system) === '') {
                # Nothing to cache (and an empty text block is a 400)
                return $payload;
            }
            # One text block with the same text: the only change to what the model reads is the marker
            $system = [['type' => 'text', 'text' => $system]];
        }
        if (!is_array($system) || !$system) {
            # No system prompt: nothing static to cache, the request goes out as it came
            return $payload;
        }
        $system = array_values($system);
        $last = count($system) - 1;
        if (is_array($system[$last]) && !isset($system[$last]['cache_control']) && $count < self::PROMPT_CACHE_MAX_BREAKPOINTS) {
            $system[$last]['cache_control'] = $marker;
        }
        $payload['system'] = $system;
        return $payload;
    }

    /**
     * Every block-level cache_control in a payload (system, messages, tools and nested content) replaced by $marker,
     * or removed when $marker is null; $count is the number of markers found. The top-level key is not touched here.
     */
    protected static function mapCacheMarkers(array $payload, ?array $marker, int &$count = 0): array
    {
        foreach (['system', 'messages', 'tools'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                $payload[$key] = static::mapCacheMarkersIn($payload[$key], $marker, $count);
            }
        }
        return $payload;
    }

    /**
     * mapCacheMarkers() for one (nested) list of blocks.
     */
    private static function mapCacheMarkersIn(array $value, ?array $marker, int &$count): array
    {
        if (array_key_exists('cache_control', $value)) {
            $count++;
            if ($marker === null) {
                unset($value['cache_control']);
            } else {
                $value['cache_control'] = $marker;
            }
        }
        foreach ($value as $key => $item) {
            # A tool's JSON schema may name a property 'cache_control': that is data, not a marker
            if (is_array($item) && $key !== 'input_schema') {
                $value[$key] = static::mapCacheMarkersIn($item, $marker, $count);
            }
        }
        return $value;
    }

    /**
     * All text from an Anthropic messages response. Newer models may emit
     * NON-text blocks (e.g. thinking) before/between the text blocks, so
     * `content[0]['text']` is not guaranteed: concatenate every text block.
     *
     * @throws AIResponseException when the response carries no text at all
     * @api (AIResponse::text() is the same for code holding an AIResponse)
     */
    protected function extractAnthropicText(array $body): string
    {
        # One implementation for both ways in: the logic lives in AIResponse::text()
        return AIResponse::fromBody($body, self::PROVIDER_ANTHROPIC)->text();
    }

    /**
     * Call Anthropic Claude API
     *
     * @api (one user prompt, analyzer defaults; for anything else build the payload and use sendRequest())
     */
    protected function callAnthropic(string $prompt, array $options = []): string
    {
        # Built by promptPayload() since 2026-12-01, so a variant comparison (AIContentAnalyzer::compareVariants())
        # sends exactly what this call sends for the same settings
        $payload = $this->promptPayload(self::PROVIDER_ANTHROPIC, $prompt, $options);

        $body = $this->anthropicMessagesRequest($payload, [], $options['feature'] ?? null);

        # Every text block, not content[0]: a newer model may put a non-text block first (extractAnthropicText())
        return $this->extractAnthropicText($body);
    }

    /**
     * Call OpenAI API (the OpenAI request boundary: payload contract, cap and usage log as for Anthropic)
     *
     * @api (one user prompt, analyzer defaults; for anything else build the payload and use sendRequest())
     */
    protected function callOpenAI(string $prompt, array $options = []): string
    {
        # Built by promptPayload(), sent through openAIChatRequest() (the boundary: UTF-8 contract, cap, usage log)
        $payload = $this->promptPayload(self::PROVIDER_OPENAI, $prompt, $options);
        $body = $this->openAIChatRequest($payload, [], $options['feature'] ?? null);

        if (!isset($body['choices'][0]['message']['content'])) {
            throw new AIResponseException('Unexpected OpenAI API response format');
        }

        return $body['choices'][0]['message']['content'];
    }

    /**
     * The payload of a one-prompt call (callAnthropic(), callOpenAI(), AIContentAnalyzer::compareVariants()): one user
     * message, the class's model and max_tokens, and only the parameters that are set. Moved here from the two call
     * methods on 2026-12-01 (unchanged for the options they took), so a comparison measures what production sends.
     *
     * @param array $options 'model', 'max_tokens', 'temperature' (as callProvider()); since 2026-12-01 also 'effort'
     *                       (Anthropic output_config.effort, OpenAI reasoning_effort) and 'thinking' (Anthropic only: a
     *                       type string such as 'adaptive' or 'disabled', or the whole thinking object), both not sent
     *                       when unset (the model's own default)
     */
    protected function promptPayload(string $provider, string $prompt, array $options = []): array
    {
        $maxTokens = (int) ($options['max_tokens'] ?? static::config()->get('max_tokens') ?? 4096);
        $messages = [['role' => 'user', 'content' => $prompt]];

        if ($provider === self::PROVIDER_OPENAI) {
            # The small current OpenAI model, the default a consumer such as a site assistant uses for its OpenAI calls
            # too.
            # max_completion_tokens, not max_tokens: current OpenAI models are reasoning models, which refuse max_tokens
            # (deprecated); older chat models accept max_completion_tokens too. On a reasoning model the budget covers
            # its reasoning as well as the visible text.
            $payload = [
                'model' => $options['model'] ?? static::config()->get('openai_model') ?? 'gpt-6-luna',
                'max_completion_tokens' => $maxTokens,
                'messages' => $messages,
            ];
            if (!empty($options['effort'])) {
                # reasoning_effort: how a consumer that builds its own OpenAI payload (e.g. a site assistant) sends
                # effort too
                $payload['reasoning_effort'] = (string) $options['effort'];
            }
        } else {
            # 'auto' resolves to the newest Sonnet via /v1/models (see resolveAnthropicModel)
            $payload = [
                'model' => $this->resolveAnthropicModel($options['model'] ?? static::config()->get('anthropic_model') ?? 'auto'),
                'max_tokens' => $maxTokens,
                'messages' => $messages,
            ];
            if (!empty($options['effort'])) {
                # output_config.effort, as a consumer that builds its own Anthropic payload (e.g. a site assistant)
                # sends it
                $payload['output_config'] = ['effort' => (string) $options['effort']];
            }
            if (!empty($options['thinking'])) {
                # A bare type ('adaptive', 'disabled') is the common case; an array passes e.g. a budget as is
                $payload['thinking'] = is_array($options['thinking']) ? $options['thinking'] : ['type' => (string) $options['thinking']];
            }
        }
        # Sent only when set (option or config): current Anthropic models (Sonnet 5.5, Haiku 5.5, Opus 5.5) and OpenAI
        # reasoning models reject a non-default temperature with a 400, so the default is null = not sent (issue #5)
        $temperature = $this->configuredTemperature($options);
        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }
        return $payload;
    }

    /**
     * The temperature of a callAnthropic()/callOpenAI() call: the 'temperature' option, else the class's config, else
     * null (not sent: the model's own default).
     */
    protected function configuredTemperature(array $options): ?float
    {
        $temperature = $options['temperature'] ?? static::config()->get('temperature');
        return is_numeric($temperature) ? (float) $temperature : null;
    }

    /**
     * POST to the OpenAI chat completions endpoint: the OpenAI request boundary, as anthropicMessagesRequest() is for
     * Anthropic. Payload contract (sanitizeUtf8Recursive), the monthly cap before sending, the usage log after.
     *
     * Raw seam for caller-built payloads (e.g. structured output via response_format, reasoning_effort, a developer
     * message): this method adds nothing to the payload, so the caller picks the parameters its model supports.
     * Newer OpenAI models are reasoning models: they take max_completion_tokens (max_tokens is deprecated) and
     * reasoning_effort (OpenAI API reference, chat completions, read 2026-11-25).
     *
     * @param array $json The chat-completions payload (model/messages/...)
     * @param array $requestOptions Extra Guzzle options (e.g. a longer timeout)
     * @param string|null $feature Usage/cap key; null = this class's getAIFeature()
     * @param bool $retry this request is a second attempt of a call (logged as AIUsageLog.Retry; capped as any call)
     * @return array Decoded response body
     * @throws \Restruct\AI\Exception\AIException|\InvalidArgumentException
     * @api for a class using this trait (signature-stable); from outside, sendRequest()
     */
    protected function openAIChatRequest(array $json, array $requestOptions = [], ?string $feature = null, bool $retry = false): array
    {
        # Same UTF-8 neutralising as anthropicMessagesRequest(), before the cap check so a bad payload
        # fails as the programming error it is without logging a call
        $json = $this->sanitizeUtf8Recursive($json);
        $model = (string) ($json['model'] ?? '');

        $feature = $feature ?? $this->getAIFeature();
        $guard = AIUsageGuard::singleton();
        $guard->assertWithinBudget($feature, self::PROVIDER_OPENAI, $model);
        $startedAt = microtime(true);

        try {
            $response = $this->getHttpClient()->post('https://api.openai.com/v1/chat/completions', $requestOptions + [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $this->getApiKey(self::PROVIDER_OPENAI),
                ],
                'json' => $json,
            ]);
        } catch (GuzzleException $e) {
            $error = AIProviderException::fromGuzzle(self::PROVIDER_OPENAI, $e);
            $guard->record($feature, self::PROVIDER_OPENAI, $model, [], $startedAt, $error, null, $retry);
            throw $error;
        }

        $body = json_decode($response->getBody()->getContents(), true) ?: [];
        $finishReason = $body['choices'][0]['finish_reason'] ?? null;
        $guard->record(
            $feature,
            self::PROVIDER_OPENAI,
            (string) ($body['model'] ?? $model),
            (array) ($body['usage'] ?? []),
            $startedAt,
            null,
            # finish_reason length = cut off at max_completion_tokens (reasoning included): logged as truncated
            is_string($finishReason) ? $finishReason : null,
            $retry
        );
        return $body;
    }

    /**
     * The text of an OpenAI chat-completions response (first choice).
     *
     * @throws AIResponseException when there is no text: a refusal (message.refusal), or a reply cut off before any
     *                             visible output (a reasoning model can spend max_completion_tokens on reasoning)
     * @api (AIResponse::text() is the same for code holding an AIResponse)
     */
    protected function extractOpenAIText(array $body): string
    {
        # One implementation for both ways in: the logic lives in AIResponse::text()
        return AIResponse::fromBody($body, self::PROVIDER_OPENAI)->text();
    }

    /**
     * Send a caller-built payload to a provider and get the reply as an AIResponse: the public way in for code that
     * builds its own request (system prompt, content blocks, structured output, reasoning settings).
     *
     * Goes through the same boundary as every other call (anthropicMessagesRequest() / openAIChatRequest()), so the
     * UTF-8 payload contract, an 'auto' model resolution (Anthropic), the monthly cap before sending and the usage log
     * after all apply. The payload is sent as given: nothing is added (since 1.1.0 except the Anthropic prompt-cache markers,
     * AISettings.prompt_cache, see withPromptCache()), so the caller picks the parameters its model
     * supports (see the two boundaries for the provider specifics). Whether the provider is enabled is NOT checked
     * here, as the boundaries never did: check isProviderEnabled() first, or expect the provider's 401 as an
     * AIProviderException (logged as an error row).
     *
     * @param string $provider PROVIDER_ANTHROPIC or PROVIDER_OPENAI
     * @param array $payload messages-API payload (Anthropic) or chat-completions payload (OpenAI)
     * @param array $options 'feature' (usage/cap key; default this class's getAIFeature()), 'retry' (bool: this request
     *                       is a second attempt of a call, logged as AIUsageLog.Retry), 'request_options' (extra Guzzle
     *                       options, e.g. a shorter timeout), 'request_key' (string stored on the usage row(s) as
     *                       AIUsageLog.RequestKey, so a caller can link its own record to the calls it made)
     * @throws \Restruct\AI\Exception\AIException|\InvalidArgumentException
     * @api
     */
    public function sendRequest(string $provider, array $payload, array $options = []): AIResponse
    {
        if (!in_array($provider, [self::PROVIDER_ANTHROPIC, self::PROVIDER_OPENAI], true)) {
            throw new AIConfigurationException("Unknown AI provider '$provider'");
        }
        $requestOptions = (array) ($options['request_options'] ?? []);
        $feature = isset($options['feature']) ? (string) $options['feature'] : null;
        $retry = (bool) ($options['retry'] ?? false);

        # Dispatched through $this, so a subclass that overrides a boundary (tests, a custom transport) still applies
        $send = fn() => $provider === self::PROVIDER_OPENAI
            ? $this->openAIChatRequest($payload, $requestOptions, $feature, $retry)
            : $this->anthropicMessagesRequest($payload, $requestOptions, $feature, $retry);

        $startedAt = microtime(true);
        $requestKey = (string) ($options['request_key'] ?? '');
        # The key is held by the guard for the duration of the call only, so the boundaries' signatures stay as they are
        $body = $requestKey !== '' ? AIUsageGuard::singleton()->withRequestKey($requestKey, $send) : $send();
        return AIResponse::fromBody($body, $provider, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * The payload fragment that asks a provider for structured output matching a JSON schema, to merge into a
     * caller-built payload ($payload + jsonSchemaPayload(...), or array_replace_recursive() when the payload already
     * has an output_config, e.g. an effort). Read the reply with AIResponse::json().
     *
     * Anthropic: output_config.format {type: json_schema, schema}; OpenAI: response_format {type: json_schema,
     * json_schema: {name, strict, schema}}. Both reject schemas outside their supported subset (e.g. OpenAI strict mode
     * needs additionalProperties false and every property required), so keep the schema to that subset.
     *
     * @param string $provider PROVIDER_ANTHROPIC or PROVIDER_OPENAI
     * @param array $schema a JSON schema (type object)
     * @param string $name schema name, OpenAI only (letters, digits, _ and -)
     * @param bool $strict OpenAI strict mode (Anthropic's structured output is always constrained)
     * @throws AIConfigurationException on an unknown provider
     * @api
     */
    public static function jsonSchemaPayload(string $provider, array $schema, string $name = 'response', bool $strict = true): array
    {
        return match ($provider) {
            self::PROVIDER_ANTHROPIC => ['output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]],
            self::PROVIDER_OPENAI => ['response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => $name, 'strict' => $strict, 'schema' => $schema],
            ]],
            default => throw new AIConfigurationException("Unknown AI provider '$provider'"),
        };
    }
}
