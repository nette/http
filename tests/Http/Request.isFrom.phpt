<?php declare(strict_types=1);

use Nette\Http;
use Nette\Http\{FetchDest, FetchSite};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('matches Sec-Fetch-Site', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'same-origin',
	]);

	Assert::true($request->isFrom(FetchSite::SameOrigin));
	Assert::false($request->isFrom(FetchSite::CrossSite));
});


test('matches site & dest', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'same-origin',
		'Sec-Fetch-Dest' => 'document',
	]);

	Assert::true($request->isFrom(FetchSite::SameOrigin, FetchDest::Document));
	Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Empty));
});


test('matches site, dest & user', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'same-origin',
		'Sec-Fetch-Dest' => 'document',
		'Sec-Fetch-User' => '?1',
	]);

	Assert::true($request->isFrom(FetchSite::SameOrigin, FetchDest::Document, user: true));
	Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Document, user: false));
});


test('user-activation flag', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'same-origin',
		'Sec-Fetch-Dest' => 'empty',
	]);

	Assert::false($request->isFrom(FetchSite::SameOrigin, user: true));
	Assert::true($request->isFrom(FetchSite::SameOrigin, user: false));
});


test('fails when expected header missing', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'same-origin',
	]);

	Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Document));
});


test('accepts multiple expected values', function () {
	$request = new Http\Request(new Http\UrlScript, headers: [
		'Sec-Fetch-Site' => 'cross-site',
		'Sec-Fetch-Dest' => 'image',
	]);

	Assert::true($request->isFrom([FetchSite::SameOrigin, FetchSite::CrossSite], [FetchDest::Document, FetchDest::Image]));
	Assert::false($request->isFrom([FetchSite::CrossSite], [FetchDest::Document]));
	Assert::false($request->isFrom([FetchSite::SameOrigin], [FetchDest::Image]));
});


test('unknown header value matches nothing', function () {
	$request = new Http\Request(new Http\UrlScript, headers: ['Sec-Fetch-Site' => 'garbage']);
	Assert::false($request->isFrom(FetchSite::SameOrigin));
	Assert::false($request->isFrom(FetchSite::CrossSite));
});


test('no header, no cookie returns false', function () {
	$request = new Http\Request(new Http\UrlScript);

	Assert::false($request->isFrom(FetchSite::SameOrigin));
	Assert::false($request->isFrom(FetchSite::CrossSite));
});


test('cookie fallback proves only "not cross-site"', function () {
	$request = new Http\Request(new Http\UrlScript, cookies: [
		Http\Helpers::StrictCookieName => '1',
	]);

	Assert::true($request->isFrom(FetchSite::SameOrigin));
	Assert::true($request->isFrom(FetchSite::SameSite));
	Assert::true($request->isFrom(FetchSite::None));
	Assert::true($request->isFrom([FetchSite::SameOrigin, FetchSite::CrossSite]));
	Assert::false($request->isFrom(FetchSite::CrossSite));
});


test('cookie fallback fails closed for dest & user', function () {
	$request = new Http\Request(new Http\UrlScript, cookies: [
		Http\Helpers::StrictCookieName => '1',
	]);

	// dest/user can't be proven by the cookie alone, so a stricter check must not pass
	Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Document));
	Assert::false($request->isFrom(FetchSite::SameOrigin, user: true));
	Assert::false($request->isFrom(FetchSite::SameOrigin, user: false));
});


test('cookie fallback not used when Sec-Fetch-Site present', function () {
	$request = new Http\Request(new Http\UrlScript, cookies: [
		Http\Helpers::StrictCookieName => '1',
	], headers: [
		'Sec-Fetch-Site' => 'cross-site',
	]);

	Assert::false($request->isFrom(FetchSite::SameOrigin));
	Assert::true($request->isFrom(FetchSite::CrossSite));
});


test('Origin fallback proves only same-origin', function () {
	$request = new Http\Request(new Http\UrlScript('http://example.com:8080/path'), headers: [
		'Origin' => 'http://example.com:8080',
	]);

	Assert::true($request->isFrom(FetchSite::SameOrigin));
	Assert::true($request->isFrom([FetchSite::CrossSite, FetchSite::SameOrigin]));
	Assert::false($request->isFrom(FetchSite::SameSite));
	Assert::false($request->isFrom(FetchSite::None));
	Assert::false($request->isFrom(FetchSite::CrossSite));
});


test('Origin fallback requires the origin of the URL', function () {
	$cases = [
		['http://example.com/', 'http://evil.com'],
		['http://example.com/', 'http://example.com:8080'],
		['http://example.com:8080/', 'http://example.com'],
		['http://example.com/', 'https://example.com'],
		['https://example.com/', 'http://example.com'],
		['http://example.com/', 'http://sub.example.com'],
		['http://sub.example.com/', 'http://example.com'],
		['http://example.com/', 'null'],
	];

	foreach ($cases as [$url, $origin]) {
		$request = new Http\Request(new Http\UrlScript($url), headers: ['Origin' => $origin]);
		Assert::false($request->isFrom(FetchSite::SameOrigin), "$origin -> $url");
	}
});


test('Origin fallback fails closed for dest & user', function () {
	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
		'Origin' => 'http://example.com',
	]);

	Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Document));
	Assert::false($request->isFrom(FetchSite::SameOrigin, user: true));
	Assert::false($request->isFrom(FetchSite::SameOrigin, user: false));
});


test('Origin fallback not used when Sec-Fetch-Site present', function () {
	foreach (['cross-site', 'garbage'] as $site) {
		$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
			'Sec-Fetch-Site' => $site,
			'Origin' => 'http://example.com',
		]);
		Assert::false($request->isFrom(FetchSite::SameOrigin), $site);
	}

	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
		'Sec-Fetch-Site' => 'same-origin',
		'Origin' => 'http://evil.com',
	]);
	Assert::true($request->isFrom(FetchSite::SameOrigin));
});


test('cookie fallback works with any Origin', function () {
	foreach (['http://example.com', 'http://evil.com', 'null'] as $origin) {
		$request = new Http\Request(new Http\UrlScript('http://example.com/'), cookies: [
			Http\Helpers::StrictCookieName => '1',
		], headers: [
			'Origin' => $origin,
		]);

		Assert::true($request->isFrom(FetchSite::SameOrigin), $origin);
		Assert::true($request->isFrom(FetchSite::SameSite), $origin);
		Assert::true($request->isFrom(FetchSite::None), $origin);
		Assert::false($request->isFrom(FetchSite::CrossSite), $origin);
	}
});


test('Referer plays no role', function () {
	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
		'Referer' => 'http://example.com/',
	]);
	Assert::false($request->isFrom(FetchSite::SameOrigin));

	$request = new Http\Request(new Http\UrlScript('http://example.com/'), cookies: [
		Http\Helpers::StrictCookieName => '1',
	], headers: [
		'Referer' => 'http://evil.com/',
	]);
	Assert::true($request->isFrom(FetchSite::SameOrigin));
});


test('isSameSite() via Sec-Fetch-Site', function () {
	foreach (['same-origin', 'same-site'] as $site) {
		$request = new Http\Request(new Http\UrlScript, headers: ['Sec-Fetch-Site' => $site]);
		Assert::true($request->isSameSite(), $site);
	}

	foreach (['cross-site', 'none'] as $site) {
		$request = new Http\Request(new Http\UrlScript, headers: ['Sec-Fetch-Site' => $site]);
		Assert::false($request->isSameSite(), $site);
	}
});


test('isSameSite() via cookie fallback', function () {
	$request = new Http\Request(new Http\UrlScript, cookies: [
		Http\Helpers::StrictCookieName => '1',
	]);
	Assert::true($request->isSameSite());

	$request = new Http\Request(new Http\UrlScript);
	Assert::false($request->isSameSite());
});


test('isSameSite() via Origin fallback', function () {
	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: ['Origin' => 'http://example.com']);
	Assert::true($request->isSameSite());

	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: ['Origin' => 'http://sub.example.com']);
	Assert::false($request->isSameSite());
});
