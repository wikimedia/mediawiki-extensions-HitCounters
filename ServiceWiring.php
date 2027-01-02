<?php
/**
 * Service wiring for the HitCounters extension.
 *
 * @license GPL-3.0-or-later
 */

use HitCounters\CounterStore;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;

return [
	'HitCounters.Logger' => static function ( MediaWikiServices $services ): LoggerInterface {
		return LoggerFactory::getInstance( 'HitCounters' );
	},
	'HitCounters.CounterStore' => static function ( MediaWikiServices $services ): CounterStore {
		$objectCacheFactory = $services->getObjectCacheFactory();
		return new CounterStore(
			$services->getConnectionProvider(),
			$objectCacheFactory->getLocalClusterInstance(),
			$objectCacheFactory->getInstance( CACHE_ANYTHING ),
			$services->getNamespaceInfo(),
			$services->getService( 'HitCounters.Logger' ),
		);
	},
];
