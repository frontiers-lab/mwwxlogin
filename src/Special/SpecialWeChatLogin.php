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

	public function __construct(
		AuthManager $authManager,
		WeChatLoginConfig $config,
		WeChatLoginClient $client,
		WeChatLoginAccountManager $accounts,
		WeChatLoginStateManager $stateManager
	) {
		parent::__construct( 'WeChatLogin' );
		$this->authManager = $authManager;
		$this->config = $config;
		$this->client = $client;
		$this->accounts = $accounts;
		$this->stateManager = $stateManager;
		$this->logger = LoggerFactory::getInstance( 'WeChatLogin' );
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
				'exception' => $e,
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

		$returnTo = $this->getSafeReturnTo(
			(string)$this->getRequest()->getText( 'returnto', '' )
		);

		$begin = new WeChatBeginAuthenticationRequest(
			$appKey,
			$this->getAppLabel( $app ),
			$this->msg( 'wechatlogin-button-help' )
		);

		try {
			$response = $this->authManager->beginAuthentication( [ $begin ], $returnTo );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: beginAuthentication failed', [
				'exception' => $e,
			] );
			$this->showError( 'wechatlogin-error-workflow' );
			return;
		}

		$this->handleAuthResponse( $response, $returnTo );
	}

	private function handleAuthResponse( $response, string $returnTo ): void {
		switch ( $response->status ) {
			case \MediaWiki\Auth\AuthenticationResponse::PASS:
				$this->getOutput()->redirect( $returnTo );
				return;
			case \MediaWiki\Auth\AuthenticationResponse::REDIRECT:
				$this->getOutput()->redirect( (string)$response->redirectTarget );
				return;
			case \MediaWiki\Auth\AuthenticationResponse::FAIL:
			case \MediaWiki\Auth\AuthenticationResponse::RESTART:
			case \MediaWiki\Auth\AuthenticationResponse::UI:
			default:
				$message = $response->message instanceof Message
					? $response->message
					: $this->msg( 'wechatlogin-error-workflow' );
				$this->showMessageError( $message );
		}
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
				'exception' => $e,
			] );
			$this->stateManager->clearCallback( $request );
			$this->stateManager->consume( $request, $state );
			$this->showError( 'wechatlogin-error-workflow' );
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::PASS ) {
			$returnTo = (string)( $pending['returnTo'] ?? '' );
			$target = $returnTo !== '' ? $returnTo : Title::newMainPage()->getFullURL();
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
			$returnToTitle = (string)( $pending['returnToTitle'] ?? '' );
			if ( $returnToTitle !== '' ) {
				$params['returnto'] = $returnToTitle;
			}
			$returnToQuery = (string)( $pending['returnToQuery'] ?? '' );
			if ( $returnToQuery !== '' ) {
				$params['returntoquery'] = $returnToQuery;
			}
			$this->getOutput()->redirect(
				\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'Userlogin' )->getFullURL( $params )
			);
			return;
		}

		if ( $response->status === \MediaWiki\Auth\AuthenticationResponse::RESTART ) {
			$this->getOutput()->redirect(
				\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'Userlogin' )->getFullURL()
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

		if ( $code === '' ) {
			$this->showError(
				$error !== '' ? 'wechatlogin-error-denied' : 'wechatlogin-error-missing-code'
			);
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
				'exception' => $e,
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

		$this->getOutput()->redirect(
			\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
				->getFullURL( [ 'linked' => 1 ] )
		);
	}

	private function handleLinkStart(): void {
		$user = $this->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			$this->showError( 'wechatlogin-error-not-logged-in' );
			return;
		}
		if ( !$this->config->allowLink() ) {
			$this->showError( 'wechatlogin-error-link-disabled' );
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
		if ( $this->config->getApp( $appKey ) === null ) {
			$this->showError( 'wechatlogin-error-invalid-config' );
			return;
		}

		$returnTo = $this->getSafeReturnTo(
			(string)$this->getRequest()->getText( 'returnto', '' ),
			\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )->getFullURL()
		);

		try {
			$state = $this->stateManager->create( $this->getRequest(), [
				'app' => $appKey,
				'mode' => 'link',
				'returnTo' => $returnTo,
				'user' => (int)$user->getId(),
			] );
			$url = $this->client->getAuthorizeUrl( $appKey, $state );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not start account linking', [
				'exception' => $e,
			] );
			$this->showError( 'wechatlogin-error-no-session' );
			return;
		}

		$this->getOutput()->redirect( $url );
	}

	private function handleUnlink(): void {
		$user = $this->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			$this->showError( 'wechatlogin-error-not-logged-in' );
			return;
		}
		if ( !$this->config->allowUnlink() ) {
			$this->showError( 'wechatlogin-error-unlink-disabled' );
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

		try {
			$status = $this->accounts->unlink( $user, $identityId );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: unlink failed', [ 'exception' => $e ] );
			$this->showError( 'wechatlogin-error-database' );
			return;
		}
		if ( !$status->isOK() ) {
			$this->showMessageError( WeChatLoginStatus::message( $status ) );
			return;
		}

		$this->getOutput()->redirect(
			\MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', 'manage' )
				->getFullURL( [ 'unlinked' => 1 ] )
		);
	}

	private function handleManage(): void {
		$user = $this->getUser();
		if ( !$user->isRegistered() || $user->isTemp() ) {
			$this->showError( 'wechatlogin-error-not-logged-in' );
			return;
		}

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

		if ( $this->getConfig()->get( MainConfigNames::EnableEmail ) && $user->getEmail() === '' ) {
			$out->addWikiMsg( 'wechatlogin-manage-email-note' );
		}

		if ( $this->getRequest()->getCheck( 'linked' ) ) {
			$out->addWikiMsg( 'wechatlogin-success-linked' );
		}
		if ( $this->getRequest()->getCheck( 'unlinked' ) ) {
			$out->addWikiMsg( 'wechatlogin-success-unlinked' );
		}

		try {
			$links = $this->accounts->listLinks( $user );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'WeChatLogin: could not list links', [ 'exception' => $e ] );
			$out->showErrorPage(
				$this->msg( 'wechatlogin-manage-title' ),
				$this->msg( 'wechatlogin-error-database' )
			);
			return;
		}

		if ( $links === [] ) {
			$out->addWikiMsg( 'wechatlogin-manage-none' );
		} else {
			$html = Html::openElement( 'ul', [ 'class' => 'mw-wechatlogin-links' ] );
			foreach ( $links as $record ) {
				if ( !$record instanceof WeChatLoginRecord ) {
					continue;
				}
				$html .= $this->buildLinkRow( $record, $user );
			}
			$html .= Html::closeElement( 'ul' );
			$out->addHTML( $html );

			if ( $this->config->allowUnlink() ) {
				$out->addWikiMsg( 'wechatlogin-manage-unlink-note' );
			}
		}

		if ( $this->config->allowLink() && $this->config->getApps() !== [] ) {
			$out->addWikiMsg( 'wechatlogin-manage-link-heading' );
			$buttons = '';
			foreach ( $this->config->getApps() as $key => $app ) {
				$url = \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', 'link' )
					->getLocalURL( [ 'app' => $key ] );
				$buttons .= Html::element(
					'a',
					[ 'href' => $url, 'class' => 'mw-wechatlogin-button mw-wechatlogin-link-button' ],
					$this->getAppLabel( $app )->text()
				);
			}
			$out->addHTML( Html::rawElement(
				'div',
				[ 'class' => 'mw-wechatlogin-link-buttons' ],
				$buttons
			) );
		}
	}

	private function buildLinkRow( WeChatLoginRecord $record, $user ): string {
		$parts = [];
		foreach ( $record->apps as $appId => $appData ) {
			$label = $this->getAppLabelByAppId( (string)$appId );
			$parts[] = Html::element(
				'span',
				[ 'class' => 'mw-wechatlogin-app' ],
				$label . ' (' . $this->maskOpenId( (string)( $appData['openid'] ?? '' ) ) . ')'
			);
		}

		$unlink = '';
		if ( $this->config->allowUnlink() ) {
			$unlink = Html::openElement( 'form', [
				'method' => 'post',
				'action' => \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', 'unlink' )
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
		$buttons = '';
		foreach ( $this->config->getApps() as $key => $app ) {
			$query = [ 'app' => $key ];
			if ( $returnto !== '' ) {
				$query['returnto'] = $returnto;
			}
			$url = \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'WeChatLogin', $mode )
				->getLocalURL( $query );
			$buttons .= Html::element(
				'a',
				[ 'href' => $url, 'class' => 'mw-wechatlogin-button mw-wechatlogin-link-button' ],
				$this->getAppLabel( $app )->text()
			);
		}
		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'mw-wechatlogin-link-buttons' ],
			$buttons
		) );
	}

	private function showError( string $key, array $params = [] ): void {
		$this->setHeaders();
		$this->getOutput()->showErrorPage(
			$this->msg( 'wechatlogin-login-title' ),
			$this->msg( $key, ...$params )
		);
	}

	private function showMessageError( Message $message ): void {
		$this->setHeaders();
		$this->getOutput()->showErrorPage(
			$this->msg( 'wechatlogin-login-title' ),
			$message
		);
	}

	private function getAppLabel( array $app ): Message {
		return $this->msg( $this->config->getAppLabelKey( $app ) );
	}

	private function getAppLabelByAppId( string $appId ): string {
		foreach ( $this->config->getApps() as $app ) {
			if ( $app['appid'] === $appId ) {
				return $this->getAppLabel( $app )->text();
			}
		}
		return $appId;
	}

	private function maskOpenId( string $openId ): string {
		if ( strlen( $openId ) <= 12 ) {
			return '***';
		}
		return substr( $openId, 0, 6 ) . '…' . substr( $openId, -4 );
	}

	/**
	 * Only allow local titles as a return target.
	 */
	private function getSafeReturnTo( string $url, ?string $default = null ): string {
		$url = trim( $url );
		if ( $url !== '' ) {
			try {
				$title = Title::newFromURL( $url );
				if ( $title === null ) {
					$title = Title::newFromText( $url );
				}
				if ( $title !== null && $title->isLocal() ) {
					return $title->getFullURL();
				}
			} catch ( \Throwable $e ) {
				// Fall through to the default.
			}
		}

		return $default ?? Title::newMainPage()->getFullURL();
	}

}
