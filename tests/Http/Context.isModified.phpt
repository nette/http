<?php declare(strict_types=1);

/**
 * Test: Nette\Http\Context::isModified() and ETag.
 */

use Nette\Http\{Context, IResponse, Request, Response, UrlScript};
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function isModified(?string $ifNoneMatch, ?string $etag = 'abc', ?string $responseEtag = null): bool
{
	$response = new Response;
	if ($responseEtag !== null) {
		$response->setHeader('ETag', $responseEtag);
	}

	$request = new Request(new UrlScript, headers: $ifNoneMatch === null ? [] : ['If-None-Match' => $ifNoneMatch]);
	$res = new Context($request, $response)->isModified(etag: $etag);
	Assert::same($res ? IResponse::S200_OK : IResponse::S304_NotModified, $response->getCode());
	return $res;
}


test('strong match', function () {
	Assert::false(isModified('"abc"'));
	Assert::false(isModified('"xyz", "abc"'));
	Assert::false(isModified('*'));
});


test('weak comparison', function () {
	Assert::false(isModified('W/"abc"'));
	Assert::false(isModified('"xyz",W/"abc"'));
	Assert::false(isModified('W/"abc"', null, 'W/"abc"'));
	Assert::false(isModified('"abc"', null, 'W/"abc"'));
});


test('no match', function () {
	Assert::true(isModified(null));
	Assert::true(isModified('"abcd"'));
	Assert::true(isModified('W/"xyz"'));
	Assert::true(isModified('"abc"', null));
});
