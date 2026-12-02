<?php

namespace Restruct\AI\Markdown;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;

/**
 * On SiteTree: <link rel="alternate" type="text/markdown" href="<page>.md"> in the page head, for pages that
 * actually serve a .md (PageMarkdown::alternateLink() decides). Through MetaComponents, so it lands wherever
 * the theme prints $MetaTags.
 *
 * @extends Extension<SiteTree>
 */
class MarkdownAlternateExtension extends Extension
{
    # SS5 hook name
    public function MetaComponents(array &$tags): void
    {
        $this->addAlternate($tags);
    }

    # SS6 renamed the hook
    public function updateMetaComponents(array &$tags): void
    {
        $this->addAlternate($tags);
    }

    private function addAlternate(array &$tags): void
    {
        $link = PageMarkdown::singleton()->alternateLink($this->getOwner());
        if ($link === null) {
            return;
        }
        $tags['aiMarkdownAlternate'] = [
            'tag' => 'link',
            'attributes' => ['rel' => 'alternate', 'type' => 'text/markdown', 'href' => $link],
        ];
    }
}
