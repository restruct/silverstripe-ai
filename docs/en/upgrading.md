# Upgrading

## From 1.3.x to 1.4.0

No schema change: `flush=1` is enough. The Markdown pages (`<page>.md`, `/llms.txt`) can now render and narrow
through [restruct/silverstripe-rendered-content-extractor](https://github.com/restruct/silverstripe-rendered-content-extractor)
(#1). A site without silverstripe/cms has nothing to do.

**A site that serves the Markdown pages (or reads them, e.g. a search index built from `markdownFor()`):**

1. `composer require restruct/silverstripe-rendered-content-extractor:^0.1.2`, then `flush=1`. Without it nothing
   changes: the 1.3 code runs, deprecated, until 2.0.
2. Move config to the extractor's classes. The old keys keep working in 1.4.x (entries a project ADDED are carried
   over), so this can wait, but it must be done before 2.0:

   | 1.3 key | 1.4 key |
   |---|---|
   | `Restruct\AI\Markdown\PageMarkdown.ignore_selectors` | `Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower.ignore_selectors` |
   | `Restruct\AI\Markdown\PageMarkdown.excluded_classes` | `Restruct\Silverstripe\RenderedContentExtractor\PageEligibility.excluded_classes` |

   A project that REMOVED a default from either list (with `Config::modify()->set()`) must now remove it from the
   new key: the old key's defaults are not carried over, the new class has the same defaults of its own.
3. Optional: page code with side effects (view counters, mail, outside calls) can skip them during a `.md` render
   with `PageRenderer::isRendering()`.

**What output may differ, with the extractor installed:**

- A render that contains a `<main>` but no header, footer or nav: 1.3 kept the whole HTML, 1.4 only the `<main>`.
  This hits a `Layout` template that wraps its content in `<main>` next to a sidebar or other blocks: what sits
  outside the `<main>` is no longer in the `.md`. Fix: move it inside, or name a container of your own in
  `ContentNarrower.custom_content_selectors`.
- A page whose content area is `role="main"` and not `<main>`: now narrowed to it (1.3: kept whole, or the body).
- A page with a hidden `<main hidden>` before the visible one: now the visible one (1.3: the first).
- Elements marked `data-content-ignore` are now dropped.
- A `.md` render started from a CMS request or a queued job now uses the site's front-end themes and default
  locale (1.3: whatever the request had, e.g. the admin theme or the editor's CMS language).

On a site whose Layout templates have no `<main>` (a theme that renders `<main>` in the outer `Page.ss`, which the
`.md` render does not use) and whose ignore list was in the old key, the `.md` output of the pages we compared was
byte-identical before and after. Compare a few of your own pages before and after (`curl <page>.md`).

**Code:** `asAnonymousLive()`, `markdownFor()`, `pageHtml()`, `isEligible()` and `eligibilityReason()` keep their
signatures. A subclass that overrides `narrow()` keeps working. `selectorToXPath()` is deprecated.

## From 1.2.x to 1.3.0

No schema change: `composer update restruct/silverstripe-ai` and `flush=1`. Nothing to configure.

- New: `PageMarkdown::eligibilityReason($page)` names why a page is not served as `.md` (see the
  [CHANGELOG](../../CHANGELOG.md)).
- `isEligible()` returns what it returned before. **A subclass that overrides `isEligible()`** keeps working, but
  `eligibilityReason()` does not know about its extra rule: move the rule into an `eligibilityReason()` override
  (return a reason of your own, a string) to have both agree, or use the `updateIsEligible` hook, which both see.

## From 1.0.x to 1.1.0

Prompt caching for Anthropic requests, **on by default**.

1. `composer update restruct/silverstripe-ai`, then `dev/build flush=1` (SS6: `sake db:build --flush`) before the new
   code takes traffic: it adds the column `AIUsageLog.CacheWrite1hTokens`, which the cap check reads on every call.
2. Decide whether the default suits each feature:

| Setting | 1.0.x | 1.1.0 | If you want the old behaviour |
|---|---|---|---|
| `AISettings.prompt_cache` | no `cache_control` sent | `system`: a breakpoint on the last system-prompt block | `prompt_cache: off` (or per feature in `prompt_cache_features`) |
| String `system` prompt on the wire | a string | one text block with the same text (only when caching applies) | `prompt_cache: off` |
| Cache-read price in the estimate | 0.1x for every model | 0.05x for Claude Sonnet 5.5 / Opus 5.5, 0.025x for Fable 5.1 / Mythos 5.1 | set each prefix to `0.1` in `AIUsageGuard.cache_read_factors` (config maps merge by key, so an empty map removes nothing) |

**What the default costs.** The first request with a given system prompt writes it to the cache at 1.25x the input
price; every request with the same prompt within five minutes after that reads it at 0.1x (0.05x on Sonnet 5.5).
A feature whose system prompt repeats within five minutes saves from the second request on. A feature that sends a
system prompt only now and then pays the 25% write premium on it each time without a read: switch caching off for
it:

```yaml
Restruct\AI\AISettings:
  prompt_cache_features:
    my_nightly_feature:
      prompt_cache: off
```

A system prompt below the model's minimum (512 tokens on current Claude models) is not cached and costs nothing
extra. Requests without a system prompt (`callProvider()`, `callAnthropic()`, `analyze()`) are sent as before.

**Code.** A subclass that overrides `AIUsageGuard::estimate()` must accept the new optional `$cacheWrite1h` argument.
A test that asserts the exact Anthropic payload of a request with a system prompt sees `system` as a list of blocks
with `cache_control`; set `prompt_cache: off` in that test, or assert on the text.

## From 1.0.0 to 1.0.1

A security release (review of 2026-12-02). No schema change: `flush=1` is enough. New defaults a site should know:

| Setting | 1.0.0 | 1.0.1 | If you relied on the old value |
|---|---|---|---|
| Daily cap (`AIUsageGuard.default_daily_cap_fraction`) | none | a tenth of each monthly cap | set `daily_cap` per feature / group, or `default_daily_cap_fraction: null` |
| Cap alerts (`alert_thresholds`) | none | one line at 50% (warning) and 80% (error) of each cap | `alert_thresholds: []` |
| Cap refusal logging (`refusal_error_interval`) | every refusal at error level | the first per feature per hour at error level, then info | `refusal_error_interval: 0` |
| Generic key `AI_INTEGRATION_API_KEY` | sent to any provider without its own key | only to the provider it belongs to (`generic_key_provider`, else its `sk-ant-` / `sk-` prefix) | set the provider-specific key for the other provider |
| `.md` / `llms.txt` caching | `public` for every request | `private` when the request has a session cookie; `Vary: Cookie` always | nothing |
| `PageMarkdown::asAnonymousLive()` | the Injector's (the visitor's) request and session | a fresh request with an empty session, also registered as the Injector's `HTTPRequest` while it runs | page code that needs the visitor's session inside it never got the anonymous view; there is nothing to restore |

Composer floor: `silverstripe/framework` `^5.4.31 || ^6` (5.4.31 fixes SS-2026-008 and SS-2026-009).

# Upgrading from 0.x to 1.0

1.0 is the first public release. The 0.x line was used privately; this page lists what changed for a project that
used it, newest-relevant first. Run `dev/build` after upgrading.

## Checklist

1. PHP ^8.2.
2. `composer update restruct/silverstripe-ai`, then `dev/build flush=1` (SS6: `sake db:build --flush`) before the new
   code takes traffic: it adds the column `AIUsageLog.RequestKey` (and `StopReason`, `Retry` and the `truncated`
   status when you come from a version before 0.3.1).
3. If you relied on a default listed under "New defaults", set the old value in your config.
4. If you used the site search index or the site assistant that were part of 0.x, see "Package split".
5. If you call `analyzeComparison()`, read "Deprecated".
6. If a class overrides `anthropicMessagesRequest()` or `openAIChatRequest()`, check its signature (see "Signatures").

## New defaults

| Setting | 0.x | 1.0 | If you relied on the old value |
|---|---|---|---|
| `AIContentAnalyzer.temperature` | `0.3` (always sent) | `null` (not sent) | set `temperature: 0.3` on your analyzer, but only for a model that accepts it: current Anthropic models and OpenAI reasoning models reject a non-default temperature with a 400 |
| `AIContentAnalyzer.openai_model` (and the fallback in `callOpenAI()`) | `gpt-4o-mini` | `gpt-6-luna` | set `openai_model` |
| OpenAI output budget | sent as `max_tokens` | sent as `max_completion_tokens` | nothing: older chat models accept `max_completion_tokens` too. On a reasoning model the budget includes its reasoning, so a `max_tokens` that was just enough may now cut replies off (logged as `truncated`); raise it |
| `AISettings.anthropic_fallback_model` | `claude-sonnet-4-6` | `claude-sonnet-5-5` | set it |
| PHP | ^8.1 | ^8.2 | |

The estimate rates gained a `gpt-6-luna` row; any other OpenAI model still uses `default_rate_per_mtok` (the
highest rate) unless you add a row.

## Package split

In 0.x this package also held a site search index (a FULLTEXT chunk table of the published pages) and an "ask the
site" assistant with its endpoint, question log, retention job and attack suite. These moved to a separate package
that requires this one. Their class names, table names, `ClassName` values, queued job classes and config fragment
names (`silverstripe-ai-site-assistant`, `silverstripe-ai-routes`, `silverstripe-ai-question-log`) are unchanged,
so a project that used them installs that package next to this one and changes nothing else: no data migration, and
project YAML that orders itself after those fragments keeps working.

Two default changes of the same release belong to the assistant and are documented with it (its answer retry's
thinking setting, now picked per model, and its default language, now the site's locale).

The AI section in the CMS no longer names the assistant's question log: that tab and its permission are added by the
other package's config (`AIAdmin.managed_models`, `AIAdmin.view_permission_codes`). A project that added its own
tab can now do the same (see [CMS section](admin.md)).

## Deprecated

**`AIContentAnalyzer::analyzeComparison($content, $context)`**: use `compareVariants()` (see
[Comparing](comparing.md)). It still works and now calls `compareVariants()` with the default variants (one per
available provider, or config `comparison_variants`). Its result is a superset of the old one: per provider still
`success`, `proposals` and `error`, plus model, usage, cost, latency and more. **Behaviour change:** its calls are
now logged and capped under `<feature>.compare` instead of the analyzer's own feature. Add a cap for that key if you
run comparisons in production, or the feature falls under `default_monthly_cap`. Deprecated since 1.0.

## New public API

Nothing to change, but code that did these things by hand can use them:

- `sendRequest($provider, $payload, $options): AIResponse` for caller-built payloads, from outside the class too;
- `AIResponse`: `text()`, `json()`, `isRefusal()`, `isTruncated()`, `stopReason()`, normalised `usage()`;
- `AIProviderTrait::jsonSchemaPayload()` for structured output on both providers;
- `setHttpClient()` and the shared test mock in `src/Dev` (`MockAIClient`, `MockAIProviderTrait`) instead of setting
  the protected `$httpClient` or copying a mock per project (the property still works);
- `AIUsageGuard::estimateUsage()`, `withRequestKey()`; `AIUsageLog.RequestKey` to link your own records to their
  calls;
- one-prompt calls take `effort` and `thinking` options (not sent unless set);
- `compareVariants()`, `AIComparisonTable`, `bin/ai-compare.php`.

`extractAnthropicText()` and `extractOpenAIText()` now delegate to `AIResponse::text()`: same results, and an OpenAI
refusal or a reply without text throws `AIResponseException` with a clearer message.

## Signatures

`anthropicMessagesRequest()` and `openAIChatRequest()` have a fourth parameter, `bool $retry = false`, since 0.3.1. A
subclass (often a test double) that overrides one with the old three-parameter signature fails with a fatal error
under 1.0. Add the parameter, or drop the override and use `MockAIProviderTrait` (see [Testing](testing.md)).

The members tagged `@api` in the source are signature-stable within 1.x.

## Usage log changes since 0.1.x

- `Status` has a value `truncated`: sent and billed, but cut off at the output limit (it used to read `ok`).
- `StopReason` (the provider's stop reason) and `Retry` (a second attempt) were added; NULL on older rows.
- `RequestKey` (1.0) is NULL on older rows; no data migration.
- Cap groups (`AIUsageGuard.cap_groups`) let several features share one cap.
- Rates: Haiku has a long-prompt tier (`[0.1, 0.5, 0.5, 2.5]`); rows are per family with a `-4` row for the dearer
  4.x generation.
