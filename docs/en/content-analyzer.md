# Content analyzer

`Restruct\AI\Provider\AIContentAnalyzer` is the base class for "content in, structured result out" features:
classification, summaries, proposals, generated text. It uses the [provider layer](provider-layer.md), so every
call is capped and logged.

## Subclassing

Three methods to write:

```php
use Restruct\AI\Prompt\PromptRegistry;
use Restruct\AI\Provider\AIContentAnalyzer;

class TicketClassifier extends AIContentAnalyzer
{
    private static ?string $ai_feature = 'ticket_classification';
    private static string $anthropic_model = 'auto:haiku';
    private static int $max_tokens = 1024;

    protected function buildPrompt(string $content, array $context): string
    {
        # A CMS-editable prompt (see prompts.md); {{ticket}} and {{product}} are filled in
        return PromptRegistry::singleton()->render('ticket.classify', [
            'ticket' => $content,
            'product' => $context['product'] ?? 'unknown',
        ]);
    }

    protected function parseResponse(string $response): array
    {
        $data = $this->parseJsonResponse($response);
        return is_array($data['labels'] ?? null) ? $data['labels'] : [];
    }

    protected function getTypeName(): string
    {
        return 'ticket label';   # used in log lines only
    }
}
```

`buildPrompt($content, $context)` returns the whole prompt; `parseResponse($response)` turns the reply text into
the array `analyze()` returns; `getTypeName()` names the result in log lines.

## Calling it

```php
$labels = TicketClassifier::singleton()->analyze($text, ['product' => 'Mixer'], 'anthropic');
```

`analyze($content, $context = [], $provider = null)`:

- returns `[]` for empty content, without a call;
- makes `$content` and the top-level string values of `$context` valid UTF-8 before building the prompt (the
  request boundary does the rest of the payload);
- sends the prompt with `callProvider()` to `$provider`, default config `default_provider`;
- logs the outcome at info level (`Analyzed <context code or "content"> with <provider>: N <type> proposals
  generated`), or the failure at error level, and rethrows it.

`isEnabled()` is true when either provider is available.

## Config on the subclass

| Key | Default | Meaning |
|---|---|---|
| `default_provider` | `anthropic` | provider when `analyze()` gets none |
| `anthropic_model` | `auto` | `auto`, `auto:<family>` or a model id |
| `openai_model` | `gpt-6-luna` | OpenAI model id |
| `max_tokens` | 4096 | output budget (OpenAI: `max_completion_tokens`); includes thinking/reasoning |
| `temperature` | null | not sent; see [temperature](installation-and-configuration.md#temperature) |
| `ai_feature` | null | usage and cap key; null = the class name |
| `comparison_variants` | `[]` | default variants for `compareVariants()` |
| `comparison_feature_suffix` | `.compare` | appended to the feature key for comparison calls |

Each subclass has its own values, so each feature picks its own model.

## Parsing JSON replies

`parseJsonResponse($response)` strips a surrounding Markdown code fence (```` ```json ````), decodes, and returns an
array, or null when the reply is not JSON (logged at warning level with the first 500 characters of the reply).
For a reply that must be JSON, prefer structured output: build the payload with
[`jsonSchemaPayload()`](provider-layer.md#structured-output-jsonschemapayload) and read it with
`AIResponse::json()`.

## Errors

`analyze()` throws what the provider layer throws (see [Errors](provider-layer.md#errors)). A typical consumer:

```php
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIDisabledException;
use Restruct\AI\Exception\AIException;

try {
    $labels = TicketClassifier::singleton()->analyze($text);
} catch (AIDisabledException | AIBudgetExceededException $e) {
    $labels = [];   # AI off or over budget: carry on without it (the refusal is already logged)
} catch (AIException $e) {
    $labels = [];   # provider or reply problem; $e->getMessage() is safe to show an editor
}
```

## Comparing variants

`compareVariants()` runs the same content through several prompts, models or providers and reports cost, latency
and output per variant. See [Comparing](comparing.md). `analyzeComparison($content, $context)` is the 0.x form:
deprecated, it now calls `compareVariants()` with the default variants and returns a superset of the old result.

## More than one prompt per call

For a system prompt, several messages, a document block or structured output, build the payload yourself and use
`sendRequest()` from inside the analyzer (it uses the same trait), e.g. in your own public method next to
`analyze()`. See [Provider layer](provider-layer.md).
