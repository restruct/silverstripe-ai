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
     * Generic key env vars, used for a provider that has no provider-specific key set, but only for the provider the
     * key belongs to (generic_key_provider, else told from the key's own prefix): see apiKey().
     */
    private static array $env_generic_key = ['AI_INTEGRATION_API_KEY'];

    /**
     * The provider the generic key is for ('anthropic' or 'openai'); null = told from the key itself: 'sk-ant-'
     * is Anthropic's prefix, any other 'sk-' key is OpenAI's. A generic key whose provider is neither set nor
     * recognisable is used for any provider, as in 1.0.0 (a test value, a proxy's key). Since 1.0.1 (security
     * review 2026-12-02, L5: with both providers in use and only the generic key set, one vendor's key was sent
     * as a bearer token to the other vendor on every call).
     */
    private static ?string $generic_key_provider = null;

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
        # A provider-specific key always wins; the generic one only for the provider it belongs to (1.0.1, L5)
        $key = self::firstEnv($specific);
        if ($key === null) {
            $generic = self::firstEnv((array) static::config()->get('env_generic_key'));
            if ($generic !== null) {
                $owner = self::genericKeyProvider($generic);
                $key = $owner === null || $owner === $provider ? $generic : null;
            }
        }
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
     * The provider a generic key belongs to: generic_key_provider when set, else its prefix ('sk-ant-' =
     * anthropic, other 'sk-' = openai), else null (unknown: usable for any provider).
     */
    public static function genericKeyProvider(string $key): ?string
    {
        $configured = strtolower(trim((string) static::config()->get('generic_key_provider')));
        if ($configured !== '') {
            return $configured;
        }
        $key = trim($key);
        if (str_starts_with($key, 'sk-ant-')) {
            return 'anthropic';
        }
        if (str_starts_with($key, 'sk-')) {
            return 'openai';
        }
        return null;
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
