<?php

namespace HitCounters;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * @coversDefaultClass HitCounters\CounterStore
 */
class CounterStoreTest extends MediaWikiUnitTestCase {
	private BagOStuff|MockObject $localClusterCache;
	private BagOStuff|MockObject $objectCache;
	private IConnectionProvider|MockObject $connectionProvider;
	private NamespaceInfo|MockObject $namespaceInfo;
	private LoggerInterface|MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->localClusterCache = $this->createMock( BagOStuff::class );
		$this->objectCache = $this->createMock( BagOStuff::class );
		$this->connectionProvider = $this->createMock( IConnectionProvider::class );
		$this->namespaceInfo = $this->createMock( NamespaceInfo::class );
		$this->logger = $this->createMock( LoggerInterface::class );
	}

	private function newStore(): CounterStore {
		return new CounterStore(
			$this->connectionProvider,
			$this->localClusterCache,
			$this->objectCache,
			$this->namespaceInfo,
			$this->logger
		);
	}

	private function newTitle(
		bool $isSpecial = false,
		string $key = 'Main_Page',
		int $pageId = 123
	): Title|MockObject {
		$title = $this->createMock( Title::class );
		$title->method( 'isSpecialPage' )->willReturn( $isSpecial );
		$title->method( 'getPrefixedDBkey' )->willReturn( $key );
		$title->method( 'getArticleID' )->willReturn( $pageId );
		return $title;
	}

	/**
	 * @covers ::cacheStore
	 */
	public function testCacheStoreUsesShorterTtlForSmallCounts(): void {
		$this->localClusterCache->expects( $this->once() )
			->method( 'set' )
			->with( 'key', 99, 60 );

		CounterStore::cacheStore( $this->localClusterCache, 'key', 99 );
	}

	/**
	 * @covers ::cacheStore
	 */
	public function testCacheStoreUsesLongerTtlForLargeCounts(): void {
		$this->localClusterCache->expects( $this->once() )
			->method( 'set' )
			->with( 'key', 100, 24 * 3600 );

		CounterStore::cacheStore( $this->localClusterCache, 'key', 100 );
	}

	/**
	 * @covers ::getCount
	 */
	public function testGetCountForSpecialPageReturnsNull(): void {
		$this->localClusterCache->expects( $this->never() )->method( 'get' );
		$this->connectionProvider->expects( $this->never() )->method( 'getReplicaDatabase' );

		$this->assertNull( $this->newStore()->getCount( $this->newTitle( true ) ) );
	}

	/**
	 * @covers ::getCount
	 */
	public function testGetCountUsesCachedValue(): void {
		$this->localClusterCache->method( 'makeKey' )
			->with( 'viewcount', 'Main_Page' )
			->willReturn( 'viewcount:Main_Page' );
		$this->localClusterCache->method( 'get' )
			->with( 'viewcount:Main_Page' )
			->willReturn( 42 );
		$this->connectionProvider->expects( $this->never() )->method( 'getReplicaDatabase' );

		$this->assertSame( 42, $this->newStore()->getCount( $this->newTitle() ) );
	}

	/**
	 * @covers ::getCount
	 */
	public function testGetCountQueriesDatabaseOnCacheMiss(): void {
		$this->localClusterCache->method( 'makeKey' )
			->with( 'viewcount', 'Main_Page' )
			->willReturn( 'viewcount:Main_Page' );
		$this->localClusterCache->method( 'get' )->willReturn( false );
		$this->localClusterCache->expects( $this->once() )
			->method( 'set' )
			->with( 'viewcount:Main_Page', 7, 60 );

		$dbr = $this->createMock( IReadableDatabase::class );
		$dbr->expects( $this->once() )
			->method( 'selectField' )
			->with(
				[ 'hit_counter' ],
				[ 'hits' => 'page_counter' ],
				[ 'page_id' => 123 ],
				'HitCounters\CounterStore::getCount'
			)
			->willReturn( '7' );
		$this->connectionProvider->expects( $this->once() )
			->method( 'getReplicaDatabase' )
			->willReturn( $dbr );

		$this->assertSame( 7, $this->newStore()->getCount( $this->newTitle() ) );
	}

	/**
	 * @covers ::views
	 */
	public function testViewsUsesCachedTotal(): void {
		$this->objectCache->method( 'makeKey' )
			->with( 'sitestats', 'activeusers-updated' )
			->willReturn( 'sitestats:activeusers-updated' );
		$this->objectCache->method( 'get' )->willReturn( 250 );
		$this->connectionProvider->expects( $this->never() )->method( 'getReplicaDatabase' );

		$this->assertSame( 250, $this->newStore()->views() );
	}

	/**
	 * @covers ::views
	 */
	public function testViewsQueriesDatabaseWhenCacheIsEmpty(): void {
		$this->objectCache->method( 'makeKey' )
			->with( 'sitestats', 'activeusers-updated' )
			->willReturn( 'sitestats:activeusers-updated' );
		$this->objectCache->method( 'get' )->willReturn( false );
		$this->objectCache->expects( $this->once() )
			->method( 'set' )
			->with( 'sitestats:activeusers-updated', 123, 24 * 3600 );
		$this->logger->expects( $this->exactly( 2 ) )->method( 'debug' );

		$dbr = $this->createMock( IReadableDatabase::class );
		$dbr->expects( $this->once() )
			->method( 'selectField' )
			->with( 'hit_counter', 'SUM(page_counter)', '', 'HitCounters\CounterStore::views' )
			->willReturn( '123' );
		$this->connectionProvider->expects( $this->once() )
			->method( 'getReplicaDatabase' )
			->willReturn( $dbr );

		$this->assertSame( 123, $this->newStore()->views() );
	}

	/**
	 * @covers ::getQueryInfo
	 */
	public function testGetQueryInfo(): void {
		$this->namespaceInfo->method( 'getContentNamespaces' )->willReturn( [ NS_MAIN, NS_USER ] );

		$this->assertSame(
			[
				'tables' => [ 'p' => 'page', 'h' => 'hit_counter' ],
				'fields' => [
					'namespace' => 'p.page_namespace',
					'title' => 'p.page_title',
					'value' => 'h.page_counter',
					'length' => 'p.page_len',
				],
				'conds' => [
					'p.page_is_redirect' => 0,
					'p.page_namespace' => [ NS_MAIN, NS_USER ],
				],
				'join_conds' => [
					'p' => [ 'INNER JOIN', 'p.page_id = h.page_id' ],
				],
			],
			$this->newStore()->getQueryInfo()
		);
	}
}
