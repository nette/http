<?php declare(strict_types=1);

use Nette\Http;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('no strict cookie', function () {
	$request = new Http\Request(new Http\UrlScript);
	Assert::false($request->isSameSite());

	$request = new Http\Request(new Http\UrlScript, headers: ['Sec-Fetch-Site' => 'same-origin']);
	Assert::false($request->isSameSite());
});


test('strict cookie without Sec-Fetch-Site', function () {
	$request = new Http\Request(new Http\UrlScript, cookies: ['_nss' => '1']);
	Assert::true($request->isSameSite());
});


test('strict cookie with Sec-Fetch-Site', function () {
	$check = fn(string $site) => (new Http\Request(
		new Http\UrlScript,
		cookies: ['_nss' => '1'],
		headers: ['Sec-Fetch-Site' => $site],
	))->isSameSite();

	Assert::true($check('same-origin'));
	Assert::true($check('same-site'));
	Assert::true($check('none'));
	Assert::false($check('cross-site')); // planted cookie
});
