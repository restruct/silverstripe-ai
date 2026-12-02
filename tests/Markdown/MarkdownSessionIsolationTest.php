<?php

namespace Restruct\AI\Tests\Markdown;

use Restruct\AI\Control\MarkdownMiddleware;
use Restruct\AI\Markdown\PageMarkdown;
use Restruct\AI\Tests\Stub\TestSessionGateExtension;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Control\Session;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Security review 2026-12-02, M3: the .md pages and /llms.txt are the ANONYMOUS view whoever asks, also when a
 * page's canView() reads the visitor's session, and a response to a request with a session cookie is never stored
 * by a shared cache.
 */
class MarkdownSessionIsolationTest extends FunctionalTest
{
    protected $usesDatabase = true;

    # Redeclared: setUpBeforeClass() fills it, and must not write SapphireTest's own (shared) static
    protected static $required_extensions = [];

    public static function setUpBeforeClass(): void
    {
        # Only with the CMS: the class name in required_extensions is loaded at class set-up (the CI job without
        # silverstripe/cms skips these tests in setUp())
        if (class_exists(SiteTree::class)) {
            static::$required_extensions = [SiteTree::class => [TestSessionGateExtension::class]];
        }
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SiteTree::class)) {
            $this->markTestSkipped('silverstripe/cms is not installed: the Markdown pages and llms.txt need it');
        }
        MarkdownMiddleware::config()->set('enabled', true);
        Injector::inst()->get(\Psr\SimpleCache\CacheInterface::class . '.aiMarkdown')->clear();
        $config = SiteConfig::current_site_config();
        $config->Title = 'Test site';
        $config->write();
        foreach (['Public' => 'public-page', 'For one customer' => 'customer-only'] as $title => $segment) {
            $page = SiteTree::create(['Title' => $title, 'URLSegment' => $segment, 'Content' => '<p>' . $title . ' text</p>']);
            $page->write();
            $page->publishRecursive();
        }
    }

    /**
     * The visitor's own request, with the session data the gate reads, as the Injector and the controller stack
     * hold it during a real request.
     */
    private function withVisitorSession(callable $fn): mixed
    {
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([TestSessionGateExtension::SESSION_KEY => 'customer-42']));
        Injector::inst()->registerService($request, HTTPRequest::class);
        $controller = ContentController::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            return $fn();
        } finally {
            $controller->popCurrent();
            Injector::inst()->unregisterNamedObject(HTTPRequest::class);
        }
    }

    public function testM3VisitorSessionDoesNotOpenAPageToTheAnonymousView(): void
    {
        $markdown = PageMarkdown::singleton();
        # Control: the gate does open the page to the visitor's own session
        $this->withVisitorSession(function () {
            $page = SiteTree::get()->filter('URLSegment', 'customer-only')->first();
            $this->assertTrue($page->canView(), 'control: the visitor may see the page in the site itself');
        });

        $this->withVisitorSession(function () use ($markdown) {
            $this->assertNull($markdown->findPage('customer-only'), 'the .md must not be served on the visitor\'s session');
            $this->assertNotNull($markdown->findPage('public-page'), 'control: a public page is found');
            $llms = $markdown->llmsTxt();
            $this->assertStringContainsString('Public', $llms);
            $this->assertStringNotContainsString('For one customer', $llms);
            # The visitor's request is back in the Injector afterwards
            $this->assertSame('customer-42', Injector::inst()->get(HTTPRequest::class)->getSession()->get(TestSessionGateExtension::SESSION_KEY));
        });
    }

    public function testM3ThroughTheMiddlewareWithASession(): void
    {
        $this->session()->set(TestSessionGateExtension::SESSION_KEY, 'customer-42');
        $response = $this->get('customer-only.md');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('For one customer text', (string) $response->getBody());
        $this->assertSame(200, $this->get('public-page.md')->getStatusCode(), 'control');
    }

    public function testM3ResponseToARequestWithASessionCookieIsPrivateAndVariesOnCookie(): void
    {
        $response = $this->get('public-page.md', null, ['Cookie' => 'PHPSESSID=abc123']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Cookie', (string) $response->getHeader('Vary'));
        $cacheControl = (string) $response->getHeader('Cache-Control');
        $this->assertStringNotContainsString('public', $cacheControl);
        # A flushed run (phpunit '' flush=1) gets no-cache from FlushMiddleware at a higher forcing level
        if (!str_contains($cacheControl, 'no-cache') && !str_contains($cacheControl, 'no-store')) {
            $this->assertStringContainsString('private', $cacheControl);
        }

        # The secure session cookie name counts too (SS5 only: SS6 uses the PHP session name over HTTPS as well)
        $secure = (string) Session::config()->get('cookie_name_secure');
        if ($secure !== '') {
            $response = $this->get('public-page.md', null, ['Cookie' => 'other=1; ' . $secure . '=xyz']);
            $this->assertStringNotContainsString('public', (string) $response->getHeader('Cache-Control'));
        }
    }

    public function testM3CookieLessRequestStaysPubliclyCacheable(): void
    {
        HTTPCacheControlMiddleware::reset();
        $response = $this->get('public-page.md');
        $this->assertStringContainsString('Cookie', (string) $response->getHeader('Vary'));
        $cacheControl = (string) $response->getHeader('Cache-Control');
        if (!str_contains($cacheControl, 'no-cache') && !str_contains($cacheControl, 'no-store')) {
            $this->assertStringContainsString('public', $cacheControl);
        }
    }
}
