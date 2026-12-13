<?php

namespace Restruct\AI\Usage;

use Psr\Log\LoggerInterface;
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIConfigurationException;
use Restruct\AI\Model\AIUsageLog;
use Restruct\AI\Provider\AIResponse;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLSelect;

/**
 * Monthly spend cap per feature (checked before a call) and the usage log (written after it).
 *
 * Called from the two request boundaries in AIProviderTrait, so every consumer is covered without opting in.
 *
 * The log holds TOKENS, not money: the invoice is priced from the provider's own usage report per API key. Money
 * appears only as an ESTIMATE in euros - the cost per feature per month shown in the CMS, and the unit of the cap.
 * One list rate per model family (USD list price read as EUR), so it is close to the invoice but not equal to it,
 * and needs no upkeep when a single model's price changes (2026-11-11/12).
 *
 * Since 1.0.1 (security review 2026-12-02, M1) also a DAILY cap under each monthly one, so one scripted client can
 * cost at most a day's share and switch a feature off until tomorrow instead of until next month; and a log line
 * when spend crosses alert_thresholds of a cap, so the first warning comes long before the refusal.
 *
 * @api assertWithinBudget(), record(), estimate(), estimateUsage(), withRequestKey(), capFor(), dailyCapFor(),
 *      spentThisMonth(), spentToday(), and the features / cap_groups / rate / daily cap / alert config
 */
class AIUsageGuard
{
    use Injectable;
    use Configurable;

    # Length of AIUsageLog.Feature
    public const FEATURE_MAX_LENGTH = 100;

    # Length of AIUsageLog.RequestKey (a SHA-256 hex digest fits)
    public const REQUEST_KEY_MAX_LENGTH = 64;

    /**
     * The caller's key for the calls made inside withRequestKey(), written to AIUsageLog.RequestKey; null outside it.
     * Instance state on the singleton: one request is handled at a time per PHP process.
     */
    private ?string $requestKey = null;

    /**
     * Cap for a feature that has no cap of its own, in estimated euros per calendar month; null = uncapped.
     */
    private static ?float $default_monthly_cap = null;

    /**
     * Known features: key => ['label' => ..., 'monthly_cap' => float|null, 'cap_group' => string]. A feature that
     * is not listed still works and is logged; it falls under default_monthly_cap. A feature with a cap_group that
     * is defined in cap_groups shares that group's cap (its own monthly_cap is then ignored).
     */
    private static array $features = [];

    /**
     * Shared caps: group => ['label' => ..., 'monthly_cap' => float|null]. Every feature naming the group in its
     * cap_group counts toward one budget - for features that make up one user-facing function together (e.g. the
     * two calls behind one assistant answer), so a project sets one number instead of guessing a split
     * (2026-11-24).
     */
    private static array $cap_groups = [];

    /**
     * Daily cap of a feature or cap group that sets no daily_cap of its own: this fraction of its monthly cap
     * (0.1 = a tenth, so a cap cannot be emptied in less than ten days). null or 0 = no daily cap unless one is set.
     * A daily_cap key on the feature or group always wins; daily_cap: null there switches it off for that one.
     * Since 1.0.1 (security review 2026-12-02, M1: the monthly cap was the only brake, and one client could empty it
     * in two days and so switch the feature off for everyone for the rest of the month).
     */
    private static ?float $default_daily_cap_fraction = 0.1;

    /**
     * Fractions of a cap (monthly and daily) at which one log line is written when spend crosses them: the call
     * whose own cost carries the spend over the line logs it, so it is written once per period, not per request.
     * Below the last threshold at warning level, the last one at error level (that is the one an error tracker or
     * mail handler picks up). Empty = no alerts. Since 1.0.1 (M1: before, the first log line was the refusal).
     *
     * @var float[]
     */
    private static array $alert_thresholds = [0.5, 0.8];

    /**
     * A cap refusal is logged at error level at most once per this many seconds per feature (the first refusal);
     * the ones after it at info level. Every refusal still writes its usage row (the evidence). Since 1.0.1
     * (security review 2026-12-02, L2: over the cap, every further request wrote an error, which floods an error
     * tracker exactly when the first alert matters). 0 = every refusal at error level, as in 1.0.0.
     */
    private static int $refusal_error_interval = 3600;

    /**
     * [input, output] list rate per MILLION tokens, keyed by model id prefix (longest match wins): one row per
     * family at the price of its current models ('auto' resolves to those), plus a row for the dearer 4.x
     * generation where it is still served (Anthropic list prices, 2026-11). A row may carry a second pair,
     * [input, output, inputLong, outputLong], for a model priced higher once a prompt exceeds long_prompt_tokens
     * (Haiku 5.5: 0.10/0.50 up to 100K prompt tokens, 0.50/2.50 above). Unknown models (incl. OpenAI unless a
     * project adds a row) use default_rate_per_mtok. OpenAI rows: per model, only for the models the module's own
     * features default to (OpenAI list prices, standard tier, developers.openai.com/api/docs/pricing read
     * 2026-11-25); OpenAI bills cached input at 0.1x for these, which estimate()'s cache-read factor matches.
     *
     * Upkeep: there is no price feed; these are list prices copied by hand. When a provider changes prices, update
     * this table (or override it in project config) - the quarterly invoice per API key is the check that the
     * estimate still tracks reality.
     */
    private static array $family_rates_per_mtok = [
        # Was [0.5, 2.5] (the >100K tier for every call) until 2026-11-24: estimated typical ~15K-token prompts 5x high
        'claude-haiku' => [0.1, 0.5, 0.5, 2.5],
        'claude-haiku-4' => [1, 5],
        'claude-sonnet' => [2, 10],
        'claude-sonnet-4' => [3, 15],
        'claude-opus' => [5, 25],
        'claude-fable' => [10, 50],
        'claude-mythos' => [10, 50],
        # The OpenAI default of AIContentAnalyzer.openai_model (and of a site assistant's OpenAI path), 2026-11-25;
        # Haiku 5.5's price class
        'gpt-6-luna' => [0.1, 0.5],
    ];

    /**
     * Rate for a model no prefix matches: the highest family rate, so an unknown model never under-counts.
     */
    private static array $default_rate_per_mtok = [10, 50];

    /**
     * Cache reads as a fraction of the input rate, for a model no cache_read_factors prefix matches: Anthropic's
     * standard 0.1x, which is also what OpenAI bills cached input at for the models in family_rates_per_mtok.
     */
    private static float $cache_read_factor = 0.1;

    /**
     * Cache-read factor per model id prefix (longest match wins), for the models Anthropic prices below 0.1x. Read
     * 2026-12-02: Claude Sonnet 5.5 and Opus 5.5 0.05x (prompt-caching docs, pricing footnote: $0.10 and $0.20 per
     * MTok), Claude Fable 5.1 / Mythos 5.1 0.025x ($0.25 per MTok; Claude API skill, models). Since 1.1.0; before,
     * every cache read was priced at 0.1x. Same upkeep as family_rates_per_mtok: copied by hand.
     */
    private static array $cache_read_factors = [
        'claude-sonnet-5-5' => 0.05,
        'claude-opus-5-5' => 0.05,
        'claude-fable-5-1' => 0.025,
        'claude-mythos-5-1' => 0.025,
    ];

    /**
     * Cache writes as a fraction of the input rate: 5-minute TTL and 1-hour TTL (Anthropic, every current model).
     */
    private static float $cache_write_factor = 1.25;

    private static float $cache_write_1h_factor = 2.0;

    /**
     * Prompt size (input + cache read + cache write tokens of ONE call) above which a row's long-prompt pair applies.
     */
    private static int $long_prompt_tokens = 100000;

    /**
     * Refuse the call (and log the refusal) when the feature is over its cap or cannot be counted.
     *
     * @throws AIBudgetExceededException|AIConfigurationException
     */
    public function assertWithinBudget(string $feature, string $provider, string $model): void
    {
        # Longer keys would be stored truncated in AIUsageLog.Feature and never match again: an uncountable cap
        if ($feature === '' || strlen($feature) > self::FEATURE_MAX_LENGTH) {
            $e = new AIConfigurationException(sprintf('AI feature key must be 1-%d characters, got %d', self::FEATURE_MAX_LENGTH, strlen($feature)));
            $this->logger()->error('[AI] ' . $e->getMessage());
            throw $e;
        }

        $cap = $this->capFor($feature);
        if ($cap === null) {
            return;
        }

        $spent = $this->spentThisMonth($feature);
        if ($spent >= $cap) {
            $e = new AIBudgetExceededException(sprintf(
                "AI feature '%s' reached its monthly cap (estimated EUR %.2f of %.2f)",
                $feature,
                $spent,
                $cap
            ));
            $this->refuse($feature, $provider, $model, $e);
        }

        # The daily cap (1.0.1, M1): checked after the monthly one, so a month that is used up still says so
        $daily = $this->dailyCapFor($feature);
        if ($daily !== null) {
            $today = $this->spentToday($feature);
            if ($today >= $daily) {
                $e = new AIBudgetExceededException(sprintf(
                    "AI feature '%s' reached its daily cap (estimated EUR %.2f of %.2f today)",
                    $feature,
                    $today,
                    $daily
                ));
                $this->refuse($feature, $provider, $model, $e);
            }
        }
    }

    /**
     * Stop reasons (Anthropic stop_reason, OpenAI finish_reason) that mean the reply was cut off before the model
     * finished: logged as status truncated, not ok.
     */
    private static array $truncated_stop_reasons = ['max_tokens', 'model_context_window_exceeded', 'length'];

    /**
     * Log one call that was sent. $usage is the provider's usage block (either provider's key names).
     * Never throws: a failing log write must not turn a good AI answer into an error.
     *
     * @param string|null $stopReason the provider's stop_reason / finish_reason (null: none, e.g. on an error)
     * @param bool $retry this call is a second attempt of the same request (see AIUsageLog.Retry)
     */
    public function record(
        string $feature,
        string $provider,
        string $model,
        array $usage,
        float $startedAt,
        ?\Throwable $error = null,
        ?string $stopReason = null,
        bool $retry = false
    ): void {
        $status = AIUsageLog::STATUS_OK;
        if ($error) {
            $status = AIUsageLog::STATUS_ERROR;
        } elseif ($stopReason !== null && in_array($stopReason, (array) static::config()->get('truncated_stop_reasons'), true)) {
            # Billed like any call, but not a finished reply: "ok" here hid the 2026-11-27 production incident
            $status = AIUsageLog::STATUS_TRUNCATED;
        }
        # OpenAI: prompt_tokens INCLUDES the cached part (prompt_tokens_details.cached_tokens); split it out so cached
        # input is priced as a cache read, as for Anthropic (whose input_tokens already excludes it)
        # That mapping lives in AIResponse::normaliseUsage(): one place for the log and for callers
        $normalised = AIResponse::normaliseUsage($usage);
        $capped = $this->capFor($feature) !== null || $this->dailyCapFor($feature) !== null;
        $written = $this->write($capped, [
            'Feature' => $feature,
            'Provider' => $provider,
            'Model' => $model,
            # Anthropic: input_tokens excludes cached input; OpenAI: prompt_tokens includes it (no split logged)
            # (since 2026-11-25 the OpenAI split IS logged: uncached part here, cached part as CacheReadTokens)
            'InputTokens' => $normalised['input_tokens'],
            'OutputTokens' => $normalised['output_tokens'],
            'CacheReadTokens' => $normalised['cache_read_input_tokens'],
            'CacheWriteTokens' => $normalised['cache_creation_input_tokens'],
            # Since 1.1.0: the 1h-TTL part of the write (priced at 2x instead of 1.25x)
            'CacheWrite1hTokens' => AIResponse::cacheWrite1hTokens($usage),
            'Status' => $status,
            'ErrorClass' => $error ? get_class($error) : '',
            'DurationMs' => (int) round((microtime(true) - $startedAt) * 1000),
            # Cut to the column; '' = NULL, as ErrorClass
            'StopReason' => mb_substr((string) $stopReason, 0, 40),
            'Retry' => $retry,
            # Set only inside withRequestKey() (sendRequest()'s request_key); NULL otherwise, as on rows before 2026-12-01
            'RequestKey' => $this->requestKey,
        ]);
        if ($written && $capped) {
            $this->alertOnThresholds($feature, $this->estimateUsage($usage, $model));
        }
    }

    /**
     * Run $fn with every usage row it causes (sent, failed or refused calls) carrying $key as AIUsageLog.RequestKey,
     * so the caller can link its own record (a question, a job, a page) to the calls behind it without this module
     * knowing that record. The previous key is restored afterwards, also when $fn throws, so nested use is safe.
     *
     * @api
     * @return mixed what $fn returns
     */
    public function withRequestKey(string $key, callable $fn): mixed
    {
        $previous = $this->requestKey;
        # Cut to the column, as Feature is checked; '' = no key (NULL)
        $key = mb_substr($key, 0, self::REQUEST_KEY_MAX_LENGTH);
        $this->requestKey = $key === '' ? null : $key;
        try {
            return $fn();
        } finally {
            $this->requestKey = $previous;
        }
    }

    /**
     * The key withRequestKey() is currently running under, or null.
     *
     * @api
     */
    public function currentRequestKey(): ?string
    {
        return $this->requestKey;
    }

    public function capFor(string $feature): ?float
    {
        $group = $this->capGroupFor($feature);
        if ($group !== null) {
            $cap = ((array) static::config()->get('cap_groups'))[$group]['monthly_cap'] ?? null;
            return $cap === null || $cap === '' ? null : (float) $cap;
        }
        $features = (array) static::config()->get('features');
        if (isset($features[$feature]) && array_key_exists('monthly_cap', (array) $features[$feature])) {
            $cap = $features[$feature]['monthly_cap'];
        } else {
            $cap = static::config()->get('default_monthly_cap');
        }
        return $cap === null || $cap === '' ? null : (float) $cap;
    }

    /**
     * The daily cap of a feature (its cap group's, when it has one), in estimated euros per calendar day; null =
     * none. An explicit daily_cap on the group or feature wins (null there = none); otherwise the monthly cap times
     * default_daily_cap_fraction. Since 1.0.1.
     *
     * @api
     */
    public function dailyCapFor(string $feature): ?float
    {
        $group = $this->capGroupFor($feature);
        $def = $group !== null
            ? (array) (((array) static::config()->get('cap_groups'))[$group] ?? [])
            : (array) (((array) static::config()->get('features'))[$feature] ?? []);
        if (array_key_exists('daily_cap', $def)) {
            $cap = $def['daily_cap'];
            return $cap === null || $cap === '' ? null : (float) $cap;
        }
        $monthly = $this->capFor($feature);
        $fraction = (float) (static::config()->get('default_daily_cap_fraction') ?? 0);
        if ($monthly === null || $fraction <= 0) {
            return null;
        }
        return $monthly * $fraction;
    }

    /**
     * The cap group a feature counts toward, or null when it has none or names a group that is not defined (then
     * its own cap applies, so a typo in cap_group never leaves a feature uncapped by accident).
     */
    public function capGroupFor(string $feature): ?string
    {
        $group = (string) (((array) static::config()->get('features'))[$feature]['cap_group'] ?? '');
        return $group !== '' && isset(((array) static::config()->get('cap_groups'))[$group]) ? $group : null;
    }

    /**
     * All features whose spend counts toward $feature's cap: the feature itself, plus its cap group's members.
     *
     * @return string[]
     */
    public function featuresSharingCap(string $feature): array
    {
        $group = $this->capGroupFor($feature);
        if ($group === null) {
            return [$feature];
        }
        $members = [$feature];
        foreach ((array) static::config()->get('features') as $key => $def) {
            if ((string) ($def['cap_group'] ?? '') === $group) {
                $members[] = (string) $key;
            }
        }
        # Sorted: the same set whichever member asks (stable SQL and tests)
        $members = array_values(array_unique($members));
        sort($members);
        return $members;
    }

    /**
     * The feature's CMS label: the translation under AIUsageGuard.Feature_<feature> when a lang file has one (#3:
     * a module that registers a feature ships its label there), else the config label, else the feature key.
     * Dots in the feature key become underscores, because _t() reads the dot as its class/entity separator.
     */
    public function labelFor(string $feature): string
    {
        $configLabel = (string) (((array) static::config()->get('features'))[$feature]['label'] ?? $feature);
        # Keyed on this class, not static::class, so a subclassed guard reads the same lang keys
        return _t(AIUsageGuard::class . '.Feature_' . str_replace('.', '_', $feature), $configLabel);
    }

    /**
     * [input, output] coarse rate per million tokens for a model id; $long = the call's prompt exceeded
     * long_prompt_tokens (only rows with a long-prompt pair differ).
     */
    public function rateFor(string $model, bool $long = false): array
    {
        $best = (array) static::config()->get('default_rate_per_mtok');
        $bestLength = -1;
        foreach ((array) static::config()->get('family_rates_per_mtok') as $prefix => $rate) {
            $prefix = (string) $prefix;
            if ($prefix !== '' && str_starts_with($model, $prefix) && strlen($prefix) > $bestLength && count((array) $rate) >= 2) {
                $best = array_values((array) $rate);
                $bestLength = strlen($prefix);
            }
        }
        if ($long && count($best) >= 4) {
            return [(float) $best[2], (float) $best[3]];
        }
        return [(float) ($best[0] ?? 0), (float) ($best[1] ?? 0)];
    }

    /**
     * SQL expression: 1 when a log row's prompt exceeded long_prompt_tokens, else 0. Aggregates group on it, since
     * the rate depends on each call's own prompt size, which a monthly sum would hide.
     */
    public function longPromptSql(): string
    {
        # An int from config, cast: safe to inline (SQLSelect cannot bind parameters inside the SELECT list)
        $threshold = (int) static::config()->get('long_prompt_tokens');
        return 'CASE WHEN ("InputTokens" + "CacheReadTokens" + "CacheWriteTokens") > ' . $threshold . ' THEN 1 ELSE 0 END';
    }

    /**
     * Estimated cost in euros for token counts. Cache reads at the model's cache-read factor (cacheReadFactorFor():
     * 0.1x, less on some newer models), cache writes at 1.25x the input rate, the 1h-TTL part of them
     * ($cacheWrite1h, included in $cacheWrite) at 2x. Until 1.1.0 every read was 0.1x and every write 1.25x.
     */
    public function estimate(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, bool $long = false, int $cacheWrite1h = 0): float
    {
        [$in, $out] = $this->rateFor($model, $long);
        # The 1h part can never exceed the whole write (a hand-built usage array could say otherwise)
        $cacheWrite1h = min(max(0, $cacheWrite1h), $cacheWrite);
        $inputEquivalent = $input
            + $this->cacheReadFactorFor($model) * $cacheRead
            + (float) static::config()->get('cache_write_factor') * ($cacheWrite - $cacheWrite1h)
            + (float) static::config()->get('cache_write_1h_factor') * $cacheWrite1h;
        return ($inputEquivalent * $in + $output * $out) / 1_000_000;
    }

    /**
     * The cache-read price of a model as a fraction of its input rate: the longest matching cache_read_factors
     * prefix, else cache_read_factor. Since 1.1.0.
     *
     * @api
     */
    public function cacheReadFactorFor(string $model): float
    {
        $factor = (float) static::config()->get('cache_read_factor');
        $bestLength = -1;
        foreach ((array) static::config()->get('cache_read_factors') as $prefix => $value) {
            $prefix = (string) $prefix;
            if ($prefix !== '' && is_numeric($value) && str_starts_with($model, $prefix) && strlen($prefix) > $bestLength) {
                $factor = (float) $value;
                $bestLength = strlen($prefix);
            }
        }
        return $factor;
    }

    /**
     * Estimated cost in euros of one call's usage: a usage block of either provider, raw or normalised
     * (AIResponse::normaliseUsage(), AIResponse::usage() / usageSummary()), priced with its own long-prompt test.
     *
     * $model defaults to the array's 'model' key (usageSummary() carries one). long_prompt_tokens 0 means no long-prompt
     * tier here; this is how a consumer's own log (a site assistant's question log) priced a call before this
     * method existed (2026-12-01), unlike longPromptSql(), which inlines the threshold as is.
     *
     * @api
     */
    public function estimateUsage(array $usage, ?string $model = null): float
    {
        $model ??= (string) ($usage['model'] ?? '');
        $n = AIResponse::normaliseUsage($usage);
        $threshold = (int) static::config()->get('long_prompt_tokens');
        $prompt = $n['input_tokens'] + $n['cache_read_input_tokens'] + $n['cache_creation_input_tokens'];
        return $this->estimate(
            $model,
            $n['input_tokens'],
            $n['output_tokens'],
            $n['cache_read_input_tokens'],
            $n['cache_creation_input_tokens'],
            $threshold > 0 && $prompt > $threshold,
            # The raw block's breakdown (a normalised array has none: priced as 5-minute writes)
            AIResponse::cacheWrite1hTokens($usage)
        );
    }

    /**
     * Estimated spend in euros on a feature since the start of the current calendar month (site time), including
     * the other members of its cap group. Concurrent in-flight calls are not counted yet, so a cap can be
     * overshot by their cost.
     */
    public function spentThisMonth(string $feature): float
    {
        return $this->spentSince($feature, date('Y-m-01 00:00:00', DBDatetime::now()->getTimestamp()));
    }

    /**
     * Estimated spend in euros on a feature (and its cap group) since midnight, site time. Since 1.0.1.
     *
     * @api
     */
    public function spentToday(string $feature): float
    {
        return $this->spentSince($feature, date('Y-m-d 00:00:00', DBDatetime::now()->getTimestamp()));
    }

    /**
     * Estimated spend in euros on a feature and its cap group since $start ('Y-m-d H:i:s', site time).
     */
    protected function spentSince(string $feature, string $start): float
    {
        $features = $this->featuresSharingCap($feature);
        try {
            # Summed per model and prompt-size tier, priced in PHP: the rate depends on both
            $rows = SQLSelect::create([
                'Model' => '"Model"',
                'Input' => 'SUM("InputTokens")',
                'Output' => 'SUM("OutputTokens")',
                'CacheRead' => 'SUM("CacheReadTokens")',
                'CacheWrite' => 'SUM("CacheWriteTokens")',
                'CacheWrite1h' => 'SUM("CacheWrite1hTokens")',
                'LongPrompt' => $this->longPromptSql(),
            ], '"AIUsageLog"')
                ->addWhere(['"Feature" IN (' . DB::placeholders($features) . ')' => $features])
                ->addWhere(['"Created" >= ?' => $start])
                ->setGroupBy(['"Model"', $this->longPromptSql()])
                ->execute();
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += $this->estimate((string) $row['Model'], (int) $row['Input'], (int) $row['Output'], (int) $row['CacheRead'], (int) $row['CacheWrite'], (bool) $row['LongPrompt'], (int) $row['CacheWrite1h']);
            }
        } catch (\Throwable $e) {
            # e.g. no AIUsageLog table before dev/build: a capped feature cannot be counted, so it refuses -
            # as an AIException, so consumers catching only those still see it
            throw new AIConfigurationException('AI usage log not readable (run dev/build?): ' . get_class($e), 0);
        }
        return $sum;
    }

    /**
     * One log line per threshold that this call's cost carried the spend over, per cap (monthly and daily): spend
     * after the call >= threshold x cap > spend before it. Never throws (called from record()).
     */
    protected function alertOnThresholds(string $feature, float $cost): void
    {
        $thresholds = array_values(array_filter(array_map('floatval', (array) static::config()->get('alert_thresholds')), fn($t) => $t > 0 && $t < 1));
        if (!$thresholds || $cost <= 0) {
            return;
        }
        sort($thresholds);
        $last = end($thresholds);
        $group = $this->capGroupFor($feature);
        $name = $group !== null ? "cap group '" . $group . "'" : "AI feature '" . $feature . "'";
        try {
            foreach (['monthly' => [$this->capFor($feature), fn() => $this->spentThisMonth($feature)], 'daily' => [$this->dailyCapFor($feature), fn() => $this->spentToday($feature)]] as $period => [$cap, $spentFn]) {
                if ($cap === null || $cap <= 0) {
                    continue;
                }
                $after = $spentFn();
                $before = $after - $cost;
                foreach ($thresholds as $threshold) {
                    $line = $threshold * $cap;
                    if ($before < $line && $after >= $line) {
                        $message = sprintf('[AI] %s passed %d%% of its %s cap (estimated EUR %.2f of %.2f)', $name, (int) round($threshold * 100), $period, $after, $cap);
                        $threshold === $last ? $this->logger()->error($message) : $this->logger()->warning($message);
                    }
                }
            }
        } catch (\Throwable $e) {
            # An unreadable log already fails the next budget check closed; an alert is not worth an exception here
            $this->logger()->warning('[AI] cap alert check failed: ' . get_class($e));
        }
    }

    /**
     * Log the refusal, record it, throw it. At error level (otherwise a consumer's quiet fallback hides it) for the
     * first refusal of a feature in refusal_error_interval, at info level after that (see that setting).
     */
    private function refuse(string $feature, string $provider, string $model, \Throwable $e): never
    {
        $this->isFirstRefusalInInterval($feature)
            ? $this->logger()->error('[AI] ' . $e->getMessage())
            : $this->logger()->info('[AI] ' . $e->getMessage() . ' (repeat refusal, logged at error level once per ' . (int) static::config()->get('refusal_error_interval') . ' s)');
        $this->write(false, [
            'Feature' => $feature,
            'Provider' => $provider,
            'Model' => $model,
            'Status' => AIUsageLog::STATUS_REFUSED,
            'ErrorClass' => get_class($e),
            'RequestKey' => $this->requestKey,
        ]);
        throw $e;
    }

    /**
     * Whether no refused row of $feature was logged within refusal_error_interval seconds (the usage log is the
     * memory: durable, per site, and needs no cache). Called before this refusal's own row is written.
     */
    protected function isFirstRefusalInInterval(string $feature): bool
    {
        $interval = (int) (static::config()->get('refusal_error_interval') ?? 3600);
        if ($interval <= 0) {
            return true;
        }
        try {
            $since = date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $interval);
            return !AIUsageLog::get()->filter([
                'Feature' => $feature,
                'Status' => AIUsageLog::STATUS_REFUSED,
                'Created:GreaterThanOrEqual' => $since,
            ])->exists();
        } catch (\Throwable $e) {
            # Unreadable log: say it loudly
            return true;
        }
    }

    /**
     * @param bool $counts the row counts toward a cap: a lost row means spend the cap never sees, so that is an
     *                     ERROR, not a warning (the answer itself is still returned)
     * @return bool whether the row was written
     */
    private function write(bool $counts, array $fields): bool
    {
        try {
            AIUsageLog::create($fields)->write();
            return true;
        } catch (\Throwable $e) {
            $message = '[AI] usage log write failed (' . get_class($e) . '): ' . $e->getMessage();
            $counts
                ? $this->logger()->error($message . ' - this call is NOT counted toward the cap of ' . $fields['Feature'])
                : $this->logger()->warning($message);
            return false;
        }
    }

    private function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }
}
