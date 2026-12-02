<?php

namespace Restruct\AI\Provider;

use Psr\Log\LoggerInterface;
use Restruct\AI\Exception\AIBudgetExceededException;
use Restruct\AI\Exception\AIDisabledException;
use Restruct\AI\Prompt\PromptRegistry;
use Restruct\AI\Usage\AIUsageGuard;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Config\Collections\MutableConfigCollectionInterface;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * Base class for AI content analyzers.
 *
 * Provides common infrastructure for AI-powered content analysis and generation.
 * Extend this class to create specific analyzers (classification, summaries, generated content, etc.).
 *
 * Usage:
 *   $analyzer = MyAnalyzer::singleton();
 *   $proposals = $analyzer->analyze($content, $context, 'anthropic');
 *
 * Comparing prompts, models and providers on the same content: compareVariants() (one content, N named variants,
 * with tokens, estimated cost, latency and stop reason per variant), AIComparisonTable to show the results, and
 * bin/ai-compare.php to run it from the command line (README, "Comparing prompts and models").
 *
 * @api the three abstract hooks, analyze(), compareVariants(), isEnabled(), parseJsonResponse(), plus the
 *      AIProviderTrait members tagged @api (analyzeComparison() is deprecated)
 */
abstract class AIContentAnalyzer
{
    use Injectable;
    use Configurable;
    use AIProviderTrait;

    /**
     * Default AI provider
     */
    private static string $default_provider = 'anthropic';

    /**
     * Anthropic model to use: 'auto' = newest Sonnet via the live models
     * endpoint (snapshot ids get retired; see AIProviderTrait).
     */
    private static string $anthropic_model = 'auto';

    /**
     * OpenAI model to use: the small current model, as a site assistant built on this module uses (a reasoning
     * model, so it takes max_completion_tokens and no temperature; callOpenAI() sends neither max_tokens nor a temperature by default)
     */
    private static string $openai_model = 'gpt-6-luna';

    /**
     * Maximum tokens for AI response
     */
    private static int $max_tokens = 4096;

    /**
     * Temperature (0-1, lower = more consistent); null = not sent, the model's own default. Current Anthropic models
     * (Sonnet 5.5, Haiku 5.5, Opus 5.5) and OpenAI reasoning models reject any other value with a 400 (issue #5), so
     * set it only for a model that accepts it.
     */
    private static ?float $temperature = null;

    /**
     * Usage/cap key for this analyzer's calls (see AIUsageGuard.features); null = the class name.
     */
    private static ?string $ai_feature = null;

    /**
     * Variants compareVariants() runs when it is given none: label => variant (see compareVariants()). Empty = one
     * variant per available provider, labelled by provider name, with this analyzer's own settings (what
     * analyzeComparison() always did).
     */
    private static array $comparison_variants = [];

    /**
     * Appended to this analyzer's feature key for comparison calls, so comparisons are logged and capped apart from
     * the production feature (AIUsageGuard.features.<feature>.compare) and a test round never eats its budget.
     */
    private static string $comparison_feature_suffix = '.compare';

    /**
     * Keys a comparison variant may have; anything else is refused before a call, because a misspelt key (modle)
     * would silently compare the default against itself.
     */
    public const VARIANT_KEYS = [
        'provider', 'model', 'max_tokens', 'temperature', 'thinking', 'effort',
        'context', 'prompt', 'prompt_key', 'config', 'feature',
    ];

    /**
     * Build the prompt for this analyzer type.
     *
     * @param string $content The source content to analyze
     * @param array $context Additional context (e.g., document code, subject)
     * @return string The complete prompt
     */
    abstract protected function buildPrompt(string $content, array $context): string;

    /**
     * Parse the AI response into structured proposals.
     *
     * @param string $response Raw AI response
     * @return array Array of proposal items
     */
    abstract protected function parseResponse(string $response): array;

    /**
     * Get the type name for logging
     */
    abstract protected function getTypeName(): string;

    /**
     * Analyze content and return proposals.
     *
     * @param string $content The content to analyze
     * @param array $context Additional context for the prompt
     * @param string|null $provider AI provider ('anthropic' or 'openai')
     * @return array Array of proposal items
     * @throws \Exception If analysis fails
     */
    public function analyze(string $content, array $context = [], ?string $provider = null): array
    {
        $provider = $provider ?? static::config()->get('default_provider');

        if (empty(trim($content))) {
            return [];
        }

        # Neutralise invalid UTF-8 BEFORE the prompt is built: Guzzle's 'json' option json_encode()s the
        # payload and throws "Malformed UTF-8 characters" on a single bad byte (seen in production 2026-08,
        # form submissions with mangled encodings) - the whole analysis was lost to the fallback.
        # This early pass covers only $content + top-level string context values. The complete guarantee
        # is the recursive pass at the request boundary (AIProviderTrait::anthropicMessagesRequest() and
        # callOpenAI()), which every caller of the trait gets.
        $content = $this->sanitizeUtf8($content);
        $context = array_map(fn($v) => is_string($v) ? $this->sanitizeUtf8($v) : $v, $context);

        $prompt = $this->buildPrompt($content, $context);

        try {
            $response = $this->callProvider($prompt, $provider);
            $proposals = $this->parseResponse($response);

            $this->log(sprintf(
                'Analyzed %s with %s: %d %s proposals generated',
                $context['code'] ?? 'content',
                $provider,
                count($proposals),
                $this->getTypeName()
            ));

            return $proposals;

        } catch (\Exception $e) {
            $this->log("Analysis failed ({$this->getTypeName()}): " . $e->getMessage(), 'error');
            throw $e;
        }
    }

    /**
     * Analyze with every available provider and return a comparison.
     *
     * @deprecated 1.0 use compareVariants(), which this now calls with the default variants (one per available
     *             provider, or config comparison_variants). The result is a superset of the old one: per label
     *             still success, proposals and error, plus the fields compareVariants() documents. Calls are logged
     *             under the comparison feature (<feature>.compare), no longer under the analyzer's own feature.
     * @param string $content The content to analyze
     * @param array $context Additional context for the prompt
     * @return array Results keyed by provider name (or by label, when comparison_variants is configured)
     */
    public function analyzeComparison(string $content, array $context = []): array
    {
        return $this->compareVariants($content, [], $context);
    }

    /**
     * Run the same content through N named variants (provider, model, settings, prompt) and return one result per
     * variant, so prompts, models and providers can be compared on cost, speed and output. Sequential; one variant's
     * failure never stops the others.
     *
     * A variant (label => array, every key optional):
     *  - provider: 'anthropic' | 'openai' (default: config default_provider)
     *  - model: a model id, or for Anthropic 'auto' / 'auto:<family>' (default: the analyzer's config for the provider)
     *  - max_tokens, effort, thinking: as promptPayload() (effort and thinking not sent when unset)
     *  - temperature: a number, or null = not sent even when the analyzer's config sets one
     *  - context: merged over $context for this variant (buildPrompt() can pick a prompt variant from it)
     *  - prompt: a prompt template instead of buildPrompt(): {{content}} and the scalar context values are filled in
     *    (PromptRegistry::fill()); without {{content}} the content is appended after a blank line
     *  - prompt_key: a PromptRegistry key, used as prompt (CMS override included)
     *  - config: overrides of this analyzer's own config for this variant only (Config::withConfig(): gone afterwards,
     *    also when the variant fails)
     *  - feature: usage/cap key (default: this analyzer's feature + comparison_feature_suffix)
     *
     * A result (label => array): variant, provider, model (the id the provider reported; the requested one when
     * nothing was sent), feature, success, proposals (parseResponse()), raw (the reply text), error (message or
     * null), usage (AIResponse::usage(), normalised), cost (estimated euros, AIUsageGuard::estimateUsage()),
     * latency_ms, stop_reason, truncated, refused (over a cap, over max_eur, or a provider refusal), estimated (true
     * in a dry run: usage and cost are an upper bound, nothing was sent). The label is stored as the usage rows'
     * RequestKey, so the log can be read per variant.
     *
     * @param array $variants label => variant; empty = config comparison_variants, else one per available provider
     * @param array $options 'dry_run' (bool: build every prompt and price it, send nothing; input tokens are counted
     *                       as characters / 4 and output as max_tokens, so the figure is a rough upper bound),
     *                       'max_eur' (float: estimated euros this comparison may spend; a variant whose upper-bound
     *                       estimate would cross it is refused before sending), 'on_result' (callable(array $result):
     *                       called after each variant, e.g. to print progress)
     * @return array<string, array> results keyed by variant label, in the order given
     * @throws \InvalidArgumentException on a variant with an unknown key or provider (before anything is sent)
     * @api
     */
    public function compareVariants(string $content, array $variants = [], array $context = [], array $options = []): array
    {
        $variants = $variants ?: $this->defaultComparisonVariants();
        foreach ($variants as $label => $variant) {
            $this->assertValidVariant((string) $label, (array) $variant);
        }

        # The same early UTF-8 pass as analyze(); the request boundary covers the rest of the payload
        $content = $this->sanitizeUtf8($content);
        $context = array_map(fn($v) => is_string($v) ? $this->sanitizeUtf8($v) : $v, $context);

        $dryRun = (bool) ($options['dry_run'] ?? false);
        $maxEur = isset($options['max_eur']) ? (float) $options['max_eur'] : null;
        $onResult = $options['on_result'] ?? null;
        $spent = 0.0;
        $results = [];

        foreach ($variants as $label => $variant) {
            $label = (string) $label;
            $variant = (array) $variant;
            # Config overrides live only inside this closure: Config::withConfig() restores the previous config on
            # return and on a throw, so nothing leaks to the next variant or to the rest of the request
            $result = Config::withConfig(function (MutableConfigCollectionInterface $config) use ($label, $variant, $content, $context, $dryRun, $maxEur, $spent) {
                foreach ((array) ($variant['config'] ?? []) as $key => $value) {
                    $config->set(static::class, (string) $key, $value);
                }
                if (array_key_exists('temperature', $variant)) {
                    # Through config, not the call option: an explicit null must mean "not sent", and the option's
                    # null falls back to config (configuredTemperature())
                    $config->set(static::class, 'temperature', $variant['temperature']);
                }
                return $this->runComparisonVariant($label, $variant, $content, $context, $dryRun, $maxEur, $spent);
            });
            $spent += (float) $result['cost'];
            $results[$label] = $result;
            if (is_callable($onResult)) {
                $onResult($result);
            }
        }

        return $results;
    }

    /**
     * The variants compareVariants() runs when given none: config comparison_variants, else one per available
     * provider with the analyzer's own settings (the old analyzeComparison()).
     */
    protected function defaultComparisonVariants(): array
    {
        $configured = (array) static::config()->get('comparison_variants');
        if ($configured) {
            return $configured;
        }
        $variants = [];
        foreach ($this->getAvailableProviders() as $provider) {
            $variants[$provider] = ['provider' => $provider];
        }
        return $variants;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function assertValidVariant(string $label, array $variant): void
    {
        if ($label === '') {
            throw new \InvalidArgumentException('A comparison variant needs a label');
        }
        $unknown = array_diff(array_keys($variant), self::VARIANT_KEYS);
        if ($unknown) {
            throw new \InvalidArgumentException(sprintf(
                "Comparison variant '%s' has unknown key(s): %s (allowed: %s)",
                $label,
                implode(', ', $unknown),
                implode(', ', self::VARIANT_KEYS)
            ));
        }
        $provider = $variant['provider'] ?? null;
        if ($provider !== null && !in_array($provider, [self::PROVIDER_ANTHROPIC, self::PROVIDER_OPENAI], true)) {
            throw new \InvalidArgumentException("Comparison variant '$label' has unknown provider '$provider'");
        }
    }

    /**
     * One variant of compareVariants(), with its config overrides already in place. Never throws for a failed call:
     * the failure is the variant's result.
     */
    private function runComparisonVariant(string $label, array $variant, string $content, array $context, bool $dryRun, ?float $maxEur, float $spent): array
    {
        $provider = (string) ($variant['provider'] ?? static::config()->get('default_provider'));
        $feature = (string) ($variant['feature'] ?? $this->getAIFeature() . static::config()->get('comparison_feature_suffix'));
        $result = [
            'variant' => $label,
            'provider' => $provider,
            'model' => (string) ($variant['model'] ?? ''),
            'feature' => $feature,
            'success' => false,
            'proposals' => [],
            'raw' => '',
            'error' => null,
            'usage' => AIResponse::normaliseUsage([]),
            'cost' => 0.0,
            'latency_ms' => null,
            'stop_reason' => null,
            'truncated' => false,
            'refused' => false,
            'estimated' => $dryRun,
        ];

        if (trim($content) === '') {
            # As analyze(): nothing to analyse is an empty result, not a call
            $result['success'] = true;
            return $result;
        }

        $guard = AIUsageGuard::singleton();
        try {
            $context = array_replace($context, (array) ($variant['context'] ?? []));
            $prompt = $this->comparisonPrompt($content, $context, $variant);
            $payload = $this->promptPayload($provider, $prompt, array_intersect_key($variant, array_flip(['model', 'max_tokens', 'effort', 'thinking'])));
            $result['model'] = (string) $payload['model'];

            # Upper bound for this variant: prompt characters / 4 in (a rough token count, no API call), the whole
            # output budget out. Used for the dry run and for the max_eur check before sending.
            $maxOut = (int) ($payload['max_tokens'] ?? $payload['max_completion_tokens'] ?? 0);
            $upper = ['input_tokens' => (int) ceil(mb_strlen($prompt) / 4), 'output_tokens' => $maxOut];
            $upperCost = $guard->estimateUsage($upper, $result['model']);

            if ($dryRun) {
                $result['usage'] = AIResponse::normaliseUsage($upper);
                $result['cost'] = $upperCost;
                $result['success'] = true;
                $result['raw'] = $prompt;
                return $result;
            }
            if ($maxEur !== null && $spent + $upperCost > $maxEur) {
                $result['refused'] = true;
                $result['error'] = sprintf('Comparison budget: estimated EUR %.4f spent + up to %.4f for this variant exceeds max_eur %.4f', $spent, $upperCost, $maxEur);
                return $result;
            }
            if (!$this->isProviderEnabled($provider)) {
                throw new AIDisabledException("Provider '$provider' is not enabled or API key is missing");
            }

            # sendRequest(): the same boundary as analyze() (cap before sending, usage row after), the label as the
            # rows' RequestKey, and the reply as an AIResponse with its latency
            $response = $this->sendRequest($provider, $payload, ['feature' => $feature, 'request_key' => $label]);
        } catch (AIBudgetExceededException $e) {
            # Refused by the feature's monthly cap before anything was sent
            $result['refused'] = true;
            $result['error'] = $e->getMessage();
            return $result;
        } catch (\Exception $e) {
            $result['error'] = $e->getMessage();
            $this->log("Comparison variant '$label' failed ({$this->getTypeName()}): " . $e->getMessage(), 'warning');
            return $result;
        }

        $result['model'] = $response->model() ?: $result['model'];
        $result['usage'] = $response->usage();
        $result['cost'] = $guard->estimateUsage($response->usage(), $result['model']);
        $result['latency_ms'] = $response->durationMs();
        $result['stop_reason'] = $response->stopReason();
        $result['truncated'] = $response->isTruncated();
        $result['refused'] = $response->isRefusal();

        try {
            $result['raw'] = $response->text();
            $result['proposals'] = $this->parseResponse($result['raw']);
            $result['success'] = true;
        } catch (\Exception $e) {
            # A reply without text (refusal, or cut off before any text): billed, so usage and cost stay filled in
            $result['error'] = $e->getMessage();
        }

        $this->log(sprintf(
            "Comparison variant '%s' (%s %s): %s, %d %s proposals, EUR %.5f",
            $label,
            $provider,
            $result['model'],
            $result['success'] ? 'ok' : 'failed',
            count($result['proposals']),
            $this->getTypeName(),
            $result['cost']
        ));
        return $result;
    }

    /**
     * The prompt of one comparison variant: its prompt / prompt_key template filled in, else buildPrompt().
     */
    protected function comparisonPrompt(string $content, array $context, array $variant): string
    {
        $registry = PromptRegistry::singleton();
        if (!empty($variant['prompt_key'])) {
            $template = $registry->textFor((string) $variant['prompt_key']);
        } elseif (isset($variant['prompt'])) {
            $template = (string) $variant['prompt'];
        } else {
            return $this->buildPrompt($content, $context);
        }
        $vars = ['content' => $content] + array_filter($context, fn($v) => is_scalar($v));
        $prompt = $registry->fill($template, $vars);
        # A template without {{content}} is an instruction; the content follows it
        if (!preg_match('/\{\{\s*content\s*\}\}/', $template)) {
            $prompt = rtrim($prompt) . "\n\n" . $content;
        }
        return $prompt;
    }

    /**
     * Check if any provider is enabled
     */
    public function isEnabled(): bool
    {
        return $this->isProviderEnabled(self::PROVIDER_ANTHROPIC)
            || $this->isProviderEnabled(self::PROVIDER_OPENAI);
    }

    /**
     * Parse JSON response, handling markdown code blocks
     *
     * @api
     */
    protected function parseJsonResponse(string $response): ?array
    {
        # Clean up response - remove markdown code blocks if present
        $response = trim($response);
        $response = preg_replace('/^```json?\s*/i', '', $response);
        $response = preg_replace('/\s*```$/i', '', $response);
        $response = trim($response);

        $decoded = json_decode($response, true);

        if (!is_array($decoded)) {
            $this->log("Failed to parse AI response as JSON: " . substr($response, 0, 500), 'warning');
            return null;
        }

        return $decoded;
    }

    /**
     * Log a message
     */
    protected function log(string $message, string $level = 'info'): void
    {
        try {
            $logger = Injector::inst()->get(LoggerInterface::class);
            $logger->$level("[" . static::class . "] $message");
        } catch (\Exception $e) {
            # Silently fail if logger not available
        }
    }
}
