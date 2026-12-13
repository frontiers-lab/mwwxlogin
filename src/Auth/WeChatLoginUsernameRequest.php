<?php
/**
 * Authentication request that asks the user to choose a wiki username.
 *
 * Returned from continuePrimaryAuthentication() as a UI response; the login
 * page renders the field and submits it back to the provider. The prefill is
 * a suggestion only (normally the sanitised WeChat nickname).
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Auth;

use MediaWiki\Auth\AuthenticationRequest;
use MediaWiki\Message\Message;

class WeChatLoginUsernameRequest extends AuthenticationRequest {

	private string $prefill;

	public function __construct( string $prefill = '' ) {
		$this->prefill = $prefill;
	}

	public function getFieldInfo(): array {
		$value = is_string( $this->username ) && $this->username !== ''
			? $this->username
			: $this->prefill;

		$info = [
			'type' => 'string',
			'label' => new Message( 'wechatlogin-username-label' ),
			'help' => new Message( 'wechatlogin-username-help' ),
			// Always present, including as an empty string: this stops
			// LoginSignupSpecialPage::postProcessFormDescriptor() from filling
			// the field with the browser's last login name.
			'value' => $value,
		];

		return [ 'username' => $info ];
	}

}
