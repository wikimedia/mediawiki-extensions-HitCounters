<?php

namespace HitCounters;

use MediaWiki\Config\Config;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;

/**
 * @coversDefaultClass HitCounters\ViewCountUpdate
 */
class ViewCountUpdateTest extends MediaWikiUnitTestCase {

	/**
	 * @covers ::__construct
	 * @covers ::getTransactionRoundRequirement
	 */
	public function testGetTransactionRoundRequirement() {
		$update = new ViewCountUpdate( 42 );

		$this->assertSame( ViewCountUpdate::TRX_ROUND_ABSENT, $update->getTransactionRoundRequirement() );
	}

	/**
	 * @covers ::__construct
	 * @covers ::doUpdate
	 */
	public function testDoUpdateIncrementsImmediately() {
		$config = $this->createMock( Config::class );
		$config->method( 'get' )->with( 'HitcounterUpdateFreq' )->willReturn( 1 );

		$dbw = $this->createMock( IDatabase::class );
		$dbw->method( 'getType' )->willReturn( 'mysql' );
		$dbw->expects( $this->once() )
			->method( 'onTransactionCommitOrIdle' )
			->willReturnCallback( static function ( $callback ) {
				$callback();
			} );
		$dbw->expects( $this->once() )
			->method( 'upsert' )
			->with(
				'hit_counter',
				[ 'page_id' => 42, 'page_counter' => 1 ],
				[ [ 'page_id' ] ],
				[ 'page_counter = page_counter + 1' ],
				'HitCounters\ViewCountUpdate::doUpdate'
			);

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->exactly( 2 ) )->method( 'debug' );

		$update = new ViewCountUpdate( 42, $config, $connectionProvider, $logger );
		$update->doUpdate();
	}

	/**
	 * @covers ::__construct
	 * @covers ::doUpdate
	 * @covers ::collect
	 */
	public function testDoUpdateQueuesWhenFrequencyAboveOne() {
		$config = $this->createMock( Config::class );
		$config->method( 'get' )->with( 'HitcounterUpdateFreq' )->willReturn( 3 );

		$dbw = $this->createMock( IDatabase::class );
		$dbw->method( 'getType' )->willReturn( 'mysql' );
		$dbw->expects( $this->once() )
			->method( 'onTransactionCommitOrIdle' )
			->willReturnCallback( static function ( $callback ) {
				$callback();
			} );
		$dbw->expects( $this->once() )
			->method( 'lock' )
			->with( 'hit_counter_extension', 'HitCounters\ViewCountUpdate::doUpdate' );
		$dbw->expects( $this->once() )
			->method( 'insert' )
			->with(
				'hit_counter_extension',
				[ 'hc_id' => 42 ],
				'HitCounters\ViewCountUpdate::doUpdate'
			);
		// With frequency 3, checkfreq = 1, so collect() always runs. It exits
		// early below the threshold.
		$dbw->expects( $this->once() )
			->method( 'selectRowCount' )
			->with(
				'hit_counter_extension',
				'*',
				[],
				'HitCounters\ViewCountUpdate::collect',
				[ 'LIMIT' => 3 ]
			)
			->willReturn( 1 );
		$dbw->expects( $this->once() )
			->method( 'unlock' )
			->with( 'hit_counter_extension', 'HitCounters\ViewCountUpdate::doUpdate' );

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'debug' );

		$update = new ViewCountUpdate( 42, $config, $connectionProvider, $logger );
		$update->doUpdate();
	}

	/**
	 * @covers ::__construct
	 * @covers ::doUpdate
	 * @covers ::collect
	 */
	public function testDoUpdateCollectsBatchedViews() {
		$config = $this->createMock( Config::class );
		$config->method( 'get' )->with( 'HitcounterUpdateFreq' )->willReturn( 3 );

		$dbw = $this->createMock( IDatabase::class );
		$dbw->method( 'getType' )->willReturn( 'mysql' );
		$dbw->method( 'tableName' )->willReturnCallback( static fn ( $table ) => $table );
		$dbw->expects( $this->once() )
			->method( 'onTransactionCommitOrIdle' )
			->willReturnCallback( static function ( $callback ) {
				$callback();
			} );
		$dbw->expects( $this->once() )->method( 'lock' );
		$dbw->expects( $this->once() )->method( 'insert' );
		$dbw->expects( $this->once() )
			->method( 'selectRowCount' )
			->with(
				'hit_counter_extension',
				'*',
				[],
				'HitCounters\ViewCountUpdate::collect',
				[ 'LIMIT' => 3 ]
			)
			->willReturn( 3 );
		$dbw->expects( $this->once() )
			->method( 'delete' )
			->with( 'hit_counter_extension', '*', 'HitCounters\ViewCountUpdate::collect' );

		$queries = [];
		$dbw->expects( $this->exactly( 4 ) )
			->method( 'query' )
			->willReturnCallback( static function ( $sql ) use ( &$queries ) {
				$queries[] = $sql;
				return true;
			} );
		$dbw->expects( $this->once() )->method( 'unlock' );

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'debug' );

		$update = new ViewCountUpdate( 42, $config, $connectionProvider, $logger );
		$update->doUpdate();

		$this->assertSame(
			[
				'CREATE TEMPORARY TABLE acchits ENGINE=HEAP  AS ' .
					'SELECT hc_id,COUNT(*) AS hc_n FROM hit_counter_extension GROUP BY hc_id',
				'INSERT INTO hit_counter (page_id, page_counter) ' .
					'SELECT a.hc_id, 0 FROM acchits a ' .
					'LEFT JOIN hit_counter p ON p.page_id = a.hc_id ' .
					'WHERE p.page_id IS NULL',
				'UPDATE hit_counter,acchits SET page_counter=page_counter + hc_n ' .
					'WHERE page_id = hc_id',
				'DROP TABLE acchits',
			],
			$queries
		);
	}
}
