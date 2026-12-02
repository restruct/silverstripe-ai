<?php

namespace Restruct\AI\Tests\Markdown;

use Restruct\AI\Markdown\HtmlToMarkdown;
use Restruct\AI\Tests\Stub\TestMdController;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\BasicAuth;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\SiteConfig\SiteConfig;

class PageMarkdownTest extends FunctionalTest
{
    protected $usesDatabase = true;

    private function page(string $title, string $segment, string $content, array $extra = [], bool $publish = true): SiteTree
    {
        $page = SiteTree::create(['Title' => $title, 'URLSegment' => $segment, 'Content' => $content] + $extra);
        $page->write();
        if ($publish) {
            $page->publishRecursive();
        }
        return $page;
    }

    protected function setUp(): void
    {
        parent::setUp();
        # Pages need silverstripe/cms, which this module only suggests; the CI job without it runs the rest of the
        # suite and reports these as skipped (with this reason) instead of erroring
        if (!class_exists(SiteTree::class)) {
            $this->markTestSkipped('silverstripe/cms is not installed: the Markdown pages and llms.txt need it');
        }
        # Off by default; these tests are about what it does once a site switches it on
        \Restruct\AI\Control\MarkdownMiddleware::config()->set('enabled', true);
        # The llms.txt cache outlives the test DB
        Injector::inst()->get(\Psr\SimpleCache\CacheInterface::class . '.aiMarkdown')->clear();
        $config = SiteConfig::current_site_config();
        $config->Title = 'Test site';
        $config->Tagline = 'Short summary';
        $config->write();
    }

    public function testConverter(): void
    {
        $md = HtmlToMarkdown::singleton()->convert('<div><h2>Head</h2><p>Some <strong>bold</strong> and a <a href="/x">link</a>.</p><script>alert(1)</script><ul><li>one</li></ul></div>');
        $this->assertSame("## Head\n\nSome **bold** and a [link](/x).\n\n- one", $md);
    }

    public function testPublishedPageIsServedAsMarkdown(): void
    {
        $this->page('About us', 'about-us', '<p>We <em>teach</em>.</p>', ['MetaDescription' => 'Who we are']);

        $response = $this->get('about-us.md');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/markdown', $response->getHeader('Content-Type'));
        # Rendered through a template: no module heading (the Layout carries its own h1; 2026-11-11)
        $this->assertStringStartsWith('Source: ', $response->getBody());
        $this->assertStringContainsString('We *teach*.', $response->getBody());
        $this->assertSame('noindex', $response->getHeader('X-Robots-Tag'));

        # The plain URL still renders the page as usual
        $this->assertStringNotContainsString('Source: ', $this->get('about-us')->getBody());
    }

    public function testDraftOnlyChangesAreNotServed(): void
    {
        $page = $this->page('Public', 'public', '<p>Live text</p>');
        $page->Content = '<p>Draft secret</p>';
        $page->write();

        $body = $this->get('public.md')->getBody();
        $this->assertStringContainsString('Live text', $body);
        $this->assertStringNotContainsString('Draft secret', $body);
    }

    public function testIneligiblePagesFallThroughTo404(): void
    {
        $this->page('Unpublished', 'unpublished', '<p>x</p>', [], false);
        $this->page('Members', 'members', '<p>x</p>', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $this->page('Hidden', 'hidden', '<p>x</p>', ['ShowInSearch' => 0]);
        $redirect = RedirectorPage::create(['Title' => 'Go', 'URLSegment' => 'go', 'ExternalURL' => 'https://example.com', 'RedirectionType' => 'External']);
        $redirect->write();
        $redirect->publishRecursive();

        # A live page that may not be read as .md: plain 404, never the page's HTML under .md
        foreach (['members.md', 'hidden.md', 'go.md'] as $url) {
            $response = $this->get($url);
            $this->assertSame(404, $response->getStatusCode(), $url);
            $this->assertSame('Not found', $response->getBody(), $url);
        }
        # No live page at all: normal routing, which ends in the site's own 404
        foreach (['unpublished.md', 'nothing-here.md'] as $url) {
            $response = $this->get($url);
            $this->assertSame(404, $response->getStatusCode(), $url);
            $this->assertStringNotContainsString('<p>x</p>', (string) $response->getBody(), $url);
        }
    }

    public function testLoggedInEditorStillOnlyGetsAnonymousView(): void
    {
        $this->page('Members', 'members', '<p>members only</p>', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $this->logInWithPermission('ADMIN');
        $response = $this->get('members.md');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('members only', (string) $response->getBody());
    }

    public function testLlmsTxt(): void
    {
        $parent = $this->page('Courses', 'courses', '<p>x</p>', ['MetaDescription' => 'All courses']);
        $this->page('Baking', 'baking', '<p>x</p>', ['ParentID' => $parent->ID]);
        $this->page('Members', 'members', '<p>x</p>', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);

        $response = $this->get('llms.txt');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/plain', $response->getHeader('Content-Type'));
        $body = $response->getBody();
        $this->assertStringStartsWith("# Test site\n\n> Short summary\n\n## Pages\n", $body);
        $this->assertMatchesRegularExpression('#- \[Courses\]\(http[^)]*/courses\.md\): All courses#', $body);
        $this->assertMatchesRegularExpression('#- \[Baking\]\(http[^)]*/courses/baking\.md\)#', $body);
        $this->assertStringNotContainsString('Members', $body);
        # Listed links resolve
        $this->assertSame(200, $this->get('courses/baking.md')->getStatusCode());
    }

    public function testNonPageRouteWithMdExtensionStillReachesItsController(): void
    {
        # In FRONT of the CMS catch-all rule; merge() appends behind it, where it would never match
        Director::config()->set('rules', ['verifymd' => TestMdController::class] + (array) Director::config()->get('rules'));
        $this->assertSame('CONTROLLER-OUTPUT', $this->get('verifymd')->getBody(), 'control: the route is live');
        $response = $this->get('verifymd.md');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('CONTROLLER-OUTPUT', $response->getBody());
    }

    public function testMiddlewareRunsAfterTheCoreSecurityMiddlewares(): void
    {
        $names = array_keys(Injector::inst()->get(Director::class)->getMiddlewares());
        $own = array_search('AIMarkdownMiddleware', $names, true);
        $this->assertNotFalse($own);
        foreach (['AllowedHostsMiddleware', 'SessionMiddleware', 'HTTPCacheControleMiddleware', 'BasicAuthMiddleware'] as $core) {
            $index = array_search($core, $names, true);
            if ($index !== false) {
                $this->assertGreaterThan($index, $own, "AIMarkdownMiddleware must run after {$core}");
            }
        }
        $this->assertContains('BasicAuthMiddleware', $names, 'control: the core list was read');
    }

    public function testBasicAuthProtectsMarkdownToo(): void
    {
        $this->page('About us', 'about-us', '<p>Secret staging text</p>');
        BasicAuth::config()->set('ignore_cli', false);
        BasicAuth::protect_entire_site(true);
        try {
            foreach (['about-us', 'about-us.md', 'llms.txt'] as $url) {
                $response = $this->get($url);
                $this->assertSame(401, $response->getStatusCode(), $url);
                $this->assertStringNotContainsString('Secret staging text', (string) $response->getBody(), $url);
            }
        } finally {
            BasicAuth::protect_entire_site(false);
        }
    }

    public function testLlmsTxtIsCachedForAWhileAndSendsCacheHeader(): void
    {
        $this->page('First', 'first', '<p>x</p>');
        $response = $this->get('llms.txt');
        # A flushed run (phpunit '' flush=1) gets no-cache from FlushMiddleware at a higher forcing level than
        # ours, so the header is only observable in a run without flush - run this test without flush too
        $kernel = Injector::inst()->get(\SilverStripe\Core\Kernel::class);
        if (!(method_exists($kernel, 'isFlushed') && $kernel->isFlushed())) {
            $this->assertStringContainsString('max-age=3600', (string) $response->getHeader('Cache-Control'));
            $this->assertStringContainsString('public', (string) $response->getHeader('Cache-Control'));
        }
        $this->assertStringNotContainsString('Second', $response->getBody());

        # Served from cache until it expires (time-based); a fresh build includes the new page
        $this->page('Second', 'second', '<p>x</p>');
        $this->assertStringNotContainsString('[Second]', $this->get('llms.txt')->getBody());
        Injector::inst()->get(\Psr\SimpleCache\CacheInterface::class . '.aiMarkdown')->clear();
        $this->assertStringContainsString('[Second]', $this->get('llms.txt')->getBody());
    }

    public function testLlmsTxtStopsAtTheConfiguredMaximum(): void
    {
        foreach (range(1, 5) as $i) {
            $this->page("Page {$i}", "page-{$i}", '<p>x</p>');
        }
        \Restruct\AI\Markdown\PageMarkdown::config()->set('llms_max_pages', 3);
        $this->assertSame(3, substr_count($this->get('llms.txt')->getBody(), '- ['));
    }

    public function testOffByDefault(): void
    {
        \Restruct\AI\Control\MarkdownMiddleware::config()->set('enabled', false);
        $this->page('About us', 'about-us', '<p>x</p>');
        $this->assertNotSame('text/markdown; charset=utf-8', $this->get('about-us.md')->getHeader('Content-Type'));
        $this->assertStringNotContainsString('## Pages', (string) $this->get('llms.txt')->getBody());
        $shipped = (new \ReflectionProperty(\Restruct\AI\Control\MarkdownMiddleware::class, 'enabled'))->getDefaultValue();
        $this->assertFalse($shipped, 'the module ships with the endpoints off');
    }

    public function testPageIsRenderedThroughItsTemplateNotTheContentFallback(): void
    {
        $logger = new \Restruct\AI\Tests\Stub\TestLogger();
        Injector::inst()->registerService($logger, \Psr\Log\LoggerInterface::class);
        $page = $this->page('Rendered', 'rendered', '<p>Body text here</p>');

        $html = \SilverStripe\Versioned\Versioned::withVersionedMode(function () use ($page) {
            \SilverStripe\Versioned\Versioned::set_stage(\SilverStripe\Versioned\Versioned::LIVE);
            return (new \Restruct\AI\Tests\Stub\TestPageMarkdown())->renderForTest($page);
        });
        $this->assertNotNull($html, 'rendering succeeded: ' . implode(' | ', array_column($logger->records, 'message')));
        $this->assertStringContainsString('Body text here', $html);
        # A template render is more than the bare Content field
        $this->assertGreaterThan(strlen('<p>Body text here</p>'), strlen(trim($html)));
        $this->assertSame([], $logger->messagesAt(\Psr\Log\LogLevel::WARNING));
    }

    public function testNarrowingMarkers(): void
    {
        $md = \Restruct\AI\Markdown\PageMarkdown::singleton();
        $page = '<html><body><header>Site menu</header><main><h1>Title</h1><div data-ai-ignore>Share bar</div>'
            . '<p>Real text</p><div v-if="open">{{ vue }}</div></main><footer>Footer</footer></body></html>';
        $out = $md->narrow($page);
        $this->assertStringContainsString('Real text', $out);
        foreach (['Site menu', 'Footer', 'Share bar', '{{ vue }}'] as $gone) {
            $this->assertStringNotContainsString($gone, $out, $gone);
        }

        # A Layout fragment without chrome is kept whole
        $this->assertStringContainsString('<p>a</p>', $md->narrow('<article><p>a</p></article>'));
    }

    public function testHeadingOnlyWhereNoTemplateCarriesTheTitle(): void
    {
        $this->page('About us', 'about-us', '<p>We teach.</p>', ['MetaDescription' => 'Who we are']);

        $page = SiteTree::get()->filter('URLSegment', 'about-us')->first();

        # Template render: the page's own h1 carries the title, no module heading
        $this->assertStringStartsWith('Source: ', \Restruct\AI\Markdown\PageMarkdown::singleton()->markdownFor($page));

        # Content fallback (rendering refused or failed): nothing else carries the title, so the module adds it
        $fallback = new \Restruct\AI\Tests\Stub\TestPageMarkdown();
        $fallback->failRender = true;
        $this->assertStringStartsWith("# About us\n\n> Who we are\n\nSource: ", $fallback->markdownFor($page));
    }

    public function testThemeRootTemplateWrapsTheLayout(): void
    {
        \SilverStripe\View\SSViewer::set_themes(['restruct/silverstripe-ai:tests/templates', '$default']);
        $this->page('Rooted', 'rooted', '<p>Body text</p>');

        $body = $this->get('rooted.md')->getBody();
        # The root template's own markup, and the Layout it includes, with the page's fields
        $this->assertStringContainsString('# Root: Rooted', $body);
        $this->assertStringContainsString('Layout marker', $body);
        $this->assertStringContainsString('Body text', $body);
    }

    public function testIgnoreSelectorsDropElementsSiteWide(): void
    {
        $md = \Restruct\AI\Markdown\PageMarkdown::singleton();
        $this->assertSame("//i[contains(concat(' ', normalize-space(@class), ' '), ' material-icons ')]", $md->selectorToXPath('i.material-icons'));
        $this->assertSame("//*[@id='share']", $md->selectorToXPath('#share'));
        $this->assertSame("//*[@role='presentation']", $md->selectorToXPath('[role="presentation"]'));
        $this->assertSame('//aside', $md->selectorToXPath('//aside'));
        $this->assertNull($md->selectorToXPath('main > p'), 'combinators are not supported');

        $logger = new \Restruct\AI\Tests\Stub\TestLogger();
        Injector::inst()->registerService($logger, \Psr\Log\LoggerInterface::class);
        # A project appends to the defaults in its own YAML
        \Restruct\AI\Markdown\PageMarkdown::config()->merge('ignore_selectors', ['.material-icons', 'main > p']);

        $out = $md->narrow('<article><p><i class="material-icons big">payment</i> Price</p><i class="material-icons-not">kept</i>'
            . '<p data-ai-ignore>gone</p><p v-else-if="x">{{ y }}</p></article>');
        $this->assertStringContainsString('Price', $out);
        $this->assertStringContainsString('kept', $out, 'a class is matched as a whole word');
        foreach (['payment', 'gone', '{{ y }}'] as $gone) {
            $this->assertStringNotContainsString($gone, $out, $gone);
        }
        # The unsupported entry is reported and skipped, the rest still applies
        $this->assertCount(1, $logger->messagesAt(\Psr\Log\LogLevel::ERROR));
    }

    public function testExtensionHooksNarrowEligibilityAndAdjustTheResult(): void
    {
        \Restruct\AI\Markdown\PageMarkdown::add_extension(\Restruct\AI\Tests\Stub\TestMarkdownExtension::class);
        try {
            $this->page('Shown', 'shown', '<p>Shown text</p>');
            $this->page('Skip me', 'skip-me', '<p>x</p>');
            $this->page('Members', 'members', '<p>members only</p>', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);

            $this->assertStringEndsWith("Footer from extension\n", $this->get('shown.md')->getBody());
            $this->assertSame(404, $this->get('skip-me.md')->getStatusCode());
            # The extension sets eligible = true for this one, but anonymous visitors may not view it
            $this->assertSame(404, $this->get('members.md')->getStatusCode());
        } finally {
            \Restruct\AI\Markdown\PageMarkdown::remove_extension(\Restruct\AI\Tests\Stub\TestMarkdownExtension::class);
        }
    }

    public function testPagesAdvertiseTheirMarkdownVariant(): void
    {
        $this->page('About us', 'about-us', '<p>x</p>');
        $this->page('Members', 'members', '<p>x</p>', ['CanViewType' => InheritedPermissions::LOGGED_IN_USERS]);
        $md = rtrim(Director::absoluteURL('about-us'), '/') . '.md';

        $response = $this->get('about-us');
        $this->assertStringContainsString('<link rel="alternate" type="text/markdown" href="' . $md . '"', $response->getBody());
        $this->assertStringContainsString('<' . $md . '>; rel="alternate"; type="text/markdown"', (string) $response->getHeader('Link'));

        # A page that serves no .md advertises none, even to a member who may view it
        $this->logInWithPermission('ADMIN');
        $members = $this->get('members');
        $this->assertSame(200, $members->getStatusCode());
        $this->assertStringNotContainsString('text/markdown', $members->getBody());
        $this->assertNull($members->getHeader('Link'));
        $this->logOut();
    }

    public function testAdvertisingCanBeSwitchedOffAndFollowsTheMiddleware(): void
    {
        $this->page('About us', 'about-us', '<p>x</p>');

        \Restruct\AI\Markdown\PageMarkdown::config()->set('advertise', false);
        $this->assertStringNotContainsString('text/markdown', $this->get('about-us')->getBody());

        # A site that does not serve .md never points at it
        \Restruct\AI\Markdown\PageMarkdown::config()->set('advertise', true);
        \Restruct\AI\Control\MarkdownMiddleware::config()->set('enabled', false);
        $response = $this->get('about-us');
        $this->assertStringNotContainsString('text/markdown', $response->getBody());
        $this->assertNull($response->getHeader('Link'));
    }
}
