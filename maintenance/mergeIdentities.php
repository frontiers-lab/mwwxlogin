<?php
/**
 * Merge two WeChatLogin identity rows (administrator maintenance).
 *
 * Use when the same person ended up with two identity rows, typically
 * because two apps were only bound to a WeChat Open Platform account after
 * both had already created accounts, so a unionid conflict now blocks one
 * of the logins with "already linked".
 *
 * Usage:
 *   php maintenance/run.php WeChatLogin:mergeIdentities --from=<id> --to=<id> [--dry-run]
 *
 * The target identity (and its account) survives; app rows move to it.
 * Nothing is changed when both identities have a row for the same appid.
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Maintenance;

use Maintenance;
use MediaWiki\Extension\WeChatLogin\WeChatLoginStatus;

$IP = getenv( 'MW_INSTALL_PATH' ) !== false ? getenv( 'MW_INSTALL_PATH' ) : __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";

class MergeIdentities extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Merge one WeChatLogin identity row into another (app rows move, source row is deleted).'
		);
		$this->addOption( 'from', 'Identity id to merge away', true, true );
		$this->addOption( 'to', 'Identity id that survives', true, true );
		$this->addOption( 'dry-run', 'Only report what would happen' );
		$this->requireExtension( 'WeChatLogin' );
	}

	public function execute() {
		$from = (int)$this->getOption( 'from' );
		$to = (int)$this->getOption( 'to' );
		$store = $this->getServiceContainer()->get( 'WeChatLogin.Store' );

		$fromRecord = $store->getIdentityRecordById( $from );
		$toRecord = $store->getIdentityRecordById( $to );
		if ( $fromRecord === null || $toRecord === null ) {
			$this->fatalError( 'Both identity ids must exist.' );
		}
		$this->output( sprintf(
			"From #%d user=%d global=%d name=%s apps=%s\n",
			$from, $fromRecord->userId, $fromRecord->globalId, $fromRecord->username,
			implode( ',', array_keys( $fromRecord->apps ) )
		) );
		$this->output( sprintf(
			"To   #%d user=%d global=%d name=%s apps=%s\n",
			$to, $toRecord->userId, $toRecord->globalId, $toRecord->username,
			implode( ',', array_keys( $toRecord->apps ) )
		) );

		if ( $this->hasOption( 'dry-run' ) ) {
			$this->output( "Dry run: nothing changed.\n" );
			return;
		}

		$status = $store->mergeIdentities( $from, $to );
		if ( !$status->isOK() ) {
			$this->fatalError(
				'Merge failed: ' . WeChatLoginStatus::message( $status )->text()
			);
		}
		$this->output( sprintf(
			"Merged #%d into #%d, moved %d app row(s).\n",
			$from, $to, (int)( $status->getValue()['movedApps'] ?? 0 )
		) );
	}
}

$maintClass = MergeIdentities::class;
require_once RUN_MAINTENANCE_IF_MAIN;
