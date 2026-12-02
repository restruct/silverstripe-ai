# Provider layer

`Restruct\AI\Provider\AIProviderTrait` makes every provider call. Use it through
[`AIContentAnalyzer`](content-analyzer.md) for prompt-in, structured-out features, or directly in any class with
`Configurable`:

```php
use Restruct\AI\Provider\AIProviderTrait;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

class SummaryService
{
    use Injectable;
    use Configurable;
    use AIProviderTrait;

    private static ?string $ai_feature = 'summaries';   # usage log and cap key; default: the class name
}
```

Members tagged `@api` in the source are signature-stable within a major version.

## Every call passes one boundary

Every request goes through one of two methods: `anthropicMessagesRequest()` or `openAIChatRequest()`. That is where,
for every caller:

1. the payload is checked: only scalars, null and arrays (anything else throws `\InvalidArgumentException` before
   the network), and every string is made valid UTF-8 (invalid bytes are replaced, so one mangled byte in a form
   submission cannot lose the whole call);
2. an Anthropic `auto` model is resolved ([model resolution](installation-and-configuration.md#model-resolution-auto-and-autofamily));
3. Anthropic only: the feature's prompt-cache setting is applied ([Prompt caching](#prompt-caching), since 1.1.0);
4. the feature's monthly cap is checked, before anything is sent ([Usage log and budgets](usage-and-budgets.md));
5. the call is sent;
6. one usage row is written: tokens, model, status, stop reason, duration. Never the prompt or the reply.

## Prompt caching

Since 1.1.0 the Anthropic boundary adds `cache_control` breakpoints, so a system prompt that repeats across
requests is read from Anthropic's prompt cache instead of being processed again. OpenAI caches long prompts by
itself; nothing is added there, and its cached tokens are logged as `CacheReadTokens` too.

**What is cached.** The prefix up to a breakpoint: with the default `system` mode, the tools and the whole system
prompt. The messages (page text, documents, the question, the conversation) come after it and are processed at the
normal price on every request. A caller that marks a block itself (a breakpoint at the end of the static part of its
system prompt) keeps that marker; the boundary adds one on the last system block. A request without a system prompt
(`callProvider()`, `callAnthropic()`) is sent unchanged.

**Defaults.** `prompt_cache: system`, `prompt_cache_ttl: 5m`, per feature in `prompt_cache_features`:

```yaml
Restruct\AI\AISettings:
  prompt_cache: system        # system | auto | off
  prompt_cache_ttl: 5m        # 5m | 1h
  prompt_cache_features:
    my_batch_job:
      prompt_cache: off       # this feature never repeats its prompt within five minutes
    my_chat:
      prompt_cache_ttl: 1h    # visitors reply 5-60 minutes apart
```

- `system`: an explicit breakpoint on the last block of the system prompt (a string system prompt becomes one text
  block with the same text).
- `auto`: Anthropic's automatic caching (one top-level `cache_control`; the API places the breakpoint on the last
  block and moves it as a conversation grows). Only for requests that END in content the next request repeats; one
  that ends in a one-off question pays the write premium on it every time.
- `off`: no `cache_control` anywhere, also none the caller put in.
- The TTL applies to every breakpoint in the request (mixing TTLs in the wrong order is a 400); at most four
  breakpoints are sent.

**What it costs.** A cache write costs 1.25x the input price (2x with `1h`), a read 0.1x (0.05x on Claude Sonnet 5.5
and Opus 5.5). With the 5-minute TTL the second request within five minutes already pays for the first write; each
read refreshes the five minutes. A prefix below the model's minimum (512 tokens on the current Claude models) is
silently not cached and costs nothing extra.

**Keep the prefix stable.** The cache is a byte-exact prefix match: a date, a time, a request id, a visitor's name
or page text in the system prompt makes every request a write that is never read. Put such content in the messages.

**Seeing the hit rate.** Every call's `CacheReadTokens` and `CacheWriteTokens` are in the usage log (CMS: AI >
Usage, and the `AIUsageLog` table). Hit rate of a feature = `CacheReadTokens / (InputTokens + CacheReadTokens +
CacheWriteTokens)` over its rows:

```sql
SELECT "Feature", SUM("CacheReadTokens") / SUM("InputTokens" + "CacheReadTokens" + "CacheWriteTokens") AS "HitRate"
FROM "AIUsageLog" WHERE "Provider" = 'anthropic' AND "Created" >= CURDATE() - INTERVAL 7 DAY GROUP BY "Feature";
```

Reads that stay 0 while writes keep coming mean the prefix changes between requests (see above), or the requests
are more than the TTL apart.

`AIProviderTrait::withPromptCache($payload, $mode, $ttl)` is the transform itself (static, `@api`), for a test or a
payload you inspect before sending.

## `sendRequest()`: your own payload, an `AIResponse` back

The public way in for code that builds its own request (a system prompt, content blocks, structured output,
reasoning settings):

```php
use Restruct\AI\Provider\AIProviderTrait;

$service = SummaryService::singleton();
$response = $service->sendRequest(AIProviderTrait::PROVIDER_ANTHROPIC, [
    'model' => 'auto:haiku',
    'max_tokens' => 1024,
    'system' => 'Summarise the text in three sentences.',
    'messages' => [['role' => 'user', 'content' => $text]],
], [
    'feature' => 'summaries',                         # usage/cap key; default: the class's ai_feature
    'request_options' => ['timeout' => 20],           # extra Guzzle options for this request
    'request_key' => 'job-' . $jobID,                 # stored on the usage row as RequestKey
    'retry' => false,                                 # true: this is a second attempt (logged as Retry)
]);

$summary = $response->text();
```

The payload is sent as given: nothing is added (except the Anthropic prompt-cache markers of
[Prompt caching](#prompt-caching), since 1.1.0), so you pick the parameters your model supports. Whether the provider
is enabled is not checked here; check `isProviderEnabled()` first, or expect the provider's 401 as an
`AIProviderException`.

`request_key` links your own record (a job, a page, a question) to the usage rows of the calls it caused, without
this module knowing your record. It is cut to 64 characters. For several calls under one key, wrap them in
`AIUsageGuard::singleton()->withRequestKey($key, fn() => ...)`.

## `AIResponse`

One reply, read the same way for both providers. Immutable.

| Method | Returns |
|---|---|
| `text()` | all text: Anthropic text blocks joined (a newer model may put a thinking block first), OpenAI's first message content. Throws `AIResponseException` when there is none (a refusal, or a reply cut off before any text) |
| `json()` | `text()` decoded as a JSON object or array; throws `AIResponseException` otherwise |
| `hasText()` | whether there is any visible text |
| `isRefusal()` | Anthropic `stop_reason: refusal`, OpenAI `message.refusal` |
| `refusalCategory()` | Anthropic's `stop_details.category`, or `''`; safe to log |
| `stopReason()` | Anthropic `stop_reason` / OpenAI `finish_reason`, or null |
| `isTruncated()` | the stop reason is in `AIUsageGuard.truncated_stop_reasons` (cut off at the output limit) |
| `usage()` | normalised token counts, see below |
| `usageSummary()` | `model` plus the counts in Anthropic's key names (for Anthropic: the usage block as sent) |
| `model()` | the model id the provider reports (resolved, never `auto`) |
| `provider()`, `body()`, `durationMs()` | the provider, the raw decoded body (e.g. for citations), the wall time `sendRequest()` measured |

`AIResponse::fromBody($body, $provider = null)` wraps a body from the raw boundaries; without a provider it is told
from the body's shape.

**Normalised usage** (`AIResponse::normaliseUsage($usage)`): `input_tokens` (uncached input), `output_tokens`
(reasoning included), `cache_read_input_tokens`, `cache_creation_input_tokens`, `reasoning_tokens` (part of
`output_tokens`, not on top). OpenAI's `prompt_tokens` include cached input; the cached part is split out as a
cache read so both providers are priced the same way.

## Structured output: `jsonSchemaPayload()`

```php
$schema = [
    'type' => 'object',
    'properties' => ['label' => ['type' => 'string'], 'confidence' => ['type' => 'number']],
    'required' => ['label', 'confidence'],
    'additionalProperties' => false,
];
$payload = [
    'model' => 'auto:haiku',
    'max_tokens' => 512,
    'messages' => [['role' => 'user', 'content' => $prompt]],
] + AIProviderTrait::jsonSchemaPayload(AIProviderTrait::PROVIDER_ANTHROPIC, $schema);

$data = $service->sendRequest(AIProviderTrait::PROVIDER_ANTHROPIC, $payload)->json();
```

- Anthropic: `output_config.format = {type: json_schema, schema}`. If your payload already has an `output_config`
  (an effort), merge with `array_replace_recursive()` instead of `+`.
- OpenAI: `response_format = {type: json_schema, json_schema: {name, strict, schema}}`; `$name` (letters, digits,
  `_`, `-`) and `$strict` (default true) apply to OpenAI only.
- Both providers accept a subset of JSON Schema. OpenAI strict mode needs `additionalProperties: false` and every
  property in `required`.

## Inside a class that uses the trait

| Member | Use |
|---|---|
| `callProvider($prompt, $provider, $options)` | one user prompt, the class's config for model and limits; returns the reply text. `$options`: `model`, `max_tokens`, `temperature`, `effort`, `thinking`, `feature` |
| `anthropicMessagesRequest($json, $requestOptions = [], $feature = null, $retry = false)` | the raw Anthropic boundary: returns the decoded body. For caller-built content, e.g. a PDF `document` block next to the prompt |
| `openAIChatRequest($json, $requestOptions = [], $feature = null, $retry = false)` | the raw OpenAI boundary |
| `extractAnthropicText($body)`, `extractOpenAIText($body)` | the same as `AIResponse::text()` |
| `sanitizeUtf8($text)` | the UTF-8 repair the boundaries apply, for your own strings |
| `setHttpClient($client)` | swap the Guzzle client (tests: see [Testing](testing.md)) |
| `resolveAnthropicModel($spec)`, `pickNewestModelId($models, $family)` | model resolution |

All protected except `setHttpClient()`, `resolveAnthropicModel()`, `pickNewestModelId()`, `sendRequest()`,
`jsonSchemaPayload()`, `isAIEnabled()`, `isProviderEnabled()` and `getAvailableProviders()`.

## What a one-prompt call sends

`callProvider()` (and so `AIContentAnalyzer::analyze()`) sends one user message with:

| | Anthropic | OpenAI |
|---|---|---|
| model | option `model`, else config `anthropic_model` (default `auto`), resolved | option `model`, else config `openai_model` (default `gpt-6-luna`) |
| output budget | `max_tokens` (option, else config, default 4096) | `max_completion_tokens` (same value) |
| `effort` option | `output_config.effort` | `reasoning_effort` |
| `thinking` option | `thinking`: a type string (`'adaptive'`, `'disabled'`) or the whole object | not sent |
| temperature | only when set (option or config) | only when set |

Effort and thinking are not sent unless set, so the model's own defaults apply.

## Provider notes

**Thinking (Anthropic).** Newer models think by default, and thinking counts toward `max_tokens`. A reply can stop
at `max_tokens` after a thinking block and before any text: it is logged as `truncated`, and `text()` throws.
Leave room in `max_tokens`, lower the effort, or turn thinking off where the model allows it. Which `thinking`
values a model accepts differs per model (some reject `disabled`); check the provider's model notes before
setting one.

**Effort (Anthropic).** `output_config.effort` (`low`, `medium`, `high`, ...). Models before the 4.6 generation
reject it: leave it unset when pinning one of those.

**OpenAI reasoning models.** Current OpenAI models are reasoning models: they refuse `max_tokens` (the module sends
`max_completion_tokens`, which older chat models accept too), reject a non-default `temperature`, and spend part of
`max_completion_tokens` on reasoning. A reply that used the whole budget on reasoning has no text
(`finish_reason: length`, logged as `truncated`). `reasoning_effort` sets how much they reason.

**Retries.** The module retries automatically in one case only: an Anthropic 400 that names `temperature` is sent
once more without it. Nothing else is retried. A caller that retries a call itself passes `retry: true` (or the
boundaries' `$retry` argument), so the usage log can tell retries from first attempts; a retry is capped like any
call.

## Errors

Everything extends `Restruct\AI\Exception\AIException` (a `\RuntimeException`), so `catch (\Exception)` keeps
working:

| Exception | When |
|---|---|
| `AIDisabledException` | AI off, or no key for the provider |
| `AIProviderException` | transport or HTTP error. Message: provider, HTTP status and the provider's own error text; never the key, headers or request body. `getHttpStatus()` gives the status. The Guzzle exception is not chained, because it holds the request headers |
| `AIResponseException` | no text, unexpected format, invalid JSON from `json()` |
| `AIBudgetExceededException` | the feature is over its monthly cap; thrown before sending |
| `AIConfigurationException` | a setup error found at call time: feature key empty or over 100 characters, usage log not readable for a capped feature (no `dev/build` yet), unknown provider |

A payload with an object or resource in it throws `\InvalidArgumentException` (a programming error).

## Queued jobs

`Restruct\AI\Job\AbstractAIJob` is an optional base for a queued job that calls a provider:

```php
class SummariseJob extends AbstractAIJob
{
    public function process()
    {
        $summary = $this->runAI(fn() => SummaryService::singleton()->sendRequest(...)->text());
        if ($summary === null) {
            return;   # AI is off or the cap is reached: the job is already complete, with a warning message
        }
        # ... use $summary
        $this->isComplete = true;
    }
}
```

- `runAI($fn)` turns `AIDisabledException` and `AIBudgetExceededException` into a completed job with a warning
  message: a retry cannot help until someone changes config, so the job should not sit in Broken. Every other
  error is rethrown and fails the job as usual.
- The queue is config: `job_type` (default `'2'`, QUEUED). The QueuedJob constants are strings: IMMEDIATE `'1'`,
  QUEUED `'2'`, LARGE `'3'`. IMMEDIATE only picks the faster runner; it is not synchronous.
- There is no retry or requeue loop in the base class.
