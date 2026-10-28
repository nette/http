<?php

/**
 * Test: Nette\Http\Context::isModified() and ETag.
 */

declare(strict_types=1);

use Nette\Http;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


class Response implements Http\IResponse
{
	public $code = self::S200_OK;
	public $headers = [];


	public function setCode(int $code, ?string $reason = null)
	{
		$this->code = $code;
		return $this;
	}


	public function getCode(): int
	{
		return $this->code;
	}


	public function setHeader(string $name, string $value)
	{
		$this->headers[$name] = $value;
		return $this;
	}


	public function addHeader(string $name, string $value)
	{
		return $this->setHeader($name, $value);
	}


	public function setContentType(string $type, ?string $charset = null)
	{
		return $this;
	}


	public function redirect(string $url, int $code = self::S302_Found): void
	{
	}


	public function setExpiration(?string $expire)
	{
		return $this;
	}


	public function isSent(): bool
	{
		return false;
	}


	public function getHeader(string $header): ?string
	{
		return $this->headers[$header] ?? null;
	}


	public function getHeaders(): array
	{
		return $this->headers;
	}


	public function setCookie(
		string $name,
		string $value,
		$expire,
		?string $path = null,
		?string $domain = null,
		?bool $secure = null,
		?bool $httpOnly = null
	) {
		return $this;
	}


	public function deleteCookie(string $name, ?string $path = null, ?string $domain = null, ?bool $secure = null)
	{
	}
}


function isModified(?string $ifNoneMatch, ?string $etag = 'abc', ?string $responseEtag = null): bool
{
	$response = new Response;
	if ($responseEtag !== null) {
		$response->setHeader('ETag', $responseEtag);
	}

	$headers = $ifNoneMatch === null ? [] : ['If-None-Match' => $ifNoneMatch];
	$request = new Http\Request(new Http\UrlScript, null, null, null, $headers);
	$res = (new Http\Context($request, $response))->isModified(null, $etag);
	Assert::same($res ? Response::S200_OK : Response::S304_NotModified, $response->getCode());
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
