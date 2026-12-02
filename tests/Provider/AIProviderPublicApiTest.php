<?php

namespace Restruct\AI\Tests\Provider;

use GuzzleHttp\Client;
use Restruct\AI\Dev\MockAIClient;
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIConfigurationException;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Provider\AIResponse;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Dev\SapphireTest;

/**
 * The base's public request API (2026-12-01): sendRequest(), jsonSchemaPayload(), setHttpClient(), request keys on the
 * usage log, and the shared test mock.
 */
class AIProviderPublicApiTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const PAYLOAD = ['model' => 'claude-test-model', 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'hi']]];

    public function testSendRequestSendsThePayloadAsGivenAndLogsTheCall(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([
            MockAIClient::anthropicResponse([['type' => 'text', 'text' => 'ok']], ['input_tokens' => 7, 'output_tokens' => 3], 'claude-test-model', ['stop_reason' => 'end_turn']),
        ]);

        $response = $stub->sendRequest('anthropic', self::PAYLOAD, ['feature' => 'api_test', 'request_options' => ['timeout' => 3]]);

        $this->assertInstanceOf(AIResponse::class, $response);
        $this->assertSame('ok', $response->text());
        $this->assertSame('anthropic', $response->provider());
        $this->assertNotNull($response->durationMs());
        $this->assertSame(self::PAYLOAD, $stub->lastSentJson(), 'nothing added to the payload');
        $this->assertSame(['https://api.anthropic.com/v1/messages'], $stub->sentUrls());

        $row = AIUsageLog::get()->filter('Feature', 'api_test')->first();
        $this->assertNotNull($row);
        $this->assertSame(7, (int) $row->InputTokens);
        $this->assertSame('end_turn', $row->StopReason);
        $this->assertFalse((bool) $row->Retry);
        $this->assertNull($row->RequestKey, 'no key passed: NULL, as on rows from before the column');
    }

    public function testSendRequestOpenAIWithRetryAndRequestKey(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([MockAIClient::openAIResponse('{"x":true}')]);
        $payload = ['model' => 'gpt-test', 'messages' => [['role' => 'user', 'content' => 'hi']]]
            + TestAnalyzer::jsonSchemaPayload('openai', ['type' => 'object', 'properties' => ['x' => ['type' => 'boolean']], 'required' => ['x'], 'additionalProperties' => false], 'probe');

        $response = $stub->sendRequest('openai', $payload, ['feature' => 'api_test', 'retry' => true, 'request_key' => 'q-123']);

        $this->assertSame(['x' => true], $response->json());
        $this->assertSame(['https://api.openai.com/v1/chat/completions'], $stub->sentUrls());
        $this->assertSame('probe', $stub->lastSentJson()['response_format']['json_schema']['name']);
        $row = AIUsageLog::get()->filter('Feature', 'api_test')->first();
        $this->assertTrue((bool) $row->Retry);
        $this->assertSame('q-123', $row->RequestKey);
        $this->assertNull(AIUsageGuard::singleton()->currentRequestKey(), 'the key does not outlive the call');
    }

    public function testRequestKeyIsOnRefusedRowsAndRestoredAfterAThrow(): void
    {
        AIUsageGuard::config()->set('features', ['capped_api_test' => ['monthly_cap' => 0]]);
        $stub = (new TestAnalyzer())->useMockResponses([]);
        try {
            $stub->sendRequest('anthropic', self::PAYLOAD, ['feature' => 'capped_api_test', 'request_key' => 'q-refused']);
            $this->fail('no refusal');
        } catch (AIBudgetExceededException $e) {
        }
        $row = AIUsageLog::get()->filter('Feature', 'capped_api_test')->first();
        $this->assertSame(AIUsageLog::STATUS_REFUSED, $row->Status);
        $this->assertSame('q-refused', $row->RequestKey);
        $this->assertNull(AIUsageGuard::singleton()->currentRequestKey());
        $this->assertCount(0, $stub->history, 'never sent');
    }

    public function testUnknownProviderIsAConfigurationError(): void
    {
        $this->expectException(AIConfigurationException::class);
        (new TestAnalyzer())->sendRequest('other', self::PAYLOAD);
    }

    public function testJsonSchemaPayloadShapes(): void
    {
        $schema = ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
        $this->assertSame(
            ['output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]]],
            TestAnalyzer::jsonSchemaPayload('anthropic', $schema)
        );
        $this->assertSame(
            ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'thing', 'strict' => false, 'schema' => $schema]]],
            TestAnalyzer::jsonSchemaPayload('openai', $schema, 'thing', false)
        );
        $this->expectException(AIConfigurationException::class);
        TestAnalyzer::jsonSchemaPayload('other', $schema);
    }

    public function testSharedMockAnswersTheModelListOutsideQueueAndHistory(): void
    {
        $history = [];
        $client = MockAIClient::create([MockAIClient::anthropicText('done')], $history, [['id' => 'claude-haiku-9', 'created_at' => '2026-02-01T00:00:00Z']]);
        $this->assertInstanceOf(Client::class, $client);
        $models = json_decode((string) $client->get('https://api.anthropic.com/v1/models?limit=100')->getBody(), true);
        $this->assertSame('claude-haiku-9', $models['data'][0]['id']);
        $this->assertCount(0, $history);

        $client->post('https://api.anthropic.com/v1/messages', ['json' => ['a' => 1]]);
        $this->assertSame([['a' => 1]], MockAIClient::sentJson($history));
    }

    public function testSetHttpClientNullFallsBackToADefaultClient(): void
    {
        $stub = (new TestAnalyzer())->useMockResponses([]);
        $this->assertSame($stub, $stub->setHttpClient(null));
    }
}
