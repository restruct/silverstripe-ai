# Installation and configuration

## Install

```
composer require restruct/silverstripe-ai
vendor/bin/sake dev/build flush=1     # SS6: vendor/bin/sake db:build --flush
```

`dev/build` creates the tables `AIUsageLog` and `AIPrompt` (plus `AIPrompt_Versions`) and one `AIPrompt` row per
registered prompt.

Requirements: PHP ^8.2, Silverstripe framework ^5.4 or ^6, silverstripe/admin, silverstripe/versioned,
symbiote/silverstripe-queuedjobs, guzzlehttp/guzzle ^7.5, league/html-to-markdown ^5.1. `silverstripe/cms` is
optional: it is only needed for the Markdown pages and `/llms.txt` (those config fragments carry an
`Only: classexists` guard, so a site without the CMS simply does not get them). A site that serves the Markdown
pages should also require [restruct/silverstripe-rendered-content-extractor](https://github.com/restruct/silverstripe-rendered-content-extractor) ^0.1.2 (a
suggest, since it needs the CMS): see [Markdown pages](markdown-alternate.md#rendering-and-narrowing).

## Switching AI on, and the API keys

AI is off until an env var says otherwise, and a provider is available only when it has a key:

```
AI_INTEGRATION_ENABLED=1
AI_INTEGRATION_ANTHROPIC_KEY=sk-ant-...
AI_INTEGRATION_OPENAI_KEY=sk-...
# or one generic key, used only for the provider it belongs to (since 1.0.1):
# AI_INTEGRATION_API_KEY=...
```

A provider-specific key always wins. The generic key goes only to the provider it belongs to:
`AISettings.generic_key_provider` when set, else its prefix (`sk-ant-` Anthropic, any other `sk-` OpenAI); a key with
neither is used for any provider. A key belongs to one vendor, so with both providers in use, set both specific keys.

The env var NAMES are config on `Restruct\AI\AISettings`, as lists: the first non-empty value wins. A project that
already has its own names adds them in YAML; lists merge by appending, so the module's names are checked first and
the generic key is checked after every provider-specific name:

```yaml
Restruct\AI\AISettings:
  env_enabled: [MY_OLD_AI_SWITCH]
  env_keys:
    anthropic: [MY_OLD_ANTHROPIC_KEY]
  env_generic_key: [MY_OLD_AI_KEY]
```

A key that is empty or contains control characters is treated as missing, and an error is logged (without the
value).

`AISettings::isEnabled()` and `AISettings::apiKey($provider)` read these. On a class that uses `AIProviderTrait`,
`isAIEnabled()`, `isProviderEnabled($provider)` and `getAvailableProviders()` do the same per instance.

Keep keys in the environment only. Nothing in the module reads a key from YAML or the database. Give each site, and
each test environment, its own key: the provider's usage report per key is then the real cost per site (see
[Usage log and budgets](usage-and-budgets.md)).

## Providers

Two providers, named by the constants `AIProviderTrait::PROVIDER_ANTHROPIC` (`'anthropic'`) and
`PROVIDER_OPENAI` (`'openai'`):

| Provider | Endpoint | Request shape |
|---|---|---|
| Anthropic | `https://api.anthropic.com/v1/messages` | messages API, header `anthropic-version: 2023-06-01` |
| OpenAI | `https://api.openai.com/v1/chat/completions` | chat completions |

An analyzer's provider is `default_provider` (`anthropic`) unless a call passes another one. See
[Provider layer](provider-layer.md) for what is sent.

## Model resolution: `auto` and `auto:<family>`

Anthropic model settings take a model id, or:

- `auto`: the newest live model of the Sonnet family;
- `auto:<family>`: the newest live model of that family, e.g. `auto:haiku`, `auto:opus`.

The module asks `GET /v1/models` once, picks the newest id that starts with `claude-<family>` (sorted on
`created_at`, so dated snapshots and undated aliases both count) and caches the result for a day (cache
`aiModelResolution`). Why: pinned snapshot ids are retired by the provider over time, and a retired id fails every
call built on it.

**Fallback.** When the lookup fails (endpoint down, key problem) or no live model matches the family, the call uses
`AISettings.anthropic_fallback_model` (default `claude-sonnet-5-5`) and logs the reason. Failures are not cached,
so the next call tries again.

An explicit model id is used as configured. OpenAI has no `auto`: OpenAI model ids have no family-plus-date scheme to
pick the newest from, so set an id (the analyzer default is `gpt-6-luna`).

`resolveAnthropicModel($spec)` is public if you need the resolved id yourself.

## Temperature

`temperature` defaults to null, which means it is not sent and the model uses its own default. Current Anthropic
models and OpenAI reasoning models reject a non-default temperature with HTTP 400. Set it only for a model that
accepts it. If an Anthropic model rejects it anyway, the call is retried once without it and that model is
remembered as temperature-averse for a day.

## HTTP timeouts

```yaml
Restruct\AI\AISettings:
  http_timeout: 60           # seconds, whole request
  http_connect_timeout: 10
```

These suit editor and background work. A caller that runs while a visitor waits passes shorter timeouts per request
(`sendRequest()`'s `request_options`, see [Provider layer](provider-layer.md)).

## Tests

The module's own tests live in the repository, not in a dist install (`tests/` is export-ignored). To run them,
install from source (`composer require restruct/silverstripe-ai --prefer-source`) or clone the repository into a
project, then from the project root:

```
vendor/bin/phpunit vendor/restruct/silverstripe-ai/tests '' flush=1     # SS6: SS_PHPUNIT_FLUSH=1 vendor/bin/phpunit ...
```

No test reaches the network: HTTP is mocked. Without silverstripe/cms the Markdown page tests report as skipped.
The repository's CI (`.github/workflows/ci.yml`) runs the suite on Silverstripe 5.4 and 6, with and without the
CMS, on MySQL. For your own tests, see [Testing](testing.md).
