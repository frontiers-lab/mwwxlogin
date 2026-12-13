<?php
/**
 * Persistent mapping between WeChat identities and wiki accounts.
 *
 * Schema:
 *   wechatlogin_identity  one row per WeChat person (unionid when available)
 *   wechatlogin_app       one row per (appid, openid), pointing at an identity
 *
 * In local mode the identity row stores a local user id. In CentralAuth mode
 * the table lives in the shared CentralAuth database and the identity row
 * stores a global user id, so the link is visible from every wiki.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;
use StatusValue;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\LBFactory;

class WeChatLoginStore {

	private const IDENTITY_TABLE = 'wechatlogin_identity';
	private const APP_TABLE = 'wechatlogin_app';
	private const CENTRAL_DOMAIN = 'virtual-centralauth';

	private WeChatLoginConfig $config;
	private LBFactory $lbFactory;
	private IConnectionProvider $connectionProvider;
	private LoggerInterface $logger;

	public function __construct(
		WeChatLoginConfig $config,
		LBFactory $lbFactory,
		IConnectionProvider $connectionProvider,
		LoggerInterface $logger
	) {
		$this->config = $config;
		$this->lbFactory = $lbFactory;
		$this->connectionProvider = $connectionProvider;
		$this->logger = $logger;
	}

	/**
	 * Find an identity by unionid (preferred) or by appid+openid.
	 */
	public function findIdentity( string $appId, string $openId, ?string $unionId ): ?WeChatLoginRecord {
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			// CentralAuth may be in read-only mode. Existing links can still be
			// authenticated from a replica; writes are best-effort later.
			$db = $this->getReadDb();
		}

		if ( $unionId !== null && $unionId !== '' ) {
			$row = $this->loadIdentityRowByUnionId( $db, $unionId );
			if ( $row ) {
				return $this->loadRecord( (int)$row->wli_id, $db );
			}
		}

		$appRow = $this->loadAppRow( $db, $appId, $openId );
		if ( $appRow ) {
			return $this->loadRecord( (int)$appRow->wla_identity_id, $db );
		}

		return null;
	}

	/**
	 * Load an identity row by id from the primary database.
	 *
	 * Used by the attach path to tell a global account this identity already
	 * owns from a same-name global account that appeared concurrently.
	 */
	public function getIdentityRecordById( int $identityId ): ?WeChatLoginRecord {
		try {
			return $this->loadRecord( $identityId, $this->getWriteDb() );
		} catch ( \Throwable $e ) {
			$this->logger->warning(
				'WeChatLogin store error in getIdentityRecordById',
				[ 'exceptionClass' => get_class( $e ) ]
			);
			return null;
		}
	}

	/**
	 * Make sure an app row exists for an identity that was found by unionid.
	 */
	public function rememberApp( int $identityId, WeChatLoginIdentity $identity ): StatusValue {
		$invalid = $this->validateIdentityLengths( $identity );
		if ( $invalid !== null ) {
			return $invalid;
		}
		try {
			$db = $this->getWriteDb();
			$now = $db->timestamp();

			$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );

			// Backfill a unionid that only appeared after the account was
			// created (apps bound to an Open Platform account later).
			// Without this the same person keeps one account per app
			// forever, and a later unionid-first lookup hits the other
			// identity and fails as already-linked.
			if ( $identity->unionId !== null && $identity->unionId !== '' ) {
				$backfill = $this->backfillUnionId( $db, $identityId, $identity->unionId, $now );
				if ( !$backfill->isOK() ) {
					$db->cancelAtomic( __METHOD__ );
					return $backfill;
				}
			}

			$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
			if ( $appRow !== null && (int)$appRow->wla_identity_id !== $identityId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}

			$this->upsertAppRow( $db, $identityId, $identity, $now, $appRow );

			$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
			if ( $appRow === null || (int)$appRow->wla_identity_id !== $identityId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}

			$db->endAtomic( __METHOD__ );
			return StatusValue::newGood();
		} catch ( \Throwable $e ) {
			if ( isset( $db ) ) {
				$this->cancelQuietly( $db, __METHOD__ );
			}
			$this->logger->error( 'WeChatLogin store error in rememberApp', [ 'exceptionClass' => get_class( $e ) ] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}

	/**
	 * Reserve (or locate) the identity row for a new login.
	 *
	 * Reserving before the MediaWiki account is auto-created prevents two
	 * concurrent logins from creating two accounts for the same WeChat user.
	 *
	 * @return StatusValue value: [
	 *   identityId => int,
	 *   existing => bool,
	 *   record => WeChatLoginRecord,
	 * ]
	 */
	public function reserveIdentity( WeChatLoginIdentity $identity, string $username ): StatusValue {
		$invalid = $this->validateIdentityLengths( $identity );
		if ( $invalid !== null ) {
			return $invalid;
		}
		if ( strlen( $username ) > 255 ) {
			return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
		}
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin store error in reserveIdentity', [
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$unionId = ( $identity->unionId !== null && $identity->unionId !== '' ) ? $identity->unionId : null;
		$now = $db->timestamp();

		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
			if ( $appRow !== null ) {
				$identityId = (int)$appRow->wla_identity_id;
				$record = $this->loadRecord( $identityId, $db );
				if ( $record !== null ) {
					if ( $unionId !== null ) {
						if ( $record->unionId !== null && $record->unionId !== $unionId ) {
							$db->cancelAtomic( __METHOD__ );
							return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
						}
						if ( $record->unionId === null ) {
							$backfill = $this->backfillUnionId( $db, $identityId, $unionId, $now );
							if ( !$backfill->isOK() ) {
								$db->cancelAtomic( __METHOD__ );
								return $backfill;
							}
							$record = $this->loadRecord( $identityId, $db );
							if ( $record === null ) {
								$db->cancelAtomic( __METHOD__ );
								return StatusValue::newFatal( 'wechatlogin-error-database' );
							}
						}
					}

					$this->upsertAppRow( $db, $identityId, $identity, $now, $appRow );
					$db->endAtomic( __METHOD__ );
					return StatusValue::newGood( [
						'identityId' => $identityId,
						'existing' => true,
						'record' => $record,
					] );
				}
				// Stale app row without an identity row. Remove it and continue.
				$db->newDeleteQueryBuilder()
					->deleteFrom( self::APP_TABLE )
					->where( [ 'wla_id' => $appRow->wla_id ] )
					->caller( __METHOD__ )
					->execute();
			}

			if ( $unionId !== null ) {
				$identityRow = $this->loadIdentityRowByUnionId( $db, $unionId );
				if ( $identityRow ) {
					$identityId = (int)$identityRow->wli_id;
					$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
					if ( $appRow !== null && (int)$appRow->wla_identity_id !== $identityId ) {
						$db->cancelAtomic( __METHOD__ );
						return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
					}
					$this->upsertAppRow( $db, $identityId, $identity, $now, $appRow );
					$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
					if ( $appRow === null || (int)$appRow->wla_identity_id !== $identityId ) {
						$db->cancelAtomic( __METHOD__ );
						return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
					}
					$record = $this->loadRecord( $identityId, $db );
					if ( $record === null ) {
						$db->cancelAtomic( __METHOD__ );
						return StatusValue::newFatal( 'wechatlogin-error-database' );
					}
					$db->endAtomic( __METHOD__ );
					return StatusValue::newGood( [
						'identityId' => $identityId,
						'existing' => true,
						'record' => $record,
					] );
				}
			}

			$db->newInsertQueryBuilder()
				->insertInto( self::IDENTITY_TABLE )
				->ignore()
				->row( [
					'wli_user_id' => 0,
					'wli_global_id' => 0,
					'wli_username' => $username,
					'wli_unionid' => $unionId,
					'wli_created' => $now,
					'wli_updated' => $now,
				] )
				->caller( __METHOD__ )
				->execute();

			if ( $db->affectedRows() === 1 ) {
				$identityId = (int)$db->insertId();
			} else {
				// Lost a race. Find the winner by unionid or app link.
				$identityId = 0;
				if ( $unionId !== null ) {
					$identityRow = $this->loadIdentityRowByUnionId( $db, $unionId );
					if ( $identityRow ) {
						$identityId = (int)$identityRow->wli_id;
					}
				}
				if ( $identityId === 0 ) {
					$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
					if ( $appRow ) {
						$identityId = (int)$appRow->wla_identity_id;
					}
				}
				if ( $identityId === 0 ) {
					$db->cancelAtomic( __METHOD__ );
					return StatusValue::newFatal( 'wechatlogin-error-database' );
				}

				$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
				$this->upsertAppRow( $db, $identityId, $identity, $now, $appRow );
				$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
				if ( $appRow === null || (int)$appRow->wla_identity_id !== $identityId ) {
					$db->cancelAtomic( __METHOD__ );
					return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
				}
				$record = $this->loadRecord( $identityId, $db );
				if ( $record === null ) {
					$db->cancelAtomic( __METHOD__ );
					return StatusValue::newFatal( 'wechatlogin-error-database' );
				}
				$db->endAtomic( __METHOD__ );
				return StatusValue::newGood( [
					'identityId' => $identityId,
					'existing' => true,
					'record' => $record,
				] );
			}

			$this->insertAppIgnore( $db, $identityId, $identity, $now );
			$appRow = $this->loadAppRow( $db, $identity->appId, $identity->openId );
			if ( $appRow === null || (int)$appRow->wla_identity_id !== $identityId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}

			$record = $this->loadRecord( $identityId, $db );
			if ( $record === null ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-database' );
			}
			$db->endAtomic( __METHOD__ );
			return StatusValue::newGood( [
				'identityId' => $identityId,
				'existing' => false,
				'record' => $record,
			] );
		} catch ( \Throwable $e ) {
			$this->cancelQuietly( $db, __METHOD__ );
			$this->logger->error( 'WeChatLogin store error in reserveIdentity', [ 'exceptionClass' => get_class( $e ) ] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}

	/**
	 * Attach an identity reservation to a concrete account.
	 */
	public function attachIdentity( int $identityId, int $userId, int $globalId, string $username ): StatusValue {
		if ( $userId <= 0 && $globalId <= 0 ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin store error in attachIdentity', [
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$now = $db->timestamp();

		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			$qb = $db->newSelectQueryBuilder()
				->select( [ 'wli_id', 'wli_user_id', 'wli_global_id' ] )
				->from( self::IDENTITY_TABLE )
				->where( [ 'wli_id' => $identityId ] );
			if ( $db->getType() !== 'sqlite' ) {
				$qb->forUpdate();
			}
			$row = $qb->caller( __METHOD__ )->fetchRow();

			if ( !$row ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-not-found' );
			}

			$existingUserId = (int)$row->wli_user_id;
			$existingGlobalId = (int)$row->wli_global_id;
			if ( $userId > 0 && $existingUserId > 0 && $existingUserId !== $userId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}
			if ( $globalId > 0 && $existingGlobalId > 0 && $existingGlobalId !== $globalId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}

			$set = [ 'wli_updated' => $now ];
			if ( $userId > 0 ) {
				$set['wli_user_id'] = $userId;
			}
			if ( $globalId > 0 ) {
				$set['wli_global_id'] = $globalId;
			}
			if ( $username !== '' ) {
				$set['wli_username'] = $username;
			}

			$db->newUpdateQueryBuilder()
				->update( self::IDENTITY_TABLE )
				->set( $set )
				->where( [ 'wli_id' => $identityId ] )
				->caller( __METHOD__ )
				->execute();

			$db->endAtomic( __METHOD__ );
			return StatusValue::newGood();
		} catch ( \Throwable $e ) {
			$this->cancelQuietly( $db, __METHOD__ );
			$this->logger->error( 'WeChatLogin store error in attachIdentity', [ 'exceptionClass' => get_class( $e ) ] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}

	/**
	 * Link an identity to an account, creating the identity row if needed.
	 */
	public function linkIdentity(
		WeChatLoginIdentity $identity,
		int $userId,
		int $globalId,
		string $username
	): StatusValue {
		if ( $userId <= 0 && $globalId <= 0 ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}

		$reserve = $this->reserveIdentity( $identity, $username );
		if ( !$reserve->isOK() ) {
			return $reserve;
		}

		$value = $reserve->getValue();
		$identityId = (int)$value['identityId'];
		$record = $value['record'] ?? null;
		if ( $record instanceof WeChatLoginRecord ) {
			if ( $userId > 0 && $record->userId > 0 && $record->userId !== $userId ) {
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}
			if ( $globalId > 0 && $record->globalId > 0 && $record->globalId !== $globalId ) {
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}
		}

		$attach = $this->attachIdentity( $identityId, $userId, $globalId, $username );
		if ( !$attach->isOK() ) {
			// Do not leave an unlinked reservation behind: it would block
			// this identity's login as "in progress" and then be reused
			// with a different name. Only reservations that were unlinked
			// before this call are removed (deleteReservation re-checks).
			if ( !( $record instanceof WeChatLoginRecord && $record->isLinked() ) ) {
				$this->deleteReservation( $identityId );
			}
			return $attach;
		}

		return StatusValue::newGood( [ 'identityId' => $identityId ] );
	}

	/**
	 * Change the username stored on a still-unlinked reservation.
	 */
	public function setReservationUsername( int $identityId, string $username ): StatusValue {
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin store error in setReservationUsername', [
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$db->newUpdateQueryBuilder()
			->update( self::IDENTITY_TABLE )
			->set( [
				'wli_username' => $username,
				'wli_updated' => $db->timestamp(),
			] )
			->where( [
				'wli_id' => $identityId,
				'wli_user_id' => 0,
				'wli_global_id' => 0,
			] )
			->caller( __METHOD__ )
			->execute();

		return $db->affectedRows() > 0
			? StatusValue::newGood()
			: StatusValue::newFatal( 'wechatlogin-error-database' );
	}

	public function updateUsername( int $identityId, string $username ): void {
		if ( $username === '' ) {
			return;
		}

		try {
			$db = $this->getWriteDb();
			$db->newUpdateQueryBuilder()
				->update( self::IDENTITY_TABLE )
				->set( [
					'wli_username' => $username,
					'wli_updated' => $db->timestamp(),
				] )
				->where( [ 'wli_id' => $identityId ] )
				->caller( __METHOD__ )
				->execute();
		} catch ( \Throwable $e ) {
			// Best-effort: a stale display name must not block login.
			$this->logger->warning( 'WeChatLogin: could not update stored username', [
				'identityId' => $identityId,
				'exceptionClass' => get_class( $e ),
			] );
		}
	}

	/**
	 * Drop a reservation that never became an account.
	 */
	public function deleteReservation( int $identityId ): void {
		try {
			$db = $this->getWriteDb();
			$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
			$qb = $db->newSelectQueryBuilder()
				->select( [ 'wli_user_id', 'wli_global_id' ] )
				->from( self::IDENTITY_TABLE )
				->where( [ 'wli_id' => $identityId ] );
			if ( $db->getType() !== 'sqlite' ) {
				$qb->forUpdate();
			}
			$row = $qb->caller( __METHOD__ )->fetchRow();

			if ( $row && (int)$row->wli_user_id === 0 && (int)$row->wli_global_id === 0 ) {
				// The owner conditions are repeated on the DELETE itself so a
				// concurrent attach between the check and the delete cannot
				// lose a live mapping.
				$db->newDeleteQueryBuilder()
					->deleteFrom( self::IDENTITY_TABLE )
					->where( [
						'wli_id' => $identityId,
						'wli_user_id' => 0,
						'wli_global_id' => 0,
					] )
					->caller( __METHOD__ )
					->execute();
				if ( $db->affectedRows() > 0 ) {
					$db->newDeleteQueryBuilder()
						->deleteFrom( self::APP_TABLE )
						->where( [ 'wla_identity_id' => $identityId ] )
						->caller( __METHOD__ )
						->execute();
				}
			}
			$db->endAtomic( __METHOD__ );
		} catch ( \Throwable $e ) {
			if ( isset( $db ) ) {
				$this->cancelQuietly( $db, __METHOD__ );
			}
			$this->logger->error( 'WeChatLogin store error in deleteReservation', [ 'exceptionClass' => get_class( $e ) ] );
		}
	}

	/**
	 * @return WeChatLoginRecord[]
	 */
	public function listLinks( int $userId, int $globalId ): array {
		if ( $userId <= 0 && $globalId <= 0 ) {
			return [];
		}

		// Use the primary: the manage page is shown immediately after a link
		// write, and replication lag would make the new link appear missing.
		// In read-only mode (for example CentralAuth maintenance) fall back to a
		// replica so the list is still readable.
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			$db = $this->getReadDb();
		}
		$where = $globalId > 0
			? [ 'wli_global_id' => $globalId ]
			: [ 'wli_user_id' => $userId ];

		$rows = $db->newSelectQueryBuilder()
			->select( [ 'wli_id' ] )
			->from( self::IDENTITY_TABLE )
			->where( $where )
			->orderBy( 'wli_id' )
			->caller( __METHOD__ )
			->fetchResultSet();

		$records = [];
		foreach ( $rows as $row ) {
			$record = $this->loadRecord( (int)$row->wli_id, $db );
			if ( $record !== null ) {
				$records[] = $record;
			}
		}
		return $records;
	}

	/**
	 * Remove a link from the wiki. The WeChat account itself is not touched.
	 */
	public function unlink( int $identityId, int $userId, int $globalId ): StatusValue {
		if ( $userId <= 0 && $globalId <= 0 ) {
			return StatusValue::newFatal( 'wechatlogin-error-not-owner' );
		}
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin store error in unlink', [
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			$qb = $db->newSelectQueryBuilder()
				->select( [ 'wli_user_id', 'wli_global_id' ] )
				->from( self::IDENTITY_TABLE )
				->where( [ 'wli_id' => $identityId ] );
			if ( $db->getType() !== 'sqlite' ) {
				$qb->forUpdate();
			}
			$row = $qb->caller( __METHOD__ )->fetchRow();

			if ( !$row ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-not-found' );
			}
			if ( $userId > 0 && (int)$row->wli_user_id !== $userId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-not-owner' );
			}
			if ( $globalId > 0 && (int)$row->wli_global_id !== $globalId ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-not-owner' );
			}

			$db->newDeleteQueryBuilder()
				->deleteFrom( self::APP_TABLE )
				->where( [ 'wla_identity_id' => $identityId ] )
				->caller( __METHOD__ )
				->execute();
			$db->newDeleteQueryBuilder()
				->deleteFrom( self::IDENTITY_TABLE )
				->where( [ 'wli_id' => $identityId ] )
				->caller( __METHOD__ )
				->execute();

			$db->endAtomic( __METHOD__ );
			return StatusValue::newGood();
		} catch ( \Throwable $e ) {
			$this->cancelQuietly( $db, __METHOD__ );
			$this->logger->error( 'WeChatLogin store error in unlink', [ 'exceptionClass' => get_class( $e ) ] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}

	/**
	 * Write a newly learned unionid onto an identity row that has none.
	 * Caller must hold the atomic section. If another identity already owns
	 * the unionid, that is a merge conflict for an administrator, not
	 * something to resolve silently during login.
	 */
	private function backfillUnionId(
		IDatabase $db,
		int $identityId,
		string $unionId,
		$now
	): StatusValue {
		$existing = $this->loadIdentityRowByUnionId( $db, $unionId );
		if ( $existing && (int)$existing->wli_id !== $identityId ) {
			$this->logger->warning(
				'WeChatLogin: unionid belongs to another identity; merge required',
				[ 'identityId' => $identityId, 'otherIdentityId' => (int)$existing->wli_id ]
			);
			return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
		}
		if ( !$existing ) {
			$db->newUpdateQueryBuilder()
				->update( self::IDENTITY_TABLE )
				->set( [
					'wli_unionid' => $unionId,
					'wli_updated' => $now,
				] )
				->where( [
					'wli_id' => $identityId,
					'wli_unionid' => null,
				] )
				->caller( __METHOD__ )
				->execute();
		}
		return StatusValue::newGood();
	}

	/**
	 * Identifiers longer than the mapping columns must never be stored:
	 * MySQL would truncate (collision risk) while other backends accept
	 * them, so behaviour would diverge by database.
	 */
	private function validateIdentityLengths( WeChatLoginIdentity $identity ): ?StatusValue {
		if ( strlen( $identity->appId ) > 64
			|| strlen( $identity->openId ) > 128
			|| ( $identity->unionId !== null && strlen( $identity->unionId ) > 128 )
		) {
			return StatusValue::newFatal( 'wechatlogin-error-invalid-response' );
		}
		return null;
	}

	/**
	 * Merge identity $fromId into $toId (administrator maintenance only).
	 *
	 * App rows move to the target; if both identities have a row for the
	 * same appid that is a conflict and nothing is changed. The unionid is
	 * kept from whichever side has one. The source identity row is deleted.
	 * Owner ids are not touched: the caller decides which account survives
	 * by choosing the target.
	 *
	 * @return StatusValue value: [ movedApps => int ]
	 */
	public function mergeIdentities( int $fromId, int $toId ): StatusValue {
		if ( $fromId <= 0 || $toId <= 0 || $fromId === $toId ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		try {
			$db = $this->getWriteDb();
		} catch ( \Throwable $e ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$now = $db->timestamp();
		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			$from = $this->loadRecord( $fromId, $db );
			$to = $this->loadRecord( $toId, $db );
			if ( $from === null || $to === null ) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-not-found' );
			}
			foreach ( array_keys( $from->apps ) as $appId ) {
				if ( isset( $to->apps[$appId] ) ) {
					$db->cancelAtomic( __METHOD__ );
					return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
				}
			}
			if ( $from->unionId !== null && $to->unionId !== null
				&& $from->unionId !== $to->unionId
			) {
				$db->cancelAtomic( __METHOD__ );
				return StatusValue::newFatal( 'wechatlogin-error-already-linked' );
			}

			$db->newUpdateQueryBuilder()
				->update( self::APP_TABLE )
				->set( [ 'wla_identity_id' => $toId, 'wla_updated' => $now ] )
				->where( [ 'wla_identity_id' => $fromId ] )
				->caller( __METHOD__ )
				->execute();
			$moved = $db->affectedRows();

			if ( $to->unionId === null && $from->unionId !== null ) {
				// Clear the source first so the unique index never sees the
				// unionid on two rows.
				$db->newUpdateQueryBuilder()
					->update( self::IDENTITY_TABLE )
					->set( [ 'wli_unionid' => null ] )
					->where( [ 'wli_id' => $fromId ] )
					->caller( __METHOD__ )
					->execute();
				$db->newUpdateQueryBuilder()
					->update( self::IDENTITY_TABLE )
					->set( [ 'wli_unionid' => $from->unionId, 'wli_updated' => $now ] )
					->where( [ 'wli_id' => $toId ] )
					->caller( __METHOD__ )
					->execute();
			}

			$db->newDeleteQueryBuilder()
				->deleteFrom( self::IDENTITY_TABLE )
				->where( [ 'wli_id' => $fromId ] )
				->caller( __METHOD__ )
				->execute();

			$db->endAtomic( __METHOD__ );
			$this->logger->info( 'WeChatLogin: merged identities', [
				'fromIdentityId' => $fromId,
				'toIdentityId' => $toId,
				'movedApps' => $moved,
			] );
			return StatusValue::newGood( [ 'movedApps' => $moved ] );
		} catch ( \Throwable $e ) {
			$this->cancelQuietly( $db, __METHOD__ );
			$this->logger->error( 'WeChatLogin store error in mergeIdentities', [
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}

	/**
	 * Delete unlinked reservations older than $maxAgeSeconds
	 * (administrator maintenance only).
	 *
	 * @return int number of identity rows deleted, or -1 on failure
	 */
	public function deleteStaleReservations( int $maxAgeSeconds, bool $dryRun = false ): int {
		try {
			$db = $this->getWriteDb();
			$cutoff = $db->timestamp( time() - max( 3600, $maxAgeSeconds ) );
			$rows = $db->newSelectQueryBuilder()
				->select( [ 'wli_id' ] )
				->from( self::IDENTITY_TABLE )
				->where( [
					'wli_user_id' => 0,
					'wli_global_id' => 0,
					$db->expr( 'wli_updated', '<', $cutoff ),
				] )
				->caller( __METHOD__ )
				->fetchResultSet();
			$ids = [];
			foreach ( $rows as $row ) {
				$ids[] = (int)$row->wli_id;
			}
			if ( $dryRun ) {
				return count( $ids );
			}
			foreach ( $ids as $id ) {
				$this->deleteReservation( $id );
			}
			return count( $ids );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin store error in deleteStaleReservations', [
				'exceptionClass' => get_class( $e ),
			] );
			return -1;
		}
	}

	private function loadIdentityRowByUnionId( IReadableDatabase $db, string $unionId ): ?object {
		$row = $db->newSelectQueryBuilder()
			->select( [ 'wli_id' ] )
			->from( self::IDENTITY_TABLE )
			->where( [ 'wli_unionid' => $unionId ] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row === false ? null : $row;
	}

	private function loadAppRow( IReadableDatabase $db, string $appId, string $openId ): ?object {
		$row = $db->newSelectQueryBuilder()
			->select( [ 'wla_id', 'wla_identity_id' ] )
			->from( self::APP_TABLE )
			->where( [
				'wla_appid' => $appId,
				'wla_openid' => $openId,
			] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row === false ? null : $row;
	}

	private function loadRecord( int $identityId, IReadableDatabase $db ): ?WeChatLoginRecord {
		$row = $db->newSelectQueryBuilder()
			->select( [
				'wli_id',
				'wli_user_id',
				'wli_global_id',
				'wli_username',
				'wli_unionid',
				'wli_updated',
			] )
			->from( self::IDENTITY_TABLE )
			->where( [ 'wli_id' => $identityId ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			return null;
		}

		$apps = [];
		$appRows = $db->newSelectQueryBuilder()
			->select( [ 'wla_appid', 'wla_openid', 'wla_nickname' ] )
			->from( self::APP_TABLE )
			->where( [ 'wla_identity_id' => $identityId ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		foreach ( $appRows as $appRow ) {
			$apps[(string)$appRow->wla_appid] = [
				'openid' => (string)$appRow->wla_openid,
				'nickname' => (string)$appRow->wla_nickname,
			];
		}

		return new WeChatLoginRecord(
			(int)$row->wli_id,
			(int)$row->wli_user_id,
			(int)$row->wli_global_id,
			(string)$row->wli_username,
			$row->wli_unionid === null || $row->wli_unionid === '' ? null : (string)$row->wli_unionid,
			$this->timestampToUnix( $row->wli_updated ),
			$apps
		);
	}

	/** @param string $now DB timestamp */
	private function insertAppIgnore(
		IDatabase $db,
		int $identityId,
		WeChatLoginIdentity $identity,
		string $now
	): void {
		$db->newInsertQueryBuilder()
			->insertInto( self::APP_TABLE )
			->ignore()
			->row( [
				'wla_identity_id' => $identityId,
				'wla_appid' => $identity->appId,
				'wla_openid' => $identity->openId,
				'wla_nickname' => $this->nicknameForDb( $identity->nickname ),
				'wla_created' => $now,
				'wla_updated' => $now,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/** @param string $now DB timestamp */
	private function upsertAppRow(
		IDatabase $db,
		int $identityId,
		WeChatLoginIdentity $identity,
		string $now,
		?object $appRow
	): void {
		if ( $appRow === null ) {
			$this->insertAppIgnore( $db, $identityId, $identity, $now );
			return;
		}

		$db->newUpdateQueryBuilder()
			->update( self::APP_TABLE )
			->set( [
				'wla_nickname' => $this->nicknameForDb( $identity->nickname ),
				'wla_updated' => $now,
			] )
			->where( [ 'wla_id' => $appRow->wla_id ] )
			->caller( __METHOD__ )
			->execute();
	}

	private function nicknameForDb( string $nickname ): string {
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $nickname, 0, 255, 'UTF-8' );
		}
		return substr( $nickname, 0, 255 );
	}

	private function timestampToUnix( $value ): int {
		if ( $value === null || $value === '' || $value === false ) {
			return 0;
		}
		$unix = \wfTimestamp( TS_UNIX, $value );
		return $unix === false ? 0 : (int)$unix;
	}

	private function cancelQuietly( IDatabase $db, string $fname ): void {
		try {
			$db->cancelAtomic( $fname );
		} catch ( \Throwable $e ) {
			// The transaction may already have been rolled back by the DB layer.
		}
	}

	private function getWriteDb(): IDatabase {
		if ( $this->config->isCentralStore() ) {
			if ( !$this->config->isCentralAuthLoaded() ) {
				throw new \RuntimeException(
					'WeChatLogin is configured to use the CentralAuth store, but CentralAuth is not loaded.'
				);
			}
			return $this->getCentralDb();
		}

		return $this->connectionProvider->getPrimaryDatabase();
	}

	private function getReadDb(): IReadableDatabase {
		if ( $this->config->isCentralStore() ) {
			if ( !$this->config->isCentralAuthLoaded() ) {
				throw new \RuntimeException(
					'WeChatLogin is configured to use the CentralAuth store, but CentralAuth is not loaded.'
				);
			}

			$provider = $this->getCentralService();
			if ( $provider !== null ) {
				if ( method_exists( $provider, 'getReplicaDatabase' ) ) {
					return $provider->getReplicaDatabase();
				}
				if ( method_exists( $provider, 'getCentralReplicaDB' ) ) {
					return $provider->getCentralReplicaDB();
				}
			}

			return $this->lbFactory->getReplicaDatabase( self::CENTRAL_DOMAIN );
		}

		return $this->connectionProvider->getReplicaDatabase();
	}

	/**
	 * Prefer CentralAuth's own connection provider so its read-only flag and
	 * virtual-domain configuration are respected. Fall back to the LBFactory
	 * for CentralAuth versions that only register the virtual domain.
	 */
	private function getCentralDb(): IDatabase {
		$provider = $this->getCentralService();
		if ( $provider !== null ) {
			if ( method_exists( $provider, 'getPrimaryDatabase' ) ) {
				return $provider->getPrimaryDatabase();
			}
			if ( method_exists( $provider, 'getCentralPrimaryDB' ) ) {
				return $provider->getCentralPrimaryDB();
			}
		}

		return $this->lbFactory->getPrimaryDatabase( self::CENTRAL_DOMAIN );
	}

	private function getCentralService(): ?object {
		$services = MediaWikiServices::getInstance();

		foreach ( [
			'CentralAuth.CentralAuthConnectionProvider',
			'CentralAuth.CentralAuthDatabaseManager',
		] as $serviceName ) {
			if ( !$services->hasService( $serviceName ) ) {
				continue;
			}
			try {
				return $services->get( $serviceName );
			} catch ( \Throwable $e ) {
				// Try the next service name / the LBFactory fallback.
			}
		}

		return null;
	}

}
