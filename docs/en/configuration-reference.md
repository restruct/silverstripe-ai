# Configuration reference

Every config key of this package, with its default. Generated from the classes' `private static` properties
(read by reflection, 2026-12-01) and checked against the code; ORM statics (`db`, `indexes`, ...) are left out.
Lists merge by appending, so a project's list entries are added after the defaults.

## `Restruct\AI\AISettings`

| Key | Default | Meaning |
|---|---|---|
| `env_enabled` | `[AI_INTEGRATION_ENABLED]` | env vars that switch AI on (first non-empty value, truthy) |
| `env_keys` | `{anthropic: [AI_INTEGRATION_ANTHROPIC_KEY], openai: [AI_INTEGRATION_OPENAI_KEY]}` | provider-specific key env vars |
| `env_generic_key` | `[AI_INTEGRATION_API_KEY]` | key env vars used for a provider without a specific key, and only for the provider the key belongs to (see `generic_key_provider`) |
| `generic_key_provider` | `null` | provider the generic key belongs to; null = told from the key (`sk-ant-` Anthropic, other `sk-` OpenAI; an unrecognised key works for any provider). Since 1.0.1 |
| `anthropic_fallback_model` | `claude-sonnet-5-5` | model used when `auto` resolution fails |
| `http_timeout` | `60` | seconds per request |
| `http_connect_timeout` | `10` | seconds to connect |
| `prompt_cache` | `system` | Anthropic prompt caching for every feature without its own setting: `system` (a breakpoint on the last system-prompt block), `auto` (Anthropic's automatic caching), `off` (no `cache_control` sent). See [Prompt caching](provider-layer.md#prompt-caching). Since 1.1.0 |
| `prompt_cache_ttl` | `5m` | cache lifetime of every breakpoint: `5m` or `1h` (writes at 2x instead of 1.25x). Since 1.1.0 |
| `prompt_cache_features` | `[]` | per feature key: `{prompt_cache, prompt_cache_ttl}`; a key left out falls back to the global one. Since 1.1.0 |

## `Restruct\AI\Provider\AIContentAnalyzer` (per subclass)

| Key | Default | Meaning |
|---|---|---|
| `default_provider` | `anthropic` | provider when a call names none |
| `anthropic_model` | `auto` | `auto` (newest Sonnet), `auto:<family>` or a model id |
| `openai_model` | `gpt-6-luna` | OpenAI model id |
| `max_tokens` | `4096` | output budget; OpenAI: sent as `max_completion_tokens` |
| `temperature` | `null` | null = not sent |
| `ai_feature` | `null` | usage/cap key; null = the class name |
| `comparison_variants` | `[]` | variants `compareVariants()` runs when given none; empty = one per available provider |
| `comparison_feature_suffix` | `.compare` | appended to the feature key for comparison calls |

A class that uses `AIProviderTrait` directly reads the same keys from its own config when it uses `callProvider()`;
`ai_feature` applies to every call.

## `Restruct\AI\Usage\AIUsageGuard`

| Key | Default | Meaning |
|---|---|---|
| `default_monthly_cap` | `null` | cap (estimated EUR per month) for features without their own; null = uncapped |
| `features` | `[]` | `key => {label, monthly_cap, daily_cap, cap_group}` |
| `cap_groups` | `[]` | `group => {label, monthly_cap, daily_cap}`; members share one cap |
| `default_daily_cap_fraction` | `0.1` | daily cap of a capped feature or group without its own `daily_cap`: this fraction of its monthly cap; null or 0 = none. `daily_cap: null` on a feature or group switches it off there. Since 1.0.1 |
| `alert_thresholds` | `[0.5, 0.8]` | fractions of a cap (monthly and daily) at which one log line is written when spend crosses them; the last at error level, the others at warning; empty = none. Since 1.0.1 |
| `refusal_error_interval` | `3600` | a cap refusal is logged at error level once per this many seconds per feature, the rest at info; 0 = every refusal at error level. Since 1.0.1 |
| `family_rates_per_mtok` | `claude-haiku: [0.1, 0.5, 0.5, 2.5]`, `claude-haiku-4: [1, 5]`, `claude-sonnet: [2, 10]`, `claude-sonnet-4: [3, 15]`, `claude-opus: [5, 25]`, `claude-fable: [10, 50]`, `claude-mythos: [10, 50]`, `gpt-6-luna: [0.1, 0.5]` | `[input, output]` (optionally `+ [inputLong, outputLong]`) per million tokens, by model id prefix, longest match wins |
| `default_rate_per_mtok` | `[10, 50]` | rate for a model no prefix matches |
| `cache_read_factor` | `0.1` | cache reads as a fraction of the input rate, for a model no `cache_read_factors` prefix matches. Since 1.1.0 |
| `cache_read_factors` | `claude-sonnet-5-5: 0.05`, `claude-opus-5-5: 0.05`, `claude-fable-5-1: 0.025`, `claude-mythos-5-1: 0.025` | cache-read factor by model id prefix, longest match wins. Since 1.1.0 |
| `cache_write_factor` | `1.25` | cache writes (5-minute TTL) as a fraction of the input rate. Since 1.1.0 |
| `cache_write_1h_factor` | `2.0` | cache writes with the 1-hour TTL. Since 1.1.0 |
| `long_prompt_tokens` | `100000` | prompt size (input + cache tokens of one call) above which a row's long-prompt pair applies |
| `truncated_stop_reasons` | `[max_tokens, model_context_window_exceeded, length]` | stop reasons logged as `truncated` |

## `Restruct\AI\Prompt\PromptRegistry`

| Key | Default | Meaning |
|---|---|---|
| `prompts` | `[]` | `key => {title, body}` |
| `providers` | `[]` | Injector service names of `PromptProvider` classes |

## `Restruct\AI\Job\AbstractAIJob` (per subclass)

| Key | Default | Meaning |
|---|---|---|
| `job_type` | `'2'` | QueuedJob type: `'1'` IMMEDIATE, `'2'` QUEUED, `'3'` LARGE |

## `Restruct\AI\Dev\CliBootstrap`

| Key | Default | Meaning |
|---|---|---|
| `boot_hooks` | `[]` | `name => class` of `CliBootHook` implementations, called after boot and before a `bin/` script's task; set a name to `null` to remove one |

## `Restruct\AI\Admin\AIAdmin`

| Key | Default | Meaning |
|---|---|---|
| `url_segment` | `ai` | |
| `menu_title` | `AI` | |
| `menu_icon_class` | `font-icon-chart-line` | |
| `managed_models` | `[AIUsageLog, AIPrompt]` | tabs; modules append their own |
| `view_permission_codes` | `[AI_VIEW_USAGE, AI_EDIT_PROMPTS]` | any of these opens the section |
| `required_permission_codes` | `AI_VIEW_USAGE` | the code the menu and permission UI show |

## `Restruct\AI\Control\MarkdownMiddleware`

| Key | Default | Meaning |
|---|---|---|
| `enabled` | `false` | serve `<page>.md` and `/llms.txt` |
| `max_age` | `3600` | public cache max-age of those responses, seconds |
| `excluded_prefixes` | `[admin, dev, assets, resources, _resources, Security]` | first URL segments never handled |

## `Restruct\AI\Markdown\PageMarkdown`

| Key | Default | Meaning |
|---|---|---|
| `excluded_classes` | `[RedirectorPage, VirtualPage, ErrorPage]` | page classes (and subclasses) never served or listed. **Deprecated in 1.4.0**: with the extractor, set `PageEligibility.excluded_classes`; entries added here still apply until 2.0 |
| `llms_cache_seconds` | `3600` | how long a built `/llms.txt` is served |
| `llms_max_pages` | `500` | most pages listed in `/llms.txt` |
| `advertise` | `true` | add the `<link rel="alternate">` tag and `Link` header (only while the middleware is enabled) |
| `ignore_selectors` | `['[data-ai-ignore]', '[v-if]', '[v-else-if]', '[v-else]', '[v-for]', '[v-cloak]', '[v-show]']` | elements dropped before conversion: simple CSS or XPath. **Deprecated in 1.4.0**: with the extractor, set `ContentNarrower.ignore_selectors`; entries added here still apply until 2.0 |

With restruct/silverstripe-rendered-content-extractor installed (1.4.0), narrowing and the page-type check are
configured on its classes, `Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower` and `PageEligibility`:
see its README.

## `Restruct\AI\Markdown\HtmlToMarkdown`

| Key | Default | Meaning |
|---|---|---|
| `remove_nodes` | `script style noscript iframe form button svg template` | elements dropped with their content (space-separated) |

## Environment variables

| Name | Meaning |
|---|---|
| `AI_INTEGRATION_ENABLED` | truthy = AI on |
| `AI_INTEGRATION_ANTHROPIC_KEY` | Anthropic key |
| `AI_INTEGRATION_OPENAI_KEY` | OpenAI key |
| `AI_INTEGRATION_API_KEY` | key for a provider without its own, only the provider it belongs to (`generic_key_provider`, else its prefix) |

The names are config (`AISettings`, above).

## Caches

| Service | Holds |
|---|---|
| `Psr\SimpleCache\CacheInterface.aiModelResolution` | resolved `auto` models and temperature-averse models, a day each |
| `Psr\SimpleCache\CacheInterface.aiMarkdown` | the built `/llms.txt` |

## Config fragments

`silverstripe-ai` (caches), `silverstripe-ai-markdown-pages` (the `.md` advertising extensions; needs the CMS),
`silverstripe-ai-middleware` (the middleware; needs the CMS). Order project config after them with
`After: '#silverstripe-ai'` (etc.) when your config module is not `app`.

## Permissions

| Code | Name |
|---|---|
| `AI_VIEW_USAGE` | View AI usage and cost |
| `AI_EDIT_PROMPTS` | Edit AI prompts |
