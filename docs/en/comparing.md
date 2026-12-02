# Comparing prompts, models and providers

Before changing a prompt or moving a feature to another model, run both on the same inputs and compare cost, speed
and output. `AIContentAnalyzer::compareVariants()` does that for any [analyzer](content-analyzer.md).

## `compareVariants()`

```php
use Restruct\AI\Compare\AIComparisonTable;

$results = TicketClassifier::singleton()->compareVariants($text, [
    'haiku'    => ['provider' => 'anthropic', 'model' => 'auto:haiku', 'effort' => 'low'],
    'sonnet'   => ['provider' => 'anthropic', 'model' => 'auto:sonnet'],
    'gpt'      => ['provider' => 'openai', 'model' => 'gpt-6-luna'],
    'prompt-b' => ['prompt_key' => 'ticket.classify.v2'],
], $context, ['max_eur' => 0.05]);

echo AIComparisonTable::fromResults($results)->toMarkdown();
```

`compareVariants($content, $variants = [], $context = [], $options = [])`.

**A variant** (label => array, every key optional):

| Key | Meaning |
|---|---|
| `provider` | `anthropic` or `openai`; default: config `default_provider` |
| `model` | a model id, or for Anthropic `auto` / `auto:<family>`; default: the analyzer's config |
| `max_tokens`, `effort`, `thinking` | as for a [one-prompt call](provider-layer.md#what-a-one-prompt-call-sends) |
| `temperature` | a number, or null = not sent even when the analyzer's config sets one |
| `context` | merged over `$context` for this variant (so `buildPrompt()` can pick a prompt variant) |
| `prompt` | a template used instead of `buildPrompt()`: `{{content}}` and the context's scalar values are filled in; without `{{content}}` the content is appended after a blank line |
| `prompt_key` | a [prompt registry](prompts.md) key used as `prompt` (a CMS override included) |
| `config` | overrides of the analyzer's own config for this variant only (`Config::withConfig()`: gone afterwards, also when the variant fails) |
| `feature` | usage/cap key; default: the analyzer's feature plus `comparison_feature_suffix` |

An unknown key or provider throws `\InvalidArgumentException` before anything is sent, because a misspelt key would
silently compare the default against itself.

Without variants, it runs config `comparison_variants`, or else one variant per available provider with the
analyzer's own settings.

**Options:** `dry_run` (build and price every prompt, send nothing), `max_eur` (estimated euros the run may spend:
a variant whose worst case would cross it is refused before sending), `on_result` (a callable, called after each
variant, e.g. to print progress).

**A result** (label => array): `variant`, `provider`, `model` (the id the provider reported; the requested one when
nothing was sent), `feature`, `success`, `proposals` (`parseResponse()`), `raw` (the reply text; in a dry run, the
prompt), `error`, `usage` (normalised), `cost` (estimated euros), `latency_ms`, `stop_reason`, `truncated`,
`refused` (over a cap, over `max_eur`, or a provider refusal), `estimated` (true in a dry run).

Variants run one after another; one failing never stops the others.

**Worst case** of a variant, used for `dry_run` and `max_eur`: prompt characters / 4 as input tokens (a rough
count, no API call) and the whole `max_tokens` as output.

## Budget for comparisons

Every comparison call is logged under `<feature>.compare` (config `comparison_feature_suffix`), with the variant
label as `RequestKey`. Comparisons therefore get their own cap and never spend the production feature's budget:

```yaml
Restruct\AI\Usage\AIUsageGuard:
  features:
    ticket_classification.compare: { label: 'Ticket classification: comparisons', monthly_cap: 2 }
```

## `AIComparisonTable`

| Method | Use |
|---|---|
| `fromResults($results, $input = '')` | a table for one input |
| `add($inputLabel, $results)` | collect several inputs (N inputs x M variants) into one table |
| `rows()` | flat rows of scalars, for an `ArrayList`, a GridField or a CSV: `input`, `variant`, `provider`, `model`, `ok` (`yes`, `no`, `refused`, `dry-run`), `latency_ms`, `tokens_in` (cached input included), `tokens_out`, `cost`, `stop_reason`, `truncated`, `proposals` (a count), `error` |
| `totals()` | `rows`, `failed`, `tokens_in`, `tokens_out`, `cost` |
| `toMarkdown($withOutput = false)` | a padded Markdown table that also reads in a terminal; `true` appends each reply in its own fenced block |
| `outputs()` | each reply, JSON pretty-printed, for a diff |
| `results()` | the results as added |

## From the command line

`bin/ai-compare.php` runs an analyzer over inputs against variants, on SS5 and SS6. Run it from the project root:

```bash
# Estimate first: builds and prices every prompt, sends nothing
php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer='App\AI\TicketClassifier' \
    --file=samples/ticket-1.md --file=samples/ticket-2.md --variants=app/ai-variants.yml --dry-run

# Live, with a budget for the whole run
php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer='App\AI\TicketClassifier' \
    --text='The mixer arrived broken.' \
    --variant='haiku=anthropic/auto:haiku?effort=low' --variant='sonnet=anthropic/auto:sonnet' --max-eur=0.05

# A published page as input (rendered as its Markdown), replies written to files for a diff
php vendor/restruct/silverstripe-ai/bin/ai-compare.php --analyzer='App\AI\PageSummary' --page=12 \
    --variants=app/ai-variants.yml --max-eur=0.10 --outputs-dir=/tmp/compare --output
```

| Option | Meaning |
|---|---|
| `--analyzer=FQCN` | a concrete `AIContentAnalyzer` subclass (required) |
| `--file=path` | a text or Markdown input (repeatable) |
| `--page=ID` | a published, publicly viewable page, as its Markdown (needs silverstripe/cms; repeatable) |
| `--text=...` | a literal input |
| `--variants=file` | YAML or JSON: a map of variants, or `{variants: ..., context: ...}` |
| `--variant='label=provider/model?key=value&...'` | a variant on the command line (repeatable); the model may contain a colon; numbers become numbers and `null` becomes null (`temperature=null`) |
| `--context=JSON or file` | merged into every variant's context |
| `--max-eur=0.05` | estimated euros the whole run may spend. **Required for a live run**: without it the script refuses |
| `--dry-run` | estimate only |
| `--json[=file]` | print JSON instead of the table (and write it to the file) |
| `--output` | print each reply after the table |
| `--outputs-dir=dir` | write each reply to `<dir>/<input>__<variant>.txt` |
| `--flush` | flush the manifest while booting |

### Your own command-line script

The script is a thin file around `Restruct\AI\Dev\CliBootstrap`, which a module or project can use for its own
`bin/` script (one script for SS5 and SS6, where a `BuildTask` cannot serve both). It refuses any SAPI but the
command line, finds the project root (the working directory, else a parent of the script), boots the kernel the way a
web request would and runs the task inside it:

```php
<?php
# bin/my-task.php in a module that requires restruct/silverstripe-ai. Required by path: there is no autoloader yet
require_once getcwd() . '/vendor/restruct/silverstripe-ai/src/Dev/CliBootstrap.php';

use Restruct\AI\Dev\CliBootstrap;

CliBootstrap::requireCli();
$options = getopt('', ['out:', 'flush']);
# Relative paths are made absolute before the bootstrap changes into the project root
$options = CliBootstrap::absolutePaths($options, ['out'], (string) getcwd());

# The task returns the exit code; an exception is printed to STDERR and exits 2
exit(CliBootstrap::run('my-task', __DIR__, fn() => \App\Dev\MyTask::singleton()->run($options), isset($options['flush'])));
```

Code that must run after boot and before a script's task (a locale, a reading mode) goes in a boot hook: a class
implementing `Restruct\AI\Dev\CliBootHook`, registered under `CliBootstrap.boot_hooks`
([Configuration reference](configuration-reference.md)). It gets the script's name, so it can act for one script only.

A variants file:

```yaml
variants:
  haiku: { provider: anthropic, model: 'auto:haiku', effort: low }
  sonnet: { provider: anthropic, model: 'auto:sonnet' }
  prompt-b: { provider: anthropic, model: 'auto:haiku', prompt_key: ticket.classify.v2 }
context:
  product: Mixer
```

Exit code 0 when every variant succeeded, 1 when one failed or was refused, 2 on a usage, access or boot error
(nothing sent).

It is a script and not a BuildTask because one BuildTask class cannot serve both SS5 and SS6. It boots the project
the way a web request would and refuses to run outside the command line. The logic is
`Restruct\AI\Compare\AIComparisonTask::run($options)`, which a project can call from its own task; called from code
outside the command line, it requires ADMIN.
