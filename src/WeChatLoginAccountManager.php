<?php
/**
 * Account creation, lookup and CentralAuth glue.
 *
 * This class is the only place that talks to CentralAuth. CentralAuth is an
 * optional dependency, so all calls are made through a class-string with
 * class_exists()/method_exists() guards.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserNameUtils;
use MediaWiki\WikiMap\WikiMap;
use Psr\Log\LoggerInterface;
use StatusValue;
use Wikimedia\Rdbms\IDBAccessObject;

class WeChatLoginAccountManager {

	private const CA_USER = 'MediaWiki\\Extension\\CentralAuth\\User\\CentralAuthUser';
	private const MAX_USERNAME_BYTES = 255;

	private WeChatLoginConfig $config;
	private WeChatLoginStore $store;
	private UserFactory $userFactory;
	private UserIdentityLookup $userIdentityLookup;
	private UserNameUtils $userNameUtils;
	private LoggerInterface $logger;

	public function __construct(
		WeChatLoginConfig $config,
		WeChatLoginStore $store,
		UserFactory $userFactory,
		UserIdentityLookup $userIdentityLookup,
		UserNameUtils $userNameUtils,
		LoggerInterface $logger
	) {
		$this->config = $config;
		$this->store = $store;
		$this->userFactory = $userFactory;
		$this->userIdentityLookup = $userIdentityLookup;
		$this->userNameUtils = $userNameUtils;
		$this->logger = $logger;
	}

	/**
	 * Deterministic username for a WeChat identity.
	 *
	 * Hash mode: <prefix><24 hex>.
	 * Nickname mode: <sanitised nickname> <16 hex>.
	 *
	 * The HMAC suffix is derived from $wgSecretKey, so another user cannot
	 * pre-register the name even if they know the WeChat openid.
	 */
	public function generateUsername( WeChatLoginIdentity $identity ): string {
		$hash = $this->identityHash( $identity );

		if ( $this->config->getUsernameMode() === WeChatLoginConfig::USERNAME_NICKNAME ) {
			$nickname = $this->sanitizeNickname( $identity->nickname );
			if ( $nickname !== '' ) {
				$name = $this->canonicalizeUsername( $nickname . ' ' . substr( $hash, 0, 16 ) );
				if ( $name !== null ) {
					return $name;
				}
			}
		}

		$prefix = $this->config->getUsernamePrefix();
		$candidates = [];
		if ( $prefix !== '' ) {
			$candidates[] = $prefix . substr( $hash, 0, 24 );
		}
		$candidates[] = 'Wx' . substr( $hash, 0, 24 );
		$candidates[] = 'Wx' . substr( $hash, 0, 32 );

		foreach ( $candidates as $candidate ) {
			if ( strlen( $candidate ) > self::MAX_USERNAME_BYTES ) {
				continue;
			}
			$name = $this->canonicalizeUsername( $candidate );
			if ( $name !== null ) {
				return $name;
			}
		}

		return $this->canonicalizeUsername( $candidates[1] ) ?? $candidates[1];
	}

	/**
	 * Prepare a brand-new account for a WeChat identity.
	 *
	 * The identity row is reserved first. AuthManager creates the local
	 * account, then attachCreatedUser() creates/attaches the CentralAuth global
	 * account. No global account is created when local auto-creation fails.
	 *
	 * This is the legacy entry point used by the hash/nickname username modes.
	 * A collision is fatal there: silently picking another generated name could
	 * bypass a CentralAuth lock.
	 *
	 * @return StatusValue value: [ username => string, identityId => int, isNew => bool ]
	 */
	public function prepareNewAccount( WeChatLoginIdentity $identity ): StatusValue {
		if ( !$this->hasUsableSecretKey() ) {
			// Generated names are only unpredictable while the HMAC key is a
			// real secret. With no $wgSecretKey they could be pre-registered,
			// so fail closed instead of minting predictable names. Manual
			// mode does not use generated names and is unaffected.
			$this->logger->error(
				'WeChatLogin: $wgSecretKey is empty; refusing to generate a username'
			);
			return StatusValue::newFatal( 'wechatlogin-error-invalid-config' );
		}
		$username = $this->generateUsername( $identity );

		if ( !$this->isUsernameAvailable( $username, $this->shouldCheckCentral() ) ) {
			// Do not silently pick another name. A name collision can mean the
			// global account already exists (possibly locked), and creating a
			// suffixed account could bypass a CentralAuth lock.
			return StatusValue::newFatal( 'wechatlogin-error-username-taken' );
		}

		return $this->reservePreparedAccount( $identity, $username );
	}

	/**
	 * Prepare a new account with a username the user chose.
	 *
	 * Unlike prepareNewAccount(), a collision is recoverable: the caller keeps
	 * the user on the form and lets them pick another name.
	 *
	 * @return StatusValue value: [ username => string, identityId => int, isNew => bool ]
	 */
	public function prepareNewAccountWithUsername(
		WeChatLoginIdentity $identity,
		string $username
	): StatusValue {
		$validated = $this->validateChosenUsername( $username );
		if ( !$validated->isOK() ) {
			return $validated;
		}
		$canonical = (string)$validated->getValue();

		if ( !$this->isUsernameAvailable( $canonical, $this->shouldCheckCentral() ) ) {
			return StatusValue::newFatal( 'wechatlogin-error-username-taken-manual' );
		}

		return $this->reservePreparedAccount( $identity, $canonical );
	}

	/**
	 * Validate a username the user typed.
	 *
	 * @return StatusValue value: canonical username, or fatal
	 *   wechatlogin-error-username-invalid
	 */
	public function validateChosenUsername( string $raw ): StatusValue {
		$raw = trim( $raw );
		if ( $raw === '' ) {
			return StatusValue::newFatal( 'wechatlogin-error-username-empty' );
		}
		if ( strlen( $raw ) > 235 ) {
			// isCreatable() enforces the same 235-byte limit; report it as a
			// format problem rather than a generic rejection.
			return StatusValue::newFatal( 'wechatlogin-error-username-invalid' );
		}

		// getCanonical() applies ucfirst, normalises underscores, rejects '#',
		// and runs isValid()/isUsable(): length, IP-like names, reserved names,
		// temp-user reservations and malformed titles.
		$canonical = $this->userNameUtils->getCanonical( $raw, UserNameUtils::RIGOR_USABLE );
		if ( $canonical === false ) {
			return StatusValue::newFatal( 'wechatlogin-error-username-invalid' );
		}

		// isCreatable() adds $wgInvalidUsernameCharacters and the 235-byte
		// limit that keeps per-user JS/CSS subpages working.
		if ( !$this->userNameUtils->isCreatable( $canonical ) ) {
			return StatusValue::newFatal( 'wechatlogin-error-username-invalid' );
		}

		return StatusValue::newGood( $canonical );
	}

	/**
	 * Suggested prefill for the username form.
	 *
	 * Returns a sanitised nickname only when it is already a usable username;
	 * otherwise an empty string, so the user starts from a clean field rather
	 * than an invalid suggestion.
	 */
	public function suggestUsername( WeChatLoginIdentity $identity ): string {
		$nickname = $this->sanitizeNickname( $identity->nickname );
		if ( $nickname === '' ) {
			return '';
		}

		$validated = $this->validateChosenUsername( $nickname );
		if ( !$validated->isOK() ) {
			return '';
		}
		$canonical = (string)$validated->getValue();
		// Do not prefill a name that is already taken: the first submit
		// would be guaranteed to fail.
		return $this->isUsernameAvailable( $canonical, $this->shouldCheckCentral() )
			? $canonical
			: '';
	}

	/**
	 * Shared post-validation reservation flow for both generated and manual
	 * usernames.
	 *
	 * @return StatusValue value: [ username => string, identityId => int, isNew => bool ]
	 */
	private function reservePreparedAccount( WeChatLoginIdentity $identity, string $username ): StatusValue {
		$reserve = $this->store->reserveIdentity( $identity, $username );
		if ( !$reserve->isOK() ) {
			return $reserve;
		}

		$value = $reserve->getValue();
		if ( !is_array( $value ) || !isset( $value['identityId'] ) ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		$identityId = (int)$value['identityId'];
		$record = $value['record'] ?? null;

		if ( !empty( $value['existing'] ) && $record instanceof WeChatLoginRecord ) {
			if ( $record->isLinked() ) {
				$account = $this->findAccount( $record );
				if ( !$account->isOK() ) {
					return $account;
				}
				return StatusValue::newGood( [
					'username' => $account->getValue(),
					'identityId' => $record->identityId,
					'isNew' => false,
				] );
			}

			// A concurrent login reserved this identity but has not finished
			// creating the account yet.
			if ( $record->updated > time() - 60 ) {
				return StatusValue::newFatal( 'wechatlogin-error-in-progress' );
			}

			$update = $this->store->setReservationUsername( $record->identityId, $username );
			if ( !$update->isOK() ) {
				return $update;
			}
			$identityId = $record->identityId;
		}

		// The CentralAuth global account is deliberately created later, in
		// attachCreatedUser(): the local account must exist first. If local
		// auto-creation is denied (for example, because autocreateaccount is
		// not granted), this avoids leaving orphaned global accounts behind.

		return StatusValue::newGood( [
			'username' => $username,
			'identityId' => $identityId,
			'isNew' => true,
		] );
	}

	/**
	 * Resolve the wiki account linked to a stored identity.
	 *
	 * @return StatusValue value: canonical username
	 */
	public function findAccount( WeChatLoginRecord $record ): StatusValue {
		if ( $this->config->isCentralStore() ) {
			$name = $this->resolveGlobalName( $record->globalId, $record->username );
			if ( $name === null ) {
				return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
			}

			$centralUser = $this->centralUserByName( $name );
			if ( $centralUser === null || !$centralUser->exists() ) {
				return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
			}
			if ( $record->globalId > 0 && (int)$centralUser->getId() !== $record->globalId ) {
				// The name was resolved from the global id, so a mismatch
				// means the account was renamed/deleted and the name now
				// belongs to someone else. Never log into it.
				$this->logger->warning( 'WeChatLogin: global id mismatch on login', [
					'identityId' => $record->identityId,
				] );
				return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
			}
			if ( $this->isCentralLocked( $centralUser ) ) {
				return StatusValue::newFatal( 'wechatlogin-error-account-locked' );
			}
			if ( $centralUser->canAuthenticate() !== true ) {
				return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
			}

			// If a local account with this name already exists but is not
			// attached to the global account, logging into it would mix two
			// identities. Require a merge instead.
			$localIdentity = $this->userIdentityLookup->getUserIdentityByName(
				$name,
				IDBAccessObject::READ_LATEST
			);
			if ( $localIdentity !== null && $localIdentity->isRegistered() ) {
				$localId = method_exists( $centralUser, 'getLocalId' )
					? $centralUser->getLocalId( WikiMap::getCurrentWikiId(), IDBAccessObject::READ_LATEST )
					: null;
				if ( $localId === null || (int)$localId !== (int)$localIdentity->getId() ) {
					return StatusValue::newFatal( 'wechatlogin-error-account-conflict' );
				}
			}

			if ( $name !== $record->username ) {
				$this->store->updateUsername( $record->identityId, $name );
			}
			return StatusValue::newGood( $name );
		}

		$user = $this->userFactory->newFromId( $record->userId );
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
		}

		if ( $user->getName() !== $record->username ) {
			$this->store->updateUsername( $record->identityId, $user->getName() );
		}
		return StatusValue::newGood( $user->getName() );
	}

	/**
	 * Called from autoCreatedAccount/postAuthentication after the local user
	 * exists. Attaches the reserved identity and, in CentralAuth mode, makes
	 * sure the local account is attached to the global account.
	 *
	 * @param bool $allowCreateGlobal True only for a local account this login
	 *   just auto-created. Existing local accounts must not get a new
	 *   passwordless global account behind their back; they use
	 *   Special:MergeAccount instead.
	 */
	public function attachCreatedUser( User $user, int $identityId, bool $allowCreateGlobal = false ): StatusValue {
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
		}

		try {
			$globalId = 0;
			if ( $this->config->isCentralStore() ) {
				// A linked identity already owns a global account; a fresh
				// reservation does not. This is what distinguishes "attach the
				// global account this identity already points at" from
				// "adopt a same-name global account that appeared concurrently".
				$record = $this->store->getIdentityRecordById( $identityId );
				$ownedGlobalId = $record !== null ? $record->globalId : 0;

				$centralUser = $this->centralUserByName( $user->getName() );
				if ( $centralUser === null ) {
					return StatusValue::newFatal( 'wechatlogin-error-centralauth-missing' );
				}

				$createdHere = false;
				if ( !$centralUser->exists() ) {
					if ( !$allowCreateGlobal ) {
						// Do not silently create a passwordless global account
						// for an existing local user.
						return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
					}
					$create = $this->createGlobalAccount( $user->getName(), (string)$user->getEmail() );
					if ( !$create->isOK() ) {
						return $create;
					}
					$centralUser = $this->centralUserByName( $user->getName() );
					if ( $centralUser === null || !$centralUser->exists() ) {
						return StatusValue::newFatal( 'wechatlogin-error-create-failed' );
					}
					$createdHere = true;
				}

				if ( $this->isCentralLocked( $centralUser ) ) {
					return StatusValue::newFatal( 'wechatlogin-error-account-locked' );
				}

				$globalId = (int)$centralUser->getId();
				if ( $globalId <= 0 ) {
					return StatusValue::newFatal( 'wechatlogin-error-database' );
				}
				if ( $centralUser->isAttached() ) {
					if ( method_exists( $centralUser, 'getLocalId' ) ) {
						$localId = $centralUser->getLocalId(
							WikiMap::getCurrentWikiId(),
							IDBAccessObject::READ_LATEST
						);
						if ( $localId === null || (int)$localId !== (int)$user->getId() ) {
							return StatusValue::newFatal( 'wechatlogin-error-account-conflict' );
						}
					}
				} else {
					// Only the login that actually created this global account,
					// or an identity that was already linked to it, may attach
					// it. Any other pre-existing global account with the same
					// user-chosen name belongs to someone else (possibly on
					// another wiki); adopting it would be an account takeover.
					// The second attachCreatedUser() call from
					// postAuthentication() sees isAttached() above and still
					// passes.
					$isOwnGlobal = $createdHere
						|| ( $ownedGlobalId > 0 && $ownedGlobalId === $globalId );
					if ( !$isOwnGlobal ) {
						return StatusValue::newFatal( 'wechatlogin-error-account-conflict' );
					}
					if ( !$this->attachAndName( $centralUser ) ) {
						// Do not write the mapping for an attach that did not
						// happen; the caller must see the failure.
						return StatusValue::newFatal( 'wechatlogin-error-database' );
					}
				}
			}

			// In CentralAuth mode the local id is wiki-specific and must not be
			// written into the shared row; the global id is the canonical owner.
			$localId = $this->config->isCentralStore() ? 0 : (int)$user->getId();
			return $this->store->attachIdentity( $identityId, $localId, $globalId, $user->getName() );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: attachCreatedUser failed', [
				'user' => $user->getName(),
				'identityId' => $identityId,
				'exceptionClass' => get_class( $e ),
			] );
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
	}


	/**
	 * Resolve the CentralAuth account for a local user, requiring that the
	 * local account is actually attached to it.
	 *
	 * An unattached same-name local account is a different person until
	 * Special:MergeAccount says otherwise; it must not see, link or unlink
	 * the global account's WeChat identities (invariant 4).
	 *
	 * @return StatusValue value: CentralAuthUser object
	 */
	private function attachedCentralUser( User $user ): StatusValue {
		$centralUser = $this->centralUserByName( $user->getName() );
		if ( $centralUser === null ) {
			return StatusValue::newFatal( 'wechatlogin-error-centralauth-missing' );
		}
		if ( !$centralUser->exists() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-merge-required' );
		}
		if ( $this->isCentralLocked( $centralUser ) ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-locked' );
		}
		if ( !$centralUser->isAttached() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-conflict' );
		}
		if ( method_exists( $centralUser, 'getLocalId' ) ) {
			$localId = $centralUser->getLocalId(
				WikiMap::getCurrentWikiId(),
				IDBAccessObject::READ_LATEST
			);
			if ( $localId === null || (int)$localId !== (int)$user->getId() ) {
				return StatusValue::newFatal( 'wechatlogin-error-account-conflict' );
			}
		}
		if ( (int)$centralUser->getId() <= 0 ) {
			return StatusValue::newFatal( 'wechatlogin-error-database' );
		}
		return StatusValue::newGood( $centralUser );
	}

	/**
	 * Explicitly link a WeChat identity to an already logged-in user.
	 */
	public function linkToUser( WeChatLoginIdentity $identity, User $user ): StatusValue {
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
		}
		if ( $identity->unionIdMayBeMissing ) {
			// The unionid may exist but userinfo failed transiently. Linking
			// now would create a second identity row for the same person.
			return StatusValue::newFatal( 'wechatlogin-error-network' );
		}

		$userId = 0;
		$globalId = 0;

		if ( $this->config->isCentralStore() ) {
			// Do not create the global account here. A pre-existing local
			// account may have a password; creating a global account with
			// no usable password would silently remove that login method.
			// Special:MergeAccount is the safe path (merge-required), and
			// an unattached same-name global account is a conflict.
			$attached = $this->attachedCentralUser( $user );
			if ( !$attached->isOK() ) {
				return $attached;
			}
			$globalId = (int)$attached->getValue()->getId();
		} else {
			$userId = (int)$user->getId();
		}

		return $this->store->linkIdentity( $identity, $userId, $globalId, $user->getName() );
	}

	/**
	 * @return WeChatLoginRecord[]
	 */
	public function listLinks( User $user ): array {
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return [];
		}

		if ( $this->config->isCentralStore() ) {
			$attached = $this->attachedCentralUser( $user );
			if ( !$attached->isOK() ) {
				return [];
			}
			return $this->store->listLinks( 0, (int)$attached->getValue()->getId() );
		}

		return $this->store->listLinks( (int)$user->getId(), 0 );
	}

	public function unlink( User $user, int $identityId ): StatusValue {
		if ( !$user->isRegistered() || $user->isTemp() ) {
			return StatusValue::newFatal( 'wechatlogin-error-account-not-found' );
		}

		if ( $this->config->isCentralStore() ) {
			$attached = $this->attachedCentralUser( $user );
			if ( !$attached->isOK() ) {
				return $attached;
			}
			return $this->store->unlink( $identityId, 0, (int)$attached->getValue()->getId() );
		}

		return $this->store->unlink( $identityId, (int)$user->getId(), 0 );
	}

	/**
	 * Whether an account with this name exists locally or (when CentralAuth
	 * is loaded) globally. Used to detect a reservation whose account was
	 * created but whose mapping attach failed.
	 */
	public function usernameAccountExists( string $username ): bool {
		if ( $username === '' ) {
			return false;
		}
		$identity = $this->userIdentityLookup->getUserIdentityByName(
			$username,
			IDBAccessObject::READ_LATEST
		);
		if ( $identity !== null && $identity->isRegistered() ) {
			return true;
		}
		if ( $this->shouldCheckCentral() ) {
			$centralUser = $this->centralUserByName( $username );
			return $centralUser !== null && $centralUser->exists();
		}
		return false;
	}

	/**
	 * Clean a WeChat nickname for use as a real name: no tags, control or
	 * bidi-override characters that could impersonate another display name.
	 */
	public function cleanRealName( string $nickname ): string {
		$clean = $this->sanitizeNickname( $nickname );
		return mb_strcut( $clean, 0, 255, 'UTF-8' );
	}

	private function isCentralLocked( object $centralUser ): bool {
		return $centralUser->isLocked()
			|| ( method_exists( $centralUser, 'isSuppressed' ) && $centralUser->isSuppressed() );
	}

	private function hasUsableSecretKey(): bool {
		return $this->config->hasSecretKey();
	}

	private function createGlobalAccount( string $username, string $email = '' ): StatusValue {
		$centralUser = $this->centralUserByName( $username );
		if ( $centralUser === null ) {
			return StatusValue::newFatal( 'wechatlogin-error-centralauth-missing' );
		}
		if ( $centralUser->exists() ) {
			return StatusValue::newFatal( 'wechatlogin-error-username-taken' );
		}

		// null means "no usable password". The account can only be entered
		// through WeChat unless the user later sets a password explicitly.
		if ( !$centralUser->register( null, $email ) ) {
			return StatusValue::newFatal( 'wechatlogin-error-create-failed' );
		}

		$centralUser = $this->centralUserByName( $username );
		if ( $centralUser === null || !$centralUser->exists() ) {
			return StatusValue::newFatal( 'wechatlogin-error-create-failed' );
		}

		$this->scheduleCreationJobs( $centralUser );

		return StatusValue::newGood( (int)$centralUser->getId() );
	}

	/** @param object $centralUser CentralAuthUser (optional dependency) */
	private function scheduleCreationJobs( object $centralUser ): void {
		try {
			$services = MediaWikiServices::getInstance();
			if ( !$services->hasService( 'CentralAuth.CentralAuthUtilityService' ) ) {
				return;
			}
			$utility = $services->get( 'CentralAuth.CentralAuthUtilityService' );
			if ( method_exists( $utility, 'scheduleCreationJobs' ) ) {
				$utility->scheduleCreationJobs( $centralUser );
			}
		} catch ( \Throwable $e ) {
			// Missing local accounts are also created on first visit; a job
			// scheduling failure must not fail the login.
			$this->logger->warning( 'WeChatLogin: could not schedule CentralAuth creation jobs', [
				'exceptionClass' => get_class( $e ),
			] );
		}
	}

	private function resolveGlobalName( int $globalId, string $username ): ?string {
		$class = self::CA_USER;
		if ( !class_exists( $class ) ) {
			return null;
		}

		if ( $globalId > 0 ) {
			if ( method_exists( $class, 'newPrimaryInstanceFromId' ) ) {
				try {
					$centralUser = $class::newPrimaryInstanceFromId( $globalId );
					if ( $centralUser !== false && $centralUser !== null && $centralUser->exists() ) {
						return $centralUser->getName();
					}
				} catch ( \Throwable $e ) {
					try {
						if ( method_exists( $class, 'newFromId' ) ) {
							$centralUser = $class::newFromId( $globalId );
							if ( $centralUser !== false && $centralUser !== null && $centralUser->exists() ) {
								return $centralUser->getName();
							}
						}
					} catch ( \Throwable $e2 ) {
						// Fall through to the warning.
					}
					$this->logger->warning( 'WeChatLogin: could not resolve CentralAuth id', [
						'globalId' => $globalId,
						'exceptionClass' => get_class( $e ),
					] );
				}
			}

			// Do not fall back to the stored name when we have a global id.
			// The id may have been deleted and the name re-registered by a
			// different person; a name fallback would log into that account.
			return null;
		}

		// Legacy/manual rows may only have a username.
		if ( $username !== '' ) {
			$centralUser = $this->centralUserByName( $username );
			if ( $centralUser !== null && $centralUser->exists() ) {
				return $centralUser->getName();
			}
		}

		return null;
	}

	private function shouldCheckCentral(): bool {
		// Check whenever CentralAuth is loaded, not only when the mapping store
		// is central. On a CentralAuth wiki with a local store, CentralAuth's
		// own autoCreatedAccount() can otherwise attach the new local account
		// to an existing global account with the same user-chosen name.
		return $this->config->isCentralStore() || $this->config->isCentralAuthLoaded();
	}

	private function isUsernameAvailable( string $username, bool $central ): bool {
		if ( !$this->userNameUtils->isUsable( $username ) ) {
			return false;
		}

		if ( $central ) {
			$centralUser = $this->centralUserByName( $username );
			if ( $centralUser === null || $centralUser->exists() ) {
				return false;
			}
		}

		// Even in CentralAuth mode, the current wiki may already have a local
		// account with this generated name. AuthManager would silently log into
		// it (auto-creation is skipped for an existing user), so treat that as a
		// collision rather than attaching a WeChat identity to it. Read from the
		// primary to close the race with a concurrent account creation.
		$identity = $this->userIdentityLookup->getUserIdentityByName(
			$username,
			IDBAccessObject::READ_LATEST
		);
		return $identity === null || !$identity->isRegistered();
	}

	private function identityHash( WeChatLoginIdentity $identity ): string {
		if ( !$this->config->hasSecretKey() ) {
			// Defence in depth: prepareNewAccount() already fails closed,
			// but a generated name must never be derived from an empty key.
			throw new \RuntimeException( 'WeChatLogin: $wgSecretKey is empty' );
		}
		$material = $identity->unionId !== null && $identity->unionId !== ''
			? 'union:' . $identity->unionId
			: 'openid:' . $identity->appId . ':' . $identity->openId;

		return hash_hmac( 'sha256', $material, $this->config->getSecretKey() );
	}

	private function canonicalizeUsername( string $name ): ?string {
		if ( strlen( $name ) > self::MAX_USERNAME_BYTES || !$this->userNameUtils->isUsable( $name ) ) {
			return null;
		}
		$canonical = $this->userNameUtils->getCanonical( $name, UserNameUtils::RIGOR_USABLE );
		return $canonical === false ? null : $canonical;
	}

	private function sanitizeNickname( string $nickname ): string {
		$nickname = Sanitizer::stripAllTags( $nickname );
		if ( $nickname === '' || !mb_check_encoding( $nickname, 'UTF-8' ) ) {
			return '';
		}

		// MediaWiki usernames cannot contain these characters, and control
		// characters are never desirable.
		// Strip control characters and Unicode bidi overrides, which are a
		// common way to make one name look like another.
		$nickname = preg_replace(
			'/(?:[\x00-\x1F\x7F]|\x{202A}-\x{202E}|\x{2066}-\x{2069})/u',
			'',
			$nickname
		) ?? '';
		$nickname = preg_replace( '/[#<>\[\]|{}]/u', '', $nickname ) ?? '';
		$nickname = preg_replace( '/\s+/u', ' ', $nickname ) ?? '';
		$nickname = trim( $nickname );

		if ( $nickname === '' ) {
			return '';
		}

		return mb_strcut( $nickname, 0, 180, 'UTF-8' );
	}

	private function attachAndName( object $centralUser ): bool {
		$wikiId = WikiMap::getCurrentWikiId();
		try {
			if ( method_exists( $centralUser, 'attach' ) ) {
				$centralUser->attach( $wikiId, 'login' );
			}
			if ( method_exists( $centralUser, 'addLocalName' ) ) {
				$centralUser->addLocalName( $wikiId );
			}
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: CentralAuth attach failed', [
				'exceptionClass' => get_class( $e ),
			] );
			return false;
		}
		// attach() does not reliably report failure; verify the end state.
		return $centralUser->isAttached();
	}

	private function centralUserByName( string $username ): ?object {
		$class = self::CA_USER;
		if ( !class_exists( $class ) ) {
			return null;
		}

		try {
			return $class::getPrimaryInstanceByName( $username );
		} catch ( \Throwable $e ) {
			// The primary may be unavailable or read-only (for example during
			// CentralAuth maintenance). Fall back to a replica for read checks;
			// writes will still fail cleanly.
			try {
				if ( method_exists( $class, 'getInstanceByName' ) ) {
					$this->logger->warning(
						'WeChatLogin: CentralAuth primary lookup failed, using replica',
						[ 'username' => $username ]
					);
					return $class::getInstanceByName( $username );
				}
			} catch ( \Throwable $e2 ) {
				// Fall through to the log below.
			}

			$this->logger->warning( 'WeChatLogin: CentralAuth user lookup failed', [
				'username' => $username,
				'exceptionClass' => get_class( $e ),
			] );
			return null;
		}
	}

}
