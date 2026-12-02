<?php

namespace Restruct\AI\Tests\Stub;

use Restruct\AI\Markdown\PageMarkdown;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * Exposes the template rendering step, so a test can tell "rendered" from "fell back to Content".
 */
class TestPageMarkdown extends PageMarkdown implements TestOnly
{
    # Simulates a page whose rendering fails or is refused, so markdownFor() takes the Content fallback
    public bool $failRender = false;

    public function renderForTest(SiteTree $page): ?string
    {
        return $this->renderPage($page);
    }

    protected function renderPage(SiteTree $page): ?string
    {
        return $this->failRender ? null : parent::renderPage($page);
    }
}
