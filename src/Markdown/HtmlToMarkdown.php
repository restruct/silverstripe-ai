<?php

namespace Restruct\AI\Markdown;

use League\HTMLToMarkdown\HtmlConverter;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;

/**
 * HTML -> Markdown for content that goes to a model or to an AI crawler (the .md page variants, llms.txt, and
 * later the site search index). One converter so every consumer sees the same text.
 */
class HtmlToMarkdown
{
    use Injectable;
    use Configurable;

    /**
     * Elements dropped with their content: never useful as text.
     */
    private static string $remove_nodes = 'script style noscript iframe form button svg template';

    public function convert(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $converter = new HtmlConverter([
            'header_style' => 'atx',
            # Unknown tags (div, span, figure, ...) are unwrapped, their text kept
            'strip_tags' => true,
            'remove_nodes' => (string) static::config()->get('remove_nodes'),
            'hard_break' => true,
            'strip_placeholder_links' => true,
        ]);
        $markdown = $converter->convert($html);
        # The converter writes text back through DOM serialisation, so entities stay encoded ("Startdata &amp;
        # locaties"; seen on a real site 2026-11-23). Decode them for readers and for search, except &lt; / &gt;:
        # a decoded "<tag>" would turn page TEXT into raw HTML for whatever renders this Markdown
        $markdown = preg_replace_callback(
            '/&(?!lt;|gt;)(#[0-9]+|#x[0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/',
            fn(array $m) => html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $markdown
        );
        # An empty heading element (<h3></h3>, or one whose only content was stripped) leaves a bare "###" line
        $markdown = preg_replace('/^[ \t]{0,3}#{1,6}[ \t]*$/m', '', $markdown);
        # Tidy what unwrapped layout markup leaves behind
        $markdown = preg_replace("/[ \t]+\n/", "\n", $markdown);
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);
        return trim((string) $markdown);
    }
}
