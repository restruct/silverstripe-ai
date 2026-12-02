<?php

namespace Restruct\AI\Control;

use Restruct\AI\Markdown\PageMarkdown;
use SilverStripe\Control\Cookie;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Control\Middleware\HTTPMiddleware;
use SilverStripe\Core\Config\Configurable;

/**
 * Serves <page-url>.md and /llms.txt before normal routing.
 *
 * HTTPRequest splits a trailing ".ext" off the URL for routing (getExtension(); getURL() puts it back on), so
 * "about-us.md" would otherwise route to the about-us page and render its HTML. Anything this middleware does not answer
 * goes on unchanged - including a .md link to a page that is not eligible, which falls through to the normal
 * 404 handling rather than revealing that the page exists.
 */
class MarkdownMiddleware implements HTTPMiddleware
{
    use Configurable;

    /**
     * Off by default: installing the module must not open public endpoints by itself (raised by a consumer
     * 2026-11-11). A site that wants .md pages and /llms.txt sets this to true.
     */
    private static bool $enabled = false;

    private static int $max_age = 3600;

    /**
     * First URL segments never handled here (routes of their own).
     */
    private static array $excluded_prefixes = ['admin', 'dev', 'assets', 'resources', '_resources', 'Security'];

    public function process(HTTPRequest $request, callable $delegate)
    {
        if (!static::config()->get('enabled') || !in_array($request->httpMethod(), ['GET', 'HEAD'], true)) {
            return $delegate($request);
        }

        $extension = strtolower((string) $request->getExtension());
        # getURL() re-appends the extension; strip it to get the page link
        $url = trim((string) $request->getURL(), '/');
        if ($extension !== '') {
            $url = (string) substr($url, 0, -(strlen($extension) + 1));
        }

        if ($extension === 'txt' && $url === 'llms') {
            return $this->respond(PageMarkdown::singleton()->llmsTxt(), 'text/plain; charset=utf-8', $request);
        }

        $firstSegment = explode('/', $url)[0];
        if ($extension === 'md' && $url !== '' && !in_array($firstSegment, (array) static::config()->get('excluded_prefixes'), true)) {
            $markdown = PageMarkdown::singleton();
            $page = $markdown->findPage($url);
            if ($page) {
                return $this->respond($markdown->markdownFor($page), 'text/markdown; charset=utf-8', $request);
            }
            if ($markdown->livePageExists($url)) {
                $response = HTTPResponse::create('Not found', 404);
                $response->addHeader('Content-Type', 'text/plain; charset=utf-8');
                return $response;
            }
        }

        return $delegate($request);
    }

    private function respond(string $body, string $type, ?HTTPRequest $request = null): HTTPResponse
    {
        $cache = HTTPCacheControlMiddleware::singleton();
        if ($request !== null && $this->hasSessionCookie($request)) {
            # 1.0.1 (security review 2026-12-02, M3): a request with a session cookie is never stored by a shared
            # cache. The body is built as the anonymous view whoever asks (PageMarkdown::asAnonymousLive()), but
            # project page code can still reach a session in ways this module cannot see, so only a cookie-less
            # request (nothing that could vary) may produce a publicly cacheable response
            $cache->privateCache(true)->setMaxAge((int) static::config()->get('max_age'));
        } else {
            # Forced: framework config starts every request 'disabled' at forcing level 3, which an unforced
            # publicCache() (level 1) cannot lift. Safe here: the body is the ANONYMOUS view, identical for everyone.
            # An error response still wins (augmentState disables cache at the higher error level).
            $cache->publicCache(true)->setMaxAge((int) static::config()->get('max_age'));
        }
        # A shared cache keys the stored copy on the Cookie header too, so a copy made for a cookie-less request is
        # never handed to one with a session, nor the other way round
        $cache->addVary('Cookie');
        $response = HTTPResponse::create($body, 200);
        $response->addHeader('Content-Type', $type);
        # The .md variant is a copy of the page, not a page of its own
        $response->addHeader('X-Robots-Tag', 'noindex');
        return $response;
    }

    /**
     * Whether the request carries a session cookie: the PHP session name or the framework's secure session
     * cookie name (Session.cookie_name_secure), from the cookie jar (where Session itself looks) or the Cookie
     * header.
     */
    protected function hasSessionCookie(HTTPRequest $request): bool
    {
        $names = array_values(array_unique(array_filter([session_name(), 'PHPSESSID', (string) Session::config()->get('cookie_name_secure')])));
        foreach ($names as $name) {
            if ((string) Cookie::get($name) !== '') {
                return true;
            }
        }
        $header = (string) $request->getHeader('Cookie');
        if ($header === '') {
            return false;
        }
        foreach (explode(';', $header) as $pair) {
            $name = trim(explode('=', $pair, 2)[0]);
            if ($name !== '' && in_array($name, $names, true)) {
                return true;
            }
        }
        return false;
    }
}
