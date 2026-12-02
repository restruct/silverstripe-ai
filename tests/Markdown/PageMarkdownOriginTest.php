<?php

namespace Restruct\AI\Tests\Markdown;

use Restruct\AI\Control\MarkdownMiddleware;
use Restruct\AI\Markdown\PageMarkdown;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;

/**
 * 1.0.2: asAnonymousLive() renders with a fresh request (1.0.1, M3), which was "http" whatever the original was, so
 * the .md "Source:" line of an https site read http://. The fresh request now takes over the original's scheme and
 * Host, and still nothing of its session.
 */
class PageMarkdownOriginTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(SiteTree::class)) {
            $this->markTestSkipped('silverstripe/cms is not installed: the Markdown pages need it');
        }
        MarkdownMiddleware::config()->set('enabled', true);
        Injector::inst()->get(\Psr\SimpleCache\CacheInterface::class . '.aiMarkdown')->clear();
    }

    private function aboutUs(): SiteTree
    {
        $page = SiteTree::create(['Title' => 'About us', 'URLSegment' => 'about-us', 'Content' => '<p>We teach.</p>']);
        $page->write();
        $page->publishRecursive();
        return $page;
    }

    private function original(string $scheme, string $host): HTTPRequest
    {
        $request = new HTTPRequest('GET', 'about-us.md');
        $request->setScheme($scheme);
        $request->addHeader('Host', $host);
        $request->setSession(new Session(['visitor-data' => 'must not be carried']));
        return $request;
    }

    public function testAnHttpsRequestGivesAnHttpsSourceLine(): void
    {
        $page = $this->aboutUs();
        $injector = Injector::inst();
        $injector->registerService($this->original('https', 'www.example.org'), HTTPRequest::class);
        try {
            $markdown = PageMarkdown::singleton()->markdownFor($page);
            $this->assertStringContainsString('Source: https://www.example.org/about-us', $markdown);

            # Scheme and host only: the request $fn runs under has an empty session
            $seen = PageMarkdown::singleton()->asAnonymousLive(function () {
                $request = Controller::curr()->getRequest();
                return [$request->getScheme(), $request->getHeader('Host'), $request->getSession()->get('visitor-data')];
            });
            $this->assertSame(['https', 'www.example.org', null], $seen);

            # Control: an http original stays http
            $injector->registerService($this->original('http', 'www.example.org'), HTTPRequest::class);
            $this->assertStringContainsString('Source: http://www.example.org/about-us', PageMarkdown::singleton()->markdownFor($page));
        } finally {
            $injector->unregisterNamedObject(HTTPRequest::class);
        }
    }

    public function testEndToEndOverHttps(): void
    {
        $this->aboutUs();
        # Director::test() takes the scheme from $_SERVER (HTTPRequestBuilder), not from the URL it is given, and
        # without HTTPS set it would depend on the environment's SS_BASE_URL: set it, as a TLS server would
        $vars = Environment::getVariables();
        try {
            $https = $vars;
            $https['_SERVER']['HTTPS'] = 'on';
            Environment::setVariables($https);
            $response = $this->get('https://www.example.org/about-us.md');
        } finally {
            Environment::setVariables($vars);
        }
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('Source: https://www.example.org/about-us', (string) $response->getBody());
    }
}
