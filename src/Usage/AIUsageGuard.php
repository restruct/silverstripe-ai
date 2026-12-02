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
 * @api assertWithinBudget(), record(), estimate(), estimateUsage(), withRequestKey(), capFor(), spentThisMonth(),
 *      and the features / cap_groups / rate config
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
        $this->write($this->capFor($feature) !== null, [
            'Feature' => $feature,
            'Provider' => $provider,
            'Model' => $model,
            # Anthropic: input_tokens excludes cached input; OpenAI: prompt_tokens includes it (no split logged)
            # (since 2026-11-25 the OpenAI split IS logged: uncached part here, cached part as CacheReadTokens)
            'InputTokens' => $normalised['input_tokens'],
            'OutputTokens' => $normalised['output_tokens'],
            'CacheReadTokens' => $normalised['cache_read_input_tokens'],
            'CacheWriteTokens' => $normalised['cache_creation_input_tokens'],
            'Status' => $status,
            'ErrorClass' => $error ? get_class($error) : '',
            'DurationMs' => (int) round((microtime(true) - $startedAt) * 1000),
            # Cut to the column; '' = NULL, as ErrorClass
            'StopReason' => mb_substr((string) $stopReason, 0, 40),
            'Retry' => $retry,
            # Set only inside withRequestKey() (sendRequest()'s request_key); NULL otherwise, as on rows before 2026-12-01
            'RequestKey' => $this->requestKey,
        ]);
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

    public function labelFor(string $feature): string
    {
        return (string) (((array) static::config()->get('features'))[$feature]['label'] ?? $feature);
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
     * Estimated cost in euros for token counts. Cache reads at 0.1x and cache writes at 1.25x the input rate (the
     * 5-minute cache; some newer models read cheaper still).
     */
    public function estimate(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, bool $long = false): float
    {
        [$in, $out] = $this->rateFor($model, $long);
        return (($input + 0.1 * $cacheRead + 1.25 * $cacheWrite) * $in + $output * $out) / 1_000_000;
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
            $threshold > 0 && $prompt > $threshold
        );
    }

    /**
     * Estimated spend in euros on a feature since the start of the current calendar month (site time), including
     * the other members of its cap group. Concurrent in-flight calls are not counted yet, so a cap can be
     * overshot by their cost.
     */
    public function spentThisMonth(string $feature): float
    {
        $monthStart = date('Y-m-01 00:00:00', DBDatetime::now()->getTimestamp());
        $features = $this->featuresSharingCap($feature);
        try {
            # Summed per model and prompt-size tier, priced in PHP: the rate depends on both
            $rows = SQLSelect::create([
                'Model' => '"Model"',
                'Input' => 'SUM("InputTokens")',
                'Output' => 'SUM("OutputTokens")',
                'CacheRead' => 'SUM("CacheReadTokens")',
                'CacheWrite' => 'SUM("CacheWriteTokens")',
                'LongPrompt' => $this->longPromptSql(),
            ], '"AIUsageLog"')
                ->addWhere(['"Feature" IN (' . DB::placeholders($features) . ')' => $features])
                ->addWhere(['"Created" >= ?' => $monthStart])
                ->setGroupBy(['"Model"', $this->longPromptSql()])
                ->execute();
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += $this->estimate((string) $row['Model'], (int) $row['Input'], (int) $row['Output'], (int) $row['CacheRead'], (int) $row['CacheWrite'], (bool) $row['LongPrompt']);
            }
        } catch (\Throwable $e) {
            # e.g. no AIUsageLog table before dev/build: a capped feature cannot be counted, so it refuses -
            # as an AIException, so consumers catching only those still see it
            throw new AIConfigurationException('AI usage log not readable (run dev/build?): ' . get_class($e), 0);
        }
        return $sum;
    }

    /**
     * Log the refusal at error level (otherwise a consumer's quiet fallback hides it), record it, throw it.
     */
    private function refuse(string $feature, string $provider, string $model, \Throwable $e): never
    {
        $this->logger()->error('[AI] ' . $e->getMessage());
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
     * @param bool $counts the row counts toward a cap: a lost row means spend the cap never sees, so that is an
     *                     ERROR, not a warning (the answer itself is still returned)
     */
    private function write(bool $counts, array $fields): void
    {
        try {
            AIUsageLog::create($fields)->write();
        } catch (\Throwable $e) {
            $message = '[AI] usage log write failed (' . get_class($e) . '): ' . $e->getMessage();
            $counts
                ? $this->logger()->error($message . ' - this call is NOT counted toward the cap of ' . $fields['Feature'])
                : $this->logger()->warning($message);
        }
    }

    private function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }
}
