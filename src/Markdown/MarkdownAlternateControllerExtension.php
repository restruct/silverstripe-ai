<?php

namespace Restruct\AI\Markdown;

use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;

/**
 * On ContentController: a `Link: <<page>.md>; rel="alternate"; type="text/markdown"` response header, the same
 * pointer as the head tag for clients that only read headers. Added after init, so a page whose init redirects
 * or denies sends nothing extra.
 *
 * @extends Extension<ContentController>
 */
class MarkdownAlternateControllerExtension extends Extension
{
    public function onAfterInit(): void
    {
        $controller = $this->getOwner();
        $page = $controller->data();
        if (!$page instanceof SiteTree || !$page->isInDB()) {
            return;
        }
        $link = PageMarkdown::singleton()->alternateLink($page);
        if ($link === null) {
            return;
        }
        $response = $controller->getResponse();
        $value = sprintf('<%s>; rel="alternate"; type="text/markdown"', $link);
        # Keep a Link header other code already set (preload hints and the like)
        $existing = $response->getHeader('Link');
        $response->addHeader('Link', $existing ? $existing . ', ' . $value : $value);
    }
}
