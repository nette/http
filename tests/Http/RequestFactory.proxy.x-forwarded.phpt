<?php declare(strict_types=1);

/**
 * Test: Nette\Http\RequestFactory and proxy with "X-forwarded" headers.
 */

use Nette\Http\RequestFactory;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('X-Forwarded headers handling with proxy', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '127.0.0.3',
		'REMOTE_HOST' => 'localhost',
		'HTTP_X_FORWARDED_FOR' => '23.75.45.200',
		'HTTP_X_FORWARDED_HOST' => 'otherhost',
	];

	$factory = new RequestFactory;
	$factory->setProxy('127.0.0.1');
	Assert::same('127.0.0.3', $factory->fromGlobals()->getRemoteAddress());

	$factory->setProxy('127.0.0.1/8');
	Assert::same('23.75.45.200', $factory->fromGlobals()->getRemoteAddress());

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('otherhost', $url->getHost());
	Assert::same(80, $url->getPort());
});

test('X-Forwarded-Host with port', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '127.0.0.3',
		'REMOTE_HOST' => 'localhost',
		'HTTP_X_FORWARDED_FOR' => '23.75.45.200',
		'HTTP_X_FORWARDED_HOST' => 'otherhost:8080',
	];

	$factory = new RequestFactory;
	$factory->setProxy('127.0.0.3');
	Assert::same('23.75.45.200', $factory->fromGlobals()->getRemoteAddress());

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('otherhost', $url->getHost());
	Assert::same(8080, $url->getPort());
});

test('X-Forwarded protocol and port', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '127.0.0.3',
		'HTTP_X_FORWARDED_FOR' => '23.75.45.200',
		'HTTP_X_FORWARDED_HOST' => 'otherhost',
		'HTTP_X_FORWARDED_PROTO' => 'https',
		'HTTP_X_FORWARDED_PORT' => '8080',
	];

	$factory = new RequestFactory;
	$factory->setProxy('127.0.0.3');

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('https', $url->getScheme());
	Assert::same('otherhost', $url->getHost());
	Assert::same(8080, $url->getPort());
});

test('multiple proxies in X-Forwarded headers', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.2', // proxy2
		'REMOTE_HOST' => 'proxy2',
		'HTTP_X_FORWARDED_FOR' => '123.123.123.123, not-ip.com, 172.16.0.1, 10.0.0.1',
		'HTTP_X_FORWARDED_HOST' => 'fake, not-ip.com, real, proxy1',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.0/24');
	Assert::same('172.16.0.1', $factory->fromGlobals()->getRemoteAddress());

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('real', $url->getHost());
	Assert::same(80, $url->getPort());

	$factory->setProxy(['10.0.0.1', '10.0.0.2']);
	Assert::same('172.16.0.1', $factory->fromGlobals()->getRemoteAddress());

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('real', $url->getHost());
	Assert::same(80, $url->getPort());
});

test('X-Forwarded-Host with multiple entries and port', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.2', // proxy2
		'REMOTE_HOST' => 'proxy2',
		'HTTP_X_FORWARDED_FOR' => '123.123.123.123, not-ip.com, 172.16.0.1, 10.0.0.1',
		'HTTP_X_FORWARDED_HOST' => 'fake, not-ip.com, real:8080, proxy1',
	];

	$factory = new RequestFactory;
	$factory->setProxy(['10.0.0.1', '10.0.0.2']);
	Assert::same('172.16.0.1', $factory->fromGlobals()->getRemoteAddress());

	$url = $factory->fromGlobals()->getUrl();
	Assert::same('real', $url->getHost());
	Assert::same(8080, $url->getPort());
});

test('X-Forwarded-Host entries sent by the client are ignored when proxies append', function () {
	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.0/24');

	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.1',
		'HTTP_X_FORWARDED_FOR' => '172.16.0.1',
		'HTTP_X_FORWARDED_HOST' => 'fake1, fake2:8080, real',
	];
	$request = $factory->fromGlobals();
	Assert::same('172.16.0.1', $request->getRemoteAddress());
	Assert::same('real', $request->getUrl()->getHost());
	Assert::same(80, $request->getUrl()->getPort());

	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.2',
		'HTTP_X_FORWARDED_FOR' => '172.16.0.1, 10.0.0.1',
		'HTTP_X_FORWARDED_HOST' => 'fake, real, proxy1',
	];
	Assert::same('real', $factory->fromGlobals()->getUrl()->getHost());
});

test('X-Forwarded-Host overwritten by the proxy is used despite X-Forwarded-For entries sent by the client', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.1',
		'HTTP_HOST' => 'backend',
		'HTTP_X_FORWARDED_FOR' => '123.123.123.123, 172.16.0.1',
		'HTTP_X_FORWARDED_HOST' => 'real',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.1');
	$request = $factory->fromGlobals();
	Assert::same('172.16.0.1', $request->getRemoteAddress());
	Assert::same('real', $request->getUrl()->getHost());
});

test('X-Forwarded-Host set by the first proxy and passed on by the second one', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.2',
		'HTTP_HOST' => 'backend',
		'HTTP_X_FORWARDED_FOR' => '172.16.0.1, 10.0.0.1',
		'HTTP_X_FORWARDED_HOST' => 'real',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.0/24');
	Assert::same('real', $factory->fromGlobals()->getUrl()->getHost());
});

test('X-Forwarded-For with a non-IP innermost value yields a null remote address', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.1',
		'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.1');
	Assert::null($factory->fromGlobals()->getRemoteAddress());
});

test('X-Forwarded-Proto is applied even without X-Forwarded-For, X-Forwarded-Host is not', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.1',
		'HTTP_X_FORWARDED_PROTO' => 'https',
		'HTTP_X_FORWARDED_HOST' => 'otherhost',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.1');
	$request = $factory->fromGlobals();
	Assert::null($request->getRemoteAddress());
	Assert::same('https', $request->getUrl()->getScheme());
	Assert::same(443, $request->getUrl()->getPort());
	Assert::same('', $request->getUrl()->getHost());
});

test('X-Forwarded-Proto is applied even when X-Forwarded-For is invalid, X-Forwarded-Host is not', function () {
	$_SERVER = [
		'REMOTE_ADDR' => '10.0.0.1',
		'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
		'HTTP_X_FORWARDED_PROTO' => 'https',
		'HTTP_X_FORWARDED_HOST' => 'otherhost',
	];

	$factory = new RequestFactory;
	$factory->setProxy('10.0.0.1');
	$request = $factory->fromGlobals();
	Assert::null($request->getRemoteAddress());
	Assert::same('https', $request->getUrl()->getScheme());
	Assert::same('', $request->getUrl()->getHost());
});
