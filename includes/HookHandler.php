<?php

namespace HitCounters;

use MediaWiki\Config\Config;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Language\Language;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\SiteStats\SiteStats;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\User;
use Psr\Log\LoggerInterface;
use Skin;
use Wikimedia\Rdbms\IConnectionProvider;
use WikiPage;

// Hook names such as AbuseFilter-builder map to onAbuseFilter_builder.
// phpcs:disable MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName

/**
 * Dependency-injected hook handlers for HitCounters.
 */
class HookHandler {
	public const MAGIC_WORDS = [
		'numberofviews' => [ 'HitCounters\HitCounters', 'numberOfViews' ],
		'numberofpageviews' => [ 'HitCounters\HitCounters', 'numberOfPageViews' ]
	];

	public function __construct(
		private Config $config,
		private CounterStore $counterStore,
		private IConnectionProvider $connectionProvider,
		private LinkRenderer $linkRenderer,
		private Language $contentLanguage,
		private TitleFactory $titleFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array &$extraStats
	 * @param IContextSource $statsPage
	 * @return bool
	 */
	public function onSpecialStatsAddExtra( array &$extraStats, IContextSource $statsPage ): bool {
		$totalViews = $this->counterStore->views() ?? 0;
		$extraStats = [
			'hitcounters-statistics-header-views' => [
				'hitcounters-statistics-views-total' => $totalViews,
				'hitcounters-statistics-views-peredit' => $this->contentLanguage->formatNum(
					$totalViews
					? sprintf( '%.2f', $totalViews / SiteStats::edits() )
					: 0
				) ],
			'hitcounters-statistics-mostpopular' => $this->getMostViewedPages( $statsPage )
		];
		return true;
	}

	/**
	 * @param IContextSource $statsPage
	 * @return array
	 */
	public function getMostViewedPages( IContextSource $statsPage ): array {
		$dbr = $this->connectionProvider->getReplicaDatabase();
		$param = $this->counterStore->getQueryInfo();
		$options = [];
		$options['ORDER BY'] = [ 'page_counter DESC' ];
		$options['LIMIT'] = 10;
		$res = $dbr->select(
			$param['tables'], $param['fields'], [], __METHOD__,
			$options, $param['join_conds']
		);

		$ret = [];
		if ( $res->numRows() > 0 ) {
			foreach ( $res as $row ) {
				$title = $this->titleFactory->makeTitleSafe( $row->namespace, $row->title );

				if ( $title instanceof Title ) {
					$ret[ $title->getPrefixedText() ]['number'] = $row->value;
					$ret[ $title->getPrefixedText() ]['name'] =
						$this->linkRenderer->makeLink( $title );
				}
			}
			$res->free();
		}
		return $ret;
	}

	/**
	 * @param array &$variableIDs
	 */
	public function onGetMagicVariableIDs( array &$variableIDs ): void {
		$variableIDs = array_merge( $variableIDs, array_keys( self::MAGIC_WORDS ) );
	}

	/**
	 * @param Parser $parser
	 * @return bool
	 */
	public function onParserFirstCallInit( Parser $parser ): bool {
		foreach ( self::MAGIC_WORDS as $magicWord => $processingFunction ) {
			$parser->setFunctionHook( $magicWord, $processingFunction,
				Parser::SFH_OBJECT_ARGS );
		}
		return true;
	}

	/**
	 * @param Parser $parser
	 * @param array &$cache
	 * @param string $magicWordId
	 * @param string|null &$ret
	 * @param PPFrame $frame
	 * @return bool
	 */
	public function onParserGetVariableValueSwitch(
		Parser $parser, array &$cache, $magicWordId, &$ret, PPFrame $frame
	): bool {
		foreach ( self::MAGIC_WORDS as $magicWord => $processingFunction ) {
			if ( $magicWord === $magicWordId ) {
				if ( !$this->config->get( "DisableCounters" ) ) {
					$value = $magicWord === 'numberofpageviews'
						? $this->counterStore->getCount( $frame->getTitle() )
						: $this->counterStore->views();
					$ret = $cache[$magicWordId] = $parser->getTargetLanguage()->formatNum(
						$value ?? ''
					);
					return true;
				} else {
					$this->logger->debug( 'Counters are disabled!' );
				}
			}
		}
		return true;
	}

	/**
	 * @param WikiPage $wikipage
	 * @param User $user
	 */
	public function onPageViewUpdates( WikiPage $wikipage, User $user ): void {
		// Don't update page view counters on views from bot users (bug 14044)
		if (
			!$this->config->get( "DisableCounters" ) &&
			!$user->isAllowed( 'bot' ) &&
			!$user->isAllowed( 'hitcounter-exempt' ) &&
			$wikipage->exists()
		) {
			DeferredUpdates::addUpdate(
				new ViewCountUpdate(
					$wikipage->getId(),
					$this->config,
					$this->connectionProvider,
					$this->logger
				)
			);
		}
	}

	/**
	 * Hook: SkinAddFooterLinks
	 * @param Skin $skin
	 * @param string $key the current key for the current group (row) of footer links.
	 *	 e.g. `info` or `places`.
	 * @param array &$footerItems an empty array that can be populated with new links.
	 *	 keys should be strings and will be used for generating the ID of the footer item
	 *	 and value should be an HTML string.
	 */
	public function onSkinAddFooterLinks(
		Skin $skin,
		string $key,
		array &$footerItems
	) {
		if ( $key === 'info' ) {
			if ( !$this->config->get( "DisableCounters" ) ) {
				$viewcount = $this->counterStore->getCount( $skin->getTitle() );

				if ( $viewcount ) {
					$this->logger->debug(
						"Got viewcount=$viewcount and putting in page",
						[ 'viewcount' => $viewcount ]
					);
					$viewcountMsg = $skin->msg( 'viewcount' )->
								  numParams( $viewcount )->parse();

					// Set up the footer
					$footerItems['viewcount'] = $viewcountMsg;
				}
			}
		}
	}

	/**
	 * Tells AbuseFilter about our variables
	 * @param array &$builderValues
	 * @return void
	 */
	public function onAbuseFilter_builder( array &$builderValues ): void {
		$builderValues['vars']['page_views'] = 'page-views';
		$builderValues['vars']['moved_from_views'] = 'movedfrom-views';
		$builderValues['vars']['moved_to_views'] = 'movedto-views';
	}

	/**
	 * Old, deprecated syntax
	 * @param array &$deprecatedVars
	 * @return void
	 */
	public function onAbuseFilter_deprecatedVariables( array &$deprecatedVars ): void {
		$deprecatedVars['article_views'] = 'page_views';
	}

	/**
	 * Lazy-loads the article_views variable
	 * @param VariableHolder $vars
	 * @param Title $title
	 * @param string $prefix
	 * @return void
	 */
	public function onAbuseFilter_generateTitleVars(
		VariableHolder $vars,
		Title $title,
		$prefix
	): void {
		$vars->setLazyLoadVar( $prefix . '_VIEWS', 'page-views', [ 'title' => $title ] );
	}

	/**
	 * Computes the article_views variables
	 * @param string $method
	 * @param VariableHolder $vars
	 * @param array $parameters
	 * @param null &$result
	 * @return bool
	 */
	public function onAbuseFilter_computeVariable(
		string $method, VariableHolder $vars, array $parameters, &$result
	): bool {
		// Both methods are needed because they're saved in the DB and are necessary for old entries
		if ( $method === 'article-views' || $method === 'page-views' ) {
			$result = $this->counterStore->getCount( $parameters['title'] );
			return false;
		} else {
			return true;
		}
	}
}
