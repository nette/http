# CSRF protection via Sec-Fetch headers instead of tokens and cookies

## Status

Accepted. Implemented in branch `v3.4` (released in 3.4.0): `Request::isFrom()`,
the `FetchSite` and `FetchDest` enums in `src/Http/enums.php`, and a fallback in
`Helpers::initCookie()`. The `Origin` header takes part in the fallback since 3.4.4.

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
  < 16.4). `isFrom()` asks two witnesses in turn:
  1. an `Origin` header equal to the origin of the requested URL proves
     `SameOrigin`. Browsers send it with every POST and a foreign page cannot forge
     it. It needs no cooperation of the application, so it also covers standalone
     forms of nette/forms, where nobody sends the cookie;
  2. the `_nss` cookie proves only that the request is not cross-site, so it
     answers true when the requested values include something other than
     `CrossSite`. It covers signals called by a link, because browsers omit
     `Origin` on a same-origin GET.

  Neither can determine `$dest` and `$user`; when they are given, the answer is
  `false`.
- **The `_nss` cookie is sent only in response to a request without
  `Sec-Fetch-Site`** by `Helpers::initCookie()`, which `HttpExtension` calls. Over
  HTTPS, modern browsers do not receive the cookie.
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
- **Use `Referer` in the fallback of 3.4.** After a redirect through a foreign site
  it still names the original page, whereas Firefox withholds the strict cookie, so
  it would weaken a check that the cookie does better.

## Consequences (BC)

- **Direct navigation is no longer same-site.** A link from an e-mail or a
  manually entered URL has `Sec-Fetch-Site: none`; previously the present cookie
  let it pass as same-site. Code relying on the old behavior must explicitly add
  `FetchSite::None`.
- `isFrom(FetchSite::SameOrigin)` is stricter than the old cookie check: it
  requires an exact match of scheme, host and port. The cookie in the fallback
  does not: over plain `http://` it still lets through another port or subdomain.
- `isSameSite()` keeps working (deprecated), but its semantics change per the
  points above - subdomain attacks can now be excluded by choosing `SameOrigin`.
- Browsers with Sec-Fetch stop receiving the `_nss` cookie; the response is
  cleaner by one Set-Cookie header.
