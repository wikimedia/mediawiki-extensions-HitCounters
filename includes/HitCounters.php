<?php

namespace HitCounters;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\Title;
use Wikimedia\ObjectCache\BagOStuff;

class HitCounters {
	private static function getCounterStore(): CounterStore {
		return MediaWikiServices::getInstance()->getService( 'HitCounters.CounterStore' );
	}

	/**
	 * @deprecated Internal cache helper kept for backwards compatibility.
	 * @param BagOStuff $cache
	 * @param string $key
	 * @param int|null $views
	 */
	protected static function cacheStore( BagOStuff $cache, string $key, ?int $views ): void {
		CounterStore::cacheStore( $cache, $key, $views );
	}

	/**
	 * @param Title $title
	 * @return int|null The view count for the page
	 */
	public static function getCount( Title $title ): ?int {
		return self::getCounterStore()->getCount( $title );
	}

	public static function views(): ?int {
		return self::getCounterStore()->views();
	}

	/**
	 * {{NUMBEROFVIEWS}} - number of total views of the site
	 *
	 * We can't choose our parameters since this is a hook and we
	 * don't really need to use the $parser and $cache parameters.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @param array $args
	 * @return int|null
	 */
	public static function numberOfViews(
		Parser $parser, PPFrame $frame, $args
	) {
		return self::views();
	}

	/**
	 * {{NUMBEROFPAGEVIEWS}} - number of total views of the page
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @param array $args
	 * @return int|null
	 */
	public static function numberOfPageViews(
		Parser $parser, PPFrame $frame, $args
	) {
		return self::getCount( $frame->getTitle() );
	}

	/**
	 * @return array
	 */
	public static function getQueryInfo() {
		return self::getCounterStore()->getQueryInfo();
	}
}
