<?php
/**
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginUsernameRequest;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\Auth\WeChatLoginUsernameRequest
 */
class WeChatLoginUsernameRequestTest extends MediaWikiUnitTestCase {

	public function testFieldInfoUsesExtensionMessages(): void {
		$request = new WeChatLoginUsernameRequest( 'Alice' );
		$info = $request->getFieldInfo();

		$this->assertArrayHasKey( 'username', $info );
		$this->assertSame( 'string', $info['username']['type'] );
		$this->assertSame( 'wechatlogin-username-label', $info['username']['label']->getKey() );
		$this->assertSame( 'wechatlogin-username-help', $info['username']['help']->getKey() );
	}

	public function testPrefillIsUsedWhenNothingWasSubmitted(): void {
		$request = new WeChatLoginUsernameRequest( 'Alice' );
		$this->assertSame( 'Alice', $request->getFieldInfo()['username']['value'] );
	}

	public function testSubmittedValueOverridesPrefill(): void {
		$request = new WeChatLoginUsernameRequest( 'Alice' );
		$request->username = 'Bob';
		$this->assertSame( 'Bob', $request->getFieldInfo()['username']['value'] );
	}

	public function testEmptyPrefillOmitsValue(): void {
		$request = new WeChatLoginUsernameRequest();
		$this->assertArrayNotHasKey( 'value', $request->getFieldInfo()['username'] );
	}

	public function testLoadFromSubmission(): void {
		$request = new WeChatLoginUsernameRequest();
		$this->assertTrue( $request->loadFromSubmission( [ 'username' => 'Alice' ] ) );
		$this->assertSame( 'Alice', $request->username );
	}

}
