# CSRF protection via Sec-Fetch headers instead of tokens and cookies

## Status

Accepted. `Request::isFrom()` and the `FetchSite` and `FetchDest` enums in
`src/Http/enums.php` came with 3.4.0. In 4.0 there is no `_nss` cookie; requests
without the headers are judged by `Origin` and `Referer`.

## Context

CSRF defense in Nette went through two generations:

1. **Synchronizer token** (`$form->addProtection()`): a token generated into the
   session and verified on submission. Stateful (requires a session), opt-in per
   form - forget it on one form and that form is unprotected.
2. **SameSite cookie `_nss`** (formerly `nette-samesite`): a `SameSite=Strict`
   cookie whose presence is checked by `Request::isSameSite()`. More stateless,
   but flawed:
   - it does not distinguish *origin* from *site* - subdomains (typically hosting
     user content) pass the check as "our own" requests;
   - direct navigation (a link from an e-mail, typing a URL) carries the cookie,
     so it looks same-site;
   - it can say nothing about the request type or whether a user initiated it.

Modern browsers meanwhile added the `Sec-Fetch-*` headers, which state the
request context directly: `Sec-Fetch-Site` (`same-origin` / `same-site` /
`cross-site` / `none`), `Sec-Fetch-Dest` (document, image, script, ...) and
`Sec-Fetch-User` (`?1` = the action was initiated by the user). They cannot be
set by JavaScript or extensions and are stateless. Two gaps remain:

- Safari < 16.4 never sends them;
- **no browser sends them over plain `http://`**, except to localhost, because they
  are limited to potentially trustworthy URLs. That concerns intranets, access by
  an IP address and development on a host such as `http://project.test`
  (`http://project.localhost` counts as localhost).

## Decision

- A new method **`Request::isFrom(FetchSite|array $site, FetchDest|array|null
  $dest = null, ?bool $user = null)`** reads the `Sec-Fetch-Site`,
  `Sec-Fetch-Dest` and `Sec-Fetch-User` headers. The values are backed enums
  `FetchSite` and `FetchDest`, so the query reads type-safely: "did the request
  come from my origin and was it user-initiated?" =
  `isFrom(FetchSite::SameOrigin, user: true)`.
- **Fallback for requests without `Sec-Fetch-Site`** (plain `http://`, Safari
  < 16.4): the `Origin` header, or `Referer` when there is no `Origin` at all, is
  compared with the origin of the requested URL. A match proves `SameOrigin`,
  anything else is `false`.
  - `Origin` comes with every POST, so it covers forms. **Browsers omit it on a
    same-origin GET, so signals called by a link stand on `Referer` alone.**
  - A foreign page can forge neither. It can only suppress them, and then the
    request is refused.
  - `Origin: null` is a present header, `Referer` does not replace it.
  - `$dest` and `$user` cannot be determined this way; when they are given, the
    answer is `false`.
- **There is no cookie.** In 3.x, a `SameSite=Strict` cookie `_nss` stood behind the
  headers.
- **`isSameSite()` is deprecated** and delegates to
  `isFrom([FetchSite::SameSite, FetchSite::SameOrigin])`.
- Automatic protection of forms and signals on top of `isFrom()` is built by
  nette/forms 3.3 and nette/application 3.3; `$form->addProtection()` is no
  longer needed.

## Rejected alternatives

- **Keep the session token as the primary mechanism.** Stateful, opt-in, prone
  to being forgotten; the browser now supplies the same information more reliably
  and without server state.
- **Keep detection via the `_nss` cookie only.** It does not distinguish origin
  from site, treats direct navigation as same-site, and does not scale to queries
  like "did the user initiate it?" / "is the destination a document?".
- **Check the `Origin`/`Referer` headers as the primary mechanism.** `Origin` is
  not sent on same-origin GET, `Referer` is often suppressed by policies and
  clients; Sec-Fetch is designed exactly for this purpose and covers all requests.
- **Keep the cookie for plain `http://`.** It would work even where `Referer` is
  suppressed, but it lets through requests from other ports and subdomains, puts a
  Set-Cookie into every response and has to be sent by somebody, which a
  standalone form cannot do once the output has started.

## Consequences (BC)

- **Direct navigation is no longer same-site.** A link from an e-mail or a
  manually entered URL has `Sec-Fetch-Site: none`; previously the present cookie
  let it pass as same-site. Code relying on the old behavior must explicitly add
  `FetchSite::None`.
- `isFrom(FetchSite::SameOrigin)` is stricter than the old cookie check: it
  requires an exact match of scheme, host and port.
- `isSameSite()` keeps working (deprecated), but its semantics change per the
  points above - subdomain attacks can now be excluded by choosing `SameOrigin`.
- **Over plain `http://`, a page with `Referrer-Policy: no-referrer` can neither
  submit a form nor call a signal**: the browser sends `Origin: null` and no
  `Referer`. The same holds for a link to a signal with `rel="noreferrer"`. The way
  out is HTTPS, another policy (`same-origin`, `strict-origin-when-cross-origin`),
  or a host under `.localhost` for development.
- Over plain `http://`, a link that leads through a redirect of a foreign site back
  to a signal passes, because `Referer` still names the original page. Over HTTPS,
  `Sec-Fetch-Site` catches it.
- The comparison needs the right URL: behind a proxy that changes `Host`, the proxy
  must be configured as trusted, otherwise requests over plain `http://` fail.
