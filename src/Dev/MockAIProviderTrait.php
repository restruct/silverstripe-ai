<?php

namespace Restruct\AI\Dev;

/**
 * For a TestOnly subclass of a class that uses AIProviderTrait (an analyzer, a service): swap the network for
 * MockAIClient and read back what was sent.
 *
 *   class TestMyAnalyzer extends MyAnalyzer implements TestOnly { use MockAIProviderTrait; }
 *   $analyzer = (new TestMyAnalyzer())->useMockResponses([MockAIClient::anthropicText('{"ok":true}')]);
 *   ... ; $analyzer->sentJson()
 *
 * Goes through the public setHttpClient(), so the class under test keeps its real boundaries, cap check and usage
 * log. Override fetchAnthropicModels() in the subclass only to test model resolution itself.
 *
 * @api
 */
trait MockAIProviderTrait
{
    /**
     * Guzzle history entries of every request that reached the (mock) network, in order.
     */
    public array $history = [];

    /**
     * Rows MockAIClient answers GET /v1/models with ('auto' resolution); null sends that request to the queue.
     */
    public ?array $mockModels = MockAIClient::DEFAULT_MODELS;

    /**
     * @param array $responses Guzzle responses or exceptions, one per expected request
     */
    public function useMockResponses(array $responses): static
    {
        $this->history = [];
        $this->setHttpClient(MockAIClient::create($responses, $this->history, $this->mockModels));
        return $this;
    }

    /**
     * JSON bodies of every request that reached the (mock) network, in order.
     */
    public function sentJson(): array
    {
        return MockAIClient::sentJson($this->history);
    }

    /**
     * The JSON body of the last request that reached the (mock) network.
     */
    public function lastSentJson(): array
    {
        $all = $this->sentJson();
        return (array) end($all);
    }

    /**
     * Request URLs of every request that reached the (mock) network, in order.
     */
    public function sentUrls(): array
    {
        return MockAIClient::sentUrls($this->history);
    }
}
