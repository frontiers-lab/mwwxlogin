<?php
/**
 * Special:WeChatLogin
 *
 * Subpages:
 *   /callback   OAuth return endpoint (also used for account linking)
 *   /start      start a login without using the Special:UserLogin button
 *   /link       link WeChat to the currently logged-in account
 *   /unlink     POST endpoint that removes a link
 *   /manage     list and manage links (default for logged-in users)
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Special;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatBeginAuthenticationRequest;
use MediaWiki\Extension\WeChatLogin\Auth\WeChatContinueAuthenticationRequest;
use MediaWiki\Extension\WeChatLogin\WeChatLoginAccountManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginClient;
use MediaWiki\Extension\WeChatLogin\WeChatLoginConfig;
use MediaWiki\Extension\WeChatLogin\WeChatLoginIdentity;
use MediaWiki\Extension\WeChatLogin\WeChatLoginRecord;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStateManager;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStatus;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\SpecialPage\UnlistedSpecialPage;
use MediaWiki\Title\Title;
use Psr\Log\LoggerInterface;

class SpecialWeChatLogin extends UnlistedSpecialPage {

	private AuthManager $authManager;
	private WeChatLoginConfig $config;
	private WeChatLoginClient $client;
	private WeChatLoginAccountManager $accounts;
	private WeChatLoginStateManager $stateManager;
	private LoggerInterface $logger;

	/**
	 * Which flow is rendering, for failure logging and error-page links.
	 * One of 'start', 'callback', 'link', 'unlink', 'manage' or ''.
	 */
	private string $errorContext = '';

	public function __construct(
		AuthManager $authManager,
		WeChatLoginConfig $config,
		WeChatLoginClient $client,
		WeChatLoginAccountManager $accounts,
		WeChatLoginStateManager $stateManager,
		?LoggerInterface $logger = null
	) {
		parent::__construct( 'WeChatLogin' );
		$this->authManager = $authManager;
		$this->config = $config;
		$this->client = $client;
		$this->accounts = $accounts;
		$this->stateManager = $stateManager;
		// Optional so extension.json can inject a logger service later
		// without changing the constructor signature again.
		$this->logger = $logger ?? LoggerFactory::getInstance( 'WeChatLogin' );
	}

	public function getDescription() {
		return $this->msg( 'wechatlogin-specialpage-title' );
	}

	public function execute( $subPage ) {
		$action = strtolower( trim( (string)$subPage ) );
		if ( $action === '' ) {
			$user = $this->getUser();
			$action = ( $user->isRegistered() && !$user->isTemp() ) ? 'manage' : 'start';
		}
		$this->errorContext = $action;

		try {
			switch ( $action ) {
				case 'callback':
					$this->handleCallback();
					break;
				case 'start':
					$this->handleStart();
					break;
				case 'link':
					$this->handleLinkStart();
					break;
				case 'unlink':
					$this->handleUnlink();
					break;
				case 'manage':
					$this->handleManage();
					break;
				default:
					$this->showError( 'wechatlogin-error-invalid-state' );
			}
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: unhandled special page error', [
				'action' => $action,
				'exceptionClass' => get_class( $e ),
			] );
			$this->showError( 'wechatlogin-error-workflow' );
		}
	}

	private function handleStart(): void {
		$apps = $this->config->getApps();
		if ( $apps === [] ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		$appKey = (string)$this->getRequest()->getText( 'app', '' );
		if ( $appKey === '' ) {
			if ( count( $apps ) === 1 ) {
				$appKey = (string)array_key_first( $apps );
			} else {
				$this->showAppChooser( 'start' );
				return;
			}
		}

		$app = $this->config->getApp( $appKey );
		if ( $app === null ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		if ( !$this->authManager->canAuthenticateNow() ) {
			$this->showError( 'wechatlogin-error-no-session' );
			return;
		}

		$returnToTitle = (string)$this->getRequest()->getText( 'returnto', '' );
		$returnToQuery = (string)$this->getRequest()->getText( 'returntoquery', '' );
		$returnTo = $this->getSafeReturnTo( $returnToTitle, $returnToQuery );

		$begin = new WeChatBeginAuthenticationRequest(
			$appKey,
			$this->getAppButtonLabel( $app ),
			$this->msg( 'wechatlogin-button-help' )
		);

		try {
			$response = $this->authManager->beginAuthentication( [ $begin ], $returnTo );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: beginAuthentication failed', [
				'exceptionClass' => get_class( $e ),
			] );
			$this->showError( 'wechatlogin-error-workflow' );
			return;
		}

		$this->handleAuthResponse( $response, $returnTo, $returnToTitle, $returnToQuery );
	}

	private function handleAuthResponse(
		$response,
		string $returnTo,
		string $returnToTitle = '',
		string $returnToQuery = ''
	): void {
		switch ( $response->status ) {
			case \MediaWiki\Auth\AuthenticationResponse::PASS:
				$this->getOutput()->redirect( $this->sanitizeLocalUrl( $returnTo ) );
				return;
			case \MediaWiki\Auth\AuthenticationResponse::REDIRECT:
				$this->getOutput()->redirect( (string)$response->redirectTarget );
				return;
			case \MediaWiki\Auth\AuthenticationResponse::RESTART:
				$this->redirectToLoginWithRestartNotice( $returnToTitle, $returnToQuery );
				return;
			case \MediaWiki\Auth\AuthenticationResponse::FAIL:
			case \MediaWiki\Auth\AuthenticationResponse::UI:
			default:
				$message = $response->message instanceof Message
					? $response->message
					: $this->msg( 'wechatlogin-error-workflow' );
				$this->showMessageError( $message );
		}
	}

	/**
	 * RESTART sends the user back to the login form. Carry a notice flag
	 * (rendered by the BeforePageDisplay hook) so the bounce is explained
	 * instead of silent, and keep the original return target.
	 */
	private function redirectToLoginWithRestartNotice(
		string $returnToTitle,
		string $returnToQuery
	): void {
		$params = [ 'wechatlogin-notice' => 'restart' ];
		$title = $this->getSafeReturnTitle( $returnToTitle );
		if ( $title !== null ) {
			$params['returnto'] = $title->getPrefixedText();
			$query = $this->sanitizeQueryString( $returnToQuery );
			if ( $query !== '' ) {
				$params['returntoquery'] = $query;
			}
		}
		$this->getOutput()->redirect(
			SpecialPage::getTitleFor( 'Userlogin' )->getFullURL( $params )
		);
	}

	private function handleCallback(): void {
		$request = $this->getRequest();
		$state = (string)$request->getText( 'state', '' );
		$code = (string)$request->getText( 'code', '' );
		$error = (string)$request->getText( 'error', '' );

		if ( $state === '' ) {
			$this->showError( 'wechatlogin-error-invalid-state' );
			return;
		}

		$pending = $this->stateManager->get( $request, $state );
		if ( $pending === null ) {
			$this->showError( 'wechatlogin-error-expired-state' );
			return;
		}

		$mode = (string)( $pending['mode'] ?? 'login' );
		if ( $mode === 'link' ) {
			$this->errorContext = 'link';
			$this->handleLinkCallback( $pending, $state, $code, $error );
			return;
		}

		$this->stateManager->setCallback( $request, [
			'state' => $state,
			'code' => $code,
			'error' => $error,
		] );

		try {
			$response = $this->authManager->continueAuthentication(
				[ new WeChatContinueAuthenticationRequest() ]
			);
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: continueAuthentication failed', [
				'exceptionClass' => get_class( $e ),
			] );
			$this->stateManager->clearCallback( $request );
			$this->stateManager->consume( $request, $state );
			$this->showError( 'wechatlogin-error-workflow' );
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::PASS ) {
			// Re-validate the stored return target as a local URL before
			// redirecting, even though it was sanitised when stored.
			$target = $this->sanitizeLocalUrl( (string)( $pending['returnTo'] ?? '' ) );
			$this->getOutput()->redirect( $target );
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::REDIRECT ) {
			$this->getOutput()->redirect( (string)$response->redirectTarget );
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::UI ) {
			// The provider needs more input (for example, a username for a new
			// account). The AuthManager state is still in the session; send the
			// user to the normal login UI in "continue" mode and preserve the
			// original return target across the extra step.
			$params = [ 'authAction' => AuthManager::ACTION_LOGIN_CONTINUE ];
			$title = $this->getSafeReturnTitle( (string)( $pending['returnToTitle'] ?? '' ) );
			if ( $title !== null ) {
				$params['returnto'] = $title->getPrefixedText();
				$query = $this->sanitizeQueryString(
					(string)( $pending['returnToQuery'] ?? '' )
				);
				if ( $query !== '' ) {
					$params['returntoquery'] = $query;
				}
			}
			$this->getOutput()->redirect(
				SpecialPage::getTitleFor( 'Userlogin' )->getFullURL( $params )
			);
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::RESTART ) {
			$this->redirectToLoginWithRestartNotice(
				(string)( $pending['returnToTitle'] ?? '' ),
				(string)( $pending['returnToQuery'] ?? '' )
			);
			return;
		}

		// AuthManager may fail before it reaches the provider (for example if
		// the login state was lost). Make sure the one-time values are gone.
		$this->stateManager->clearCallback( $request );
		$this->stateManager->consume( $request, $state );

		$message = $response->message instanceof Message
			? $response->message
			: $this->msg( 'wechatlogin-error-workflow' );
		$this->showMessageError( $message );
	}

	private function handleLinkCallback( array $pending, string $state, string $code, string $error ): void {
		$this->stateManager->consume( $this->getRequest(), $state );

		$user = $this->getUser();
		$expectedUserId = (int)( $pending['user'] ?? 0 );
		if ( !$user->isRegistered() || $user->isTemp() || $user->getId() !== $expectedUserId ) {
			$this->showError( 'wechatlogin-error-not-logged-in' );
			return;
		}
		if ( !$this->checkAccountCanManageLinks() ) {
			return;
		}
		// Re-check the switches at completion time: linking may have been
		// disabled (or the shared store lost) while the user was at WeChat.
		if ( !$this->config->allowLink() ) {
			$this->showError( 'wechatlogin-error-link-disabled' );
			return;
		}
		if ( $this->isCentralAuthMissing() ) {
			$this->showError( 'wechatlogin-error-centralauth-missing' );
			return;
		}

		if ( $code === '' ) {
			// Official-account OAuth returns only the state (no code, no
			// error parameter) when the user declines, and QR login returns
			// an error parameter. Either way a valid state with no code
			// means the authorization was not completed, so report it as a
			// cancellation rather than a missing code. The login provider
			// should use the same mapping for consistency.
			$this->logger->info( 'WeChatLogin: link authorization not completed', [
				'errorParamPresent' => $error !== '',
			] );
			$this->showError( 'wechatlogin-error-denied' );
			return;
		}
		if ( strlen( $code ) > 512 ) {
			$this->showError( 'wechatlogin-error-invalid-response' );
			return;
		}

		$appKey = (string)( $pending['app'] ?? '' );
		if ( $this->config->getApp( $appKey ) === null ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		$result = $this->client->exchangeCode( $appKey, $code );
		if ( !$result->isOK() ) {
			$this->showMessageError( WeChatLoginStatus::message( $result ) );
			return;
		}

		$identity = $result->getValue();
		if ( !$identity instanceof WeChatLoginIdentity ) {
			$this->showError( 'wechatlogin-error-invalid-response' );
			return;
		}

		try {
			$link = $this->accounts->linkToUser( $identity, $user );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: account linking failed', [
				'exceptionClass' => get_class( $e ),
			] );
			$this->showError( 'wechatlogin-error-database' );
			return;
		}
		if ( !$link->isOK() ) {
			$this->showMessageError( WeChatLoginStatus::message( $link ) );
			return;
		}

		$this->logger->info( 'WeChatLogin: account linked', [
			'user' => $user->getName(),
			'appid' => $identity->appId,
			'fingerprint' => $identity->getLogFingerprint(),
		] );

		$manageUrl = SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )->getFullURL();
		$target = $manageUrl;
		if ( !empty( $pending['returnToExplicit'] ) ) {
			// Honour an explicit local return target given when linking
			// started, after re-validating it.
			$target = $this->sanitizeLocalUrl(
				(string)( $pending['returnTo'] ?? '' ),
				$manageUrl
			);
		}
		if ( $target === $manageUrl ) {
			$target = SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
				->getFullURL( [ 'linked' => 1 ] );
		}
		$this->getOutput()->redirect( $target );
	}

	private function handleLinkStart(): void {
		if ( !$this->requireLoggedInUser() ) {
			return;
		}
		$user = $this->getUser();
		if ( !$this->config->allowLink() ) {
			$this->showError( 'wechatlogin-error-link-disabled' );
			return;
		}
		if ( $this->isCentralAuthMissing() ) {
			// Fail before sending the user to WeChat for a link that cannot
			// be stored.
			$this->showError( 'wechatlogin-error-centralauth-missing' );
			return;
		}

		$apps = $this->config->getApps();
		if ( $apps === [] ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		$appKey = (string)$this->getRequest()->getText( 'app', '' );
		if ( $appKey === '' ) {
			if ( count( $apps ) === 1 ) {
				$appKey = (string)array_key_first( $apps );
			} else {
				$this->showAppChooser( 'link' );
				return;
			}
		}
		$app = $this->config->getApp( $appKey );
		if ( $app === null ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		$returnToTitle = (string)$this->getRequest()->getText( 'returnto', '' );
		$returnToQuery = (string)$this->getRequest()->getText( 'returntoquery', '' );

		// Starting a link changes account state, so it requires a POST with
		// a salted edit token (the manage/chooser buttons are such forms).
		// A bare GET (bookmark, old link, or a cross-site trigger) only
		// shows a confirmation page and never starts the flow.
		if ( !$this->getRequest()->wasPosted() ) {
			$this->showLinkConfirm( $appKey, $app, $returnToTitle, $returnToQuery );
			return;
		}
		$token = (string)$this->getRequest()->getVal( 'token', '' );
		if ( !$user->matchEditToken( $token, 'wechatlogin-link' ) ) {
			$this->showError( 'wechatlogin-error-csrf' );
			return;
		}

		if ( $this->stateManager->isStartRateLimited( $this->getRequest() ) ) {
			$this->logger->warning( 'WeChatLogin: link start rate limited', [
				'user' => $user->getName(),
			] );
			$this->showError( 'wechatlogin-error-in-progress' );
			return;
		}

		$manageUrl = SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )->getFullURL();
		$returnTo = $this->getSafeReturnTo( $returnToTitle, $returnToQuery, $manageUrl );

		try {
			$state = $this->stateManager->create( $this->getRequest(), [
				'app' => $appKey,
				'mode' => 'link',
				'returnTo' => $returnTo,
				'returnToExplicit' => $returnToTitle !== '',
				'user' => (int)$user->getId(),
			] );
			$url = $this->client->getAuthorizeUrl( $appKey, $state );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not start account linking', [
				'exceptionClass' => get_class( $e ),
			] );
			$this->showError( 'wechatlogin-error-no-session' );
			return;
		}

		$this->getOutput()->redirect( $url );
	}

	private function showLinkConfirm(
		string $appKey,
		array $app,
		string $returnToTitle,
		string $returnToQuery
	): void {
		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.wechatlogin.styles' );
		$out->setPageTitleMsg( $this->msg( 'wechatlogin-manage-link-heading' ) );
		$out->addWikiMsg( 'wechatlogin-link-confirm-intro' );

		$noteKey = $this->getSceneNoteKey( $app );
		if ( $noteKey !== null ) {
			$out->addHTML( Html::element(
				'p',
				[ 'class' => 'mw-wechatlogin-scene-note' ],
				$this->msg( $noteKey )->text()
			) );
		}

		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'mw-wechatlogin-link-buttons' ],
			$this->buildLinkForm( $appKey, $app, $returnToTitle, $returnToQuery )
		) );
		$out->addHTML( Html::rawElement(
			'p',
			[],
			Html::element(
				'a',
				[
					'href' => SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
						->getLocalURL(),
				],
				$this->msg( 'wechatlogin-cancel-back-to-manage' )->text()
			)
		) );
	}

	private function handleUnlink(): void {
		if ( !$this->requireLoggedInUser() ) {
			return;
		}
		$user = $this->getUser();
		if ( !$this->config->allowUnlink() ) {
			$this->showError( 'wechatlogin-error-unlink-disabled' );
			return;
		}
		if ( $this->isCentralAuthMissing() ) {
			$this->showError( 'wechatlogin-error-centralauth-missing' );
			return;
		}
		if ( !$this->getRequest()->wasPosted() ) {
			$this->showError( 'wechatlogin-error-csrf' );
			return;
		}

		$token = (string)$this->getRequest()->getVal( 'token', '' );
		if ( !$user->matchEditToken( $token, 'wechatlogin-unlink' ) ) {
			$this->showError( 'wechatlogin-error-csrf' );
			return;
		}

		$identityId = $this->getRequest()->getInt( 'id', 0 );
		if ( $identityId <= 0 ) {
			$this->showError( 'wechatlogin-error-not-found' );
			return;
		}

		// Two-step, no-JS confirmation: the manage-page button posts here
		// without confirm=1 and only renders the confirmation page; the
		// actual unlink needs the second POST (still token-checked above).
		if ( (string)$this->getRequest()->getVal( 'confirm', '' ) !== '1' ) {
			$this->showUnlinkConfirm( $identityId );
			return;
		}

		try {
			$status = $this->accounts->unlink( $user, $identityId );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: unlink failed', [ 'exceptionClass' => get_class( $e ) ] );
			$this->showError( 'wechatlogin-error-database' );
			return;
		}
		if ( !$status->isOK() ) {
			$this->showMessageError( WeChatLoginStatus::message( $status ) );
			return;
		}

		$this->logger->info( 'WeChatLogin: account unlinked', [
			'user' => $user->getName(),
			'identityId' => $identityId,
		] );

		$this->getOutput()->redirect(
			SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
				->getFullURL( [ 'unlinked' => 1 ] )
		);
	}

	private function showUnlinkConfirm( int $identityId ): void {
		$user = $this->getUser();
		$record = null;
		try {
			foreach ( $this->accounts->listLinks( $user ) as $candidate ) {
				if ( $candidate instanceof WeChatLoginRecord
					&& $candidate->identityId === $identityId
				) {
					$record = $candidate;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not list links', [ 'exceptionClass' => get_class( $e ) ] );
			$this->showError( 'wechatlogin-error-database' );
			return;
		}
		if ( $record === null ) {
			$this->showError( 'wechatlogin-error-not-found' );
			return;
		}

		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.wechatlogin.styles' );
		$out->setPageTitleMsg( $this->msg( 'wechatlogin-unlink-confirm-title' ) );
		$out->addWikiMsg( 'wechatlogin-unlink-confirm-intro' );
		$out->addHTML( Html::rawElement(
			'ul',
			[ 'class' => 'mw-wechatlogin-links' ],
			$this->buildLinkRow( $record, $user, false )
		) );
		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'warningbox mw-wechatlogin-warning' ],
			$this->msg( 'wechatlogin-manage-unlink-note' )->parse()
		) );

		$form = Html::openElement( 'form', [
			'method' => 'post',
			'action' => SpecialPage::getTitleFor( 'WeChatLogin', 'unlink' )->getLocalURL(),
			'class' => 'mw-wechatlogin-unlink-form',
		] )
			. Html::hidden( 'id', $record->identityId )
			. Html::hidden( 'confirm', '1' )
			. Html::hidden( 'token', $user->getEditToken( 'wechatlogin-unlink' ) )
			. Html::submitButton(
				$this->msg( 'wechatlogin-unlink-confirm-button' )->text(),
				[ 'class' => 'mw-wechatlogin-unlink-button' ]
			)
			. Html::closeElement( 'form' );
		$out->addHTML( $form );
		$out->addHTML( Html::rawElement(
			'p',
			[],
			Html::element(
				'a',
				[
					'href' => SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
						->getLocalURL(),
				],
				$this->msg( 'wechatlogin-cancel-back-to-manage' )->text()
			)
		) );
	}

	private function handleManage(): void {
		if ( !$this->requireLoggedInUser() ) {
			return;
		}
		$user = $this->getUser();

		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.wechatlogin.styles' );
		$out->setPageTitleMsg( $this->msg( 'wechatlogin-manage-title' ) );
		$out->addWikiMsg( 'wechatlogin-manage-intro' );
		$out->addWikiMsg(
			$this->config->isCentralStore()
				? 'wechatlogin-manage-central-note'
				: 'wechatlogin-manage-local-note'
		);

		if ( $this->isCentralAuthMissing() ) {
			// The shared store is configured but unavailable: say so instead
			// of misleadingly showing "nothing linked" plus link buttons
			// that cannot work.
			$this->logFailure( 'wechatlogin-error-centralauth-missing' );
			$out->addHTML( Html::rawElement(
				'div',
				[ 'class' => 'errorbox mw-wechatlogin-error', 'role' => 'alert' ],
				$this->msg( 'wechatlogin-error-centralauth-missing' )->parse()
			) );
			$this->addPasswordAndEmailNotes();
			return;
		}

		if ( $this->getRequest()->getCheck( 'linked' ) ) {
			$this->addSuccessMessage( 'wechatlogin-success-linked' );
		}
		if ( $this->getRequest()->getCheck( 'unlinked' ) ) {
			$this->addSuccessMessage( 'wechatlogin-success-unlinked' );
		}

		$this->addPasswordAndEmailNotes();

		try {
			$links = $this->accounts->listLinks( $user );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not list links', [ 'exceptionClass' => get_class( $e ) ] );
			$this->logFailure( 'wechatlogin-error-database' );
			$out->addHTML( Html::rawElement(
				'div',
				[ 'class' => 'errorbox mw-wechatlogin-error', 'role' => 'alert' ],
				$this->msg( 'wechatlogin-error-database' )->parse()
			) );
			return;
		}

		if ( $links === [] ) {
			$out->addWikiMsg( 'wechatlogin-manage-none' );
		} else {
			// Warning before the list (and its unlink buttons), not after.
			if ( $this->config->allowUnlink() ) {
				$out->addHTML( Html::rawElement(
					'div',
					[ 'class' => 'warningbox mw-wechatlogin-warning' ],
					$this->msg( 'wechatlogin-manage-unlink-note' )->parse()
				) );
			}
			$html = Html::openElement( 'ul', [ 'class' => 'mw-wechatlogin-links' ] );
			foreach ( $links as $record ) {
				if ( !$record instanceof WeChatLoginRecord ) {
					continue;
				}
				$html .= $this->buildLinkRow( $record, $user, true );
			}
			$html .= Html::closeElement( 'ul' );
			$out->addHTML( $html );
		}

		if ( $this->config->allowLink() ) {
			if ( $this->config->getApps() === [] ) {
				$out->addHTML( Html::rawElement(
					'div',
					[ 'class' => 'errorbox mw-wechatlogin-error', 'role' => 'alert' ],
					$this->msg( 'wechatlogin-error-invalid-config' )->parse()
				) );
			} else {
				$out->addWikiMsg( 'wechatlogin-manage-link-heading' );
				$out->addWikiMsg( 'wechatlogin-manage-link-note' );
				$out->addHTML( $this->buildAppButtons( 'link', '', '' ) );
			}
		}
	}

	private function addSuccessMessage( string $key ): void {
		$this->getOutput()->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'successbox mw-wechatlogin-success', 'role' => 'status' ],
			$this->msg( $key )->parse()
		) );
	}

	private function addPasswordAndEmailNotes(): void {
		$out = $this->getOutput();
		$user = $this->getUser();
		// Accounts created through WeChat may have no password at all; the
		// wording is conditional because a password's existence cannot be
		// checked reliably here.
		$out->addWikiMsg( 'wechatlogin-manage-password-note' );
		if ( $this->getConfig()->get( MainConfigNames::EnableEmail ) ) {
			if ( $user->getEmail() === '' ) {
				$out->addWikiMsg( 'wechatlogin-manage-email-note' );
			} elseif ( !$user->isEmailConfirmed() ) {
				$out->addWikiMsg( 'wechatlogin-manage-email-unconfirmed-note' );
			}
		}
	}

	private function buildLinkRow(
		WeChatLoginRecord $record,
		$user,
		bool $showUnlinkForm
	): string {
		$parts = [];
		foreach ( $record->apps as $appId => $appData ) {
			$label = $this->getAppDisplayLabelByAppId( (string)$appId );
			$parts[] = Html::element(
				'span',
				[ 'class' => 'mw-wechatlogin-app' ],
				$label . ' (' . $this->maskOpenId( (string)( $appData['openid'] ?? '' ) ) . ')'
			);
			$nickname = trim( (string)( $appData['nickname'] ?? '' ) );
			if ( $nickname !== '' ) {
				$parts[] = Html::element(
					'span',
					[ 'class' => 'mw-wechatlogin-nickname' ],
					$this->msg( 'wechatlogin-manage-nickname', $nickname )->text()
				);
			}
		}
		if ( $record->updated > 0 ) {
			$parts[] = Html::element(
				'span',
				[ 'class' => 'mw-wechatlogin-updated' ],
				$this->msg(
					'wechatlogin-manage-updated',
					$this->getLanguage()->userTimeAndDate(
						wfTimestamp( TS_MW, $record->updated ),
						$user
					)
				)->text()
			);
		}

		$unlink = '';
		if ( $showUnlinkForm && $this->config->allowUnlink() ) {
			$unlink = Html::openElement( 'form', [
				'method' => 'post',
				'action' => SpecialPage::getTitleFor( 'WeChatLogin', 'unlink' )
					->getLocalURL(),
				'class' => 'mw-wechatlogin-unlink-form',
			] )
				. Html::hidden( 'id', $record->identityId )
				. Html::hidden( 'token', $user->getEditToken( 'wechatlogin-unlink' ) )
				. Html::submitButton(
					$this->msg( 'wechatlogin-manage-unlink' )->text(),
					[ 'class' => 'mw-wechatlogin-unlink-button' ]
				)
				. Html::closeElement( 'form' );
		}

		return Html::rawElement( 'li', [], implode( ' ', $parts ) . ' ' . $unlink );
	}

	private function showAppChooser( string $mode ): void {
		$this->setHeaders();
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.wechatlogin.styles' );
		$out->setPageTitleMsg( $this->msg( 'wechatlogin-app-chooser-title' ) );
		$out->addWikiMsg( 'wechatlogin-app-chooser-intro' );

		$returnto = (string)$this->getRequest()->getText( 'returnto', '' );
		$returntoquery = (string)$this->getRequest()->getText( 'returntoquery', '' );
		$out->addHTML( $this->buildAppButtons( $mode, $returnto, $returntoquery ) );
	}

	/**
	 * App buttons for the chooser and manage pages, suitable-for-this-
	 * browser first. Apps that do not fit the current scene (QR scan inside
	 * WeChat, official-account OAuth outside WeChat) are de-emphasised and
	 * carry an explanation, but stay clickable.
	 */
	private function buildAppButtons(
		string $mode,
		string $returnto,
		string $returntoquery
	): string {
		$apps = $this->config->getApps();
		uasort( $apps, function ( array $a, array $b ): int {
			return ( $this->isAppSuitable( $b ) ? 1 : 0 )
				<=> ( $this->isAppSuitable( $a ) ? 1 : 0 );
		} );

		$buttons = '';
		foreach ( $apps as $key => $app ) {
			if ( $mode === 'link' ) {
				$buttons .= $this->buildLinkForm(
					(string)$key,
					$app,
					$returnto,
					$returntoquery
				);
			} else {
				$query = [ 'app' => $key ];
				if ( $returnto !== '' ) {
					$query['returnto'] = $returnto;
				}
				if ( $returntoquery !== '' ) {
					$query['returntoquery'] = $returntoquery;
				}
				$url = SpecialPage::getTitleFor( 'WeChatLogin', $mode )
					->getLocalURL( $query );
				$buttons .= Html::element(
					'a',
					[
						'href' => $url,
						'class' => $this->getAppButtonClass( $app ),
					],
					$this->getAppButtonLabel( $app )->text()
				);
			}
			$noteKey = $this->getSceneNoteKey( $app );
			if ( $noteKey !== null ) {
				$buttons .= Html::element(
					'p',
					[ 'class' => 'mw-wechatlogin-scene-note' ],
					$this->msg( $noteKey )->text()
				);
			}
		}
		return Html::rawElement(
			'div',
			[ 'class' => 'mw-wechatlogin-link-buttons' ],
			$buttons
		);
	}

	/**
	 * Manage/chooser link buttons are POST forms with a salted edit token,
	 * so starting a link cannot be triggered cross-site.
	 */
	private function buildLinkForm(
		string $appKey,
		array $app,
		string $returnto,
		string $returntoquery
	): string {
		$form = Html::openElement( 'form', [
			'method' => 'post',
			'action' => SpecialPage::getTitleFor( 'WeChatLogin', 'link' )->getLocalURL(),
			'class' => 'mw-wechatlogin-link-form',
		] )
			. Html::hidden( 'app', $appKey )
			. Html::hidden( 'token', $this->getUser()->getEditToken( 'wechatlogin-link' ) );
		if ( $returnto !== '' ) {
			$form .= Html::hidden( 'returnto', $returnto );
		}
		if ( $returntoquery !== '' ) {
			$form .= Html::hidden( 'returntoquery', $returntoquery );
		}
		$form .= Html::submitButton(
			$this->getAppLinkLabel( $app )->text(),
			[ 'class' => $this->getAppButtonClass( $app ) ]
		) . Html::closeElement( 'form' );
		return $form;
	}

	private function getAppButtonClass( array $app ): string {
		$class = 'mw-wechatlogin-button mw-wechatlogin-link-button';
		if ( !$this->isAppSuitable( $app ) ) {
			$class .= ' mw-wechatlogin-button-unsuitable';
		}
		return $class;
	}

	private function isInWeChatBrowser(): bool {
		$userAgent = $this->getRequest()->getHeader( 'User-Agent' );
		return is_string( $userAgent )
			&& stripos( $userAgent, 'MicroMessenger' ) !== false;
	}

	private function isAppSuitable( array $app ): bool {
		$inWeChat = $this->isInWeChatBrowser();
		return ( $app['type'] ?? '' ) === WeChatLoginConfig::TYPE_OAUTH
			? $inWeChat
			: !$inWeChat;
	}

	private function getSceneNoteKey( array $app ): ?string {
		if ( $this->isAppSuitable( $app ) ) {
			return null;
		}
		return ( $app['type'] ?? '' ) === WeChatLoginConfig::TYPE_OAUTH
			? 'wechatlogin-scene-note-official-outside-wechat'
			: 'wechatlogin-scene-note-qr-in-wechat';
	}

	/**
	 * Login button label: an administrator-set label wins, otherwise the
	 * default differs by app type so two apps are never indistinguishable.
	 */
	private function getAppButtonLabel( array $app ): Message {
		// Config validates that a custom label is an existing message key
		// and falls back to the per-type default otherwise.
		return $this->msg( $this->config->getAppLabelKey( $app ) );
	}

	/**
	 * Bind button label: binding wording, again split by app type; a custom
	 * app label is kept inside the binding wording.
	 */
	private function getAppLinkLabel( array $app ): Message {
		$label = trim( (string)( $app['label'] ?? '' ) );
		if ( $label !== '' && $this->config->getAppLabelKey( $app ) === $label ) {
			return $this->msg(
				'wechatlogin-manage-link-button-custom',
				$this->msg( $label )->text()
			);
		}
		return $this->msg(
			( $app['type'] ?? '' ) === WeChatLoginConfig::TYPE_OAUTH
				? 'wechatlogin-manage-link-button-official'
				: 'wechatlogin-manage-link-button-qr'
		);
	}

	private function getAppDisplayLabelByAppId( string $appId ): string {
		foreach ( $this->config->getApps() as $app ) {
			if ( $app['appid'] === $appId ) {
				$label = trim( (string)( $app['label'] ?? '' ) );
				if ( $label !== '' && $this->config->getAppLabelKey( $app ) === $label ) {
					return $this->msg( $label )->text();
				}
				return $this->msg(
					( $app['type'] ?? '' ) === WeChatLoginConfig::TYPE_OAUTH
						? 'wechatlogin-manage-app-official'
						: 'wechatlogin-manage-app-qr'
				)->text();
			}
		}
		return $appId;
	}

	private function isCentralAuthMissing(): bool {
		return $this->config->isCentralStore()
			&& !$this->config->isCentralAuthLoaded();
	}

	/**
	 * Logged-in, non-temp, not blocked, and allowed to read this wiki.
	 * Renders the matching error and returns false otherwise.
	 */
	private function requireLoggedInUser(): bool {
		$user = $this->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			$this->showError( 'wechatlogin-error-not-logged-in' );
			return false;
		}
		return $this->checkAccountCanManageLinks();
	}

	private function checkAccountCanManageLinks(): bool {
		$user = $this->getUser();
		if ( $user->getBlock() !== null ) {
			$this->showError( 'wechatlogin-error-blocked' );
			return false;
		}
		if ( !$user->isAllowed( 'read' ) ) {
			$this->showError( 'wechatlogin-error-no-read' );
			return false;
		}
		return true;
	}

	private function logFailure( string $reasonKey ): void {
		if ( !in_array( $this->errorContext, [ 'link', 'unlink', 'manage' ], true ) ) {
			return;
		}
		$this->logger->info( 'WeChatLogin: {action} failed', [
			'action' => $this->errorContext,
			'reason' => $reasonKey,
			'userId' => (int)$this->getUser()->getId(),
		] );
	}

	private function showError(
		string $key,
		array $params = [],
		?string $loginReturnTo = null
	): void {
		$this->renderError( $this->msg( $key, ...$params ), $loginReturnTo );
	}

	private function showMessageError(
		Message $message,
		?string $loginReturnTo = null
	): void {
		$this->renderError( $message, $loginReturnTo );
	}

	/**
	 * Error page with a way out: back to the login page, and back to the
	 * manage page when logged in. Messages are parsed as wikitext, so
	 * links inside them (for example to Special:MergeAccount) are clickable.
	 */
	private function renderError( Message $message, ?string $loginReturnTo ): void {
		$this->logFailure( $message->getKey() );

		$this->setHeaders();
		$out = $this->getOutput();
		$out->clearHTML();
		$out->addModuleStyles( 'ext.wechatlogin.styles' );
		$out->setPageTitleMsg( $this->msg( 'wechatlogin-login-title' ) );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'errorbox mw-wechatlogin-error', 'role' => 'alert' ],
			$message->parse()
		) );

		$user = $this->getUser();
		$links = [];
		if ( $user->isRegistered() && !$user->isTemp() ) {
			$links[] = Html::element(
				'a',
				[
					'href' => SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
						->getLocalURL(),
				],
				$this->msg( 'wechatlogin-error-back-to-manage' )->text()
			);
		}
		if ( $loginReturnTo === null
			&& in_array( $this->errorContext, [ 'link', 'unlink', 'manage' ], true )
			&& !( $user->isRegistered() && !$user->isTemp() )
		) {
			// After logging in, land back on the manage page.
			$loginReturnTo = 'Special:WeChatLogin/manage';
		}
		$loginParams = [];
		if ( $loginReturnTo !== null && $loginReturnTo !== '' ) {
			$loginParams['returnto'] = $loginReturnTo;
		}
		$links[] = Html::element(
			'a',
			[
				'href' => SpecialPage::getTitleFor( 'Userlogin' )
					->getLocalURL( $loginParams ),
			],
			$this->msg( 'wechatlogin-error-back-to-login' )->text()
		);

		$out->addHTML( Html::rawElement(
			'p',
			[ 'class' => 'mw-wechatlogin-error-nav' ],
			implode( ' · ', $links )
		) );
	}

	private function maskOpenId( string $openId ): string {
		if ( strlen( $openId ) <= 12 ) {
			return '***';
		}
		return substr( $openId, 0, 6 ) . '…' . substr( $openId, -4 );
	}

	private function getSafeReturnTitle( string $titleText ): ?Title {
		$titleText = trim( $titleText );
		if ( $titleText === '' ) {
			return null;
		}
		try {
			$title = Title::newFromText( $titleText );
		} catch ( \Throwable $e ) {
			return null;
		}
		return ( $title !== null && $title->isLocal() ) ? $title : null;
	}

	private function sanitizeQueryString( string $query ): string {
		$query = ltrim( trim( $query ), '?' );
		if ( $query === ''
			|| preg_match( '/[\x00-\x20\x7f\\\\]/', $query )
		) {
			return '';
		}
		$params = [];
		parse_str( $query, $params );
		return $params === [] ? '' : wfArrayToCgi( $params );
	}

	/**
	 * Only allow local titles as a return target, preserving a sanitised
	 * returntoquery.
	 */
	private function getSafeReturnTo(
		string $titleText,
		string $query = '',
		?string $default = null
	): string {
		$titleText = trim( $titleText );
		if ( $titleText !== '' ) {
			if ( str_contains( $titleText, '://' )
				|| str_starts_with( $titleText, '/' )
			) {
				$url = $this->sanitizeLocalUrl( $titleText, $default );
				$cleanQuery = $this->sanitizeQueryString( $query );
				if ( $cleanQuery !== '' && !str_contains( $url, '?' ) ) {
					$url .= '?' . $cleanQuery;
				}
				return $url;
			}
			$title = $this->getSafeReturnTitle( $titleText );
			if ( $title !== null ) {
				$url = $title->getFullURL();
				$cleanQuery = $this->sanitizeQueryString( $query );
				if ( $cleanQuery !== '' ) {
					$url .= '?' . $cleanQuery;
				}
				return $url;
			}
		}

		return $default ?? Title::newMainPage()->getFullURL();
	}

	/**
	 * Validate a stored/full return URL as pointing at a local title on
	 * this server; anything else falls back to the default. The query
	 * string is kept after re-encoding, the fragment is dropped.
	 */
	private function sanitizeLocalUrl( string $url, ?string $default = null ): string {
		$fallback = $default ?? Title::newMainPage()->getFullURL();
		$url = trim( $url );
		if ( $url === '' || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return $fallback;
		}

		$parts = parse_url( $url );
		if ( $parts === false ) {
			return $fallback;
		}
		$scheme = strtolower( (string)( $parts['scheme'] ?? '' ) );
		if ( $scheme !== '' && !in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return $fallback;
		}
		$host = strtolower( (string)( $parts['host'] ?? '' ) );
		if ( $host !== '' ) {
			$serverHost = strtolower( (string)parse_url(
				(string)$this->getConfig()->get( MainConfigNames::Server ),
				PHP_URL_HOST
			) );
			if ( $serverHost === '' || $host !== $serverHost ) {
				return $fallback;
			}
		}

		$path = (string)( $parts['path'] ?? '' );
		$query = (string)( $parts['query'] ?? '' );
		$params = [];
		if ( $query !== '' ) {
			parse_str( $query, $params );
		}

		$title = null;
		try {
			if ( isset( $params['title'] ) && is_string( $params['title'] ) ) {
				$title = Title::newFromText( $params['title'] );
				unset( $params['title'] );
			} elseif ( $path !== '' && !str_starts_with( $path, '/' ) && $host === '' ) {
				// A bare title text rather than a URL path.
				$title = Title::newFromText( $path );
			} elseif ( $path !== '' ) {
				$title = Title::newFromURL( $path );
			}
		} catch ( \Throwable $e ) {
			return $fallback;
		}
		if ( $title === null || !$title->isLocal() ) {
			return $fallback;
		}

		$target = $title->getFullURL();
		if ( $params !== [] ) {
			$target .= '?' . wfArrayToCgi( $params );
		}
		return $target;
	}

}
