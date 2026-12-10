<?php
/**
 * Plugin Name:       Link Keeper
 * Plugin URI:        https://wordpress.org/plugins/link-keeper/
 * Description:       Local broken link checker and content audit. Runs on your own server: no accounts, no cloud, no tracking.
 * Version:           0.5.0
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            Kate
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       link-keeper
 * Domain Path:       /languages
 *
 * @package LinkKeeper
 */

defined( 'ABSPATH' ) || exit;

define( 'LKEEPER_VERSION', '0.5.0' );
define( 'LKEEPER_FILE', __FILE__ );
define( 'LKEEPER_DIR', plugin_dir_path( __FILE__ ) );

require_once LKEEPER_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( \LinkKeeper\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \LinkKeeper\Plugin::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\LinkKeeper\Plugin::instance();
	}
);
