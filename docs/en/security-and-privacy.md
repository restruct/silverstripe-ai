# Security and privacy

What the module does with keys, prompts, replies and money, and what a site owner still has to decide.

## API keys

- Keys are read from environment variables only (names in `AISettings`). Nothing reads a key from YAML, the
  database or a CMS field. Do not commit keys.
- A key with control characters is treated as missing: such a value would make the HTTP library throw an
  exception that quotes the header, i.e. the key, into an error an editor could see. The log line names the
  provider, never the value.
- `AIProviderException` messages hold the provider, the HTTP status and the provider's own error text from the
  response. Never the key, the request headers or the request body (which holds the prompt). The underlying Guzzle
  exception is not chained, because it carries the request and its headers, and error trackers serialise exception
  chains.
- Give each site and each environment its own key. A leaked key is then one site's problem, and the provider's
  usage report per key is the real cost per site.
- A provider-specific key (`AI_INTEGRATION_ANTHROPIC_KEY`, `AI_INTEGRATION_OPENAI_KEY`) always wins. The generic
  `AI_INTEGRATION_API_KEY` is sent only to the provider it belongs to: the one named in
  `AISettings.generic_key_provider`, else the one its prefix says (`sk-ant-` Anthropic, any other `sk-` OpenAI). A
  key that is neither named nor recognisable is used for any provider. Before 1.0.1 a site that set only the
  generic key and used both providers sent one vendor's key to the other on every call. With two providers, set
  both specific keys.

## Prompts and replies are not logged

- The usage log (`AIUsageLog`) holds feature, provider, model, token counts, status, error class, duration, stop
  reason, a retry flag and the caller's request key. No prompt text, no reply text, no member, no IP address.
- The module writes no prompt or reply to the application log, with one exception: when
  `AIContentAnalyzer::parseJsonResponse()` cannot parse a reply as JSON, it logs the first 500 characters of the
  reply at warning level, to make a broken prompt diagnosable. A reply can echo the input; if your inputs hold
  personal data, either use [structured output](provider-layer.md#structured-output-jsonschemapayload) (which
  does not go through that method) or keep warning-level logs under the same protection as the data.
- An analyzer logs one info line per call with the context's `code` value when you pass one (`Analyzed <code>
  with <provider>: ...`). Do not put personal data in `$context['code']`.
- What you send to a provider is your decision and your responsibility: the module sends the payload you build.
  If prompts carry personal data, the provider is a processor of that data; check its data-processing terms and
  say so in your privacy statement.

## UTF-8 sanitising

Every string in every payload is made valid UTF-8 at the request boundary (invalid byte sequences are replaced),
and anything that is not a scalar, null or array is refused before the network. One mangled byte in user input
therefore cannot fail a whole call, and no object can smuggle its own JSON into a payload.

## Budgets fail closed

- A feature over its monthly cap, or over its daily cap (by default a tenth of the monthly one, since 1.0.1), is
  refused before anything is sent (`AIBudgetExceededException`), and the refusal is written to the usage log. The
  daily cap limits what one abusive client can cost in a day, and turns "off until next month" into "off until
  tomorrow".
- The first refusal of a feature per `refusal_error_interval` (an hour) is logged at error level, later ones at
  info level, so an error tracker is not flooded while the cap holds (each refusal still has its usage row).
- When spend crosses 50% and 80% of a cap (`alert_thresholds`), one line is logged (warning, then error), once per
  period: the warning comes before the refusal, not with it.
- A capped feature whose usage cannot be counted (the log table is missing or unreadable) is refused too
  (`AIConfigurationException`), rather than running uncounted.
- A feature key that does not fit the log column (over 100 characters, or empty) is refused, because its spend
  could never be summed.
- A usage row that fails to write while it counts toward a cap is logged at error level: that spend is invisible
  to the cap.
- Limits of the cap: calls running at the same moment are not counted until they finish, so a burst can overshoot
  a cap by their cost. The estimate uses list rates per family, not the invoice.
- Comparison runs (`compareVariants()`, `bin/ai-compare.php`) log under their own feature key and the CLI refuses a
  live run without `--max-eur`.

## Public endpoints

Installing the module opens none. The Markdown pages and `/llms.txt` are off until `MarkdownMiddleware.enabled` is
set. When on:

- only content an anonymous visitor may see on the live stage is served, whoever asks (checks run as no member, on
  the live stage, with a fresh request and an empty session: since 1.0.1 the visitor's own session never reaches
  page code, so a `canView()` that reads the session cannot open a page here. Of the original request only the
  scheme and the `Host` header are carried over (1.0.2), so absolute links keep `https://`);
- pages with "Show in search" off are not served;
- the responses are the same for everyone. A request without a session cookie gets a publicly cacheable response;
  one with a session cookie gets `private` (since 1.0.1), and every response carries `Vary: Cookie` and
  `X-Robots-Tag: noindex`;
- the middleware runs after the framework's core security middlewares, so basic auth and allowed-hosts checks
  apply to `.md` requests as to pages.

Check before switching it on that nothing you consider private is reachable as a public page (a page that relies
on obscurity of its URL is listed in `/llms.txt`).

## CMS access

- The usage log is read-only: no create, edit, delete or import (importing rows would forge cost history).
- Prompts can be edited by holders of `AI_EDIT_PROMPTS` only; every save is versioned with a reason. A prompt edit
  changes what is sent on the next call, so grant it like content-publishing rights.
- The command-line comparison task runs only on the command line, or for ADMIN when called from code.

## Reporting a vulnerability

Please report security issues privately, not in a public issue: see [SECURITY.md](../../SECURITY.md) (GitHub's
private vulnerability reporting, under the repository's **Security** tab).
