# restruct/silverstripe-ai

AI provider layer for Silverstripe 5.4 and 6: Anthropic and OpenAI over plain Guzzle, with `auto` model resolution,
a token usage log per call, an estimated cost in euros and a monthly cap per feature, prompts that editors can
change in the CMS (with history), a base class for "content in, structured result out" features, a way to compare
prompts, models and providers on the same input, and Markdown variants of published pages plus `/llms.txt`.

## Requirements

- PHP ^8.2
- Silverstripe framework ^5.4 or ^6, with silverstripe/admin, silverstripe/versioned and
  symbiote/silverstripe-queuedjobs
- An Anthropic and/or OpenAI API key
- `silverstripe/cms` is optional: without it you get everything except the Markdown pages and `/llms.txt`
- For the Markdown pages, also `restruct/silverstripe-rendered-content-extractor` ^0.1.2 (suggested; since 1.4.0 it renders and
  narrows the pages, see [Markdown pages](docs/en/markdown-alternate.md#rendering-and-narrowing))

## Install

```
composer require restruct/silverstripe-ai
vendor/bin/sake dev/build flush=1     # SS6: vendor/bin/sake db:build --flush
```

```
AI_INTEGRATION_ENABLED=1
AI_INTEGRATION_ANTHROPIC_KEY=sk-ant-...
AI_INTEGRATION_OPENAI_KEY=sk-...
```

Installing opens no public endpoint and sends nothing until you call it.

## Quick start

An analyzer turns content into a structured result:

```php
use Restruct\AI\Provider\AIContentAnalyzer;

class TicketClassifier extends AIContentAnalyzer
{
    private static ?string $ai_feature = 'ticket_classification';   # usage log and cap key
    private static string $anthropic_model = 'auto:haiku';           # newest Haiku

    protected function buildPrompt(string $content, array $context): string
    {
        return "Classify this support ticket. Reply with JSON {\"label\": ...}.\n\n" . $content;
    }

    protected function parseResponse(string $response): array
    {
        return $this->parseJsonResponse($response) ?? [];
    }

    protected function getTypeName(): string
    {
        return 'ticket';
    }
}
```

```yaml
Restruct\AI\Usage\AIUsageGuard:
  features:
    ticket_classification: { label: 'Ticket classification', monthly_cap: 10 }   # estimated EUR per month
```

```php
$result = TicketClassifier::singleton()->analyze($ticketText);
```

Every call is logged (tokens, model, status, duration; no prompt or reply text) and refused before sending once the
feature's monthly cap is reached. The CMS shows usage and estimated cost under **AI**.

## Documentation

- [Installation and configuration](docs/en/installation-and-configuration.md): env keys, providers, model resolution
- [Provider layer](docs/en/provider-layer.md): `sendRequest()`, `AIResponse`, structured output, errors
- [Content analyzer](docs/en/content-analyzer.md): subclassing, prompts, parsing, exceptions
- [Comparing prompts, models and providers](docs/en/comparing.md): `compareVariants()`, the table, the CLI script
- [Usage log and budgets](docs/en/usage-and-budgets.md): features, caps, cap groups, rates, the report
- [Prompt caching](docs/en/provider-layer.md#prompt-caching): what is cached, defaults, the hit rate
- [Prompts](docs/en/prompts.md): the registry, YAML prompts, CMS editing and history
- [Markdown pages and llms.txt](docs/en/markdown-alternate.md)
- [CMS section](docs/en/admin.md)
- [Testing](docs/en/testing.md): the shared HTTP mock
- [Extension hooks](docs/en/hooks.md)
- [Configuration reference](docs/en/configuration-reference.md)
- [Security and privacy](docs/en/security-and-privacy.md)
- [Upgrading from 0.x](docs/en/upgrading.md)

A site search and "ask the site" assistant built on this package exists as a separate, private package.

## License

MIT, see [LICENSE](LICENSE).
