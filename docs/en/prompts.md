# Prompts

`Restruct\AI\Prompt\PromptRegistry` holds named prompts with a default in YAML (or code) and an optional override
that editors set in the CMS, with a history of every change.

## Registering a prompt

```yaml
Restruct\AI\Prompt\PromptRegistry:
  prompts:
    ticket.classify:
      title: 'Classify a ticket'
      body: |
        Classify this support ticket for the product {{product}}.
        Reply with JSON {"labels": [...]}.

        {{ticket}}
```

Keys are free text up to 100 characters; a dotted `feature.purpose` scheme keeps the CMS list readable.

The title is stored as written in config. The CMS shows it translated when your module's lang files have the key
`Title_<key>` under `Restruct\AI\Prompt\PromptRegistry`, with the dots in the key as underscores (1.2.0). The
database keeps the config title, so the sync does not rewrite it per locale:

```yaml
nl:
  Restruct\AI\Prompt\PromptRegistry:
    Title_ticket_classify: 'Een ticket indelen'
```

## Using it

```php
use Restruct\AI\Prompt\PromptRegistry;

$prompt = PromptRegistry::singleton()->render('ticket.classify', ['ticket' => $text, 'product' => 'Mixer']);
```

| Method | Returns |
|---|---|
| `render($key, $vars = [], $default = null)` | `textFor()` with the placeholders filled in |
| `textFor($key, $default = null)` | the CMS override if one is set, else the registered default, else `$default`; throws `\InvalidArgumentException` when there is none of the three |
| `defaultFor($key)` | the registered default (`''` when none) |
| `fill($text, $vars)` | fills `{{name}}` placeholders (names of letters, digits, `_`, `.`, `-`; spaces inside the braces allowed); values are cast to string; an unknown placeholder stays as it is |
| `prompts()` | every registered prompt: the YAML ones plus those of the providers |

Passing `$default` at the call site lets code use a prompt that YAML does not register; it is then not listed in
the CMS.

## Editing in the CMS

On `dev/build` every registered key gets an `AIPrompt` row (empty body), and titles are kept in sync, so editors
see every prompt there is. Editors cannot create or delete rows.

Under **AI > AI prompts**, members with the permission `AI_EDIT_PROMPTS` ("Edit AI prompts") see each prompt's key,
title, the default text from code, and an override field with a "reason for this change" field.

- An override is in use on the next call: there is no draft or publish step.
- Every save is kept as a version (Versioned without stages); the history grid shows version, date, reason and an
  excerpt, so it reads as a changelog.
- **Reset to the default:** empty the override and save. An empty override means the default is used (the history
  keeps the old text).
- After a module upgrade changes a default, an overridden prompt keeps its override. Compare it with the new
  default shown on the same screen.

## Prompts that follow from other config: `PromptProvider`

When the keys depend on other config (one prompt per configured item and language), a class implements
`Restruct\AI\Prompt\PromptProvider` and is listed as a provider:

```php
use Restruct\AI\Prompt\PromptProvider;
use SilverStripe\Core\Config\Configurable;

class CannedReplies implements PromptProvider
{
    use Configurable;

    private static array $replies = [];   # key => text, set in YAML

    public function providedPrompts(): array
    {
        $prompts = [];
        foreach ((array) static::config()->get('replies') as $key => $text) {
            $prompts["canned.$key"] = ['title' => "Canned reply: $key", 'body' => $text];
        }
        return $prompts;
    }
}
```

```yaml
Restruct\AI\Prompt\PromptRegistry:
  providers:
    - App\AI\CannedReplies     # an Injector service name
```

- `providedPrompts()` returns `key => ['title' => ..., 'body' => ...]`, as under `prompts`. It must not render
  prompts itself (the registry calls it while looking up defaults).
- A key also set under `prompts` takes the YAML entry.
- A provider that cannot be built, or is not a `PromptProvider`, adds nothing; it never breaks a render.
- Its prompts get `AIPrompt` rows on `dev/build` and are editable like any other.

## Extending the edit form

`AIPrompt::getCMSFields()` calls `updateCMSFields(FieldList $fields)` (see [Extension hooks](hooks.md)).
