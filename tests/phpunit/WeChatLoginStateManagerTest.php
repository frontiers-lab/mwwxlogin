<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager;
use MediaWiki\Request\WebRequest;
use MediaWiki\Session\Session;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager
 */
class WeChatLoginStateManagerTest extends MediaWikiUnitTestCase {

	// Session keys are private constants in WeChatLoginStateManager; the
	// expiry/rate-limit tests seed them directly because the TTL is clamped
	// to at least 60 seconds and cannot be waited out.
	private const PENDING_KEY = 'WeChatLogin:pending';
	private const STARTS_KEY = 'WeChatLogin:starts';

	/** @var array<string,mixed> in-memory session storage */
	private array $sessionData = [];

	private function makeManager( int $ttl = 600 ): WeChatLoginStateManager {
		$config = new WeChatLoginConfig( new HashConfig( [
			'WeChatLoginStateTtl' => $ttl,
		] ), false );
		return new WeChatLoginStateManager( $config );
	}

	private function makeRequest(): WebRequest {
		$session = $this->createMock( Session::class );
		$session->method( 'get' )->willReturnCallback(
			function ( $key, $default = null ) {
				return $this->sessionData[$key] ?? $default;
			}
		);
		$session->method( 'set' )->willReturnCallback(
			function ( $key, $value ): void {
				$this->sessionData[$key] = $value;
			}
		);
		$session->method( 'remove' )->willReturnCallback(
			function ( $key ): void {
				unset( $this->sessionData[$key] );
			}
		);
		// persist() is a no-op for the in-memory session.

		$request = $this->createMock( WebRequest::class );
		$request->method( 'getSession' )->willReturn( $session );
		return $request;
	}

	public function testCreateGetAndConsumeOnce(): void {
		$manager = $this->makeManager();
		$request = $this->makeRequest();

		$state = $manager->create( $request, [ 'app' => 'web', 'mode' => 'login' ] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $state );

		// get() peeks without consuming.
		$entry = $manager->get( $request, $state );
		$this->assertSame( 'web', $entry['app'] );
		$this->assertNotNull( $manager->get( $request, $state ) );

		$consumed = $manager->consume( $request, $state );
		$this->assertSame( 'login', $consumed['mode'] );

		// One-time: a second consume (or peek) finds nothing.
		$this->assertNull( $manager->consume( $request, $state ) );
		$this->assertNull( $manager->get( $request, $state ) );
	}

	public function testUnknownAndMalformedStatesAreRejected(): void {
		$manager = $this->makeManager();
		$request = $this->makeRequest();
		$manager->create( $request, [ 'app' => 'web' ] );

		$this->assertNull( $manager->get( $request, str_repeat( 'a', 64 ) ) );
		$this->assertNull( $manager->consume( $request, str_repeat( 'b', 64 ) ) );
		$this->assertNull( $manager->get( $request, 'not-a-state' ) );
		$this->assertNull( $manager->get( $request, '' ) );
		$this->assertNull( $manager->get( $request, str_repeat( 'A', 64 ) ) );
	}

	public function testExpiredStateIsRejectedAndRemoved(): void {
		$manager = $this->makeManager( 60 );
		$request = $this->makeRequest();
		$state = $manager->create( $request, [ 'app' => 'web' ] );

		// Age the entry past the TTL.
		$this->sessionData[self::PENDING_KEY][$state]['created'] = time() - 3600;

		$this->assertNull( $manager->get( $request, $state ) );
		$this->assertNull( $manager->consume( $request, $state ) );
		$this->assertArrayNotHasKey(
			$state, $this->sessionData[self::PENDING_KEY] ?? [] );
	}

	public function testPendingCapEvictsOldest(): void {
		$manager = $this->makeManager();
		$request = $this->makeRequest();

		$states = [];
		for ( $i = 0; $i < 11; $i++ ) {
			$states[] = $manager->create( $request, [ 'app' => 'web', 'n' => $i ] );
		}

		// MAX_PENDING is 10: the oldest state was evicted, the rest remain.
		$this->assertNull( $manager->get( $request, $states[0] ) );
		for ( $i = 1; $i < 11; $i++ ) {
			$this->assertNotNull(
				$manager->get( $request, $states[$i] ), "state $i should survive" );
		}
		$this->assertCount( 10, $this->sessionData[self::PENDING_KEY] );
	}

	public function testCallbackHandoverIsOneTime(): void {
		$manager = $this->makeManager();
		$request = $this->makeRequest();

		$this->assertNull( $manager->takeCallback( $request ) );

		$manager->setCallback( $request, [ 'code' => 'abc', 'state' => 'xyz' ] );
		$this->assertSame(
			[ 'code' => 'abc', 'state' => 'xyz' ],
			$manager->takeCallback( $request )
		);
		$this->assertNull( $manager->takeCallback( $request ) );

		$manager->setCallback( $request, [ 'code' => 'def' ] );
		$manager->clearCallback( $request );
		$this->assertNull( $manager->takeCallback( $request ) );
	}

	public function testStartRateLimit(): void {
		$manager = $this->makeManager();
		$request = $this->makeRequest();

		$this->assertFalse( $manager->isStartRateLimited( $request ) );

		// Starts older than an hour do not count.
		$this->sessionData[self::STARTS_KEY] = array_fill( 0, 30, time() - 7200 );
		$this->assertFalse( $manager->isStartRateLimited( $request ) );

		$this->sessionData[self::STARTS_KEY] = array_fill( 0, 30, time() );
		$this->assertTrue( $manager->isStartRateLimited( $request ) );
	}

}
