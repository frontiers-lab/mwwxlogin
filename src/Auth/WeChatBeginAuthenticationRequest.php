<?php
/**
 * Login-form button that starts the WeChat redirect flow.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Auth;

use MediaWiki\Auth\ButtonAuthenticationRequest;
use MediaWiki\Message\Message;

class WeChatBeginAuthenticationRequest extends ButtonAuthenticationRequest {

	private string $appKey;

	public function __construct( string $appKey, Message $label, Message $help ) {
		$this->appKey = $appKey;
		parent::__construct( 'wechatlogin-' . $appKey, $label, $help, true );
	}

	public function getAppKey(): string {
		return $this->appKey;
	}

	public function getName(): string {
		return $this->name;
	}

}
