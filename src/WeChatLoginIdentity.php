<?php
/**
 * Value object representing the identity returned by WeChat.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

final class WeChatLoginIdentity {

	/**
	 * @param bool $unionIdMayBeMissing True when the unionid could not be
	 *   determined because the userinfo request failed transiently. Such an
	 *   identity may still log into an account found by openid, but must not
	 *   create or link a new identity row: that could split one person into
	 *   two accounts (or bypass a ban on the unionid account).
	 */
	public function __construct(
		public readonly string $appId,
		public readonly string $openId,
		public readonly ?string $unionId,
		public readonly string $nickname = '',
		public readonly string $avatarUrl = '',
		public readonly string $language = 'zh_CN',
		public readonly bool $unionIdMayBeMissing = false
	) {
	}

	/**
	 * Stable, non-reversible fingerprint used in logs.
	 */
	public function getLogFingerprint(): string {
		return substr( hash( 'sha256', $this->appId . "\0" . $this->openId ), 0, 12 );
	}

}
