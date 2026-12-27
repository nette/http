<?php

declare(strict_types=1);

use Nette\Http;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function isSameSite(array $cookies, array $headers): bool
{
	return (new Http\Request(new Http\UrlScript, null, null, $cookies, $headers))->isSameSite();
}


test('no strict cookie', function () {
	Assert::false(isSameSite([], []));
	Assert::false(isSameSite([], ['Sec-Fetch-Site' => 'same-origin']));
});


test('strict cookie without Sec-Fetch-Site', function () {
	Assert::true(isSameSite(['_nss' => '1'], []));
});


test('strict cookie with Sec-Fetch-Site', function () {
	Assert::true(isSameSite(['_nss' => '1'], ['Sec-Fetch-Site' => 'same-origin']));
	Assert::true(isSameSite(['_nss' => '1'], ['Sec-Fetch-Site' => 'same-site']));
	Assert::true(isSameSite(['_nss' => '1'], ['Sec-Fetch-Site' => 'none']));
	Assert::false(isSameSite(['_nss' => '1'], ['Sec-Fetch-Site' => 'cross-site'])); // planted cookie
});
