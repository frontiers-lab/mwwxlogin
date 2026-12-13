<?php
/**
 * Value object representing the identity returned by WeChat.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

final class WeChatLoginIdentity {

	public function __construct(
		public readonly string $appId,
		public readonly string $openId,
		public readonly ?string $unionId,
		public readonly string $nickname = '',
		public readonly string $avatarUrl = '',
		public readonly string $language = 'zh_CN'
	) {
	}

	public function withUnionId( ?string $unionId ): self {
		if ( $unionId === $this->unionId ) {
			return $this;
		}
		return new self(
			$this->appId,
			$this->openId,
			$unionId,
			$this->nickname,
			$this->avatarUrl,
			$this->language
		);
	}

	/**
	 * Stable, non-reversible fingerprint used in logs.
	 */
	public function getLogFingerprint(): string {
		return substr( hash( 'sha256', $this->appId . "\0" . $this->openId ), 0, 12 );
	}

}
