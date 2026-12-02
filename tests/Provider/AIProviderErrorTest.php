<?php

namespace Restruct\AI\Tests\Provider;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\SimpleCache\CacheInterface;
use Restruct\AI\Exception\AIDisabledException;
use Restruct\AI\Exception\AIProviderException;
use Restruct\AI\Exception\AIResponseException;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * Failures surface as typed AIException subclasses whose message is safe to show an editor, and the
 * temperature self-heal still works at the raw seam.
 */
class AIProviderErrorTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const SECRET_KEY = 'sk-ant-test-SECRET-should-never-leak';

    private const PROMPT_MARKER = 'PROMPT-BODY-MARKER-personal-data';

    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = Environment::getVariables();
        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', self::SECRET_KEY);
        Injector::inst()->get(CacheInterface::class . '.aiModelResolution')->clear();
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->envBackup);
        Injector::inst()->get(CacheInterface::class . '.aiModelResolution')->clear();
        parent::tearDown();
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'model' => 'claude-test-model',
            'max_tokens' => 10,
            'messages' => [['role' => 'user', 'content' => self::PROMPT_MARKER]],
        ];
    }

    public function testHttpErrorIsWrappedWithProviderStatusAndProviderTextOnly(): void
    {
        $body = '{"type":"error","error":{"type":"invalid_request_error","message":"messages: too long"}}';
        $stub = (new TestAnalyzer())->useMockResponses([new Response(400, [], $body)]);

        try {
            $stub->sendAnthropicPayload($this->payload());
            $this->fail('expected AIProviderException');
        } catch (AIProviderException $e) {
            $this->assertSame('AI API call (anthropic) failed: HTTP 400: invalid_request_error: messages: too long', $e->getMessage());
            $this->assertSame(400, $e->getHttpStatus());
            $this->assertInstanceOf(\Exception::class, $e, 'existing catch (\Exception) blocks must still catch it');
            $this->assertStringNotContainsString(self::SECRET_KEY, $e->getMessage());
            $this->assertStringNotContainsString(self::PROMPT_MARKER, $e->getMessage());
            $this->assertStringNotContainsString('x-api-key', $e->getMessage());
            # Not chained: the Guzzle exception holds the request headers, i.e. the key
            $this->assertNull($e->getPrevious());
        }

        $log = AIUsageLog::get()->first();
        $this->assertSame(AIUsageLog::STATUS_ERROR, $log->Status);
        $this->assertSame(AIProviderException::class, $log->ErrorClass);
        $this->assertSame('test_feature', $log->Feature);
    }

    public function testConnectErrorIsWrapped(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            new ConnectException('cURL error 28: timed out', new Request('POST', 'https://api.anthropic.com/v1/messages')),
        ]);

        $this->expectException(AIProviderException::class);
        $this->expectExceptionMessage('AI API call (anthropic) failed: cURL error 28: timed out');
        $stub->sendAnthropicPayload($this->payload());
    }

    public function testCallProviderWrapsOpenAIErrors(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            new Response(429, [], '{"error":{"type":"rate_limit","message":"slow down"}}'),
        ]);

        $this->expectException(AIProviderException::class);
        $this->expectExceptionMessage('AI API call (openai) failed: HTTP 429: rate_limit: slow down');
        $stub->sendPrompt('hello', 'openai');
    }

    public function testNonJsonErrorBodyIsExcerpted(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([new Response(502, [], '<html><body>Bad gateway</body></html>')]);

        $this->expectExceptionMessage('AI API call (anthropic) failed: HTTP 502: Bad gateway');
        $stub->sendAnthropicPayload($this->payload());
    }

    public function testDisabledProviderThrowsTypedException(): void
    {
        $stub = new TestAnalyzer();
        $stub->providerEnabled = false;

        $this->expectException(AIDisabledException::class);
        $stub->sendPrompt('hello');
    }

    public function testResponseWithoutTextThrowsTypedException(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([new Response(200, [], '{"content":[{"type":"thinking","thinking":"..."}]}')]);

        $this->expectException(AIResponseException::class);
        $stub->sendPrompt('hello', 'anthropic', ['model' => 'claude-test-model']);
    }

    public function testTemperatureRejectionRetriesOnceWithoutItAndRemembers(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            new Response(400, [], '{"type":"error","error":{"type":"invalid_request_error","message":"`temperature` is deprecated for this model"}}'),
            new Response(200, [], '{"model":"claude-test-model","content":[{"type":"text","text":"ok"}],"usage":{"input_tokens":3,"output_tokens":1}}'),
            new Response(200, [], '{"content":[{"type":"text","text":"ok"}]}'),
        ]);

        $stub->sendAnthropicPayload($this->payload(['temperature' => 0.3]));
        $this->assertCount(2, $stub->history);
        $this->assertArrayNotHasKey('temperature', $stub->lastSentJson());

        # Remembered: the next call skips temperature up front, one request only
        $stub->sendAnthropicPayload($this->payload(['temperature' => 0.3]));
        $this->assertCount(3, $stub->history);
        $this->assertArrayNotHasKey('temperature', $stub->lastSentJson());

        $this->assertSame(2, AIUsageLog::get()->filter('Status', AIUsageLog::STATUS_OK)->count(), 'one row per call, not per HTTP attempt');
    }

    public function testAutoModelInRawPayloadIsResolved(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([new Response(200, [], '{"content":[{"type":"text","text":"ok"}]}')]);
        $stub->stubModels = [['id' => 'claude-sonnet-9', 'created_at' => '2026-10-01T00:00:00Z']];

        $stub->sendAnthropicPayload($this->payload(['model' => 'auto']));
        $this->assertSame('claude-sonnet-9', $stub->lastSentJson()['model']);
    }
}
