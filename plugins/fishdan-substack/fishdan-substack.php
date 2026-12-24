<?php
/**
 * Plugin Name:       fishdan Substack Publisher
 * Plugin URI:        https://www.fishdan.com/
 * Description:       Publishes new WordPress posts to a Substack publication as drafts or emailed posts.
 * Version:           0.1.1
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Daniel Fishman
 * Author URI:        https://www.fishdan.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/fishdan-plugins
 * Text Domain:       fishdan-substack
 *
 * @package DFish\Substack
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DFISH_SUBSTACK_VERSION', '0.1.1' );
define( 'DFISH_SUBSTACK_FILE', __FILE__ );
define( 'DFISH_SUBSTACK_DIR', plugin_dir_path( __FILE__ ) );

// Dedicated GitHub repository as owner/name. Leave empty until the plugin
// moves to the fishdan-plugins organization. Do not set this to fishdan/Utilities.
// Override here, or with the dfish_substack_github_repo filter.
if ( ! defined( 'DFISH_SUBSTACK_GITHUB_REPO' ) ) {
	define( 'DFISH_SUBSTACK_GITHUB_REPO', '' );
}

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'DFish\\Substack\\';
		if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$path     = DFISH_SUBSTACK_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

register_activation_hook( __FILE__, array( 'DFish\\Substack\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DFish\\Substack\\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'DFish\\Substack\\Plugin', 'instance' ) );