<?php

namespace Restruct\AI\Exception;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Transport or HTTP failure talking to a provider.
 *
 * The Guzzle exception is NOT chained as `previous`: it holds the Request, whose headers carry the API key, and
 * anything that serialises an exception chain (error trackers, debug pages) could expose it.
 *
 * The MESSAGE is shown to CMS editors by some consumers (returned as-is in an error response), so it is built
 * here from safe parts only: provider, HTTP status, and the provider's own error type + text from the RESPONSE
 * body. Never the API key, request headers or the request body (that holds the prompt, i.e. possibly personal
 * data). Guzzle's own message is not reused for HTTP errors: it embeds the request line and a body excerpt.
 */
class AIProviderException extends AIException
{
    private ?int $httpStatus = null;

    public static function fromGuzzle(string $provider, GuzzleException $e): self
    {
        $status = null;
        $detail = '';

        if ($e instanceof RequestException && $e->getResponse()) {
            $status = $e->getResponse()->getStatusCode();
            $detail = self::providerErrorText((string) $e->getResponse()->getBody());
            $message = sprintf('AI API call (%s) failed: HTTP %d%s', $provider, $status, $detail !== '' ? ': ' . $detail : '');
        } else {
            # No response (connect/timeout): Guzzle's message is the cURL error + URL, which holds no secret
            $message = sprintf('AI API call (%s) failed: %s', $provider, $e->getMessage());
        }

        $ex = new self($message, (int) $status);
        $ex->httpStatus = $status;
        return $ex;
    }

    /**
     * "type: message" from an Anthropic ({"type":"error","error":{"type":..,"message":..}}) or OpenAI
     * ({"error":{"type":..,"message":..}}) error body; else a short excerpt of the raw response body.
     */
    public static function providerErrorText(string $responseBody): string
    {
        $decoded = json_decode($responseBody, true);
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            $type = isset($error['type']) && is_string($error['type']) ? $error['type'] . ': ' : '';
            return mb_substr($type . $error['message'], 0, 500);
        }
        return mb_substr(trim(strip_tags($responseBody)), 0, 300);
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
