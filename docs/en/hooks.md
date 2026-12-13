# Extension hooks

Every `extend()` call in this package. Add an `Extension` to the class in YAML:

```yaml
Restruct\AI\Markdown\PageMarkdown:
  extensions:
    - App\AI\MarkdownTweaks
```

| Class | Hook | When | Use |
|---|---|---|---|
| `PageMarkdown` | `updateIsEligible(&$eligible, $page)` | for a page that passed every built-in check (published, anonymous may view, "Show in search" on, not an excluded class) | leave out a page type or section. Only reached for pages an anonymous visitor may view, so it can narrow what is served, never widen it |
| `PageMarkdown` | `updateAIMarkdownHtml(&$html, $page)` | on the page's in-page HTML, before `ignore_selectors` and conversion | adjust or replace the HTML |
| `PageMarkdown` | `updateAIMarkdown(&$markdown, $page)` | on the finished Markdown, `Source:` line included | add front matter or a footer line |
| `PageMarkdown` | `updateLlmsTxtSections(&$sections)` | before `/llms.txt` is assembled; `$sections` is `title => [lines]`, starting with `'Pages'` | add a section (e.g. a catalogue), reorder, or remove one. A section with no lines is left out |
| `AIPrompt` | `updateCMSFields($fields)` | at the end of `getCMSFields()` | the usual form hook for the prompt edit form |

`updateIsEligible` also decides what `llmsTxt()`, `alternateLink()` and `findPage()` return, since they all ask
`isEligible()`. A page this hook leaves out gets the reason `INELIGIBLE_HOOK` from `eligibilityReason()` (1.3.0).
`markdownFor()` runs its hooks on the live stage as no member.

Example:

```php
use SilverStripe\Core\Extension;

class MarkdownTweaks extends Extension
{
    public function updateIsEligible(bool &$eligible, $page): void
    {
        # Landing pages for campaigns are not content
        if ($page instanceof \App\Page\CampaignPage) {
            $eligible = false;
        }
    }

    public function updateLlmsTxtSections(array &$sections): void
    {
        $sections['Docs'] = ['- [API reference](https://example.org/api.md): the public API'];
    }
}
```

There are no hooks in the provider layer: the request boundary is deliberately the same for every caller. To change
what is sent, build the payload yourself and use `sendRequest()` (see [Provider layer](provider-layer.md)).

The `bin/` scripts have one hook of their own, by config rather than `extend()`: `CliBootstrap.boot_hooks` (see
[Comparing](comparing.md), "Your own command-line script").
