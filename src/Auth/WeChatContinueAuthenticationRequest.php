<?php
/**
 * Marker request used while the user is away at WeChat.
 *
 * The actual code/state are carried in the server-side session by
 * WeChatLoginStateManager, never in a form field, so there is nothing to load
 * from the submission here.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Auth;

use MediaWiki\Auth\AuthenticationRequest;

class WeChatContinueAuthenticationRequest extends AuthenticationRequest {

	public function getFieldInfo(): array {
		return [];
	}

	public function loadFromSubmission( array $data ): bool {
		return true;
	}

}
