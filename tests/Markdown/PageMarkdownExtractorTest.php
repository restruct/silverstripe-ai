<?php

namespace Restruct\AI\Tests\Markdown;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface;
use Restruct\AI\Control\MarkdownMiddleware;
use Restruct\AI\Markdown\PageMarkdown;
use Restruct\AI\Tests\Stub\TestLogger;
use Restruct\AI\Tests\Stub\TestPageEligibilityExtension;
use Restruct\AI\Tests\Stub\TestPageMarkdown;
use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use Restruct\Silverstripe\RenderedContentExtractor\PageEligibility;
use Restruct\Silverstripe\RenderedContentExtractor\PageRenderer;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\View\Requirements;
use SilverStripe\View\SSViewer;

/**
 * 1.4.0 (issue #1): PageMarkdown on restruct/silverstripe-rendered-content-extractor. Rendering isolation, the <main>
 * preference, the deprecated PageMarkdown.ignore_selectors / excluded_classes keys as aliases, and the deprecated
 * 1.3 fallback when the extractor is not installed (forced through TestPageMarkdown::$forceExtractor).
 */
class PageMarkdownExtractorTest extends SapphireTest
{
    protected $usesDatabase = true;

    # A full page with a <main> but none of header/footer/nav: 1.3 kept all of it, the extractor keeps the <main>
    private const MAIN_WITHOUT_CHROME = '<html><body><div class="top">Logo</div><main><p>Body</p></main>'
        . '<div class="bottom">Footer text</div></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SiteTree::class)) {
            $this->markTestSkipped('silverstripe/cms is not installed: the Markdown pages and llms.txt need it');
        }
        MarkdownMiddleware::config()->set('enabled', true);
        Injector::inst()->get(CacheInterface::class . '.aiMarkdown')->clear();
    }

    private function requireExtractor(): void
    {
        if (!class_exists(PageRenderer::class)) {
            $this->markTestSkipped('restruct/silverstripe-rendered-content-extractor is not installed (a suggest)');
        }
    }

    private function legacy(): TestPageMarkdown
    {
        $md = new TestPageMarkdown();
        $md->forceExtractor = false;
        return $md;
    }

    private function page(string $title, string $segment, string $content, string $class = SiteTree::class, array $extra = []): SiteTree
    {
        $page = $class::create(['Title' => $title, 'URLSegment' => $segment, 'Content' => $content] + $extra);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    public function testAnonymousLiveRunsInsideTheExtractorsIsolation(): void
    {
        $this->requireExtractor();
        $this->assertFalse(PageRenderer::isRendering());
        $this->assertTrue(PageMarkdown::singleton()->asAnonymousLive(fn () => PageRenderer::isRendering()));
        $this->assertFalse(PageRenderer::isRendering(), 'the isolation ends with the call');

        # Control: the deprecated fallback is the 1.3 code, which knows nothing of the extractor
        $this->assertFalse($this->legacy()->asAnonymousLive(fn () => PageRenderer::isRendering()));
    }

    public function testMainIsPreferredEvenWithoutHeaderFooterOrNav(): void
    {
        $this->requireExtractor();
        $out = PageMarkdown::singleton()->narrow(self::MAIN_WITHOUT_CHROME);
        $this->assertStringContainsString('<p>Body</p>', $out);
        foreach (['Logo', 'Footer text', '<main'] as $gone) {
            $this->assertStringNotContainsString($gone, $out, $gone);
        }

        # A visible <main> wins over a hidden one; [role=main] counts when there is no <main>
        $md = PageMarkdown::singleton();
        $this->assertSame('<p>Active</p>', $md->narrow('<html><body><main hidden><p>Inactive</p></main><main><p>Active</p></main></body></html>'));
        $this->assertSame('<p>Body</p>', $md->narrow('<html><body><header>Menu</header><div role="main"><p>Body</p></div></body></html>'));

        # A Layout fragment without a <main> is still kept whole
        $this->assertStringContainsString('<p>a</p>', $md->narrow('<article><p>a</p></article>'));
    }

    public function testLegacyFallbackKeepsThe13Rule(): void
    {
        # 1.3: <main> only when the HTML has a header, footer or nav
        $out = $this->legacy()->narrow(self::MAIN_WITHOUT_CHROME);
        $this->assertStringContainsString('Logo', $out);
        $this->assertStringContainsString('Footer text', $out);
        $this->assertStringContainsString('<p>Body</p>', $out);
    }

    public function testNewContentIgnoreMarkerAndOldAiIgnoreMarkerBothApply(): void
    {
        $this->requireExtractor();
        $out = PageMarkdown::singleton()->narrow(
            '<article><p>Keep</p><div data-content-ignore>New marker</div><div data-ai-ignore>Old marker</div></article>'
        );
        $this->assertStringContainsString('Keep', $out);
        $this->assertStringNotContainsString('New marker', $out);
        $this->assertStringNotContainsString('Old marker', $out);
    }

    public function testLegacyIgnoreSelectorsKeyIsStillApplied(): void
    {
        $this->requireExtractor();
        $logger = new TestLogger();
        Injector::inst()->registerService($logger, LoggerInterface::class);
        $before = ContentNarrower::config()->get('ignore_selectors');

        # A project's 1.3 YAML: entries added to PageMarkdown.ignore_selectors
        PageMarkdown::config()->merge('ignore_selectors', ['.legacy-only', "//a[@href='#']"]);
        $out = PageMarkdown::singleton()->narrow(
            '<article><p>Keep</p><p class="legacy-only">Old key</p><a href="#">Popup</a><a href="/x">Link</a></article>'
        );
        $this->assertStringContainsString('Keep', $out);
        $this->assertStringContainsString('Link', $out);
        $this->assertStringNotContainsString('Old key', $out);
        $this->assertStringNotContainsString('Popup', $out);

        # The alias is merged for the call only: ContentNarrower's own config is as it was
        $this->assertSame($before, ContentNarrower::config()->get('ignore_selectors'));
        $this->assertSame([], $logger->messagesAt(LogLevel::ERROR));

        # The new key works on its own too
        ContentNarrower::config()->merge('ignore_selectors', ['.new-key']);
        $this->assertStringNotContainsString('New key', PageMarkdown::singleton()->narrow('<article><p>Keep</p><p class="new-key">New key</p></article>'));
    }

    public function testLegacyExcludedClassesKeyIsStillHonoured(): void
    {
        $this->requireExtractor();
        $page = $this->page('Plain', 'plain', '<p>x</p>');
        $md = PageMarkdown::singleton();
        $this->assertNull($md->asAnonymousLive(fn () => $md->eligibilityReason($page)));

        # A class a project added to the deprecated key
        PageMarkdown::config()->merge('excluded_classes', [SiteTree::class]);
        $this->assertSame(PageMarkdown::INELIGIBLE_EXCLUDED_CLASS, $md->asAnonymousLive(fn () => $md->eligibilityReason($page)));
    }

    public function testPageEligibilityDecidesThePageType(): void
    {
        $this->requireExtractor();
        $page = $this->page('Plain', 'plain', '<p>x</p>');
        $md = PageMarkdown::singleton();
        PageEligibility::config()->merge('excluded_classes', [SiteTree::class]);
        $this->assertSame(PageMarkdown::INELIGIBLE_EXCLUDED_CLASS, $md->asAnonymousLive(fn () => $md->eligibilityReason($page)));
    }

    public function testAPageEligibilityExtensionThatWidensReachesLlmsTxt(): void
    {
        $this->requireExtractor();
        $config = SiteConfig::current_site_config();
        $config->Title = 'Test site';
        $config->write();
        $this->page('Go elsewhere', 'go', '', RedirectorPage::class, ['ExternalURL' => 'https://example.com', 'RedirectionType' => 'External']);

        $this->assertStringNotContainsString('Go elsewhere', PageMarkdown::singleton()->llmsTxt(), 'excluded by default');

        PageEligibility::add_extension(TestPageEligibilityExtension::class);
        try {
            Injector::inst()->get(CacheInterface::class . '.aiMarkdown')->clear();
            # Not dropped by the SQL prefilter: the per-page check, which runs the hook, decides
            $this->assertStringContainsString('Go elsewhere', PageMarkdown::singleton()->llmsTxt());
        } finally {
            PageEligibility::remove_extension(TestPageEligibilityExtension::class);
        }
    }

    public function testRenderFromCmsStateUsesFrontEndThemesAndRestoresTheCallersState(): void
    {
        $this->requireExtractor();
        # The site's configured themes include the module's test theme (a SiteTree_Markdown root template)...
        SSViewer::config()->set('themes', ['restruct/silverstripe-ai:tests/templates', '$default']);
        # ...but the request this runs in has swapped them out, as AdminController::init() does
        SSViewer::set_themes(['$default']);
        $backend = Requirements::backend();
        i18n::set_locale('de_DE');
        $page = $this->page('Rooted', 'rooted', '<p>Body text</p>');

        $markdown = PageMarkdown::singleton()->markdownFor($page);
        $this->assertStringContainsString('# Root: Rooted', $markdown, 'rendered with the front-end themes');
        $this->assertStringContainsString('Body text', $markdown);

        # The caller's state is put back
        $this->assertSame(['$default'], SSViewer::get_themes());
        $this->assertSame($backend, Requirements::backend());
        $this->assertSame('de_DE', i18n::get_locale());

        # What a render sees: the configured front-end themes. Control: the 1.3 fallback keeps the swapped-in ones
        # (the markdown above cannot tell them apart here, as '$default' also reaches the module's test templates)
        $this->assertSame(
            ['restruct/silverstripe-ai:tests/templates', '$default'],
            PageMarkdown::singleton()->asAnonymousLive(fn () => SSViewer::get_themes())
        );
        $this->assertSame(['$default'], $this->legacy()->asAnonymousLive(fn () => SSViewer::get_themes()));
    }
}
