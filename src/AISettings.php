<?php

namespace Restruct\AI;

use SilverStripe\Core\Config\Configurable;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;

/**
 * Site-wide AI settings: which env vars hold the switch and the keys, plus HTTP and fallback defaults.
 *
 * Env var NAMES are config (lists, first non-empty value wins), so a project that grew up with other names keeps
 * its .env as it is and only adds its names in YAML. Lists merge by appending, so project names are checked AFTER
 * the module defaults; the generic key list is checked after every provider-specific name.
 */
class AISettings
{
    use Configurable;

    /**
     * Env vars that switch AI on (truthy).
     */
    private static array $env_enabled = ['AI_INTEGRATION_ENABLED'];

    /**
     * Provider-specific key env vars, per provider.
     */
    private static array $env_keys = [
        'anthropic' => ['AI_INTEGRATION_ANTHROPIC_KEY'],
        'openai' => ['AI_INTEGRATION_OPENAI_KEY'],
    ];

    /**
     * Generic key env vars, used for any provider when no provider-specific key is set.
     */
    private static array $env_generic_key = ['AI_INTEGRATION_API_KEY'];

    /**
     * Known-good Anthropic model used when 'auto' resolution fails (models endpoint down / key issue): the current
     * Sonnet, the family plain 'auto' resolves to.
     */
    private static string $anthropic_fallback_model = 'claude-sonnet-5-5';

    private static int $http_timeout = 60;

    private static int $http_connect_timeout = 10;

    public static function isEnabled(): bool
    {
        return (bool) self::firstEnv((array) static::config()->get('env_enabled'));
    }

    public static function apiKey(string $provider): ?string
    {
        $specific = (array) (static::config()->get('env_keys')[$provider] ?? []);
        $key = self::firstEnv($specific) ?: self::firstEnv((array) static::config()->get('env_generic_key'));
        if ($key === null) {
            return null;
        }
        $key = trim($key);
        # A control character makes PSR-7 reject the header with an exception that QUOTES the value, i.e. the
        # key would end up in an editor-facing error. Treat it as no key, and say so without the value.
        if ($key === '' || preg_match('/[\x00-\x1F\x7F]/', $key)) {
            Injector::inst()->get(LoggerInterface::class)->error(sprintf(
                "[AI] the %s API key is empty or contains control characters; provider treated as not configured",
                $provider
            ));
            return null;
        }
        return $key;
    }

    /**
     * First non-empty value of the named env vars, or null.
     */
    private static function firstEnv(array $names): ?string
    {
        foreach ($names as $name) {
            $value = Environment::getEnv((string) $name);
            if ($value) {
                return (string) $value;
            }
        }
        return null;
    }
}
