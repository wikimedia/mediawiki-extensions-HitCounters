<?php

namespace HitCounters;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Database and cache access for page view counters.
 */
class CounterStore {
	/** @var int|null */
	private ?int $mViews = null;

	public function __construct(
		private IConnectionProvider $connectionProvider,
		private BagOStuff $localClusterCache,
		private BagOStuff $objectCache,
		private NamespaceInfo $namespaceInfo,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Store a cached view count with an expiry appropriate for its size.
	 *
	 * @param BagOStuff $cache
	 * @param string $key
	 * @param int|null $views
	 */
	public static function cacheStore( BagOStuff $cache, string $key, ?int $views ): void {
		if ( $views < 100 ) {
			// Only cache for a minute
			$cache->set( $key, $views, 60 );
		} else {
			/* update only once a day */
			$cache->set( $key, $views, 24 * 3600 );
		}
	}

	/**
	 * @param Title $title
	 * @return int|null The view count for the page
	 */
	public function getCount( Title $title ): ?int {
		if ( $title->isSpecialPage() ) {
			return null;
		}

		/*
		 * Use the cache to avoid hitting the DB if available since
		 * page views are pretty common and this is a tiny bit of
		 * information.
		 */
		$key = $this->localClusterCache->makeKey( 'viewcount', $title->getPrefixedDBkey() );
		$views = $this->localClusterCache->get( $key );

		if ( $views === false || $views <= 1 ) {
			$dbr = $this->connectionProvider->getReplicaDatabase();
			$hits = $dbr->selectField(
				[ 'hit_counter' ],
				[ 'hits' => 'page_counter' ],
				[ 'page_id' => $title->getArticleID() ],
				__METHOD__
			);

			if ( $hits !== false ) {
				$views = (int)$hits;
				self::cacheStore( $this->localClusterCache, $key, $views );
			}
		}

		return (int)$views;
	}

	/**
	 * @return int|null The total number of views for the site
	 */
	public function views(): ?int {
		# Should check for MiserMode here
		$cache = $this->objectCache;
		$key = $cache->makeKey( 'sitestats', 'activeusers-updated' );
		// Re-calculate the count if the last tally is old...
		if ( $this->mViews === null ) {
			$this->mViews = $cache->get( $key );
			$this->logger->debug(
				'{method}: got {value} from cache.',
				[
					'method' => __METHOD__,
					'value' => var_export( $this->mViews, true ),
				]
			);
			if ( !$this->mViews || $this->mViews == 1 ) {
				$dbr = $this->connectionProvider->getReplicaDatabase();
				$this->mViews = $dbr->selectField(
					'hit_counter', 'SUM(page_counter)', '', __METHOD__
				);
				$this->logger->debug(
					'{method}: got {value} from select.',
					[
						'method' => __METHOD__,
						'value' => var_export( $this->mViews, true ),
					]
				);
				self::cacheStore( $cache, $key, $this->mViews );
			}
		}
		return $this->mViews;
	}

	/**
	 * @return array Query information for QueryPage subclasses
	 */
	public function getQueryInfo(): array {
		return [
			'tables' => [ 'p' => 'page', 'h' => 'hit_counter' ],
			'fields' => [
				'namespace' => 'p.page_namespace',
				'title'  => 'p.page_title',
				'value'  => 'h.page_counter',
				'length' => 'p.page_len'
			],
			'conds' => [
				'p.page_is_redirect' => 0,
				'p.page_namespace' => $this->namespaceInfo->getContentNamespaces()
			],
			'join_conds' => [
				'p' => [
					'INNER JOIN',
					'p.page_id = h.page_id'
				]
			]
		];
	}
}
