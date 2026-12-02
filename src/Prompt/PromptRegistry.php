<?php

namespace Restruct\AI\Prompt;

use Restruct\AI\Model\AIPrompt;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * Named prompts with a default in code/YAML and an optional CMS override (AIPrompt, versioned).
 *
 * Register defaults in YAML:
 *
 *   Restruct\AI\Prompt\PromptRegistry:
 *     prompts:
 *       my_feature.classify:
 *         title: 'Classify a message'
 *         body: "Classify this message: {{message}}"
 *
 * or pass the default at the call site: render('my_feature.classify', ['message' => $m], $defaultText).
 * Placeholders are {{name}}; values are cast to string; unknown placeholders stay as they are.
 */
class PromptRegistry
{
    use Injectable;
    use Configurable;

    /**
     * key => ['title' => ..., 'body' => ...]
     */
    private static array $prompts = [];

    /**
     * Classes (Injector service names) implementing PromptProvider whose prompts are registered as well, for keys
     * that follow from other config (e.g. a site assistant's configured fixed replies, since 2026-11-26). The YAML
     * prompts win on a shared key.
     */
    private static array $providers = [];

    public function render(string $key, array $vars = [], ?string $default = null): string
    {
        return $this->fill($this->textFor($key, $default), $vars);
    }

    /**
     * The text in use: CMS override if one is set, else the registered default, else $default.
     */
    public function textFor(string $key, ?string $default = null): string
    {
        $override = AIPrompt::get()->filter('Key', $key)->first();
        if ($override && trim((string) $override->Body) !== '') {
            return (string) $override->Body;
        }
        $registered = $this->defaultFor($key);
        if ($registered === '' && $default === null) {
            throw new \InvalidArgumentException("No prompt registered or passed for key '{$key}'");
        }
        return $registered !== '' ? $registered : (string) $default;
    }

    public function defaultFor(string $key): string
    {
        # Since 2026-11-26 including the providers' prompts (prompts())
        return (string) ($this->prompts()[$key]['body'] ?? '');
    }

    /**
     * Every registered prompt: PromptRegistry.prompts, plus those of the configured providers for keys the YAML
     * does not set. A provider that fails or is not a PromptProvider adds nothing (never breaks a render).
     */
    public function prompts(): array
    {
        $prompts = (array) static::config()->get('prompts');
        foreach ((array) static::config()->get('providers') as $service) {
            try {
                $provider = Injector::inst()->get((string) $service);
            } catch (\Throwable $e) {
                continue;
            }
            if ($provider instanceof PromptProvider) {
                # + keeps the YAML entry on a shared key
                $prompts += (array) $provider->providedPrompts();
            }
        }
        return $prompts;
    }

    public function fill(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', function ($m) use ($vars) {
            return array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0];
        }, $text);
    }

    /**
     * One AIPrompt row per registered key (empty Body), so the CMS lists every prompt; titles kept in sync.
     */
    public function ensureRecords(): void
    {
        # The providers' prompts get rows too, so editors can override them (e.g. a site assistant's fixed replies)
        foreach ($this->prompts() as $key => $def) {
            $title = (string) ($def['title'] ?? $key);
            $record = AIPrompt::get()->filter('Key', $key)->first();
            if (!$record) {
                AIPrompt::create(['Key' => $key, 'Title' => $title])->write();
            } elseif ($record->Title !== $title) {
                $record->Title = $title;
                $record->write();
            }
        }
    }
}
