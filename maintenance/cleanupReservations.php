<?php
/**
 * Delete stale unlinked WeChatLogin reservations (administrator maintenance).
 *
 * A reservation is an identity row with no account attached, left behind by
 * an abandoned or failed login. Rows younger than --max-age-days are kept.
 *
 * Usage:
 *   php maintenance/run.php WeChatLogin:cleanupReservations [--max-age-days=7] [--dry-run]
 *
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\WeChatLogin\Maintenance;

use Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' ) !== false ? getenv( 'MW_INSTALL_PATH' ) : __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";

class CleanupReservations extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Delete stale unlinked WeChatLogin identity reservations.' );
		$this->addOption( 'max-age-days', 'Delete reservations older than this many days', false, true );
		$this->addOption( 'dry-run', 'Only report how many rows would be deleted' );
		$this->requireExtension( 'WeChatLogin' );
	}

	public function execute() {
		$days = max( 1, (int)$this->getOption( 'max-age-days', 7 ) );
		$dryRun = $this->hasOption( 'dry-run' );
		$store = $this->getServiceContainer()->get( 'WeChatLogin.Store' );

		$count = $store->deleteStaleReservations( $days * 86400, $dryRun );
		if ( $count < 0 ) {
			$this->fatalError( 'Cleanup failed; see the WeChatLogin log channel.' );
		}
		$this->output( $dryRun
			? "$count stale reservation(s) would be deleted.\n"
			: "Deleted $count stale reservation(s).\n" );
	}
}

$maintClass = CleanupReservations::class;
require_once RUN_MAINTENANCE_IF_MAIN;
