<?php

namespace Restruct\AI\Tests\Provider;

use GuzzleHttp\Psr7\Response;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Tests\Stub\TestAnalyzer;
use SilverStripe\Dev\SapphireTest;

/**
 * Invalid UTF-8 anywhere in the outgoing payload must be neutralised at the request boundary: Guzzle's 'json'
 * option json_encode()s the payload and throws "Malformed UTF-8 characters" on a single bad byte.
 *
 * Asserts "valid UTF-8, raw bad bytes gone, surrounding text kept" and NOT the replacement character: that comes
 * from mb_substitute_character(), a GLOBAL runtime setting.
 */
class AIPayloadSanitizeTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const ANTHROPIC_OK = '{"content":[{"type":"text","text":"[]"}]}';
    private const OPENAI_OK = '{"choices":[{"message":{"content":"[]"}}]}';

    # Latin-1 bytes and a lone 0xFF: never valid UTF-8
    private const BAD_PARTS = ['S1' => "Caf\xE9 hygi\xFFene", 'S2' => "Safety \xFE first"];

    private function makeStub(array $bodies): TestAnalyzer
    {
        return (new TestAnalyzer())->useMockResponses(array_map(fn($b) => new Response(200, [], $b), $bodies));
    }

    private function assertNeutralised(string $text): void
    {
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'), 'payload text must be valid UTF-8');
        foreach (["\xE9", "\xFF", "\xFE"] as $rawByte) {
            $this->assertStringNotContainsString($rawByte, $text, 'raw invalid byte must not survive');
        }
        # Surrounding text is kept, not truncated at the bad byte
        $this->assertStringContainsString('hygi', $text);
        $this->assertStringContainsString('first', $text);
    }

    public function testNestedContextIsNeutralisedOnTheAnalyzePath(): void
    {
        $stub = $this->makeStub([self::ANTHROPIC_OK]);
        $stub->analyze('Valid content', ['parts' => self::BAD_PARTS], 'anthropic');
        $this->assertNeutralised($stub->lastSentJson()['messages'][0]['content']);
    }

    public function testCallerBuiltDocumentPayloadIsNeutralised(): void
    {
        # The raw seam with a document block next to the prompt text, as a PDF-import feature builds it
        $stub = $this->makeStub([self::ANTHROPIC_OK]);
        $pdf = base64_encode('%PDF-1.4 stub');

        $stub->sendAnthropicPayload([
            'model' => 'claude-test-model',
            'max_tokens' => 10,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $pdf]],
                ['type' => 'text', 'text' => implode("\n", self::BAD_PARTS)],
            ]]],
        ], ['timeout' => 120]);

        $sent = $stub->lastSentJson();
        $this->assertNeutralised($sent['messages'][0]['content'][1]['text']);
        # The document itself (base64, pure ASCII) is passed through untouched
        $this->assertSame($pdf, $sent['messages'][0]['content'][0]['source']['data']);
    }

    public function testOpenAIPayloadIsNeutralised(): void
    {
        $stub = $this->makeStub([self::OPENAI_OK]);
        $stub->analyze('Valid content', ['parts' => self::BAD_PARTS], 'openai');
        $this->assertNeutralised($stub->lastSentJson()['messages'][0]['content']);
    }

    public function testNonScalarPayloadLeafIsRejectedBeforeTheNetwork(): void
    {
        # Contract: payload leaves are scalars or arrays. An object could smuggle unchecked text past the
        # sanitizer (a JsonSerializable emits its own bytes), so it must fail loudly, not pass silently.
        $stub = $this->makeStub([self::ANTHROPIC_OK]);

        try {
            $stub->sendAnthropicPayload([
                'model' => 'claude-test-model',
                'max_tokens' => 10,
                'messages' => [['role' => 'user', 'content' => new \ArrayObject(["Caf\xE9"])]],
            ]);
            $this->fail('a non-scalar payload leaf must be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ArrayObject', $e->getMessage());
            $this->assertCount(0, $stub->history, 'nothing may reach the network');
            $this->assertSame(0, AIUsageLog::get()->count(), 'a rejected payload is not a logged call');
        }
    }

    public function testValidUtf8IsSentUnchanged(): void
    {
        $stub = $this->makeStub([self::ANTHROPIC_OK]);
        $valid = "Café crème ✓ – €5, safety first";

        $stub->sendAnthropicPayload([
            'model' => 'claude-test-model',
            'max_tokens' => 10,
            'messages' => [['role' => 'user', 'content' => $valid]],
        ]);

        $this->assertSame($valid, $stub->lastSentJson()['messages'][0]['content']);
    }
}
