<?php

namespace Restruct\AI\Tests\Provider;

use Psr\SimpleCache\CacheInterface;
use Restruct\AI\AISettings;
use Restruct\AI\Provider\AIContentAnalyzer;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * The 'auto' Anthropic-model resolution - the guard against retired snapshot ids
 * (claude-sonnet-4-20250514 404'ing broke every feature on it in jun 2026).
 */
class AIModelResolutionTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const MODELS = [
        ['id' => 'claude-fable-5', 'created_at' => '2026-06-07T00:00:00Z'],
        # Deliberately out of order - the picker must sort by created_at itself.
        ['id' => 'claude-sonnet-4-6', 'created_at' => '2026-02-17T00:00:00Z'],
        ['id' => 'claude-sonnet-5', 'created_at' => '2026-06-29T00:00:00Z'],
        ['id' => 'claude-opus-4-8', 'created_at' => '2026-05-28T00:00:00Z'],
        ['id' => 'claude-haiku-4-5-20251001', 'created_at' => '2025-10-15T00:00:00Z'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        # Resolutions are cached in a filesystem cache that outlives the test - clear so stub
        # fixtures cannot leak into (or from) other runs.
        $this->resolutionCache()->clear();
    }

    protected function tearDown(): void
    {
        $this->resolutionCache()->clear();
        parent::tearDown();
    }

    private function resolutionCache(): CacheInterface
    {
        return Injector::inst()->get(CacheInterface::class . '.aiModelResolution');
    }

    private function makeStub(): TestAnalyzer
    {
        $stub = new TestAnalyzer();
        $stub->stubModels = self::MODELS;
        return $stub;
    }

    public function testPickerReturnsNewestOfFamilyRegardlessOfInputOrder(): void
    {
        $this->assertSame('claude-sonnet-5', AIContentAnalyzer::pickNewestModelId(self::MODELS, 'sonnet'));
        $this->assertSame('claude-opus-4-8', AIContentAnalyzer::pickNewestModelId(self::MODELS, 'opus'));
        $this->assertSame('claude-haiku-4-5-20251001', AIContentAnalyzer::pickNewestModelId(self::MODELS, 'haiku'));
        $this->assertNull(AIContentAnalyzer::pickNewestModelId(self::MODELS, 'nonexistent'));
        $this->assertNull(AIContentAnalyzer::pickNewestModelId([], 'sonnet'));
    }

    public function testExplicitModelIdPassesThroughWithoutLookup(): void
    {
        $stub = $this->makeStub();
        $this->assertSame('claude-sonnet-4-6', $stub->resolveAnthropicModel('claude-sonnet-4-6'));
        $this->assertSame(0, $stub->fetchCalls, 'no models-endpoint lookup for explicit ids');
    }

    public function testAutoResolvesToNewestSonnetAndCaches(): void
    {
        $stub = $this->makeStub();
        $this->assertSame('claude-sonnet-5', $stub->resolveAnthropicModel('auto'));
        # Second resolve is served from cache - no second fetch.
        $this->assertSame('claude-sonnet-5', $stub->resolveAnthropicModel('auto'));
        $this->assertSame(1, $stub->fetchCalls);
    }

    public function testAutoFamilyVariant(): void
    {
        $this->assertSame('claude-haiku-4-5-20251001', $this->makeStub()->resolveAnthropicModel('auto:haiku'));
    }

    public function testLookupFailureFallsBackAndIsNotCached(): void
    {
        $stub = $this->makeStub();
        $stub->throwOnFetch = true;

        $this->assertSame(AISettings::config()->get('anthropic_fallback_model'), $stub->resolveAnthropicModel('auto'));
        # Failures must NOT be cached: the next call retries the endpoint.
        $stub->throwOnFetch = false;
        $this->assertSame('claude-sonnet-5', $stub->resolveAnthropicModel('auto'));
        $this->assertSame(2, $stub->fetchCalls);
    }

    public function testUnknownFamilyFallsBack(): void
    {
        $this->assertSame(AISettings::config()->get('anthropic_fallback_model'), $this->makeStub()->resolveAnthropicModel('auto:nonexistent'));
    }

    public function testFallbackModelIsConfigurable(): void
    {
        AISettings::config()->set('anthropic_fallback_model', 'claude-test-fallback');
        $stub = $this->makeStub();
        $stub->throwOnFetch = true;
        $this->assertSame('claude-test-fallback', $stub->resolveAnthropicModel('auto'));
    }
}
