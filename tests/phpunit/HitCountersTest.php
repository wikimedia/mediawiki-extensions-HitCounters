<?php

namespace HitCounters;

use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @coversDefaultClass HitCounters\HitCounters
 */
class HitCountersTest extends MediaWikiIntegrationTestCase {

	/**
	 * @covers ::getQueryInfo
	 */
	public function testGetQueryInfo() {
		$info = HitCounters::getQueryInfo();

		$this->assertSame( [ 'p' => 'page', 'h' => 'hit_counter' ], $info['tables'] );
		$this->assertSame(
			[
				'namespace' => 'p.page_namespace',
				'title' => 'p.page_title',
				'value' => 'h.page_counter',
				'length' => 'p.page_len',
			],
			$info['fields']
		);
		$this->assertSame( 0, $info['conds']['p.page_is_redirect'] );
		$this->assertContains( NS_MAIN, $info['conds']['p.page_namespace'] );
		$this->assertSame(
			[ 'p' => [ 'INNER JOIN', 'p.page_id = h.page_id' ] ],
			$info['join_conds']
		);
	}

	/**
	 * @covers ::getCount
	 */
	public function testGetCountForSpecialPageReturnsNull() {
		$title = Title::makeTitle( NS_SPECIAL, 'Version' );

		$this->assertNull( HitCounters::getCount( $title ) );
	}
}
