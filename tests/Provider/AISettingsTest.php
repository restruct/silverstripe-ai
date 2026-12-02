<?php

namespace Restruct\AI\Tests\Provider;

use Restruct\AI\AISettings;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;

class AISettingsTest extends SapphireTest
{
    protected $usesDatabase = false;

    private array $envBackup = [];

    private const NAMES = [
        'AI_INTEGRATION_ENABLED', 'AI_INTEGRATION_ANTHROPIC_KEY', 'AI_INTEGRATION_OPENAI_KEY', 'AI_INTEGRATION_API_KEY',
        'LEGACY_ENABLED', 'LEGACY_ANTHROPIC_KEY', 'LEGACY_API_KEY',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = Environment::getVariables();
        foreach (self::NAMES as $name) {
            Environment::setEnv($name, '');
        }
        # The way a project adds older names: YAML lists append to the module defaults
        AISettings::config()->merge('env_enabled', ['LEGACY_ENABLED']);
        AISettings::config()->merge('env_keys', ['anthropic' => ['LEGACY_ANTHROPIC_KEY']]);
        AISettings::config()->merge('env_generic_key', ['LEGACY_API_KEY']);
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->envBackup);
        parent::tearDown();
    }

    public function testEnabledReadsAnyListedName(): void
    {
        $this->assertFalse(AISettings::isEnabled());
        Environment::setEnv('LEGACY_ENABLED', '1');
        $this->assertTrue(AISettings::isEnabled());
    }

    public function testKeyOrderIsSpecificBeforeGenericNewBeforeLegacy(): void
    {
        Environment::setEnv('LEGACY_API_KEY', 'legacy-generic');
        $this->assertSame('legacy-generic', AISettings::apiKey('anthropic'));
        Environment::setEnv('AI_INTEGRATION_API_KEY', 'new-generic');
        $this->assertSame('new-generic', AISettings::apiKey('anthropic'));
        Environment::setEnv('LEGACY_ANTHROPIC_KEY', 'legacy-specific');
        $this->assertSame('legacy-specific', AISettings::apiKey('anthropic'));
        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', 'new-specific');
        $this->assertSame('new-specific', AISettings::apiKey('anthropic'));
        # OpenAI has no specific key set: generic wins
        $this->assertSame('new-generic', AISettings::apiKey('openai'));
    }

    public function testKeyIsTrimmedAndControlCharactersMeanNoKey(): void
    {
        $logger = new \Restruct\AI\Tests\Stub\TestLogger();
        \SilverStripe\Core\Injector\Injector::inst()->registerService($logger, \Psr\Log\LoggerInterface::class);

        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', "  sk-ant-OK \n");
        $this->assertSame('sk-ant-OK', AISettings::apiKey('anthropic'));

        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', "sk-ant-SECRET\x07tail");
        $this->assertNull(AISettings::apiKey('anthropic'));
        $errors = $logger->messagesAt(\Psr\Log\LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringNotContainsString('SECRET', $errors[0], 'the key itself is never logged');
    }
}
