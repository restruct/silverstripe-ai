# Testing

Code that calls a provider should be tested without the network. The module ships one shared mock in `src/Dev/`
(so it is in every install, not only in a source checkout), for your project's tests and other modules' tests alike:

- `Restruct\AI\Dev\MockAIClient`: a Guzzle client with canned responses, a record of every request, and a canned
  Anthropic model list for `auto` resolution;
- `Restruct\AI\Dev\MockAIProviderTrait`: puts that client on a `TestOnly` subclass of the class under test.

Both are `TestOnly`.

## A test subclass

```php
use Restruct\AI\Dev\MockAIProviderTrait;
use SilverStripe\Dev\TestOnly;

class TestTicketClassifier extends TicketClassifier implements TestOnly
{
    use MockAIProviderTrait;
}
```

```php
use Restruct\AI\Dev\MockAIClient;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;

class TicketClassifierTest extends SapphireTest
{
    protected $usesDatabase = true;   # the usage log is written for every call

    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = Environment::getVariables();
        Environment::setEnv('AI_INTEGRATION_ENABLED', '1');
        Environment::setEnv('AI_INTEGRATION_ANTHROPIC_KEY', 'sk-ant-test');
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->env);
        parent::tearDown();
    }

    public function testClassifies(): void
    {
        $classifier = (new TestTicketClassifier())->useMockResponses([
            MockAIClient::anthropicText('{"labels": ["delivery"]}'),
        ]);

        $this->assertSame(['delivery'], $classifier->analyze('The mixer arrived broken.'));

        $sent = $classifier->lastSentJson();
        $this->assertStringContainsString('The mixer arrived broken.', $sent['messages'][0]['content']);
        $this->assertSame('claude-haiku-test', $sent['model'], "'auto:haiku' resolved against the canned list");
    }
}
```

The class under test keeps its real boundaries, cap check and usage log; only the network is replaced.

## `MockAIProviderTrait`

| Member | |
|---|---|
| `useMockResponses(array $responses)` | one Guzzle response (or exception) per expected request, in order; resets the history |
| `sentJson()`, `lastSentJson()` | JSON bodies of the requests that reached the mock |
| `sentUrls()` | their URLs (tells the providers apart) |
| `$history` | Guzzle's history entries |
| `$mockModels` | rows for `GET /v1/models`; null sends that request to the queue like any other |

## `MockAIClient`

| Method | |
|---|---|
| `create($responses, &$history, $models = DEFAULT_MODELS)` | the client; give it to any class with `setHttpClient()` |
| `anthropicText($text, $usage = [...])` | a messages-API reply with one text block |
| `anthropicResponse($content, $usage, $model, $extra)` | a messages-API reply with your content blocks; `$extra` adds keys such as `stop_reason` |
| `openAIResponse($content, $usage = [], $refusal = null, $finishReason = 'stop', $model = 'gpt-test')` | a chat-completions reply |
| `sentJson($history)`, `sentUrls($history)` | as on the trait |

`DEFAULT_MODELS` is one Haiku-family row (`claude-haiku-test`), enough for `auto:haiku`. The model list is answered
outside the response queue and outside the history, so whether `auto` was already resolved and cached before a test
never shifts which canned response answers which call. To test model resolution itself, pass `$models = null` or
override `fetchAnthropicModels()` in the subclass.

To simulate a provider error, queue a Guzzle exception, e.g.
`new ClientException('...', new Request('POST', '/'), new Response(429, [], '{"error":{"type":"rate_limit_error","message":"slow down"}}'))`.

## Without a subclass

Any object whose class uses `AIProviderTrait` takes the client directly:

```php
$history = [];
$service = SummaryService::singleton()->setHttpClient(MockAIClient::create([MockAIClient::anthropicText('Done.')], $history));
```

Remember to set it back (`setHttpClient(null)`) on a singleton, or the next test gets the mock.

## Caps and rates in tests

Set a known rate and cap in `setUp()` so cost assertions are exact:

```php
AIUsageGuard::config()->set('family_rates_per_mtok', ['claude-haiku-test' => [1, 1]]);
AIUsageGuard::config()->set('features', ['ticket_classification' => ['monthly_cap' => 0.01]]);
```

## The module's own tests

See [Installation and configuration](installation-and-configuration.md#tests).
