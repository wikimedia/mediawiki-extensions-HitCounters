<?php
/**
 * Update for the 'page_counter' field
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 * http://www.gnu.org/copyleft/gpl.html
 *
 * @file
 */

namespace HitCounters;

use MediaWiki\Config\Config;
use MediaWiki\Deferred\DeferrableUpdate;
use MediaWiki\Deferred\TransactionRoundAwareUpdate;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MWExceptionHandler;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Update for the 'page_counter' field, when $wgDisableCounters is false.
 *
 * Depending on $wgHitcounterUpdateFreq, this will directly increment the
 * 'page_counter' field or use the 'hitcounter' table and then collect the data
 * from that table to update the 'page_counter' field in a batch operation.
 */
class ViewCountUpdate implements DeferrableUpdate, TransactionRoundAwareUpdate {
	/** @var int Page ID to increment the view count */
	protected $pageId;

	private ?Config $config;
	private ?IConnectionProvider $connectionProvider;
	private ?LoggerInterface $logger;

	/**
	 * Constructor
	 *
	 * @param int $pageId Page ID to increment the view count
	 * @param Config|null $config
	 * @param IConnectionProvider|null $connectionProvider
	 * @param LoggerInterface|null $logger
	 */
	public function __construct(
		$pageId,
		?Config $config = null,
		?IConnectionProvider $connectionProvider = null,
		?LoggerInterface $logger = null
	) {
		$this->pageId = intval( $pageId );
		$this->config = $config;
		$this->connectionProvider = $connectionProvider;
		$this->logger = $logger;
	}

	/**
	 * @return int
	 */
	public function getTransactionRoundRequirement() {
		return self::TRX_ROUND_ABSENT;
	}

	/**
	 * Run the update
	 */
	public function doUpdate() {
		$services = null;
		if ( $this->config === null || $this->connectionProvider === null || $this->logger === null ) {
			$services = MediaWikiServices::getInstance();
		}
		$config = $this->config ?? $services->getMainConfig();
		$connectionProvider = $this->connectionProvider ?? $services->getConnectionProvider();
		$logger = $this->logger ?? LoggerFactory::getInstance( 'HitCounters' );
		$updateFreq = $config->get( "HitcounterUpdateFreq" );

		$dbw = $connectionProvider->getPrimaryDatabase();
		$pageId = $this->pageId;
		$fname = __METHOD__;

		$logger->debug( 'update freq set to: {updateFreq};', [ 'updateFreq' => $updateFreq ] );

		if ( $updateFreq <= 1 || $dbw->getType() === 'sqlite' ) {
			$dbw->onTransactionCommitOrIdle( static function () use ( $dbw, $pageId, $fname, $logger ) {
				try {
					$logger->debug( 'About to update {pageId}', [ 'pageId' => $pageId ] );
					$dbw->upsert( 'hit_counter',
						// Perform this INSERT if page_id not found
						[ 'page_id' => $pageId, 'page_counter' => 1 ],
						[ [ 'page_id' ] ],
						// Perform this SET if page_id found
						[ 'page_counter = page_counter + 1' ],
						$fname
					);
				} catch ( DBError $e ) {
					$logger->error(
						'Got an exception: {message}',
						[ 'message' => $e->getMessage(), 'exception' => $e ]
					);
					MWExceptionHandler::logException( $e );
				}
			}, $fname );
		} else {
			$dbw->onTransactionCommitOrIdle(
				function () use ( $dbw, $pageId, $fname, $updateFreq, $logger ) {
					try {
						// Since this table is non-transactional, the contention is minimal
						$lockName = 'hit_counter_extension';
						$dbw->lock( $lockName, $fname );
						$dbw->insert( 'hit_counter_extension', [ 'hc_id' => $pageId ], $fname );
						$checkfreq = intval( $updateFreq / 25 + 1 );
						if ( ( rand() % $checkfreq ) == 0 ) {
							$this->collect();
						}
						$dbw->unlock( $lockName, $fname );
					} catch ( DBError $e ) {
						// Not important enough to warrant an error page in case of failure
						$logger->error(
							'exception during insert update: {message}',
							[ 'message' => $e->getMessage(), 'exception' => $e ]
						);
						MWExceptionHandler::logException( $e );
					}
				},
				$fname
			);
		}
	}

	protected function collect() {
		$services = null;
		if ( $this->config === null || $this->connectionProvider === null ) {
			$services = MediaWikiServices::getInstance();
		}
		$config = $this->config ?? $services->getMainConfig();
		$connectionProvider = $this->connectionProvider ?? $services->getConnectionProvider();
		$updateFreq = $config->get( "HitcounterUpdateFreq" );

		$dbw = $connectionProvider->getPrimaryDatabase();
		$count = $dbw->selectRowCount(
			'hit_counter_extension',
			'*',
			[],
			__METHOD__,
			[ 'LIMIT' => $updateFreq ]
		);
		if ( $count < $updateFreq ) {
			return;
		}

		$dbType = $dbw->getType();
		$tabletype = $dbType == 'mysql' ? "ENGINE=HEAP " : '';
		$hitcounterTable = $dbw->tableName( 'hit_counter_extension' );
		$acchitsTable = $dbw->tableName( 'acchits' );
		$pageTable = $dbw->tableName( 'hit_counter' );

		$dbw->query(
			"CREATE TEMPORARY TABLE $acchitsTable $tabletype AS " .
			"SELECT hc_id,COUNT(*) AS hc_n FROM $hitcounterTable " .
			'GROUP BY hc_id',
			__METHOD__
		);
		$dbw->delete( $hitcounterTable, '*', __METHOD__ );

		// Ensure pages that do not yet have a hit_counter row get one before
		// the update runs, so their queued views are not lost.
		$dbw->query(
			"INSERT INTO $pageTable (page_id, page_counter) " .
			"SELECT a.hc_id, 0 FROM $acchitsTable a " .
			"LEFT JOIN $pageTable p ON p.page_id = a.hc_id " .
			"WHERE p.page_id IS NULL",
			__METHOD__
		);

		if ( $dbType == 'mysql' ) {
			$dbw->query( "UPDATE $pageTable,$acchitsTable " .
				'SET page_counter=page_counter + hc_n ' .
				'WHERE page_id = hc_id', __METHOD__ );
		} else {
			$dbw->query( "UPDATE $pageTable SET page_counter=page_counter + hc_n " .
				"FROM $acchitsTable WHERE page_id = hc_id", __METHOD__ );
		}
		$dbw->query( "DROP TABLE $acchitsTable", __METHOD__ );
	}
}
