<?php

namespace Restruct\AI\Prompt;

/**
 * A class that registers prompts of its own with PromptRegistry, next to the YAML ones (PromptRegistry.providers).
 *
 * For prompts whose keys follow from other config, e.g. a site assistant's fixed replies: one prompt per configured
 * reply and language, so each is CMS-editable like any registered prompt without the project repeating every key
 * under PromptRegistry.prompts. A key that is also in PromptRegistry.prompts takes the YAML entry.
 */
interface PromptProvider
{
    /**
     * key => ['title' => ..., 'body' => ...], as in PromptRegistry.prompts. Must not render prompts itself
     * (PromptRegistry calls this from defaultFor()).
     */
    public function providedPrompts(): array;
}
