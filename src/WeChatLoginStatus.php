<?php
/**
 * StatusValue -> Message helper.
 *
 * StatusValue itself has no getMessage() in MediaWiki 1.43; Status::wrap()
 * promotes it to a Status, which does.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin;

use MediaWiki\Message\Message;
use MediaWiki\Status\Status;
use StatusValue;

final class WeChatLoginStatus {

	public static function message( StatusValue $status ): Message {
		return Status::wrap( $status )->getMessage();
	}

}
