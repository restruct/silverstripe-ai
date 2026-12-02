# Changelog

All notable changes to this package. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the package uses [semantic versioning](https://semver.org/): the members tagged `@api` in the source are
signature-stable within a major version.

## [Unreleased]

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

[Unreleased]: https://github.com/restruct/silverstripe-ai/compare/1.0.0...HEAD
[1.0.0]: https://github.com/restruct/silverstripe-ai/releases/tag/1.0.0
