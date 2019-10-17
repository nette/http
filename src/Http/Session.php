<?php declare(strict_types=1);

/**
 * This file is part of the Nette Framework (https://nette.org)
 * Copyright (c) 2004 David Grudl (https://davidgrudl.com)
 */

namespace Nette\Http;

use Nette;
use function function_exists, ini_get, is_array, is_string;


/**
 * Provides access to session sections as well as session settings and management methods.
 */
class Session
{
	/** Default server-side idle timeout */
	private const DefaultFileLifetime = 3 * Nette\Utils\DateTime::HOUR;

	private const SecurityOptions = [
		'referer_check' => '',    // must be disabled because PHP implementation is invalid
		'use_cookies' => 1,       // must be enabled to prevent Session Hijacking and Fixation
		'use_only_cookies' => 1,  // must be enabled to prevent Session Fixation
		'use_trans_sid' => 0,     // must be disabled to prevent Session Hijacking and Fixation
		'use_strict_mode' => 1,   // must be enabled to prevent Session Fixation
		'cookie_httponly' => true, // must be enabled to prevent Session Hijacking
	];

	/** @var list<callable(static): void>  Occurs when the session is started */
	public array $onStart = [];

	/** @var list<callable(static): void>  Occurs before the session is written to disk */
	public array $onBeforeWrite = [];

	private bool $regenerated = false;
	private bool $started = false;

	/** @var array<string, mixed> default configuration */
	private array $options = [
		'cookie_samesite' => SameSite::Lax->value,
		'cookie_lifetime' => 0,   // session cookie - kept by the browser per its own policy
		'gc_maxlifetime' => self::DefaultFileLifetime, // server-side idle timeout, independent of the cookie lifetime above
	];
	private ?\SessionHandlerInterface $handler = null;
	private bool $readAndClose = false;
	private bool $fileExists = true;
	private bool $autoStart = true;


	public function __construct(
		private readonly IRequest $request,
		private readonly IResponse $response,
	) {
		$this->options['cookie_path'] = &$this->response->cookiePath;
		$this->options['cookie_domain'] = &$this->response->cookieDomain;
		$this->options['cookie_secure'] = &$this->response->cookieSecure;
	}


	/**
	 * Starts and initializes session data.
	 * @throws Nette\InvalidStateException
	 */
	public function start(): void
	{
		$this->doStart();
	}


	private function doStart(bool $mustExists = false): void
	{
		if (session_status() === PHP_SESSION_ACTIVE) { // adapt an existing session
			if (!$this->started) {
				$this->configure(self::SecurityOptions);
				$this->initialize();
			}

			return;
		}

		$this->configure(self::SecurityOptions + $this->options);

		if (!session_id()) { // session is started for first time
			$id = $this->request->getCookie(session_name());
			$id = is_string($id) && preg_match('#^[0-9a-zA-Z,-]{22,256}$#Di', $id)
				? $id
				: (session_create_id() ?: throw new Nette\InvalidStateException('Failed to create session ID.'));
			session_id($id); // causes resend of a cookie to make sure it has the right parameters
		}

		try {
			// session_start returns false on failure only sometimes (even in PHP >= 7.1)
			Nette\Utils\Callback::invokeSafe(
				'session_start',
				[['read_and_close' => $this->readAndClose]],
				function (string $message) use (&$e): void {
					$e = new Nette\InvalidStateException($message, previous: $e);
				},
			);
		} catch (\Throwable $e) {
		}

		if ($e) {
			session_write_close();
			throw $e;
		}

		if ($mustExists && $this->request->getCookie(session_name()) !== session_id()) {
			// PHP regenerated the ID which means that the session did not exist and cookie was invalid
			$this->destroy();
			return;
		}

		$this->sendCookie();
		$this->sendCachingCookie();

		$this->initialize();
		Nette\Utils\Arrays::invoke($this->onStart, $this);
	}


	/** @internal */
	public function autoStart(bool $forWrite): void
	{
		if ($this->started || (!$forWrite && !$this->exists())) {
			return;

		} elseif (!$this->autoStart) {
			trigger_error('Cannot auto-start session because autostarting is disabled', E_USER_WARNING);
			return;
		}

		$this->doStart(!$forWrite);
	}


	private function initialize(): void
	{
		$this->started = true;
		$this->fileExists = true;

		/* structure:
			__NF: Data, Meta, Time
				DATA: section->variable = data
				META: section->variable = Timestamp
		*/
		$nf = &$_SESSION['__NF'];

		if (!is_array($nf)) {
			$nf = [];
		}

		// regenerate empty session
		if (empty($nf['Time']) && !$this->readAndClose) {
			$nf['Time'] = time();
			if ($this->request->getCookie(session_name()) === session_id()) {
				// ensures that the session was created with use_strict_mode (ie by Nette)
				$this->regenerateId();
			}
		}

		// expire section variables
		$now = time();
		foreach ($nf['META'] ?? [] as $section => $metadata) {
			foreach ($metadata ?? [] as $variable => $value) {
				if (!empty($value['T']) && $now > $value['T']) {
					if ($variable === '') { // expire whole section
						unset($nf['META'][$section], $nf['DATA'][$section]);
						continue 2;
					}

					unset($nf['META'][$section][$variable], $nf['DATA'][$section][$variable]);
				}
			}
		}
	}


	public function __destruct()
	{
		$this->clean();
	}


	/**
	 * Checks whether the session has been started.
	 */
	public function isStarted(): bool
	{
		return $this->started && session_status() === PHP_SESSION_ACTIVE;
	}


	/**
	 * Ends the current session and store session data.
	 */
	public function close(): void
	{
		if (session_status() === PHP_SESSION_ACTIVE) {
			$this->clean();
			session_write_close();
			$this->started = false;
		}
	}


	/**
	 * Destroys all data registered to a session.
	 */
	public function destroy(): void
	{
		if (session_status() !== PHP_SESSION_ACTIVE) {
			throw new Nette\InvalidStateException('Session is not started.');
		}

		session_destroy();
		$_SESSION = null;
		$this->started = false;
		$this->fileExists = false;

		$params = session_get_cookie_params();
		$this->response->deleteCookie(session_name(), $params['path'], $params['domain'], $params['secure']);
	}


	/**
	 * Does session exist for the current request?
	 */
	public function exists(): bool
	{
		return session_status() === PHP_SESSION_ACTIVE
			|| ($this->fileExists && $this->request->getCookie($this->getName()));
	}


	/**
	 * Regenerates the session ID.
	 * @throws Nette\InvalidStateException
	 */
	public function regenerateId(): void
	{
		if ($this->regenerated) {
			return;
		}

		if (session_status() === PHP_SESSION_ACTIVE) {
			if (headers_sent($file, $line)) {
				throw new Nette\InvalidStateException('Cannot regenerate session ID after HTTP headers have been sent' . ($file ? " (output started at $file:$line)." : '.'));
			}

			session_regenerate_id(delete_old_session: true);
			$this->sendCookie();

		} else {
			session_id(session_create_id() ?: throw new Nette\InvalidStateException('Failed to create session ID.'));
		}

		$this->regenerated = true;
	}


	/**
	 * Returns the current session ID. Avoid relying on the value - it may change between requests.
	 */
	public function getId(): string
	{
		return session_id();
	}


	/**
	 * Sets the session name.
	 */
	public function setName(string $name): static
	{
		if (!preg_match('#[^0-9.][^.]*$#DA', $name)) {
			throw new Nette\InvalidArgumentException('Session name cannot contain dot.');
		}

		session_name($name);
		return $this->setOptions([
			'name' => $name,
		]);
	}


	/**
	 * Gets the session name.
	 */
	public function getName(): string
	{
		return $this->options['name'] ?? session_name();
	}


	/********************* sections management ****************d*g**/


	/**
	 * Returns specified session section.
	 * @template T of SessionSection
	 * @param class-string<T>  $class
	 * @return T
	 */
	public function getSection(string $section, string $class = SessionSection::class): SessionSection
	{
		return new $class($this, $section);
	}


	/**
	 * Checks if a session section exist and is not empty.
	 */
	public function hasSection(string $section): bool
	{
		if ($this->exists() && !$this->started) {
			$this->autoStart(forWrite: false);
		}

		return !empty($_SESSION['__NF']['DATA'][$section]);
	}


	/**
	 * Returns the names of all existing session sections.
	 * @return list<string>
	 */
	public function getSectionNames(): array
	{
		if ($this->exists() && !$this->started) {
			$this->autoStart(forWrite: false);
		}

		/** @var array<string, mixed> $data */
		$data = $_SESSION['__NF']['DATA'] ?? [];
		return array_keys($data);
	}


	/**
	 * Cleans and minimizes meta structures.
	 */
	private function clean(): void
	{
		if (!$this->isStarted()) {
			return;
		}

		Nette\Utils\Arrays::invoke($this->onBeforeWrite, $this);

		$nf = &$_SESSION['__NF'];
		foreach ($nf['DATA'] ?? [] as $name => $data) {
			foreach ($data ?? [] as $k => $v) {
				if ($v === null) {
					unset($nf['DATA'][$name][$k], $nf['META'][$name][$k]);
				}
			}

			if (empty($nf['DATA'][$name])) {
				unset($nf['DATA'][$name], $nf['META'][$name]);
			}
		}

		foreach ($nf['META'] ?? [] as $name => $data) {
			if (empty($nf['META'][$name])) {
				unset($nf['META'][$name]);
			}
		}
	}


	/********************* configuration ****************d*g**/


	/**
	 * Sets session options.
	 * @param array<string, mixed>  $options
	 * @throws Nette\NotSupportedException
	 * @throws Nette\InvalidStateException
	 */
	public function setOptions(array $options): static
	{
		$normalized = [];
		$allowed = ini_get_all('session', details: false) + ['session.read_and_close' => 1];

		foreach ($options as $key => $value) {
			if (!strncmp($key, 'session.', 8)) { // back compatibility
				$key = substr($key, 8);
			}

			$normKey = strtolower(preg_replace('#(.)(?=[A-Z])#', '$1_', $key)); // camelCase -> snake_case

			if (!isset($allowed["session.$normKey"])) {
				$hint = substr((string) Nette\Utils\Helpers::getSuggestion(array_keys($allowed), "session.$normKey"), 8);
				if ($key !== $normKey) {
					$hint = preg_replace_callback('#_(.)#', fn($m) => strtoupper($m[1]), $hint); // snake_case -> camelCase
				}

				throw new Nette\InvalidStateException("Invalid session configuration option '$key'" . ($hint ? ", did you mean '$hint'?" : '.'));
			}

			$normalized[$normKey] = $value;
		}

		if (isset($normalized['read_and_close'])) {
			if (session_status() === PHP_SESSION_ACTIVE) {
				throw new Nette\InvalidStateException('Cannot configure "read_and_close" for already started session.');
			}

			$this->readAndClose = (bool) $normalized['read_and_close'];
			unset($normalized['read_and_close']);
		}

		$this->autoStart = $normalized['auto_start'] ?? true;
		unset($normalized['auto_start']);

		if (session_status() === PHP_SESSION_ACTIVE) {
			$this->configure($normalized);
		}

		$this->options = $normalized + $this->options;
		return $this;
	}


	/**
	 * Returns all session options.
	 * @return array<string, mixed>
	 */
	public function getOptions(): array
	{
		return $this->options;
	}


	/**
	 * Configures session environment.
	 * @param array<string, mixed>  $config
	 */
	private function configure(array $config): void
	{
		$special = ['cache_expire' => 1, 'cache_limiter' => 1, 'save_path' => 1, 'name' => 1];
		$cookie = $origCookie = session_get_cookie_params();

		foreach ($config as $key => $value) {
			if ($value === null || ini_get("session.$key") == $value) { // intentionally ==
				continue;

			} elseif (str_starts_with($key, 'cookie_')) {
				$cookie[substr($key, 7)] = $value;

			} else {
				if (session_status() === PHP_SESSION_ACTIVE) {
					throw new Nette\InvalidStateException("Unable to set 'session.$key' to value '$value' (current value is '" . ini_get("session.$key") . "') when session has been started" . ($this->started ? '.' : ' by session.auto_start or session_start().'));
				}

				if (isset($special[$key])) {
					("session_$key")($value);

				} elseif (function_exists('ini_set')) {
					ini_set("session.$key", (string) $value);

				} else {
					throw new Nette\NotSupportedException("Unable to set 'session.$key' to '$value' because function ini_set() is disabled.");
				}
			}
		}

		if ($cookie !== $origCookie) {
			@session_set_cookie_params($cookie); // @ may trigger warning when session is active since PHP 7.2

			if (session_status() === PHP_SESSION_ACTIVE) {
				$this->sendCookie();
			}
		}

		if ($this->handler) {
			session_set_save_handler($this->handler);
		}
	}


	/**
	 * Sets the session lifetime as a time string (e.g. '20 minutes'), or null to revert to the default
	 * (a 3-hour server-side idle timeout; the session cookie itself is kept by the browser per its own policy).
	 */
	public function setExpiration(?string $expire): static
	{
		$seconds = Helpers::expirationToSeconds($expire);
		if ($seconds === null) {
			return $this->setOptions([
				'gc_maxlifetime' => self::DefaultFileLifetime,
				'cookie_lifetime' => 0,
			]);
		} elseif ($seconds <= 0) {
			throw new Nette\InvalidArgumentException("Session expiration must be in the future, '$expire' given.");
		}

		return $this->setOptions([
			'gc_maxlifetime' => $seconds,
			'cookie_lifetime' => $seconds,
		]);
	}


	/**
	 * Sets the session cookie parameters.
	 */
	public function setCookieParameters(
		string $path,
		?string $domain = null,
		?bool $secure = null,
		SameSite|string|null $sameSite = null,
	): static
	{
		return $this->setOptions([
			'cookie_path' => $path,
			'cookie_domain' => $domain,
			'cookie_secure' => $secure,
			'cookie_samesite' => $sameSite instanceof SameSite ? $sameSite->value : $sameSite,
		]);
	}


	/**
	 * Sets path of the directory used to save session data.
	 */
	public function setSavePath(string $path): static
	{
		return $this->setOptions([
			'save_path' => $path,
		]);
	}


	/**
	 * Sets user session handler.
	 */
	public function setHandler(\SessionHandlerInterface $handler): static
	{
		if ($this->started) {
			throw new Nette\InvalidStateException('Unable to set handler when session has been started.');
		}

		$this->handler = $handler;
		return $this;
	}


	/**
	 * Sends the session cookies.
	 */
	private function sendCookie(): void
	{
		// remove old cookie
		$cookies = array_change_key_case($this->response->getHeaders())['set-cookie'] ?? [];
		$this->response->deleteHeader('Set-Cookie');
		foreach ($cookies as $value) {
			if (!str_starts_with($value, session_name() . '=')) {
				$this->response->addHeader('Set-Cookie', $value);
			}
		}

		$cookie = session_get_cookie_params();
		$this->response->setCookie(
			session_name(),
			session_id(),
			$cookie['lifetime'] ?: null, // a relative number of seconds; setCookie() treats it as such
			$cookie['path'],
			$cookie['domain'],
			$cookie['secure'],
			$cookie['httponly'],
			SameSite::from(ucfirst(strtolower($cookie['samesite']))),
		);
	}


	/**
	 * Sends the cache control HTTP headers.
	 */
	private function sendCachingCookie(): void
	{
		$expire = 60 * (int) ini_get('session.cache_expire');
		switch (ini_get('session.cache_limiter')) {
			case 'public':
				$this->response->setHeader('Expires', Helpers::formatDate(time() + $expire));
				$this->response->setHeader('Cache-Control', "public, max-age=$expire");
				$this->response->setHeader('Last-Modified', Helpers::formatDate(getlastmod()));
				return;
			case 'private_no_expire':
				$this->response->setHeader('Cache-Control', "private, max-age=$expire");
				$this->response->setHeader('Last-Modified', Helpers::formatDate(getlastmod()));
				return;
			case 'private':
				$this->response->setHeader('Expires', 'Mon, 23 Jan 1978 10:00:00 GMT');
				$this->response->setHeader('Cache-Control', "private, max-age=$expire");
				$this->response->setHeader('Last-Modified', Helpers::formatDate(getlastmod()));
				return;
			case 'nocache':
				$this->response->setHeader('Expires', 'Mon, 23 Jan 1978 10:00:00 GMT');
				$this->response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate'); // For HTTP/1.1 conforming clients
				$this->response->setHeader('Pragma', 'no-cache'); // For HTTP/1.0 conforming clients
		}
	}
}
