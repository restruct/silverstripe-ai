<?php

namespace Restruct\AI\Tests\Stub;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Exercises PageMarkdown's extension hooks: drops one page, tries (and must fail) to widen access, appends a line.
 */
class TestMarkdownExtension extends Extension implements TestOnly
{
    public function updateIsEligible(bool &$eligible, $page): void
    {
        # Narrowing works; setting true here must not open a page anonymous visitors may not view
        $eligible = $page->URLSegment !== 'skip-me';
    }

    public function updateAIMarkdown(string &$markdown, $page): void
    {
        $markdown .= "Footer from extension\n";
    }
}
