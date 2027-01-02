<?php

namespace HitCounters;

use MediaWiki\Config\Config;
use MediaWiki\Language\Language;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * @coversDefaultClass HitCounters\HookHandler
 */
class HookHandlerTest extends MediaWikiUnitTestCase {
	private Config|MockObject $config;
	private CounterStore|MockObject $counterStore;
	private IConnectionProvider|MockObject $connectionProvider;
	private LinkRenderer|MockObject $linkRenderer;
	private Language|MockObject $contentLanguage;
	private TitleFactory|MockObject $titleFactory;
	private LoggerInterface|MockObject $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock( Config::class );
		$this->counterStore = $this->createMock( CounterStore::class );
		$this->connectionProvider = $this->createMock( IConnectionProvider::class );
		$this->linkRenderer = $this->createMock( LinkRenderer::class );
		$this->contentLanguage = $this->createMock( Language::class );
		$this->titleFactory = $this->createMock( TitleFactory::class );
		$this->logger = $this->createMock( LoggerInterface::class );
	}

	private function newHandler(): HookHandler {
		return new HookHandler(
			$this->config,
			$this->counterStore,
			$this->connectionProvider,
			$this->linkRenderer,
			$this->contentLanguage,
			$this->titleFactory,
			$this->logger
		);
	}

	/**
	 * @covers ::onGetMagicVariableIDs
	 */
	public function testOnGetMagicVariableIDs(): void {
		$variableIDs = [ 'existing' ];
		$this->newHandler()->onGetMagicVariableIDs( $variableIDs );

		$this->assertSame(
			[ 'existing', 'numberofviews', 'numberofpageviews' ],
			$variableIDs
		);
	}

	/**
	 * @covers ::onParserFirstCallInit
	 */
	public function testOnParserFirstCallInit(): void {
		$parser = $this->createMock( Parser::class );
		$parser->expects( $this->exactly( 2 ) )
			->method( 'setFunctionHook' )
			->withConsecutive(
				[ 'numberofviews', [ 'HitCounters\HitCounters', 'numberOfViews' ], Parser::SFH_OBJECT_ARGS ],
				[ 'numberofpageviews', [ 'HitCounters\HitCounters', 'numberOfPageViews' ], Parser::SFH_OBJECT_ARGS ]
			);

		$this->assertTrue( $this->newHandler()->onParserFirstCallInit( $parser ) );
	}

	/**
	 * @covers ::onParserGetVariableValueSwitch
	 */
	public function testOnParserGetVariableValueSwitchWhenDisabled(): void {
		$this->config->method( 'get' )->with( 'DisableCounters' )->willReturn( true );
		$this->logger->expects( $this->once() )->method( 'debug' )->with( 'Counters are disabled!' );
		$this->counterStore->expects( $this->never() )->method( 'views' );
		$this->counterStore->expects( $this->never() )->method( 'getCount' );

		$parser = $this->createMock( Parser::class );
		$frame = $this->createMock( PPFrame::class );
		$cache = [];
		$ret = null;

		$result = $this->newHandler()->onParserGetVariableValueSwitch(
			$parser, $cache, 'numberofviews', $ret, $frame
		);

		$this->assertTrue( $result );
		$this->assertNull( $ret );
		$this->assertSame( [], $cache );
	}

	/**
	 * @covers ::onParserGetVariableValueSwitch
	 */
	public function testOnParserGetVariableValueSwitchForViews(): void {
		$this->config->method( 'get' )->with( 'DisableCounters' )->willReturn( false );
		$this->counterStore->expects( $this->once() )->method( 'views' )->willReturn( 42 );
		$language = $this->createMock( Language::class );
		$language->expects( $this->once() )->method( 'formatNum' )->with( 42 )->willReturn( '42' );
		$parser = $this->createMock( Parser::class );
		$parser->method( 'getTargetLanguage' )->willReturn( $language );
		$frame = $this->createMock( PPFrame::class );
		$cache = [];
		$ret = null;

		$result = $this->newHandler()->onParserGetVariableValueSwitch(
			$parser, $cache, 'numberofviews', $ret, $frame
		);

		$this->assertTrue( $result );
		$this->assertSame( '42', $ret );
		$this->assertSame( '42', $cache['numberofviews'] );
	}

	/**
	 * @covers ::onParserGetVariableValueSwitch
	 */
	public function testOnParserGetVariableValueSwitchForPageViews(): void {
		$this->config->method( 'get' )->with( 'DisableCounters' )->willReturn( false );
		$title = $this->createMock( Title::class );
		$this->counterStore->expects( $this->once() )->method( 'getCount' )->with( $title )->willReturn( 7 );
		$language = $this->createMock( Language::class );
		$language->expects( $this->once() )->method( 'formatNum' )->with( 7 )->willReturn( '7' );
		$parser = $this->createMock( Parser::class );
		$parser->method( 'getTargetLanguage' )->willReturn( $language );
		$frame = $this->createMock( PPFrame::class );
		$frame->method( 'getTitle' )->willReturn( $title );
		$cache = [];
		$ret = null;

		$result = $this->newHandler()->onParserGetVariableValueSwitch(
			$parser, $cache, 'numberofpageviews', $ret, $frame
		);

		$this->assertTrue( $result );
		$this->assertSame( '7', $ret );
		$this->assertSame( '7', $cache['numberofpageviews'] );
	}

	/**
	 * @covers ::onAbuseFilter_builder
	 */
	public function testOnAbuseFilterBuilder(): void {
		$builderValues = [];
		$this->newHandler()->onAbuseFilter_builder( $builderValues );

		$this->assertSame(
			[
				'vars' => [
					'page_views' => 'page-views',
					'moved_from_views' => 'movedfrom-views',
					'moved_to_views' => 'movedto-views',
				],
			],
			$builderValues
		);
	}

	/**
	 * @covers ::onAbuseFilter_deprecatedVariables
	 */
	public function testOnAbuseFilterDeprecatedVariables(): void {
		$deprecatedVars = [];
		$this->newHandler()->onAbuseFilter_deprecatedVariables( $deprecatedVars );

		$this->assertSame( [ 'article_views' => 'page_views' ], $deprecatedVars );
	}
}
