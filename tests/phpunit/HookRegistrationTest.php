<?php

namespace HitCounters;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Skin;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use WikiPage;

/**
 * Exercises the hook registrations from extension.json through HookContainer.
 *
 * @coversNothing
 */
class HookRegistrationTest extends MediaWikiIntegrationTestCase {
	private function getHookRunner(): HookRunner {
		return new HookRunner( MediaWikiServices::getInstance()->getHookContainer() );
	}

	public function testGetMagicVariableIDsRegistration() {
		$variableIDs = [];
		$this->getHookRunner()->onGetMagicVariableIDs( $variableIDs );

		$this->assertContains( 'numberofviews', $variableIDs );
		$this->assertContains( 'numberofpageviews', $variableIDs );
	}

	public function testSkinAddFooterLinksDisabledThroughHookContainer() {
		$this->overrideConfigValue( 'DisableCounters', true );
		$skinMock = $this->getMockBuilder( Skin::class )
			->disableOriginalConstructor()
			->getMock();

		$footerItems = [];
		$this->getHookRunner()->onSkinAddFooterLinks( $skinMock, '', $footerItems );

		$this->assertSame( [], $footerItems );
	}

	public function testSkinAddFooterLinksAddsItemThroughHookContainer() {
		$this->overrideConfigValue( 'DisableCounters', false );

		$title = $this->createMock( Title::class );
		$counterStore = $this->createMock( CounterStore::class );
		$counterStore->expects( $this->once() )
			->method( 'getCount' )
			->with( $title )
			->willReturn( 5 );
		$this->setService( 'HitCounters.CounterStore', $counterStore );

		$message = $this->getMockBuilder( Message::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'numParams', 'parse' ] )
			->getMock();
		$message->method( 'numParams' )->willReturnSelf();
		$message->method( 'parse' )->willReturn( '5 views' );

		$skinMock = $this->getMockBuilder( Skin::class )
			->disableOriginalConstructor()
			->getMock();
		$skinMock->method( 'getTitle' )->willReturn( $title );
		$skinMock->method( 'msg' )->with( 'viewcount' )->willReturn( $message );

		$footerItems = [];
		$this->getHookRunner()->onSkinAddFooterLinks( $skinMock, 'info', $footerItems );

		$this->assertSame( [ 'viewcount' => '5 views' ], $footerItems );
	}

	public function testPageViewUpdatesCountsPageViewThroughHookContainer() {
		$this->overrideConfigValue( 'DisableCounters', false );
		$this->overrideConfigValue( 'HitcounterUpdateFreq', 1 );

		$dbw = $this->createMock( IDatabase::class );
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
		$connectionProvider->expects( $this->once() )
			->method( 'getPrimaryDatabase' )
			->willReturn( $dbw );
		$this->setService( 'ConnectionProvider', $connectionProvider );

		$wikipage = $this->createMock( WikiPage::class );
		$wikipage->method( 'exists' )->willReturn( true );
		$wikipage->method( 'getId' )->willReturn( 42 );
		$user = $this->createMock( User::class );
		$user->method( 'isAllowed' )->willReturn( false );

		$this->getHookRunner()->onPageViewUpdates( $wikipage, $user );
		DeferredUpdates::doUpdates();
	}

	public function testLoadExtensionSchemaUpdatesRegistration() {
		$db = $this->createMock( IDatabase::class );
		$db->method( 'getType' )->willReturn( 'mysql' );

		$updater = $this->createMock( DatabaseUpdater::class );
		$updater->method( 'getDB' )->willReturn( $db );
		$updater->expects( $this->once() )
			->method( 'modifyExtensionField' )
			->with( 'hitcounter', 'hc_id', $this->stringEndsWith( '/sql/mysql/rename_table.sql' ) );
		$updater->expects( $this->once() )
			->method( 'dropExtensionField' )
			->with( 'page', 'page_counter', $this->stringEndsWith( '/sql/drop_field.sql' ) );

		$addedTables = [];
		$updater->method( 'addExtensionTable' )
			->willReturnCallback( static function ( $table, $path ) use ( &$addedTables ) {
				$addedTables[] = [ $table, $path ];
			} );

		// HookRunner runs LoadExtensionSchemaUpdates with noServices => true;
		// this verifies the registered handler has no service dependencies.
		$this->getHookRunner()->onLoadExtensionSchemaUpdates( $updater );

		$this->assertCount( 2, $addedTables );
		$this->assertSame( 'hit_counter_extension', $addedTables[0][0] );
		$this->assertStringEndsWith( '/sql/mysql/hit_counter_extension.sql', $addedTables[0][1] );
		$this->assertSame( 'hit_counter', $addedTables[1][0] );
		$this->assertStringEndsWith( '/sql/mysql/hit_counter.sql', $addedTables[1][1] );
	}
}
