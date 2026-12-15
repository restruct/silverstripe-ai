<?php

namespace Restruct\AI\Markdown;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Restruct\AI\Control\MarkdownMiddleware;
use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use Restruct\Silverstripe\RenderedContentExtractor\PageEligibility;
use Restruct\Silverstripe\RenderedContentExtractor\PageRenderer;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTP;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Config\Collections\MutableConfigCollectionInterface;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\Deprecation;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\Security\Member;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\SSViewer;
use SilverStripe\View\ThemeResourceLoader;

/**
 * Markdown for a published page (served at <page-url>.md) and the /llms.txt index.
 *
 * Only what an ANONYMOUS visitor may see on the LIVE stage is ever returned: the checks run under a forced Live
 * reading mode and as no member, whoever makes the request. A CMS user requesting a draft gets a 404 here too.
 *
 * What a page contributes: its in-page HTML (pageHtml(): the page rendered through a <Class>_Markdown root template
 * or its own Layout template, else Content), with ignore_selectors dropped. Extension hooks: updateIsEligible,
 * updateAIMarkdownHtml (the HTML before conversion), updateAIMarkdown (the result), updateLlmsTxtSections.
 *
 * Since 1.4.0 (issue #1), when restruct/silverstripe-rendered-content-extractor is installed (usesExtractor()), the
 * rendering isolation, the narrowing and the page-type check come from that module: asAnonymousLive() runs in
 * PageRenderer::isolated() (front-end themes, a fresh Requirements backend and session, the site locale, ...),
 * narrow() is ContentNarrower (which always prefers a visible <main>; config ContentNarrower.ignore_selectors) and
 * the class check is PageEligibility (context 'markdown'; config PageEligibility.excluded_classes). Without it the
 * 1.3 code below runs unchanged; that fallback, and the PageMarkdown.ignore_selectors / excluded_classes keys, are
 * deprecated and go in 2.0.
 */
class PageMarkdown
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * Never served or listed (exact class or subclass).
     *
     * @deprecated 1.4.0 With the extractor installed the defaults come from PageEligibility.excluded_classes; entries
     * a project ADDS here are still honoured, as an alias, until 2.0. Move them to
     * Restruct\Silverstripe\RenderedContentExtractor\PageEligibility.excluded_classes.
     */
    private static array $excluded_classes = [
        RedirectorPage::class,
        VirtualPage::class,
        'SilverStripe\ErrorPage\ErrorPage',
    ];

    /**
     * Suffix of the optional ROOT template looked up along the page's class ancestry (Page_Markdown.ss,
     * App/Pages/ProductPage_Markdown.ss, ...). It replaces the page's main template for .md output and includes
     * $Layout, so a project can wrap the Layout or add $Title or other fields.
     */
    public const TEMPLATE_SUFFIX = '_Markdown';

    /**
     * eligibilityReason() values (1.3.0): why a page is not served as .md. Plain strings, stable within the major
     * version, so a consumer can count or log them as they are.
     */
    public const INELIGIBLE_EXCLUDED_CLASS = 'excluded_class';

    public const INELIGIBLE_NOT_IN_SEARCH = 'not_in_search';

    public const INELIGIBLE_NOT_VIEWABLE = 'not_viewable';

    public const INELIGIBLE_HOOK = 'update_is_eligible';

    /**
     * How long a built /llms.txt is served before it is rebuilt.
     */
    private static int $llms_cache_seconds = 3600;

    /**
     * Upper bound for the llms.txt page list.
     */
    private static int $llms_max_pages = 500;

    /**
     * Point each eligible page at its .md: a <link rel="alternate" type="text/markdown"> in the head and a Link
     * response header (MarkdownAlternateExtension, MarkdownAlternateControllerExtension). Only while
     * MarkdownMiddleware.enabled is on, so a site that does not serve .md never advertises it. Opt out with false.
     */
    private static bool $advertise = true;

    /**
     * alternateLink() results per page ID for this request: the head tag and the header both ask.
     */
    private array $alternateLinks = [];

    /**
     * The page being narrowed by markdownFor(), handed to ContentNarrower (its updateContentSelectors hook chooses a
     * container per page type). A property rather than a parameter of narrow(), so a subclass that overrides
     * narrow(string $html) keeps a compatible signature.
     */
    private ?SiteTree $narrowingPage = null;

    /**
     * Legacy config entries already reported through Deprecation::notice() in this request.
     */
    private array $deprecationNoticed = [];

    /**
     * Elements dropped from the HTML before conversion, site-wide. Each entry is a simple CSS selector (tag,
     * .class, #id, [attr], [attr=value], combined without spaces: 'i.material-icons') or an XPath expression
     * (starting with '/' or '('). Lists append, so a project adds its own after these defaults:
     * - [data-ai-ignore]: the per-element theme marker;
     * - Vue directives: their text is template syntax until a browser runs them ({{ x }}, v-for items).
     *
     * @deprecated 1.4.0 With the extractor installed narrowing is ContentNarrower's, which has these defaults (plus
     * [data-content-ignore]); entries a project ADDS here are still applied, as an alias, until 2.0. Move them to
     * Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower.ignore_selectors.
     */
    private static array $ignore_selectors = [
        '[data-ai-ignore]',
        '[v-if]',
        '[v-else-if]',
        '[v-else]',
        '[v-for]',
        '[v-cloak]',
        '[v-show]',
    ];

    /**
     * The live, anonymously viewable page at this link, or null.
     */
    public function findPage(string $link): ?SiteTree
    {
        return $this->asAnonymousLive(function () use ($link) {
            $page = SiteTree::get_by_link($link, false);
            return $page && $this->isEligible($page) ? $page : null;
        });
    }

    /**
     * Whether a LIVE page sits at this link, ignoring who may view it. Used only to tell "a page you may not
     * read as .md" from "not a page at all" (which goes on to other routes); a live page's URL is public anyway.
     */
    public function livePageExists(string $link): bool
    {
        return (bool) Versioned::withVersionedMode(function () use ($link) {
            Versioned::set_stage(Versioned::LIVE);
            return SiteTree::get_by_link($link, false);
        });
    }

    public function markdownFor(SiteTree $page): string
    {
        return $this->asAnonymousLive(function () use ($page) {
            [$html, $rendered] = $this->resolvePageHtml($page);
            $this->extend('updateAIMarkdownHtml', $html, $page);
            # The page goes along to ContentNarrower's updateContentSelectors hook (1.4.0)
            $previousPage = $this->narrowingPage;
            $this->narrowingPage = $page;
            try {
                $html = $this->narrow($html);
            } finally {
                $this->narrowingPage = $previousPage;
            }

            $body = HtmlToMarkdown::singleton()->convert($html);
            $out = '';
            # A template render carries the page's own h1, so a module heading would double it (2026-11-11);
            # the Content fallback has nothing else carrying the title
            if (!$rendered) {
                $out .= '# ' . $this->oneLine((string) $page->Title) . "\n\n";
                if ($page->MetaDescription) {
                    $out .= '> ' . $this->oneLine((string) $page->MetaDescription) . "\n\n";
                }
            }
            $out .= 'Source: ' . $page->AbsoluteLink() . "\n\n" . $body . "\n";
            # Last word on the result, e.g. a project's footer line or front matter
            $this->extend('updateAIMarkdown', $out, $page);
            return $out;
        });
    }

    /**
     * The page's in-page HTML, in order of preference:
     * 1. the page rendered through its own controller: a <Class>_Markdown root template if the theme has one,
     *    else its $Layout template - what a visitor reads, including fields, related records and blocks the
     *    template shows, without the site chrome (2026-11-11);
     * 2. neither template: the full page, narrowed by narrow() to <main> (1.4.0 with the extractor: to the first
     *    visible <main>, else [role=main], else the body);
     * 3. rendering failed or was refused: the Content field.
     */
    public function pageHtml(SiteTree $page): string
    {
        return $this->resolvePageHtml($page)[0];
    }

    /**
     * @return array{0: string, 1: bool} the HTML, and whether it came from a template render
     */
    private function resolvePageHtml(SiteTree $page): array
    {
        $rendered = $this->renderPage($page);
        if ($rendered !== null) {
            return [$rendered, true];
        }
        return [(string) $page->dbObject('Content')->AbsoluteLinks(), false];
    }

    /**
     * Render the page through its own controller (index action) with its Layout template, or the whole page when
     * it has none. Null when init redirects, denies or throws - the page is then treated as having no rendering.
     *
     * Template resolution follows ContentController::getViewer() with public API only: the record's and the
     * controller's candidate lists, typed 'Layout' (what the template engine does for $Layout), so it works the same
     * on SS5 and SS6 without the engine's protected getSubtemplateFor().
     */
    protected function renderPage(SiteTree $page): ?string
    {
        if ($this->usesExtractor()) {
            # 1.4.0 (issue #1): the extractor's isolation around our own viewer, so a render from a CMS request or a
            # queued job gets the front-end themes, a fresh Requirements backend, the site locale, a fresh request
            # and session, and leaves the caller's state as it was. Nests inside asAnonymousLive()
            return PageRenderer::singleton()->isolated(Versioned::LIVE, null, fn () => $this->renderPageWithViewer($page));
        }
        return $this->renderPageWithViewer($page);
    }

    /**
     * The render itself (1.3 renderPage() body): the page's controller, init, and our viewer choice.
     */
    private function renderPageWithViewer(SiteTree $page): ?string
    {
        $controller = ModelAsController::controller_for($page);
        $request = new HTTPRequest('GET', ltrim((string) $page->RelativeLink(), '/'));
        $request->setSession(new Session([]));
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            $controller->doInit();
            $response = $controller->getResponse();
            if ($response->isRedirect() || $response->isError()) {
                return null;
            }

            $candidates = array_merge(
                $page->getViewerTemplates(),
                SSViewer::get_templates_by_class(get_class($controller), '', Controller::class)
            );
            # Only untyped candidates can become Layout ones (the engine's own rule)
            $untyped = array_values(array_filter($candidates, fn($t) => !is_array($t)));
            $layout = $untyped;
            $layout['type'] = 'Layout';
            $root = array_values(array_filter(
                SSViewer::get_templates_by_class(get_class($page), self::TEMPLATE_SUFFIX, SiteTree::class),
                fn($t) => !is_array($t)
            ));

            if ($root && $this->templateExists($root)) {
                # The engine resolves $Layout from the viewer's own list, typed Layout: so the root names go first
                # (a Layout/Page_Markdown.ss would also win), then the page's normal ones (Layout/ProductPage.ss)
                $viewer = SSViewer::create(array_merge($root, $untyped));
            } elseif ($this->templateExists($layout)) {
                $viewer = SSViewer::create($layout);
            } else {
                $viewer = SSViewer::create($untyped);
            }
            $viewer->includeRequirements(false);
            # '#anchor' links prefixed with the current path are noise in markdown, and the rewrite needs a request
            $viewer->setRewriteHashLinks(false);
            $html = (string) $viewer->process($controller);
            return trim($html) === '' ? null : HTTP::absoluteURLs($html);
        } catch (\Throwable $e) {
            # e.g. HTTPResponse_Exception from a permission check in init, or a template error
            Injector::inst()->get(LoggerInterface::class)->warning(sprintf(
                '[AI] .md rendering of page #%d failed (%s): %s; falling back to Content',
                $page->ID,
                get_class($e),
                $e->getMessage()
            ));
            return null;
        } finally {
            $controller->popCurrent();
        }
    }

    /**
     * Whether a template candidate list resolves. SS6 moved the lookup into the TemplateEngine service
     * (ThemeResourceLoader::findTemplate() is gone there); SS5 has no engine interface and still resolves through
     * ThemeResourceLoader (SSViewer::hasTemplate() is deprecated in 5.4).
     */
    protected function templateExists(array $candidates): bool
    {
        if (interface_exists('SilverStripe\\View\\TemplateEngine')) {
            return Injector::inst()->get('SilverStripe\\View\\TemplateEngine')->hasTemplate($candidates);
        }
        return (bool) ThemeResourceLoader::inst()->findTemplate($candidates, SSViewer::get_themes());
    }

    /**
     * Keep only what is content, after dropping everything the ignore selectors match.
     *
     * With the extractor (1.4.0): ContentNarrower, i.e. the first match of ContentNarrower.custom_content_selectors,
     * then content_selectors (a visible <main>, else [role=main], else the body), with ContentNarrower.ignore_selectors
     * plus the entries a project added to the deprecated PageMarkdown.ignore_selectors. A <main> is now kept whatever
     * else the HTML has; 1.3 kept it only when a header, footer or nav was present too.
     *
     * Without it (deprecated): the 1.3 rule, legacyNarrow().
     */
    public function narrow(string $html): string
    {
        if (!$this->usesExtractor()) {
            return $this->legacyNarrow($html);
        }
        if (trim($html) === '') {
            return $html;
        }
        $page = $this->narrowingPage;
        return $this->withLegacyIgnoreSelectors(
            fn () => ContentNarrower::singleton()->narrow($html, $page)->getHtml()
        );
    }

    /**
     * Whether restruct/silverstripe-rendered-content-extractor is installed, so the rendering isolation, narrowing
     * and page-type check come from it (1.4.0). It needs silverstripe/cms, which this module only suggests, so it is
     * a suggest too; without it the deprecated 1.3 code paths run.
     */
    protected function usesExtractor(): bool
    {
        return class_exists(PageRenderer::class);
    }

    /**
     * Run $fn with the entries a project added to the deprecated PageMarkdown.ignore_selectors merged into
     * ContentNarrower.ignore_selectors, for this call only. The PageMarkdown defaults are all ContentNarrower
     * defaults too, so only additions are carried; a project that REMOVED a default here must now remove it there.
     */
    private function withLegacyIgnoreSelectors(callable $fn): mixed
    {
        $own = array_map('strval', (array) ContentNarrower::config()->get('ignore_selectors'));
        $extra = array_values(array_diff(array_map('strval', (array) static::config()->get('ignore_selectors')), $own));
        if (!$extra) {
            return $fn();
        }
        $this->deprecated(
            'ignore_selectors',
            'PageMarkdown.ignore_selectors is deprecated; move its entries to '
            . 'Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower.ignore_selectors (still applied until 2.0)'
        );
        return Config::withConfig(function (MutableConfigCollectionInterface $config) use ($extra, $fn) {
            $config->merge(ContentNarrower::class, 'ignore_selectors', $extra);
            return $fn();
        });
    }

    /**
     * One Deprecation::notice() per legacy key per request; shown only where deprecation notices are switched on
     * (SS_DEPRECATION_ENABLED), as the framework's own are.
     */
    private function deprecated(string $key, string $message): void
    {
        if (isset($this->deprecationNoticed[$key])) {
            return;
        }
        $this->deprecationNoticed[$key] = true;
        Deprecation::notice('2.0.0', $message, Deprecation::SCOPE_GLOBAL);
    }

    /**
     * The 1.3 narrowing, used when the extractor is not installed: <main> if the HTML is a full page
     * (header/footer/nav present), else all of it; drop everything PageMarkdown.ignore_selectors matches.
     *
     * @deprecated 1.4.0 Install restruct/silverstripe-rendered-content-extractor; removed in 2.0
     */
    protected function legacyNarrow(string $html): string
    {
        if (trim($html) === '' || !class_exists(\DOMDocument::class)) {
            return $html;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        foreach ((array) static::config()->get('ignore_selectors') as $selector) {
            $query = $this->selectorToXPath((string) $selector);
            # @: an invalid expression is reported below, not as a PHP warning per page
            $nodes = $query === null ? false : @$xpath->query($query);
            if ($nodes === false) {
                Injector::inst()->get(LoggerInterface::class)->error(sprintf(
                    "[AI] PageMarkdown.ignore_selectors entry '%s' is not a supported selector; skipped",
                    $selector
                ));
                continue;
            }
            foreach (iterator_to_array($nodes) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $root = null;
        if ($xpath->query('//header|//footer|//nav')->length) {
            $root = $xpath->query('//main')->item(0);
        }
        $root ??= $xpath->query('//body')->item(0);
        if (!$root) {
            return $html;
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * XPath for an ignore_selectors entry: XPath as-is, or one simple CSS compound selector translated (no
     * combinators, pseudo-classes or attribute operators beyond '='). Null when it is neither.
     *
     * @deprecated 1.4.0 With the extractor installed this is ContentNarrower::selectorToXPath() (which also takes
     * :not(...)); call that instead. Removed in 2.0
     */
    public function selectorToXPath(string $selector): ?string
    {
        if ($this->usesExtractor()) {
            return ContentNarrower::singleton()->selectorToXPath($selector);
        }
        $selector = trim($selector);
        if ($selector === '') {
            return null;
        }
        if ($selector[0] === '/' || $selector[0] === '(') {
            return $selector;
        }
        $name = '[A-Za-z_][\\w-]*';
        if (!preg_match('/^(' . $name . '|\\*)?((?:[.#]' . $name . '|\\[' . $name . '(?:=(?:"[^"]*"|\'[^\']*\'|[\\w-]+))?\\])*)$/', $selector, $m)
            || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        $conditions = [];
        preg_match_all('/([.#])(' . $name . ')|\\[(' . $name . ')(?:=("[^"]*"|\'[^\']*\'|[\\w-]+))?\\]/', $m[2], $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if ($part[1] === '.') {
                # Whole-word class match, as CSS does
                $conditions[] = "contains(concat(' ', normalize-space(@class), ' '), ' " . $part[2] . " ')";
            } elseif ($part[1] === '#') {
                $conditions[] = "@id='" . $part[2] . "'";
            } elseif (isset($part[4]) && $part[4] !== '') {
                $value = trim($part[4], '"\'');
                $conditions[] = '@' . $part[3] . '=' . (str_contains($value, "'") ? '"' . $value . '"' : "'" . $value . "'");
            } else {
                $conditions[] = '@' . $part[3];
            }
        }
        $tag = ($m[1] ?? '') !== '' ? $m[1] : '*';
        return '//' . $tag . ($conditions ? '[' . implode(' and ', $conditions) . ']' : '');
    }

    /**
     * The llms.txt index (llmstxt.org shape): site title, summary, then one line per eligible page linking its
     * .md variant, in site-tree order.
     */
    public function llmsTxt(): string
    {
        return $this->asAnonymousLive(function () {
            # Time-based, not keyed on the latest edit: a cold build walks every page (9.3s for 415 pages on a real
            # site, 2026-11-11), and an edit-keyed cache would hand that wait to the first visitor after every
            # publish - several, in parallel. One build per llms_cache_seconds at most; new pages appear within it.
            $cache = Injector::inst()->get(CacheInterface::class . '.aiMarkdown');
            $key = 'llms_' . md5(Director::absoluteBaseURL());
            $cached = $cache->get($key);
            if (is_string($cached)) {
                return $cached;
            }
            $body = $this->buildLlmsTxt();
            $cache->set($key, $body, (int) static::config()->get('llms_cache_seconds'));
            return $body;
        });
    }

    /**
     * Pages in site-tree order. ONE query for the tree (the earlier per-node child query cost ~1000 queries on a
     * 1000-page site), filtered in SQL where it can be; canView() then runs only on candidates, until the cap.
     */
    private function buildLlmsTxt(): string
    {
        $config = SiteConfig::current_site_config();
        $lines = ['# ' . $this->oneLine((string) $config->Title), ''];
        if ($config->Tagline) {
            $lines[] = '> ' . $this->oneLine((string) $config->Tagline);
            $lines[] = '';
        }

        $children = [];
        $rows = SQLSelect::create(['"SiteTree_Live"."ID"', '"SiteTree_Live"."ParentID"', '"SiteTree_Live"."ClassName"', '"SiteTree_Live"."ShowInSearch"'], '"SiteTree_Live"')
            ->setOrderBy(['"SiteTree_Live"."Sort"' => 'ASC', '"SiteTree_Live"."ID"' => 'ASC'])
            ->execute();
        foreach ($rows as $row) {
            $children[(int) $row['ParentID']][] = $row;
        }

        $excluded = [];
        # foreach ((array) static::config()->get('excluded_classes') as $class) {
        # 1.4.0: the class list the eligibility check uses (PageEligibility's with the extractor); none when a
        # PageEligibility extension may widen it, so the per-page isEligible() below decides
        foreach ($this->excludedClassesForQuery() as $class) {
            if (class_exists($class)) {
                $excluded += array_flip(array_map('strtolower', ClassInfo::subclassesFor($class)));
            }
        }

        # Depth-first over the in-memory tree; candidates in order, before any canView() work
        $candidates = [];
        $order = [];
        $visit = function (int $parentId) use (&$visit, &$children, &$order) {
            foreach ($children[$parentId] ?? [] as $row) {
                $order[] = $row;
                $visit((int) $row['ID']);
            }
        };
        $visit(0);
        foreach ($order as $row) {
            if (isset($excluded[strtolower((string) $row['ClassName'])]) || !$row['ShowInSearch']) {
                continue;
            }
            $candidates[] = (int) $row['ID'];
        }

        $sections = ['Pages' => []];
        $max = (int) static::config()->get('llms_max_pages');
        # Fetch in batches so a large site does not load every page object at once
        foreach (array_chunk($candidates, 200) as $batch) {
            $pages = [];
            foreach (SiteTree::get()->byIDs($batch) as $p) {
                $pages[$p->ID] = $p;
            }
            foreach ($batch as $id) {
                if (count($sections['Pages']) >= $max) {
                    break 2;
                }
                $page = $pages[$id] ?? null;
                if (!$page || !$this->isEligible($page)) {
                    continue;
                }
                $line = sprintf('- [%s](%s)', $this->oneLine((string) $page->Title), $this->markdownLink($page));
                if ($page->MetaDescription) {
                    $line .= ': ' . $this->oneLine((string) $page->MetaDescription);
                }
                $sections['Pages'][] = $line;
            }
        }

        # Projects add sections (e.g. a catalogue) or reorder: updateLlmsTxtSections(&$sections)
        $this->extend('updateLlmsTxtSections', $sections);
        foreach ($sections as $title => $items) {
            if (!$items) {
                continue;
            }
            $lines[] = '## ' . $title;
            $lines[] = '';
            array_push($lines, ...$items);
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    /**
     * The .md URL to advertise for a page being viewed, or null: advertising off, .md not served, not the live
     * stage (a CMS preview of a draft), or not a page an anonymous visitor may read as .md.
     */
    public function alternateLink(SiteTree $page): ?string
    {
        if (!static::config()->get('advertise')
            || !MarkdownMiddleware::config()->get('enabled')
            || Versioned::get_stage() !== Versioned::LIVE
        ) {
            return null;
        }
        if (!array_key_exists($page->ID, $this->alternateLinks)) {
            $eligible = $this->asAnonymousLive(fn() => $this->isEligible($page));
            $this->alternateLinks[$page->ID] = $eligible ? $this->markdownLink($page) : null;
        }
        return $this->alternateLinks[$page->ID];
    }

    public function markdownLink(SiteTree $page): string
    {
        $link = rtrim($page->AbsoluteLink(), '/');
        # The home page's link is the site root; give it its URLSegment so the .md has a path to sit on
        if (rtrim(Director::absoluteBaseURL(), '/') === $link) {
            $link .= '/' . $page->URLSegment;
        }
        return $link . '.md';
    }

    /**
     * Whether the page may be served as .md (and listed in /llms.txt, advertised, indexed by consumers).
     * Since 1.3.0 a thin wrapper around eligibilityReason(): the same checks in the same order, true when it names
     * no reason.
     */
    public function isEligible(SiteTree $page): bool
    {
        # foreach ((array) static::config()->get('excluded_classes') as $class) {
        #     if (is_a($page, $class)) {
        #         return false;
        #     }
        # }
        # # "Show in search" off = not meant for indexing, so not served or listed either
        # if (!$page->ShowInSearch) {
        #     return false;
        # }
        # if (!$page->canView(null)) {
        #     return false;
        # }
        # # Reached only for pages an anonymous visitor may view, so a project can narrow (leave out a page type or
        # # section) but never widen what is served
        # $eligible = true;
        # $this->extend('updateIsEligible', $eligible, $page);
        # return (bool) $eligible;
        # 1.3.0: the checks moved to eligibilityReason(), so a caller can also learn WHICH one a page failed
        return $this->eligibilityReason($page) === null;
    }

    /**
     * Why a page is not eligible (isEligible() false), or null when it is. The first check that fails, in this order:
     * - INELIGIBLE_EXCLUDED_CLASS: an excluded_classes class or subclass (redirector, virtual and error pages);
     * - INELIGIBLE_NOT_IN_SEARCH: "Show in search" is off;
     * - INELIGIBLE_NOT_VIEWABLE: canView() refuses an anonymous visitor (run it inside asAnonymousLive(), as
     *   isEligible() is, or a logged-in member's rights decide);
     * - INELIGIBLE_HOOK: an updateIsEligible extension left the page out.
     * For reporting (why is this page not served or indexed?); a project's subclass that overrides it changes what
     * isEligible() returns too.
     *
     * @api since 1.3.0
     * @return string|null one of the INELIGIBLE_* constants, or null = eligible
     */
    public function eligibilityReason(SiteTree $page): ?string
    {
        # foreach ((array) static::config()->get('excluded_classes') as $class) {
        #     if (is_a($page, $class)) {
        #         return self::INELIGIBLE_EXCLUDED_CLASS;
        #     }
        # }
        # 1.4.0: PageEligibility decides the page type when the extractor is installed
        if ($this->isExcludedClass($page)) {
            return self::INELIGIBLE_EXCLUDED_CLASS;
        }
        # "Show in search" off = not meant for indexing, so not served or listed either
        if (!$page->ShowInSearch) {
            return self::INELIGIBLE_NOT_IN_SEARCH;
        }
        if (!$page->canView(null)) {
            return self::INELIGIBLE_NOT_VIEWABLE;
        }
        # Reached only for pages an anonymous visitor may view, so a project can narrow (leave out a page type or
        # section) but never widen what is served
        $eligible = true;
        $this->extend('updateIsEligible', $eligible, $page);
        return $eligible ? null : self::INELIGIBLE_HOOK;
    }

    /**
     * Whether the page's type is never served. With the extractor: PageEligibility::isEligible($page, 'markdown')
     * says no (its excluded_classes, then its updateIsEligible hook, which may narrow or widen), or the page is of
     * a class a project added to the deprecated PageMarkdown.excluded_classes. Without it: the 1.3 check against
     * PageMarkdown.excluded_classes.
     */
    protected function isExcludedClass(SiteTree $page): bool
    {
        if (!$this->usesExtractor()) {
            foreach ((array) static::config()->get('excluded_classes') as $class) {
                if (is_a($page, $class)) {
                    return true;
                }
            }
            return false;
        }
        if (!PageEligibility::singleton()->isEligible($page, 'markdown')) {
            return true;
        }
        foreach ($this->legacyExcludedClasses() as $class) {
            if (is_a($page, $class)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Classes a project added to the deprecated PageMarkdown.excluded_classes beyond PageEligibility's list (the
     * PageMarkdown defaults are PageEligibility's defaults). Only with the extractor.
     *
     * @return string[]
     */
    private function legacyExcludedClasses(): array
    {
        $own = array_map('strval', (array) PageEligibility::config()->get('excluded_classes'));
        $extra = array_values(array_diff(array_map('strval', (array) static::config()->get('excluded_classes')), $own));
        if ($extra) {
            $this->deprecated(
                'excluded_classes',
                'PageMarkdown.excluded_classes is deprecated; move its entries to '
                . 'Restruct\Silverstripe\RenderedContentExtractor\PageEligibility.excluded_classes (still honoured until 2.0)'
            );
        }
        return $extra;
    }

    /**
     * The classes /llms.txt leaves out in SQL, before any page is loaded. Empty when a PageEligibility extension
     * is registered: its updateIsEligible hook may let an excluded class back in, which only the per-page check sees.
     *
     * @return string[]
     */
    private function excludedClassesForQuery(): array
    {
        if (!$this->usesExtractor()) {
            return array_map('strval', (array) static::config()->get('excluded_classes'));
        }
        if (PageEligibility::singleton()->getExtensionInstances()) {
            return [];
        }
        return array_merge(PageEligibility::singleton()->getExcludedClasses(), $this->legacyExcludedClasses());
    }

    /**
     * Run $fn on the LIVE stage, as no member, with a controller on the stack. This runs in a middleware, before
     * routing, so no controller exists yet - and page code commonly assumes one (Link() implementations reading
     * Controller::curr()->getRequest(); found on a real site's course pages, 2026-11-11).
     *
     * Public so other consumers of page content (the site search indexer, which runs in a queued job) read pages
     * under exactly the same conditions as the .md output, instead of keeping a copy of this setup.
     *
     * The controller carries a FRESH request with an EMPTY session, also registered as the Injector's HTTPRequest
     * while $fn runs: never the visitor's own request. Until 1.0.1 it was the Injector's request, i.e. the visitor's
     * real session, so a canView() that reads the session (a page visible to one logged-in customer through data in
     * the session, not through a Member) said yes to that visitor, and the .md / llms.txt response, publicly
     * cacheable, carried a page an anonymous visitor may not see (security review 2026-12-02, M3).
     *
     * Since 1.0.2 the fresh request takes over the original request's scheme and Host header (nothing else: no
     * session, no cookies, no other headers). A new HTTPRequest is "http" until told otherwise, so in 1.0.1 every
     * absolute link built under it (the .md "Source:" line, AbsoluteLink()) came out as http:// on an https site.
     *
     * Since 1.4.0, with the extractor installed, this is PageRenderer::isolated(Versioned::LIVE, null, $fn): the same
     * fresh request (scheme and Host carried over; outside a request the scheme of SS_BASE_URL) and empty session,
     * plus what the 1.3 code did not reset inside a CMS request or a job: front-end themes, a fresh Requirements
     * backend and HTTPCacheControlMiddleware, the default reading mode, the Director current page, the site locale.
     * PageRenderer::isRendering() is true while $fn runs, so page code can skip side effects (view counters, mail).
     */
    public function asAnonymousLive(callable $fn): mixed
    {
        if ($this->usesExtractor()) {
            return PageRenderer::singleton()->isolated(Versioned::LIVE, null, $fn);
        }
        return Versioned::withVersionedMode(function () use ($fn) {
            Versioned::set_stage(Versioned::LIVE);
            $controller = ContentController::create();
            # $request = Injector::inst()->has(HTTPRequest::class)
            #     ? Injector::inst()->get(HTTPRequest::class)
            #     : new HTTPRequest('GET', '/');
            # if (!$request->hasSession()) {
            #     $request->setSession(new Session([]));
            # }
            $request = new HTTPRequest('GET', '/');
            $request->setSession(new Session([]));
            # Code that asks the Injector for "the" request (instead of Controller::curr()) gets the same blank one
            $injector = Injector::inst();
            $previous = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
            # Where the site is reached (1.0.2): scheme and host only, so absolute links keep https
            $this->carryOrigin($previous, $request);
            $injector->registerService($request, HTTPRequest::class);
            $controller->setRequest($request);
            $controller->pushCurrent();
            try {
                return Member::actAs(null, $fn);
            } finally {
                $controller->popCurrent();
                if ($previous !== null) {
                    $injector->registerService($previous, HTTPRequest::class);
                } else {
                    $injector->unregisterNamedObject(HTTPRequest::class);
                }
            }
        });
    }

    /**
     * Copy the scheme and the Host header of the original request onto the fresh one asAnonymousLive() renders
     * with. The original is the Injector's HTTPRequest, else the current controller's request; without either (a
     * queued job, the CLI) the fresh request keeps its defaults and Director falls back to the configured base URL
     * as before. Never the session, cookies or any other header: those are what the fresh request is for.
     */
    protected function carryOrigin(?HTTPRequest $original, HTTPRequest $fresh): void
    {
        if ($original === null) {
            # SS5 has has_curr() and warns from curr() without a controller; SS6 dropped has_curr(), curr() is nullable
            $current = method_exists(Controller::class, 'has_curr')
                ? (Controller::has_curr() ? Controller::curr() : null)
                : Controller::curr();
            $original = $current?->getRequest();
        }
        if (!$original instanceof HTTPRequest) {
            return;
        }
        $scheme = strtolower((string) $original->getScheme());
        if ($scheme === 'http' || $scheme === 'https') {
            $fresh->setScheme($scheme);
        }
        $host = (string) $original->getHeader('Host');
        if ($host !== '') {
            $fresh->addHeader('Host', $host);
        }
    }

    private function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags($text)));
    }
}
