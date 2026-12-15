# Changelog

All notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the package uses [semantic versioning](https://semver.org/): the members tagged `@api` in the source are
signature-stable within a major version.

## [Unreleased]

## [1.4.0] - 2026-12-15

No schema change (`flush=1` is enough). The Markdown pages can now use
[restruct/silverstripe-rendered-content-extractor](https://github.com/restruct/silverstripe-rendered-content-extractor)
(#1); a site that serves them should require it. See [Upgrading](docs/en/upgrading.md#from-13x-to-140), which also
lists what `.md` output may differ.

### Added

- Suggested dependency `restruct/silverstripe-rendered-content-extractor` ^0.1.2 (a suggest, not a require: it
  needs silverstripe/cms, which this module only suggests). When it is installed, `PageMarkdown` uses it for:
  - rendering isolation: `asAnonymousLive()` is `PageRenderer::isolated(Versioned::LIVE, null, $fn)`, and the
    page render (`renderPage()`) runs inside it too. On top of what 1.3 did (live stage, no member, a fresh request
    with the original scheme and Host, an empty session) it resets, and afterwards restores, the front-end themes,
    the Requirements backend, `HTTPCacheControlMiddleware`, the default reading mode, the Director current page and
    the locale. A `.md` render from a CMS request or a queued job now gets the site's themes and language, and
    leaves the caller's state alone. `PageRenderer::isRendering()` is true while it runs;
  - narrowing: `narrow()` is `ContentNarrower::narrow()` (config `ContentNarrower.ignore_selectors`,
    `content_selectors`, `custom_content_selectors`; the page goes to its `updateContentSelectors` hook);
  - the page-type check: `PageEligibility::isEligible($page, 'markdown')` (config
    `PageEligibility.excluded_classes`; its `updateIsEligible` hook). This module's own `updateIsEligible` hook,
    "Show in search" and the anonymous `canView()` stay as they were. When a `PageEligibility` extension is
    registered, `/llms.txt` no longer filters page classes in SQL, so a page that extension lets back in is listed.
- `[data-content-ignore]` drops an element, next to `[data-ai-ignore]` (an extractor default).

### Changed

- With the extractor, the content area is the first visible `<main>`, else `[role=main]`, else the body. 1.3 kept
  `<main>` only when the HTML also had a header, footer or nav, did not know `[role=main]`, and took the first
  `<main>` even when hidden.
- With the extractor, `asAnonymousLive()` takes the scheme and Host from the Injector's request; outside a request
  (a queued job, the CLI) the scheme comes from `SS_BASE_URL`. 1.3 also looked at the current controller's request.

### Deprecated

- `PageMarkdown.ignore_selectors`: use `ContentNarrower.ignore_selectors`. Entries a project added are still
  applied with the extractor (merged for the call), until 2.0.
- `PageMarkdown.excluded_classes`: use `PageEligibility.excluded_classes`. Classes a project added are still
  excluded with the extractor, until 2.0.
- `PageMarkdown::selectorToXPath()`: with the extractor it returns `ContentNarrower::selectorToXPath()`.
- Running without the extractor: the 1.3 rendering and narrowing (`legacyNarrow()` and the 1.3 body of
  `asAnonymousLive()`) still run unchanged when it is not installed, and go in 2.0.

A `Deprecation::notice()` is raised once per request when the legacy keys are in use; it shows only where
deprecation notices are on (`SS_DEPRECATION_ENABLED`).

## [1.3.0] - 2026-12-13

No schema change (`flush=1` is enough). See [Upgrading](docs/en/upgrading.md#from-12x-to-130).

### Added

- `PageMarkdown::eligibilityReason($page)` (`@api`): why a page is not served as `.md`, as one of the new constants
  `INELIGIBLE_EXCLUDED_CLASS`, `INELIGIBLE_NOT_IN_SEARCH`, `INELIGIBLE_NOT_VIEWABLE`, `INELIGIBLE_HOOK` (the first
  check that fails, in that order), or null when it is. For reports such as "why is this page not in the index".
  [Markdown alternate](docs/en/markdown-alternate.md#using-the-markdown-in-code).

### Changed

- `PageMarkdown::isEligible()` now returns `eligibilityReason() === null`: the same checks in the same order, so the
  result is unchanged. A subclass that overrides `eligibilityReason()` changes `isEligible()` too; one that overrides
  only `isEligible()` keeps its own answer there, and `eligibilityReason()` does not see it.

## [1.2.0] - 2026-12-13

### Added

- Translatable feature labels and prompt titles (#3). `AIUsageGuard::labelFor()` returns the translation under
  `Restruct\AI\Usage\AIUsageGuard.Feature_<feature>` when a lang file has one, else the config `label` as before.
  `AIPrompt::getTitleNice()` returns the translation under `Restruct\AI\Prompt\PromptRegistry.Title_<key>` (dots
  in the key as underscores), else the stored title; the prompt list column and the read-only title field in the
  edit form use it. The database keeps the config title. A module that registers a feature or prompt only adds
  those keys to its lang files.

### Changed

- `AIPrompt.summary_fields` lists `TitleNice` instead of `Title`, under the same column heading. `searchable_fields`
  is now explicit (`Key`, `Title`, `LastEdited`), the set the summary fields gave before, so the search form is
  unchanged.

## [1.1.0] - 2026-12-02

Anthropic prompt caching, on by default. See [Upgrading](docs/en/upgrading.md#from-10x-to-110): it needs `dev/build`
(one new column) and changes what an Anthropic request with a system prompt costs.

### Added

- Prompt caching in the Anthropic request boundary (`anthropicMessagesRequest()`, so `sendRequest()` too):
  `AISettings.prompt_cache` (`system` | `auto` | `off`, default `system`), `prompt_cache_ttl` (`5m` | `1h`, default
  `5m`) and `prompt_cache_features` per feature. `system` puts a `cache_control` breakpoint on the last block of the
  system prompt (a string system prompt is sent as one text block, same text) and keeps markers a caller set on
  earlier blocks; `off` sends no `cache_control` at all. Requests without a system prompt are unchanged. See
  [Prompt caching](docs/en/provider-layer.md#prompt-caching).
- `AIProviderTrait::withPromptCache()` (static, `@api`): the payload transform, for tests and inspection.
- `AISettings::promptCache($feature)`.
- `AIUsageLog.CacheWrite1hTokens`: the part of a cache write made with the 1-hour TTL.
- `AIResponse::cacheWrite1hTokens($usage)`; `AIUsageGuard::cacheReadFactorFor($model)`.
- `AIUsageGuard.cache_read_factor`, `cache_read_factors`, `cache_write_factor`, `cache_write_1h_factor`.

### Changed

- The estimate prices cache reads per model: 0.05x the input rate for Claude Sonnet 5.5 and Opus 5.5, 0.025x for
  Claude Fable 5.1 and Mythos 5.1, 0.1x otherwise (was 0.1x for every model); 1-hour cache writes at 2x (were 1.25x
  like 5-minute writes). Applies to the cap, the CMS summary and `estimateUsage()`, also for older rows of those
  models.
- `AIUsageGuard::estimate()` takes an optional seventh argument, `$cacheWrite1h`. A subclass that overrides
  `estimate()` must add it to its signature.

## [1.0.2] - 2026-12-02

### Fixed

- The `.md` "Source:" line, and every other absolute link built while rendering a page as the anonymous visitor
  (`PageMarkdown::asAnonymousLive()`), read `http://` on an https site. A regression in 1.0.1: the fresh request
  that keeps the visitor's session out of page code was "http" by default. It now takes over the original
  request's scheme and `Host` header, nothing else (no session, no cookies). Without an original request (a queued
  job, the CLI) Director's configured base URL applies as before. No configuration change needed.

## [1.0.1] - 2026-12-02

Security release, from a code review and a live probe of a site running 1.0.0. See
[Upgrading](docs/en/upgrading.md#from-100-to-101) for the default changes.

### Security

- `.md` pages and `/llms.txt`: `PageMarkdown::asAnonymousLive()` runs page code with a fresh request and an empty
  session (also as the Injector's `HTTPRequest`), never the visitor's. Before, a `canView()` that read the session
  could open a page to the anonymous view for one visitor, in a response marked publicly cacheable.
  `MarkdownMiddleware` now answers `private` when the request carries a session cookie and sends `Vary: Cookie`.
- Daily cap under each monthly cap (`AIUsageGuard.default_daily_cap_fraction`, default a tenth;
  `daily_cap` per feature or cap group), so one abusive client cannot spend a month's budget, and switch the
  feature off for everyone until next month, in a day or two.
- Cap alerts: one log line when spend crosses 50% (warning) and 80% (error) of a monthly or daily cap
  (`alert_thresholds`), once per period.
- A cap refusal is logged at error level once per feature per hour (`refusal_error_interval`), later ones at info;
  each still writes its usage row. Before, every refused request was an error line.
- The generic `AI_INTEGRATION_API_KEY` is only sent to the provider it belongs to (`AISettings.generic_key_provider`,
  or its `sk-ant-` / `sk-` prefix); provider-specific keys always win.

### Added

- `AIUsageGuard::dailyCapFor()`, `spentToday()`; `AISettings::genericKeyProvider()`.

### Changed

- Requires `silverstripe/framework` `^5.4.31 || ^6` (was `^5.4 || ^6`): 5.4.31 fixes SS-2026-008 and SS-2026-009.
- The model auto-resolution fallback messages in `AIProviderTrait` use a colon instead of a dash.

## [1.0.0]

First public release. The 0.x line was used privately; a project coming from it should read
[Upgrading from 0.x](docs/en/upgrading.md), which lists every change with what to do about it.

### Added

- Public provider API: `sendRequest($provider, $payload, $options)` returning an `AIResponse` (`text()`, `json()`,
  `isRefusal()`, `isTruncated()`, `stopReason()`, normalised `usage()`), `jsonSchemaPayload()` for structured output
  on both providers, and `setHttpClient()`.
- A shared test mock in `src/Dev` (`MockAIClient`, `MockAIProviderTrait`), so projects and other modules test
  provider calls without the network and without a copied mock.
- Comparing prompts, models and providers on the same input: `compareVariants()`, `AIComparisonTable` and the
  `bin/ai-compare.php` command-line script (a live run needs `--max-eur`).
- `Restruct\AI\Dev\CliBootstrap`: the shared start of command-line scripts on SS5 and SS6 (CLI-only guard, project
  root, kernel boot, `--flush`), with boot hooks by config; `bin/ai-compare.php` uses it and other modules can too.
- `AIUsageGuard::estimateUsage()` and `withRequestKey()`; the usage log column `AIUsageLog.RequestKey` links a
  caller's own records to their calls.
- `effort` and `thinking` options on one-prompt calls (not sent unless set).
- `AIAdmin.managed_models` and `AIAdmin.view_permission_codes`: another module adds a tab and its permission to the
  AI section by config.
- CMS labels are translatable; English and Dutch ship in `lang/`.
- Continuous integration on Silverstripe 5.4 and 6, with and without silverstripe/cms.

### Changed

- New defaults: `AIContentAnalyzer.temperature` is `null` (not sent), `AIContentAnalyzer.openai_model` is
  `gpt-6-luna`, the OpenAI output budget is sent as `max_completion_tokens`, and
  `AISettings.anthropic_fallback_model` is `claude-sonnet-5-5`. The estimate rates have a row for the OpenAI default.
- PHP ^8.2 (was ^8.1).
- The site search index and the "ask the site" assistant moved to a separate package that requires this one. Class
  names, table names and config fragment names are unchanged, so a project that used them installs that package
  and changes nothing else.
- The usage summary's cost and shared-cap labels are English in the source (Dutch through `lang/nl.yml`).

### Deprecated

- `AIContentAnalyzer::analyzeComparison()`: use `compareVariants()`. It still works, now through
  `compareVariants()`, and its calls are logged and capped under `<feature>.compare`.

### Removed

- Commented-out code and features that were replaced or never used in 0.x.

[Unreleased]: https://github.com/restruct/silverstripe-ai/compare/1.3.0...HEAD
[1.3.0]: https://github.com/restruct/silverstripe-ai/compare/1.2.0...1.3.0
[1.2.0]: https://github.com/restruct/silverstripe-ai/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/restruct/silverstripe-ai/compare/1.0.2...1.1.0
[1.0.2]: https://github.com/restruct/silverstripe-ai/compare/1.0.1...1.0.2
[1.0.1]: https://github.com/restruct/silverstripe-ai/compare/1.0.0...1.0.1
[1.0.0]: https://github.com/restruct/silverstripe-ai/releases/tag/1.0.0
