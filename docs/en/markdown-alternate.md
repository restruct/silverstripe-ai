# Markdown pages and llms.txt

With silverstripe/cms installed, the module can serve each published page as Markdown at `<page-url>.md`, and an
index of those pages at `/llms.txt` (the [llmstxt.org](https://llmstxt.org) shape). Agents and crawlers then read
the page's content without menus, scripts and markup. No AI call is involved.

**Off by default:** installing the module opens no public endpoint. Switch it on per site:

```yaml
Restruct\AI\Control\MarkdownMiddleware:
  enabled: true
```

## Rendering and narrowing

Since 1.4.0 the page rendering isolation, the narrowing to the page's content and the page-type check come from
[restruct/silverstripe-rendered-content-extractor](https://github.com/restruct/silverstripe-rendered-content-extractor) (^0.1.2), when it is installed:

```
composer require restruct/silverstripe-rendered-content-extractor:^0.1.2
```

It is a suggest, not a requirement, because it needs silverstripe/cms, which this module only suggests too. Its
README is the reference for what it resets during a render, `ContentNarrower` (`ignore_selectors`,
`content_selectors`, `custom_content_selectors`, the `updateContentSelectors` hook) and `PageEligibility`
(`excluded_classes`, the `updateIsEligible` hook, called here with the context `'markdown'`).

Without it, the 1.3 rendering and narrowing run unchanged. That fallback is **deprecated** and goes in 2.0, as do
the `PageMarkdown.ignore_selectors` and `PageMarkdown.excluded_classes` keys; see
[Upgrading](upgrading.md#from-13x-to-140).

## What is served

Only pages that are **published and viewable by an anonymous visitor** are served, whoever asks: every check runs
on the live stage and as no member, so a CMS user asking for a draft gets a 404 too. Also left out: redirector,
virtual and error pages (subclasses included; `PageEligibility.excluded_classes` of the extractor, plus anything a
project still lists in the deprecated `PageMarkdown.excluded_classes`), and pages with "Show in search" off.

A `.md` request for a live page that may not be served gets a plain-text 404. A `.md` URL that is not a page at all
goes on to normal routing.

URLs whose first segment is in `MarkdownMiddleware.excluded_prefixes` (`admin`, `dev`, `assets`, `resources`,
`_resources`, `Security`) are never handled. Only GET and HEAD are.

The home page's `.md` is at `/<its URLSegment>.md` (e.g. `/home.md`), since the site root has no path to put
`.md` on.

## What a page contributes

Its in-page HTML, in this order of preference:

1. the page rendered through its own controller (what a visitor reads: fields, related records, blocks; no menu or
   footer), with a root template `<Class>_Markdown.ss` if the theme has one along the page's class ancestry
   (`Page_Markdown.ss`, `App/Pages/ProductPage_Markdown.ss`), else its `$Layout` template. Works the same on SS5 and
   SS6;
2. neither template: the full page, narrowed to its content: with the extractor, the first visible `<main>`, else
   `[role=main]`, else the body (a project can name its own container first, see the extractor's README); without
   it (deprecated), `<main>` only when the page has a header, footer or nav;
3. rendering refused or failed (init redirects or denies, a template error; logged at warning level): the Content
   field.

A root template replaces the page's main template for `.md` output only. It includes `$Layout` (resolved as usual,
so `Layout/ProductPage.ss`) and can add `$Title` or other fields around it:

```
<%-- themes/mytheme/templates/Page_Markdown.ss --%>
<h1>$Title</h1>
$Layout
```

Template output gets no module heading, since the Layout normally has its own `h1`. The Content fallback gets
`# Title` and `> MetaDescription`. Every response starts with a `Source:` line holding the page's absolute URL.
Links in the output are absolute.

The HTML is converted with league/html-to-markdown (ATX headings). Elements in `HtmlToMarkdown.remove_nodes`
(`script style noscript iframe form button svg template`) are dropped with their content.

## Leaving parts of a page out

In a template, `data-content-ignore` (with the extractor) or `data-ai-ignore` (both versions) on an element drops
it (breadcrumbs, share bars):

```
<nav class="breadcrumbs" data-content-ignore>...</nav>
```

To drop a kind of element site-wide without touching templates, list it in the extractor's
`ContentNarrower.ignore_selectors`. An entry is a CSS compound selector (`tag`, `.class`, `#id`, `[attr]`,
`[attr=value]`, combined without spaces, e.g. `i.material-icons`; the extractor also takes `:not(...)`) or an XPath
expression (starting with `/` or `(`):

```yaml
Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower:
  ignore_selectors:
    - '.material-icons'     # icon-font ligatures would otherwise come out as words ("payment", "event")
    - '//div[@role="dialog"]'
```

The defaults are `[data-content-ignore]`, `[data-ai-ignore]` and the Vue directives (`[v-if]`, `[v-else-if]`,
`[v-else]`, `[v-for]`, `[v-cloak]`, `[v-show]`), whose text is template syntax until a browser runs them. A
project's entries are added to those. An entry that is neither form is logged at error level and skipped.

Entries a project added to the 1.3 key, `Restruct\AI\Markdown\PageMarkdown.ignore_selectors`, still apply in 1.4.x
(deprecated, removed in 2.0); without the extractor that key is the only one read.

## Advertising the `.md`

Each eligible page points at its `.md` in two ways:

- `<link rel="alternate" type="text/markdown" href="...md">` through `$MetaTags`;
- a `Link: <...md>; rel="alternate"; type="text/markdown"` response header (added to any existing `Link` header).

Only on the live stage, only for pages that serve a `.md`, and only while the middleware is enabled. Opt out with
`PageMarkdown.advertise: false`. `/llms.txt` needs no pointer: agents look for it at the site root.

## llms.txt

`/llms.txt` lists the site title (`# ...`), the SiteConfig tagline (`> ...`), then a `## Pages` section with one line
per eligible page, in site-tree order: `- [Title](<page>.md): MetaDescription`. At most `llms_max_pages` (500)
pages.

It is rebuilt at most once per `PageMarkdown.llms_cache_seconds` (3600): a cold build walks every page, which takes
seconds on a large site. New pages appear within that time.

Add or reorder sections with the `updateLlmsTxtSections` hook, see [Extension hooks](hooks.md).

## Response headers

Both answers are publicly cacheable for `MarkdownMiddleware.max_age` seconds (3600): their content is the anonymous
view, the same for everyone. They carry `X-Robots-Tag: noindex`, because a `.md` is a copy of a page, not a page of
its own. Content types: `text/markdown; charset=utf-8` and `text/plain; charset=utf-8`.

## Middleware order

The middleware is registered after the framework's request processors and core security middlewares
(`After: '#requestprocessors', '#coresecurity'`), so a `.md` request passes the same checks as a page request
(allowed hosts, session, basic auth).

## Using the Markdown in code

| `PageMarkdown` method | Returns |
|---|---|
| `markdownFor($page)` | the page's Markdown, as served |
| `pageHtml($page)` | the page's in-page HTML (before narrowing and conversion) |
| `isEligible($page)` | whether the page may be served |
| `eligibilityReason($page)` | why it may not (1.3.0): `PageMarkdown::INELIGIBLE_EXCLUDED_CLASS`, `INELIGIBLE_NOT_IN_SEARCH`, `INELIGIBLE_NOT_VIEWABLE` or `INELIGIBLE_HOOK` (the first check that fails, in that order), or null when it may. Call it inside `asAnonymousLive()`, as the module does, so canView() is the anonymous one |
| `findPage($link)` | the live, anonymously viewable page at a link, or null |
| `asAnonymousLive($fn)` | runs `$fn` on the live stage, as no member, with a controller on the stack: read page content under the same conditions as the `.md` output (e.g. from a queued job). With the extractor (1.4.0) this is `PageRenderer::isolated(Versioned::LIVE, null, $fn)`, and `PageRenderer::isRendering()` is true inside it, so page code can skip side effects (view counters, mail) |
| `llmsTxt()` | the `/llms.txt` body |
| `markdownLink($page)`, `alternateLink($page)` | the `.md` URL; the URL to advertise or null |
