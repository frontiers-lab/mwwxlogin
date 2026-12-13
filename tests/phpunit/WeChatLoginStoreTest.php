<?php
/**
 * Database integration tests for the mapping store (local store mode).
 *
 * These run against the MediaWiki test database; the wechatlogin tables
 * must exist there, i.e. the extension must be loaded and update.php run
 * (as in CI). Each test uses distinct user ids / openids so leftover rows
 * from another test cannot affect assertions.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStatus;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStore;
use MediaWikiIntegrationTestCase;
use Psr\Log\NullLogger;
use StatusValue;

/**
 * @covers \MediaWiki\Extension\WeChatLogin\WeChatLoginStore
 * @group Database
 */
class WeChatLoginStoreTest extends MediaWikiIntegrationTestCase {

	protected $tablesUsed = [ 'wechatlogin_identity', 'wechatlogin_app' ];

	private function getStore(): WeChatLoginStore {
		$config = new WeChatLoginConfig( new HashConfig( [
			'WeChatLoginStore' => 'local',
			'WeChatLoginApps' => [],
		] ), false );
		$services = $this->getServiceContainer();
		return new WeChatLoginStore(
			$config,
			$services->getDBLoadBalancerFactory(),
			$services->getConnectionProvider(),
			new NullLogger()
		);
	}

	private function identity(
		string $appId,
		string $openId,
		?string $unionId = null,
		string $nickname = ''
	): WeChatLoginIdentity {
		return new WeChatLoginIdentity( $appId, $openId, $unionId, $nickname );
	}

	private function errorKey( StatusValue $status ): string {
		$this->assertFalse( $status->isOK(), 'expected a fatal status' );
		return WeChatLoginStatus::message( $status )->getKey();
	}

	/**
	 * Reserve + attach an identity; returns the identity id.
	 */
	private function linkedIdentity(
		WeChatLoginStore $store,
		WeChatLoginIdentity $identity,
		int $userId,
		string $username
	): int {
		$reserve = $store->reserveIdentity( $identity, $username );
		$this->assertTrue( $reserve->isOK(), 'reserve failed' );
		$identityId = (int)$reserve->getValue()['identityId'];
		$attach = $store->attachIdentity( $identityId, $userId, 0, $username );
		$this->assertTrue( $attach->isOK(), 'attach failed' );
		return $identityId;
	}

	public function testReserveAttachAndFind(): void {
		$store = $this->getStore();
		$identity = $this->identity( 'wx-web', 'openid-reserve-1', 'union-reserve-1', 'Alice' );

		$reserve = $store->reserveIdentity( $identity, 'Alice' );
		$this->assertTrue( $reserve->isOK() );
		$value = $reserve->getValue();
		$this->assertFalse( $value['existing'] );
		$identityId = (int)$value['identityId'];
		$this->assertGreaterThan( 0, $identityId );

		// Reserving the same identity again finds the same row.
		$again = $store->reserveIdentity( $identity, 'Alice' );
		$this->assertTrue( $again->isOK() );
		$this->assertTrue( $again->getValue()['existing'] );
		$this->assertSame( $identityId, (int)$again->getValue()['identityId'] );

		$this->assertTrue(
			$store->attachIdentity( $identityId, 42001, 0, 'Alice' )->isOK() );

		$byUnion = $store->findIdentity( 'wx-other', 'openid-unknown', 'union-reserve-1' );
		$this->assertNotNull( $byUnion );
		$this->assertSame( $identityId, $byUnion->identityId );
		$this->assertSame( 42001, $byUnion->userId );
		$this->assertSame( 0, $byUnion->globalId );
		$this->assertTrue( $byUnion->isLinked() );

		$byApp = $store->findIdentity( 'wx-web', 'openid-reserve-1', null );
		$this->assertNotNull( $byApp );
		$this->assertSame( $identityId, $byApp->identityId );
		$this->assertSame( 'openid-reserve-1', $byApp->apps['wx-web']['openid'] );

		$this->assertNull( $store->findIdentity( 'wx-web', 'openid-nope', null ) );
	}

	public function testAttachToDifferentOwnerConflicts(): void {
		$store = $this->getStore();
		$identityId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-attach-1', 'union-attach-1' ),
			42002,
			'Bob'
		);

		// Same owner again is idempotent; a different owner is refused.
		$this->assertTrue(
			$store->attachIdentity( $identityId, 42002, 0, 'Bob' )->isOK() );
		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->attachIdentity( $identityId, 42003, 0, 'Carol' ) )
		);
		$this->assertSame(
			42002,
			$store->getIdentityRecordById( $identityId )->userId
		);
	}

	public function testLinkIdentityAlreadyLinked(): void {
		$store = $this->getStore();
		$identity = $this->identity( 'wx-mp', 'openid-link-1', 'union-link-1' );

		$link = $store->linkIdentity( $identity, 42004, 0, 'Dave' );
		$this->assertTrue( $link->isOK() );

		// Re-linking to the same account is fine...
		$this->assertTrue( $store->linkIdentity( $identity, 42004, 0, 'Dave' )->isOK() );
		// ...but another account cannot take the identity over.
		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->linkIdentity( $identity, 42005, 0, 'Erin' ) )
		);
	}

	public function testUnlinkOwnership(): void {
		$store = $this->getStore();
		$identityId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-unlink-1', 'union-unlink-1' ),
			42006,
			'Frank'
		);

		$this->assertSame(
			'wechatlogin-error-not-owner',
			$this->errorKey( $store->unlink( $identityId, 42007, 0 ) )
		);
		$this->assertNotNull(
			$store->findIdentity( 'wx-web', 'openid-unlink-1', null ) );

		$this->assertTrue( $store->unlink( $identityId, 42006, 0 )->isOK() );
		$this->assertNull(
			$store->findIdentity( 'wx-web', 'openid-unlink-1', 'union-unlink-1' ) );

		$this->assertSame(
			'wechatlogin-error-not-found',
			$this->errorKey( $store->unlink( $identityId, 42006, 0 ) )
		);
	}

	public function testUnionIdBackfillViaRememberApp(): void {
		$store = $this->getStore();
		// Account created before the apps were bound to an Open Platform
		// account: no unionid yet.
		$identityId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-backfill-1', null ),
			42008,
			'Grace'
		);
		$this->assertNull( $store->getIdentityRecordById( $identityId )->unionId );

		// A later login returns the unionid; rememberApp backfills it.
		$status = $store->rememberApp(
			$identityId,
			$this->identity( 'wx-web', 'openid-backfill-1', 'union-backfill-1' )
		);
		$this->assertTrue( $status->isOK() );
		$this->assertSame(
			'union-backfill-1',
			$store->getIdentityRecordById( $identityId )->unionId
		);

		// The other app now resolves to the same account by unionid.
		$found = $store->findIdentity( 'wx-mp', 'openid-backfill-mp', 'union-backfill-1' );
		$this->assertNotNull( $found );
		$this->assertSame( $identityId, $found->identityId );
	}

	public function testUnionIdBackfillViaReserve(): void {
		$store = $this->getStore();
		$reserve = $store->reserveIdentity(
			$this->identity( 'wx-web', 'openid-backfill-2', null ), 'Heidi' );
		$this->assertTrue( $reserve->isOK() );
		$identityId = (int)$reserve->getValue()['identityId'];

		$again = $store->reserveIdentity(
			$this->identity( 'wx-web', 'openid-backfill-2', 'union-backfill-2' ),
			'Heidi'
		);
		$this->assertTrue( $again->isOK() );
		$this->assertSame(
			'union-backfill-2',
			$store->getIdentityRecordById( $identityId )->unionId
		);
	}

	public function testUnionIdConflictIsAlreadyLinked(): void {
		$store = $this->getStore();
		$this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-conflict-a', 'union-conflict-1' ),
			42009,
			'Ivan'
		);
		$otherId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-mp', 'openid-conflict-b', null ),
			42010,
			'Judy'
		);

		// The unionid already belongs to the first identity: backfilling it
		// onto the second is a merge conflict, never a silent merge.
		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->rememberApp(
				$otherId,
				$this->identity( 'wx-mp', 'openid-conflict-b', 'union-conflict-1' )
			) )
		);
		$this->assertNull( $store->getIdentityRecordById( $otherId )->unionId );

		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->reserveIdentity(
				$this->identity( 'wx-mp', 'openid-conflict-b', 'union-conflict-1' ),
				'Judy'
			) )
		);
	}

	public function testRememberAppOwnedByAnotherIdentity(): void {
		$store = $this->getStore();
		$firstId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-remember-1', 'union-remember-1' ),
			42011,
			'Karl'
		);
		$secondId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-remember-2', 'union-remember-2' ),
			42012,
			'Lena'
		);

		// The (appid, openid) pair belongs to the first identity.
		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->rememberApp(
				$secondId,
				$this->identity( 'wx-web', 'openid-remember-1', 'union-remember-2' )
			) )
		);
		$this->assertSame(
			$firstId,
			$store->findIdentity( 'wx-web', 'openid-remember-1', null )->identityId
		);
	}

	public function testDeleteReservationOnlyDeletesUnlinked(): void {
		$store = $this->getStore();

		$reserve = $store->reserveIdentity(
			$this->identity( 'wx-web', 'openid-delete-1', null ), 'Mona' );
		$reservedId = (int)$reserve->getValue()['identityId'];
		$store->deleteReservation( $reservedId );
		$this->assertNull( $store->findIdentity( 'wx-web', 'openid-delete-1', null ) );
		$this->assertNull( $store->getIdentityRecordById( $reservedId ) );

		// A linked identity must survive deleteReservation (the DELETE itself
		// carries the owner conditions).
		$linkedId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-delete-2', 'union-delete-2' ),
			42013,
			'Nina'
		);
		$store->deleteReservation( $linkedId );
		$record = $store->getIdentityRecordById( $linkedId );
		$this->assertNotNull( $record );
		$this->assertSame( 42013, $record->userId );
	}

	public function testListLinks(): void {
		$store = $this->getStore();
		$this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-list-1', 'union-list-1' ),
			42014,
			'Omar'
		);
		$this->linkedIdentity(
			$store,
			$this->identity( 'wx-mp', 'openid-list-2', 'union-list-2' ),
			42014,
			'Omar'
		);
		$this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-list-3', 'union-list-3' ),
			42015,
			'Paul'
		);

		$links = $store->listLinks( 42014, 0 );
		$this->assertCount( 2, $links );
		foreach ( $links as $link ) {
			$this->assertSame( 42014, $link->userId );
		}
		$this->assertSame( [], $store->listLinks( 0, 0 ) );
	}

	public function testMergeIdentities(): void {
		$store = $this->getStore();
		$targetId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-merge-a', 'union-merge-1' ),
			42016,
			'Quinn'
		);
		$sourceId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-mp', 'openid-merge-b', null ),
			42017,
			'Ruth'
		);

		$merge = $store->mergeIdentities( $sourceId, $targetId );
		$this->assertTrue( $merge->isOK() );
		$this->assertSame( 1, $merge->getValue()['movedApps'] );
		$this->assertNull( $store->getIdentityRecordById( $sourceId ) );
		$found = $store->findIdentity( 'wx-mp', 'openid-merge-b', null );
		$this->assertNotNull( $found );
		$this->assertSame( $targetId, $found->identityId );

		// Same appid on both sides is a conflict; nothing changes.
		$conflictId = $this->linkedIdentity(
			$store,
			$this->identity( 'wx-web', 'openid-merge-c', 'union-merge-2' ),
			42018,
			'Sara'
		);
		$this->assertSame(
			'wechatlogin-error-already-linked',
			$this->errorKey( $store->mergeIdentities( $conflictId, $targetId ) )
		);
		$this->assertNotNull( $store->getIdentityRecordById( $conflictId ) );
	}

	public function testOverlongIdentifiersRejected(): void {
		$store = $this->getStore();
		$this->assertSame(
			'wechatlogin-error-invalid-response',
			$this->errorKey( $store->reserveIdentity(
				$this->identity( 'wx-web', str_repeat( 'o', 129 ), null ),
				'Tina'
			) )
		);
		$this->assertSame(
			'wechatlogin-error-invalid-response',
			$this->errorKey( $store->reserveIdentity(
				$this->identity( 'wx-web', 'openid-long-union', str_repeat( 'u', 129 ) ),
				'Tina'
			) )
		);
	}

	public function testSetReservationUsernameOnlyWhileUnlinked(): void {
		$store = $this->getStore();
		$reserve = $store->reserveIdentity(
			$this->identity( 'wx-web', 'openid-rename-1', null ), 'Uma' );
		$identityId = (int)$reserve->getValue()['identityId'];

		$this->assertTrue(
			$store->setReservationUsername( $identityId, 'Uma2' )->isOK() );
		$this->assertSame(
			'Uma2', $store->getIdentityRecordById( $identityId )->username );

		$this->assertTrue(
			$store->attachIdentity( $identityId, 42019, 0, 'Uma2' )->isOK() );
		$this->assertFalse(
			$store->setReservationUsername( $identityId, 'Uma3' )->isOK() );
		$this->assertSame(
			'Uma2', $store->getIdentityRecordById( $identityId )->username );
	}

}
