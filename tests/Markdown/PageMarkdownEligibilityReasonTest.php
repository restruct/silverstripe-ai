<?php

namespace Restruct\AI\Tests\Markdown;

use Restruct\AI\Markdown\PageMarkdown;
use Restruct\AI\Tests\Stub\TestMarkdownExtension;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\InheritedPermissions;

/**
 * PageMarkdown::eligibilityReason() (1.3.0): names the first check a page fails, and isEligible() agrees with it.
 */
class PageMarkdownEligibilityReasonTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        # Pages need silverstripe/cms, which this module only suggests (see PageMarkdownTest)
        if (!class_exists(SiteTree::class)) {
            $this->markTestSkipped('silverstripe/cms is not installed: the Markdown pages and llms.txt need it');
        }
    }

    private function livePage(string $segment, array $extra = [], string $class = SiteTree::class): SiteTree
    {
        $page = $class::create(['Title' => ucfirst($segment), 'URLSegment' => $segment, 'Content' => '<p>x</p>'] + $extra);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    /**
     * The reason as the indexer and the .md route get it: on the live stage, as no member.
     */
    private function reasonFor(SiteTree $page): ?string
    {
        $markdown = PageMarkdown::singleton();
        return $markdown->asAnonymousLive(fn() => $markdown->eligibilityReason(SiteTree::get()->byID($page->ID)));
    }

    private function eligible(SiteTree $page): bool
    {
        $markdown = PageMarkdown::singleton();
        return $markdown->asAnonymousLive(fn() => $markdown->isEligible(SiteTree::get()->byID($page->ID)));
    }

    public function testEachBuiltInCheckHasItsOwnReason(): void
    {
        $cases = [
            [$this->livePage('shown'), null],
            [$this->livePage('hidden', ['ShowInSearch' => 0]), PageMarkdown::INELIGIBLE_NOT_IN_SEARCH],
            [$this->livePage('members', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]), PageMarkdown::INELIGIBLE_NOT_VIEWABLE],
            [$this->livePage('go', ['ExternalURL' => 'https://example.com', 'RedirectionType' => 'External'], RedirectorPage::class), PageMarkdown::INELIGIBLE_EXCLUDED_CLASS],
        ];
        foreach ($cases as [$page, $reason]) {
            $this->assertSame($reason, $this->reasonFor($page), $page->URLSegment);
            # isEligible() is unchanged: true exactly when there is no reason
            $this->assertSame($reason === null, $this->eligible($page), $page->URLSegment);
        }
    }

    public function testTheFirstFailingCheckWins(): void
    {
        # An excluded class that is also hidden from search: the class check comes first
        $page = $this->livePage('go-hidden', ['ShowInSearch' => 0, 'ExternalURL' => 'https://example.com', 'RedirectionType' => 'External'], RedirectorPage::class);
        $this->assertSame(PageMarkdown::INELIGIBLE_EXCLUDED_CLASS, $this->reasonFor($page));
        # Hidden from search and members-only: "Show in search" comes before canView()
        $page = $this->livePage('hidden-members', ['ShowInSearch' => 0, 'CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $this->assertSame(PageMarkdown::INELIGIBLE_NOT_IN_SEARCH, $this->reasonFor($page));
    }

    public function testTheHookHasItsOwnReasonAndCannotWiden(): void
    {
        PageMarkdown::add_extension(TestMarkdownExtension::class);
        try {
            $this->assertSame(PageMarkdown::INELIGIBLE_HOOK, $this->reasonFor($this->livePage('skip-me')));
            $this->assertNull($this->reasonFor($this->livePage('kept')));
            # The extension sets eligible = true here, but canView() refused first
            $members = $this->livePage('members', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
            $this->assertSame(PageMarkdown::INELIGIBLE_NOT_VIEWABLE, $this->reasonFor($members));
        } finally {
            PageMarkdown::remove_extension(TestMarkdownExtension::class);
        }
    }
}
