<?php

namespace Restruct\AI\Tests\Markdown;

use Restruct\AI\Markdown\HtmlToMarkdown;
use SilverStripe\Dev\SapphireTest;

/**
 * The converter's own clean-up on top of league/html-to-markdown. No CMS needed.
 */
class HtmlToMarkdownTest extends SapphireTest
{
    public function testEntitiesAreDecodedExceptAngleBrackets(): void
    {
        $md = HtmlToMarkdown::create()->convert(
            '<p>A &amp; B <a href="/x">Startdata &amp; locaties</a> &euro; 5 &#8211; &lt;tag&gt;</p>'
        );
        $this->assertStringContainsString('A & B', $md);
        $this->assertStringContainsString('[Startdata & locaties](/x)', $md);
        $this->assertStringContainsString("\u{20AC} 5 \u{2013}", $md);
        # Literal angle brackets in text stay encoded, so they never become HTML in a Markdown renderer
        $this->assertStringContainsString('&lt;tag&gt;', $md);
        $this->assertStringNotContainsString('&amp;', $md);
    }

    public function testDoubleEncodedEntityIsDecodedOnce(): void
    {
        $this->assertSame('&amp; once', HtmlToMarkdown::create()->convert('<p>&amp;amp; once</p>'));
    }

    public function testEmptyHeadingsAreDropped(): void
    {
        $md = HtmlToMarkdown::create()->convert('<h2>Real</h2><p>Text</p><h3></h3><p>More</p><h4><svg></svg></h4>');
        $this->assertStringContainsString('## Real', $md);
        $this->assertDoesNotMatchRegularExpression('/^#+\s*$/m', $md);
        $this->assertStringContainsString("Text\n\nMore", $md);
    }
}
