# Usage log and budgets

`Restruct\AI\Usage\AIUsageGuard` runs inside the [request boundary](provider-layer.md#every-call-passes-one-boundary),
so every consumer is covered without opting in: the cap is checked before each call, and each call is logged after
it.

## The usage log

Every call writes one `AIUsageLog` row:

| Column | |
|---|---|
| `Feature` | the feature key (at most 100 characters) |
| `Provider`, `Model` | the model the provider reported, or the requested one when no reply came |
| `InputTokens`, `OutputTokens`, `CacheReadTokens`, `CacheWriteTokens` | normalised counts (see [AIResponse](provider-layer.md#airesponse)); `InputTokens` is the uncached part only |
| `CacheWrite1hTokens` | the part of `CacheWriteTokens` written with the 1-hour TTL (since 1.1.0; 0 on older rows) |
| `Status` | `ok`, `error`, `refused` (never sent: cap reached or a setup error), `truncated` (sent and billed, but cut off at the output limit) |
| `ErrorClass` | the exception class on an error or refusal |
| `DurationMs` | wall time |
| `StopReason` | Anthropic `stop_reason` / OpenAI `finish_reason` |
| `Retry` | the caller marked this call as a second attempt |
| `RequestKey` | the caller's key (`sendRequest()`'s `request_key`, `withRequestKey()`), or NULL |

No prompt or reply text, no member, no money. A row is never edited, and a failing log write never turns a good
reply into an error (it is logged instead: as an error when the row counts toward a cap, since that spend is then
invisible to the cap).

A reply counts as truncated when its stop reason is in `truncated_stop_reasons` (default `max_tokens`,
`model_context_window_exceeded`, `length`).

## Features and caps

The cap stops runaway or abusive use. It is in **estimated euros per calendar month** (site time):

```yaml
Restruct\AI\Usage\AIUsageGuard:
  default_monthly_cap: null            # cap for features without their own; null = uncapped
  features:
    ticket_classification: { label: 'Ticket classification', monthly_cap: 25 }
    summaries: { label: 'Summaries', monthly_cap: null }   # explicitly uncapped
```

A feature that is not listed still works and is logged; it falls under `default_monthly_cap`. The label is what the
CMS report shows. To translate it, ship the key `Feature_<feature>` under `Restruct\AI\Usage\AIUsageGuard` in your
module's lang files (dots in the feature key become underscores); without one the config label shows (1.2.0):

```yaml
nl:
  Restruct\AI\Usage\AIUsageGuard:
    Feature_ticket_classification: 'Tickets indelen'
```

When a feature is at or over its cap, the next call throws `AIBudgetExceededException` before sending, logs the
refusal and writes a `refused` row. The first refusal of a feature in `refusal_error_interval` seconds (default an
hour) is logged at error level, so a consumer's quiet fallback cannot hide it; the ones after it at info level, so a
public feature that keeps being asked does not write an error per request (since 1.0.1; 0 = every refusal at error
level, as before). Calls running at the same moment are not counted until they finish, so a cap can be overshot by
their cost.

### Daily caps and alerts (1.0.1)

Every capped feature or group also has a **daily cap**, in estimated euros per calendar day: by default a tenth of
its monthly cap (`default_daily_cap_fraction: 0.1`), so no single day can use more than that and a feature that is
abused goes quiet until tomorrow instead of until next month. Set `daily_cap` to choose the amount, or `daily_cap:
null` to have none for that feature or group; `default_daily_cap_fraction: null` switches the default off everywhere.

```yaml
Restruct\AI\Usage\AIUsageGuard:
  default_daily_cap_fraction: 0.1      # null or 0 = no daily cap unless one is set
  alert_thresholds: [0.5, 0.8]         # [] = no alerts
  refusal_error_interval: 3600
  cap_groups:
    pipeline: { label: 'Pipeline', monthly_cap: 50, daily_cap: 10 }
```

When the spend crosses a fraction in `alert_thresholds` of a monthly or daily cap, the call that carried it over
logs one line: at warning level, and at error level for the last (highest) threshold. Once per threshold per period,
not per request: `[AI] cap group 'pipeline' passed 80% of its monthly cap (estimated EUR 40.10 of 50.00)`.

A capped feature needs a readable usage log: before `dev/build` has created the table, a capped call throws
`AIConfigurationException` instead of running uncounted.

### Cap groups

Features that together make one function (two calls behind one answer) can share one budget:

```yaml
Restruct\AI\Usage\AIUsageGuard:
  features:
    step_one: { label: 'Step one', cap_group: pipeline }
    step_two: { label: 'Step two', cap_group: pipeline }
  cap_groups:
    pipeline: { label: 'Pipeline', monthly_cap: 50 }
```

Each member's spend counts toward the group's cap; a member's own `monthly_cap` is then ignored. A `cap_group` that
names no defined group is ignored, so a typo leaves the feature on its own cap rather than uncapped.

## The estimate

The estimate prices the logged tokens with one list rate per model family, so it needs no upkeep when a single
model's price changes:

```yaml
Restruct\AI\Usage\AIUsageGuard:
  family_rates_per_mtok:              # [input, output] per million tokens, USD list price read as EUR
    claude-haiku: [0.1, 0.5, 0.5, 2.5]
    claude-haiku-4: [1, 5]
    claude-sonnet: [2, 10]
    claude-sonnet-4: [3, 15]
    claude-opus: [5, 25]
    claude-fable: [10, 50]
    claude-mythos: [10, 50]
    gpt-6-luna: [0.1, 0.5]
  default_rate_per_mtok: [10, 50]     # a model no prefix matches: the highest rate, so it never under-counts
  long_prompt_tokens: 100000
```

- Rows are keyed by model id prefix; the longest match wins (`claude-sonnet-4-...` takes the `claude-sonnet-4` row).
- Cache reads cost 0.1x the input rate (`cache_read_factor`), less for the models in `cache_read_factors`
  (Claude Sonnet 5.5 and Opus 5.5: 0.05x). Cache writes cost 1.25x (`cache_write_factor`), the 1-hour-TTL part of
  them 2x (`cache_write_1h_factor`). Until 1.1.0 every read was priced at 0.1x and every write at 1.25x.
- A row may carry a second pair, `[in, out, inLong, outLong]`, applied to a call whose prompt (input + cache read +
  cache write tokens) exceeds `long_prompt_tokens`.
- OpenAI models other than `gpt-6-luna` have no row and use `default_rate_per_mtok`: add a row for the model you
  use, or the estimate runs high.

There is no price feed: the rates are list prices copied by hand (2026-11). When a provider changes its prices,
update the table in project config.

**The estimate is not the invoice.** Bill from the provider's own figures: the providers report usage per API key,
so give each site and each test environment its own key. The invoice for that key is also the check that the
estimate still tracks reality.

### Estimating in code

| Method | Returns |
|---|---|
| `estimate($model, $input, $output, $cacheRead = 0, $cacheWrite = 0, $long = false, $cacheWrite1h = 0)` | euros for token counts; `$cacheWrite1h` is the 1-hour part of `$cacheWrite` (since 1.1.0) |
| `cacheReadFactorFor($model)` | the cache-read price as a fraction of the input rate (since 1.1.0) |
| `estimateUsage($usage, $model = null)` | euros for one call's usage block (either provider, raw or normalised; `$model` defaults to its `model` key), with its own long-prompt test |
| `rateFor($model, $long = false)` | `[input, output]` per million tokens |
| `capFor($feature)`, `capGroupFor($feature)`, `spentThisMonth($feature)` | the cap in force, its group, and the estimated spend this month (group members included) |
| `dailyCapFor($feature)`, `spentToday($feature)` | the daily cap in force and the estimated spend today (since 1.0.1) |

## Linking calls to your own records

```php
use Restruct\AI\Usage\AIUsageGuard;

$result = AIUsageGuard::singleton()->withRequestKey('import-' . $batchID, function () use ($rows) {
    # every usage row written in here (sent, failed or refused) gets RequestKey 'import-<id>'
    return MyAnalyzer::singleton()->analyze(...);
});
```

The previous key is restored afterwards, also on an exception, so nesting is safe. `currentRequestKey()` returns
the key in force. Keys are cut to 64 characters (a SHA-256 hex digest fits).

## The report

`AIUsageReport::singleton()->rows($months = 12)` returns, per month and feature: calls, errors, refused calls,
input/output/cache tokens, the models used, the estimated cost, the cap as configured now, the cap group, and
whether the cap was hit that month. The CMS shows it above the raw log (see [CMS section](admin.md)).
