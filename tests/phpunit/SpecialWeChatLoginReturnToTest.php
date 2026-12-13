<?php
/**
 * returnto sanitisation tests for Special:WeChatLogin.
 *
 * getSafeReturnTo() is private and the special page has no public seam for
 * it, so these tests call it through reflection. If the sanitiser is ever
 * extracted into its own class, move these cases there and drop the
 * reflection. Integration test case because Title URL generation needs a
 * configured wiki.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\WeChatLogin\Special\SpecialWeChatLogin;
use MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\Special\SpecialWeChatLogin
 */
class SpecialWeChatLoginReturnToTest extends MediaWikiIntegrationTestCase {

	private const DEFAULT_URL = 'https://example.org/default-return';

	private function safeReturnTo( string $title, string $query = '' ): string {
		$server = (string)$this->getServiceContainer()->getMainConfig()
			->get( MainConfigNames::Server );

		$special = new SpecialWeChatLogin(
			$this->createMock( AuthManager::class ),
			new WeChatLoginConfig( new HashConfig( [] ), false ),
			$this->createMock( WeChatLoginClient::class ),
			$this->createMock( WeChatLoginAccountManager::class ),
			$this->createMock( WeChatLoginStateManager::class ),
			new NullLogger()
		);
		$context = new RequestContext();
		$context->setConfig( new HashConfig( [
			MainConfigNames::Server => $server,
		] ) );
		$special->setContext( $context );

		$method = new ReflectionMethod( $special, 'getSafeReturnTo' );
		$method->setAccessible( true );
		return $method->invoke( $special, $title, $query, self::DEFAULT_URL );
	}

	public function testLocalTitleIsKept(): void {
		$url = $this->safeReturnTo( 'Main Page' );
		$this->assertStringContainsString( 'Main_Page', $url );
		$this->assertStringNotContainsString( 'evil', $url );
	}

	public function testLocalTitleQueryIsKeptAndSanitised(): void {
		$url = $this->safeReturnTo( 'Main Page', 'a=1&b=2' );
		$this->assertStringContainsString( 'Main_Page', $url );
		$this->assertStringContainsString( 'a=1', $url );

		// A query containing whitespace/control characters is dropped whole.
		$url = $this->safeReturnTo( 'Main Page', 'a=two words' );
		$this->assertStringContainsString( 'Main_Page', $url );
		$this->assertStringNotContainsString( 'two', $url );
	}

	public function testExternalUrlsFallBackToDefault(): void {
		$this->assertSame(
			self::DEFAULT_URL,
			$this->safeReturnTo( 'https://evil.example/phish' )
		);
		$this->assertSame(
			self::DEFAULT_URL,
			$this->safeReturnTo( '//evil.example/phish' )
		);
		$this->assertSame(
			self::DEFAULT_URL,
			$this->safeReturnTo( 'http://evil.example/wiki/Main_Page' )
		);
	}

	public function testEmptyAndGarbageFallBackToDefault(): void {
		$this->assertSame( self::DEFAULT_URL, $this->safeReturnTo( '' ) );
		$this->assertSame( self::DEFAULT_URL, $this->safeReturnTo( '   ' ) );
		$this->assertSame(
			self::DEFAULT_URL,
			$this->safeReturnTo( "Main Page\r\nLocation: https://evil.example" )
		);
	}

	public function testSameHostFullUrlIsKept(): void {
		$server = (string)$this->getServiceContainer()->getMainConfig()
			->get( MainConfigNames::Server );
		if ( $server === '' ) {
			$this->markTestSkipped( 'No $wgServer configured in the test wiki' );
		}
		$url = $this->safeReturnTo( $server . '/wiki/Main_Page' );
		$this->assertStringContainsString( 'Main_Page', $url );
		$this->assertNotSame( self::DEFAULT_URL, $url );
	}

}
