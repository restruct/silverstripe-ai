<?php

namespace Restruct\AI\Tests\Provider;

use Restruct\AI\AISettings;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;

/**
 * Security review 2026-12-02, L5: the generic key goes only to the provider it belongs to; a provider-specific key
 * always wins.
 */
class AISettingsGenericKeyTest extends SapphireTest
{
    protected $usesDatabase = false;

    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = Environment::getVariables();
        foreach (['AI_INTEGRATION_ANTHROPIC_KEY', 'AI_INTEGRATION_OPENAI_KEY', 'AI_INTEGRATION_API_KEY'] as $name) {
            Environment::setEnv($name, '');
        }
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->envBackup);
        parent::tearDown();
    }

    public function testL5AnthropicGenericKeyIsNeverSentToOpenAI(): void
    {
        Environment::setEnv('AI_INTEGRATION_API_KEY', 'sk-ant-api03-generic');
        $this->assertSame('sk-ant-api03-generic', AISettings::apiKey('anthropic'));
        $this->assertNull(AISettings::apiKey('openai'), 'an Anthropic key must not go to OpenAI');
    }

    public function testL5OpenAIGenericKeyIsNeverSentToAnthropic(): void
    {
        Environment::setEnv('AI_INTEGRATION_API_KEY', 'sk-proj-generic');
        $this->assertSame('sk-proj-generic', AISettings::apiKey('openai'));
        $this->assertNull(AISettings::apiKey('anthropic'));
    }

    public function testL5SpecificKeysWinOverTheGenericOne(): void
    {
        Environment::setEnv('AI_INTEGRATION_API_KEY', 'sk-ant-api03-generic');
        Environment::setEnv('AI_INTEGRATION_OPENAI_KEY', 'sk-proj-specific');
        $this->assertSame('sk-proj-specific', AISettings::apiKey('openai'));
        $this->assertSame('sk-ant-api03-generic', AISettings::apiKey('anthropic'));
        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', 'sk-ant-api03-specific');
        $this->assertSame('sk-ant-api03-specific', AISettings::apiKey('anthropic'));
    }

    public function testL5ConfiguredOwnerWinsAndAnUnrecognisedKeyStaysGeneric(): void
    {
        # A key without a known prefix (a proxy's key, a test value): usable for any provider, as in 1.0.0
        Environment::setEnv('AI_INTEGRATION_API_KEY', 'proxy-key');
        $this->assertSame('proxy-key', AISettings::apiKey('anthropic'));
        $this->assertSame('proxy-key', AISettings::apiKey('openai'));

        # Named in config: only that provider gets it
        AISettings::config()->set('generic_key_provider', 'anthropic');
        $this->assertSame('proxy-key', AISettings::apiKey('anthropic'));
        $this->assertNull(AISettings::apiKey('openai'));
    }
}
