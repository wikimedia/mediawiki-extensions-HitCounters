<?php

namespace HitCounters;

use MediaWiki\Installer\DatabaseUpdater;

/**
 * Hook handler for LoadExtensionSchemaUpdates.
 *
 * This hook is run during installation and does not allow service injection.
 */
class SchemaHookHandler {
	/**
	 * @param DatabaseUpdater $updater
	 */
	public function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
		HCUpdater::getDBUpdates( $updater );
	}
}
