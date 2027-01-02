<?php

namespace HitCounters;

use MediaWiki\Config\Config;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\DeleteQueryBuilder;
use Wikimedia\Rdbms\FakeResultWrapper;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\InsertQueryBuilder;
use Wikimedia\Rdbms\SelectQueryBuilder;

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
		$dbw->method( 'newSelectQueryBuilder' )
			->willReturnCallback( static fn () => new SelectQueryBuilder( $dbw ) );
		$dbw->method( 'newDeleteQueryBuilder' )
			->willReturnCallback( static fn () => new DeleteQueryBuilder( $dbw ) );
		$dbw->method( 'newInsertQueryBuilder' )
			->willReturnCallback( static fn () => new InsertQueryBuilder( $dbw ) );
		$dbw->method( 'buildExcludedValue' )
			->with( 'page_counter' )
			->willReturn( 'VALUES(page_counter)' );
		$dbw->expects( $this->never() )->method( 'query' );
		$dbw->expects( $this->never() )->method( 'tableName' );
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
			->method( 'select' )
			->with(
				[ 'hit_counter_extension' ],
				[ 'hc_id', 'hc_n' => 'COUNT(*)' ],
				[],
				'HitCounters\ViewCountUpdate::collect',
				[ 'GROUP BY' => [ 'hc_id' ] ],
				[]
			)
			->willReturn( new FakeResultWrapper( [
				(object)[ 'hc_id' => 10, 'hc_n' => '2' ],
				(object)[ 'hc_id' => 11, 'hc_n' => 1 ],
			] ) );
		$dbw->expects( $this->once() )
			->method( 'delete' )
			->with(
				'hit_counter_extension',
				[ IDatabase::ALL_ROWS ],
				'HitCounters\ViewCountUpdate::collect'
			);
		$dbw->expects( $this->once() )
			->method( 'upsert' )
			->with(
				'hit_counter',
				[
					[ 'page_id' => 10, 'page_counter' => 2 ],
					[ 'page_id' => 11, 'page_counter' => 1 ],
				],
				[ [ 'page_id' ] ],
				[ 'page_counter = page_counter + VALUES(page_counter)' ],
				'HitCounters\ViewCountUpdate::collect'
			);
		$dbw->expects( $this->once() )->method( 'unlock' );

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )->method( 'debug' );

		$update = new ViewCountUpdate( 42, $config, $connectionProvider, $logger );
		$update->doUpdate();
	}

	/**
	 * @covers ::__construct
	 * @covers ::collect
	 */
	public function testCollectDoesNotDeleteQueueWhenUpsertFails() {
		$config = $this->createMock( Config::class );
		$config->method( 'get' )->with( 'HitcounterUpdateFreq' )->willReturn( 3 );

		$dbw = $this->createMock( IDatabase::class );
		$dbw->method( 'newSelectQueryBuilder' )
			->willReturnCallback( static fn () => new SelectQueryBuilder( $dbw ) );
		$dbw->method( 'newInsertQueryBuilder' )
			->willReturnCallback( static fn () => new InsertQueryBuilder( $dbw ) );
		$dbw->method( 'buildExcludedValue' )
			->with( 'page_counter' )
			->willReturn( 'VALUES(page_counter)' );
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
			->method( 'select' )
			->willReturn( new FakeResultWrapper( [
				(object)[ 'hc_id' => 10, 'hc_n' => 2 ],
			] ) );
		$dbw->expects( $this->once() )
			->method( 'upsert' )
			->willThrowException( new DBError( $dbw, 'upsert failed' ) );
		$dbw->expects( $this->never() )->method( 'newDeleteQueryBuilder' );
		$dbw->expects( $this->never() )->method( 'delete' );

		$connectionProvider = $this->createMock( IConnectionProvider::class );
		$connectionProvider->method( 'getPrimaryDatabase' )->willReturn( $dbw );
		$logger = $this->createMock( LoggerInterface::class );

		$update = new class( 42, $config, $connectionProvider, $logger ) extends ViewCountUpdate {
			public function runCollect(): void {
				$this->collect();
			}
		};

		try {
			$update->runCollect();
			$this->fail( 'Expected the upsert DBError to propagate' );
		} catch ( DBError $e ) {
			$this->assertSame( 'upsert failed', $e->getMessage() );
		}
	}
}
