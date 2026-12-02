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

    /**
     * Anthropic prompt caching for every feature that sets none of its own (since 1.1.0):
     * - 'system': an explicit cache_control breakpoint on the last block of the system prompt (a string system prompt
     *   is sent as one text block for it); markers a caller already put on blocks are kept. Requests without a system
     *   prompt are sent unchanged.
     * - 'auto': Anthropic's automatic caching (a top-level cache_control; the API places the breakpoint on the last
     *   cacheable block). Only pays off when the request ENDS in content the next request repeats (a growing
     *   conversation); a request that ends in a one-off question pays the write premium for nothing.
     * - 'off': no cache_control anywhere in the request, also none a caller put there.
     * A cache write costs 1.25x the input price (2x with the 1h TTL), a cache read 0.1x or less, so 'system' pays off
     * from the second request with the same system prompt within the TTL. OpenAI caches by itself and is not affected.
     */
    private static string $prompt_cache = 'system';

    /**
     * Cache lifetime of every breakpoint in a request: '5m' (default; refreshed by every read) or '1h' (writes at 2x,
     * worth it only when requests sharing the prefix are 5-60 minutes apart).
     */
    private static string $prompt_cache_ttl = '5m';

    /**
     * Per-feature overrides, keyed by the usage/cap feature key: ['prompt_cache' => ..., 'prompt_cache_ttl' => ...];
     * a key that is left out falls back to the global setting above.
     */
    private static array $prompt_cache_features = [];

    /**
     * The prompt-cache settings of a feature: its own prompt_cache_features entry, else the global ones. An unknown
     * mode is logged and treated as 'off' (a typo must not silently pay cache writes); an unknown TTL as '5m'.
     *
     * @return array{mode: string, ttl: string}
     * @api
     */
    public static function promptCache(string $feature): array
    {
        $own = (array) (((array) static::config()->get('prompt_cache_features'))[$feature] ?? []);
        $mode = strtolower(trim((string) ($own['prompt_cache'] ?? static::config()->get('prompt_cache') ?? 'off')));
        # YAML 'off'/'false' arrive as false, i.e. ''
        if ($mode === '' || $mode === 'false' || $mode === '0') {
            $mode = 'off';
        }
        if (!in_array($mode, ['off', 'system', 'auto'], true)) {
            Injector::inst()->get(LoggerInterface::class)->warning(sprintf(
                "[AI] unknown prompt_cache mode '%s' for feature '%s'; caching off",
                mb_substr($mode, 0, 40),
                $feature
            ));
            $mode = 'off';
        }
        $ttl = strtolower(trim((string) ($own['prompt_cache_ttl'] ?? static::config()->get('prompt_cache_ttl') ?? '5m')));
        return ['mode' => $mode, 'ttl' => $ttl === '1h' ? '1h' : '5m'];
    }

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
