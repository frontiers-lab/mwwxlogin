<?php
/**
 * Session-backed OAuth state storage.
 *
 * The state value is a one-time, high-entropy nonce. It is kept server-side
 * and is only usable from the same session that started the flow, which
 * prevents login CSRF and authorization-code injection.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\Request\WebRequest;
use MediaWiki\Session\Session;

class WeChatLoginStateManager {

	private const PENDING_KEY = 'WeChatLogin:pending';
	private const CALLBACK_KEY = 'WeChatLogin:callback';
	private const MAX_PENDING = 10;
	private const STARTS_KEY = 'WeChatLogin:starts';
	// Per-session cap on login/link starts. The callback amplifies into
	// server-side WeChat API calls, so unauthenticated start spam must not
	// be free; 30/hour is far above any human login pattern.
	private const MAX_STARTS_PER_HOUR = 30;

	private WeChatLoginConfig $config;

	public function __construct( WeChatLoginConfig $config ) {
		$this->config = $config;
	}

	/**
	 * Create and remember a state entry.
	 *
	 * @param array $data app, mode, returnTo, user, ...
	 */
	public function create( WebRequest $request, array $data ): string {
		$state = bin2hex( random_bytes( 32 ) );
		$session = $request->getSession();

		$pending = $this->loadPending( $session );
		$this->cleanup( $pending );
		if ( count( $pending ) >= self::MAX_PENDING ) {
			$pending = array_slice( $pending, -self::MAX_PENDING + 1, null, true );
		}
		$pending[$state] = $data + [ 'created' => time() ];

		$starts = $this->loadStarts( $session );
		$starts[] = time();
		$session->set( self::STARTS_KEY, $starts );

		$session->set( self::PENDING_KEY, $pending );
		$session->persist();

		return $state;
	}

	/**
	 * Look up a state entry without consuming it.
	 */
	public function get( WebRequest $request, string $state ): ?array {
		if ( !$this->isValidState( $state ) ) {
			return null;
		}

		$session = $request->getSession();
		$pending = $this->loadPending( $session );
		if ( !isset( $pending[$state] ) || !is_array( $pending[$state] ) ) {
			return null;
		}

		$entry = $pending[$state];
		if ( (int)( $entry['created'] ?? 0 ) < time() - $this->config->getStateTtl() ) {
			unset( $pending[$state] );
			$session->set( self::PENDING_KEY, $pending );
			$session->persist();
			return null;
		}

		return $entry;
	}

	/**
	 * Consume a state entry. The same state cannot be used twice.
	 */
	public function consume( WebRequest $request, string $state ): ?array {
		$entry = $this->get( $request, $state );
		if ( $entry === null ) {
			return null;
		}

		$session = $request->getSession();
		$pending = $this->loadPending( $session );
		unset( $pending[$state] );
		$session->set( self::PENDING_KEY, $pending );
		$session->persist();

		return $entry;
	}

	/**
	 * Hand the callback result (code/error/state) to the auth provider.
	 */
	public function setCallback( WebRequest $request, array $data ): void {
		$session = $request->getSession();
		$session->set( self::CALLBACK_KEY, $data );
		$session->persist();
	}

	public function takeCallback( WebRequest $request ): ?array {
		$session = $request->getSession();
		$data = $session->get( self::CALLBACK_KEY );
		$session->remove( self::CALLBACK_KEY );
		$session->persist();

		return is_array( $data ) ? $data : null;
	}

	public function clearCallback( WebRequest $request ): void {
		$session = $request->getSession();
		$session->remove( self::CALLBACK_KEY );
		$session->persist();
	}


	/**
	 * Whether this session has started too many OAuth flows recently.
	 * Callers should refuse to start another one.
	 */
	public function isStartRateLimited( WebRequest $request ): bool {
		return count( $this->loadStarts( $request->getSession() ) )
			>= self::MAX_STARTS_PER_HOUR;
	}

	/** @return int[] start timestamps within the last hour */
	private function loadStarts( Session $session ): array {
		$starts = $session->get( self::STARTS_KEY );
		if ( !is_array( $starts ) ) {
			return [];
		}
		$cutoff = time() - 3600;
		return array_values( array_filter(
			array_map( 'intval', $starts ),
			static fn ( int $t ): bool => $t > $cutoff
		) );
	}

	private function loadPending( Session $session ): array {
		$pending = $session->get( self::PENDING_KEY );
		return is_array( $pending ) ? $pending : [];
	}

	private function cleanup( array &$pending ): void {
		$cutoff = time() - $this->config->getStateTtl();
		foreach ( $pending as $state => $entry ) {
			if ( !is_array( $entry ) || (int)( $entry['created'] ?? 0 ) < $cutoff ) {
				unset( $pending[$state] );
			}
		}
	}

	private function isValidState( string $state ): bool {
		return preg_match( '/^[a-f0-9]{64}$/', $state ) === 1;
	}

}
