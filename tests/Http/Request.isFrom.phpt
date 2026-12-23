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


test('no headers returns false', function () {
	foreach (['/', 'http://example.com/'] as $url) {
		$request = new Http\Request(new Http\UrlScript($url));

		Assert::false($request->isFrom(FetchSite::SameOrigin), $url);
		Assert::false($request->isFrom(FetchSite::CrossSite), $url);
	}
});


test('Origin & Referer fallback proves only same-origin', function () {
	$cases = [
		['Origin' => 'http://example.com:8080'],
		['Referer' => 'http://example.com:8080/'],
		['Referer' => 'http://example.com:8080/page?id=1'],
	];

	foreach ($cases as $headers) {
		$request = new Http\Request(new Http\UrlScript('http://example.com:8080/path'), headers: $headers);

		Assert::true($request->isFrom(FetchSite::SameOrigin));
		Assert::true($request->isFrom([FetchSite::CrossSite, FetchSite::SameOrigin]));
		Assert::false($request->isFrom(FetchSite::SameSite));
		Assert::false($request->isFrom(FetchSite::None));
		Assert::false($request->isFrom(FetchSite::CrossSite));
	}
});


test('Origin & Referer fallback requires the origin of the URL', function () {
	$cases = [
		['http://example.com/', 'http://evil.com'],
		['http://example.com/', 'http://example.com.evil.com'],
		['http://example.com/', 'http://example.com@evil.com'],
		['http://example.com/', 'http://example.com:8080'],
		['http://example.com:8080/', 'http://example.com'],
		['http://example.com/', 'https://example.com'],
		['https://example.com/', 'http://example.com'],
		['http://example.com/', 'http://sub.example.com'],
		['http://sub.example.com/', 'http://example.com'],
	];

	foreach ($cases as [$url, $source]) {
		$request = new Http\Request(new Http\UrlScript($url), headers: ['Origin' => $source]);
		Assert::false($request->isFrom(FetchSite::SameOrigin), "Origin $source -> $url");

		$request = new Http\Request(new Http\UrlScript($url), headers: ['Referer' => $source . '/']);
		Assert::false($request->isFrom(FetchSite::SameOrigin), "Referer $source/ -> $url");
	}
});


test('Referer is ignored when Origin is present', function () {
	foreach (['http://evil.com', 'null', ''] as $origin) {
		$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
			'Origin' => $origin,
			'Referer' => 'http://example.com/',
		]);
		Assert::false($request->isFrom(FetchSite::SameOrigin), $origin);
	}

	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
		'Origin' => 'http://example.com',
		'Referer' => 'http://evil.com/',
	]);
	Assert::true($request->isFrom(FetchSite::SameOrigin));
});


test('malformed Origin & Referer match nothing', function () {
	foreach (['', 'garbage', '/', 'http:', 'http://', 'http:///path', 'http://example.com:port', "\xFF\x00"] as $value) {
		foreach (['Origin', 'Referer'] as $header) {
			$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [$header => $value]);
			Assert::false($request->isFrom(FetchSite::SameOrigin), "$header: $value");
		}
	}
});


test('nothing matches a URL without host', function () { // the Host header is missing or invalid
	$url = new Http\UrlScript('http://example.com/')->withHost('');
	foreach ([
		[],
		['Origin' => 'http://evil.com'],
		['Referer' => 'http://evil.com/'],
		['Origin' => ''],
		['Origin' => 'http:'],
	] as $headers) {
		$request = new Http\Request($url, headers: $headers);
		Assert::false($request->isFrom(FetchSite::SameOrigin));
	}
});


test('Origin & Referer fallback fails closed for dest & user', function () {
	foreach (['Origin' => 'http://example.com', 'Referer' => 'http://example.com/'] as $header => $value) {
		$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [$header => $value]);

		Assert::false($request->isFrom(FetchSite::SameOrigin, FetchDest::Document), $header);
		Assert::false($request->isFrom(FetchSite::SameOrigin, user: true), $header);
		Assert::false($request->isFrom(FetchSite::SameOrigin, user: false), $header);
	}
});


test('Origin & Referer fallback not used when Sec-Fetch-Site present', function () {
	foreach (['cross-site', 'garbage'] as $site) {
		$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
			'Sec-Fetch-Site' => $site,
			'Origin' => 'http://example.com',
			'Referer' => 'http://example.com/',
		]);
		Assert::false($request->isFrom(FetchSite::SameOrigin), $site);
	}

	$request = new Http\Request(new Http\UrlScript('http://example.com/'), headers: [
		'Sec-Fetch-Site' => 'same-origin',
		'Origin' => 'http://evil.com',
		'Referer' => 'http://evil.com/',
	]);
	Assert::true($request->isFrom(FetchSite::SameOrigin));
});
