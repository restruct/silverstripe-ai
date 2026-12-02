<?php

namespace Restruct\AI\Tests\Stub;

use Restruct\AI\Dev\MockAIProviderTrait;
use Restruct\AI\Provider\AIContentAnalyzer;
use SilverStripe\Dev\TestOnly;

/**
 * Analyzer with the network replaced by a Guzzle MockHandler that records every request, and a canned
 * /v1/models payload for the 'auto' resolution.
 * Since 2026-12-01 the mock is the base's shared one (MockAIProviderTrait, via setHttpClient()); the
 * fetchAnthropicModels() override stays, because AIModelResolutionTest counts and breaks that lookup.
 */
class TestAnalyzer extends AIContentAnalyzer implements TestOnly
{
    use MockAIProviderTrait;

    private static ?string $ai_feature = 'test_feature';

    public array $stubModels = [];

    public bool $throwOnFetch = false;

    public int $fetchCalls = 0;

    public bool $providerEnabled = true;

    public function isProviderEnabled(string $provider): bool
    {
        return $this->providerEnabled;
    }

    protected function fetchAnthropicModels(): array
    {
        $this->fetchCalls++;
        if ($this->throwOnFetch) {
            throw new \RuntimeException('models endpoint down');
        }
        return $this->stubModels;
    }

    /**
     * Expose the raw request boundary.
     */
    public function sendAnthropicPayload(array $json, array $requestOptions = [], ?string $feature = null): array
    {
        return $this->anthropicMessagesRequest($json, $requestOptions, $feature);
    }

    public function sendPrompt(string $prompt, string $provider = 'anthropic', array $options = []): string
    {
        return $this->callProvider($prompt, $provider, $options);
    }

    protected function buildPrompt(string $content, array $context): string
    {
        # Nested parts reach the prompt unsanitised by analyze() (it cleans top-level values only)
        return $content . "\n" . implode("\n", (array) ($context['parts'] ?? []));
    }

    protected function parseResponse(string $response): array
    {
        return $this->parseJsonResponse($response) ?? [];
    }

    protected function getTypeName(): string
    {
        return 'test';
    }
}
