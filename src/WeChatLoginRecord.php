<?php
/**
 * A row from the WeChat login mapping tables, together with its app links.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

final class WeChatLoginRecord {

	/**
	 * @param int $identityId Primary key of wechatlogin_identity.
	 * @param int $userId Local MediaWiki user id (local store), or 0.
	 * @param int $globalId CentralAuth global user id (central store), or 0.
	 * @param string $username Username captured when the link was created.
	 * @param string|null $unionId WeChat union id, when the apps are bound to
	 *   the same WeChat Open Platform account.
	 * @param int $updated Unix timestamp of the last update.
	 * @param array<string,array{openid:string,nickname:string}> $apps
	 *   app id => app row data.
	 */
	public function __construct(
		public readonly int $identityId,
		public readonly int $userId,
		public readonly int $globalId,
		public readonly string $username,
		public readonly ?string $unionId,
		public readonly int $updated,
		public readonly array $apps
	) {
	}

	public function isLinked(): bool {
		return $this->userId > 0 || $this->globalId > 0;
	}

}
