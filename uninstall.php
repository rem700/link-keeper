<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package LinkKeeper
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/autoload.php';

\LinkKeeper\Database\Uninstaller::uninstall();
