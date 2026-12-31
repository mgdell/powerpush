<?php
/**
 * Plugin Name:       PowerPush
 * Plugin URI:        https://example.com/powerpush
 * Description:       Proof of concept: connects an existing podcast RSS feed to WordPress and displays episodes as posts. The podcast RSS feed remains the single authoritative feed — PowerPush never generates a podcast feed of its own.
 * Version:           0.9.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            PowerPush
 * License:            GPL v2 or later
 * License URI:        https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:        powerpush
 *
 * @package PowerPush
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'POWERPUSH_VERSION', '0.9.2' );
define( 'POWERPUSH_PLUGIN_FILE', __FILE__ );
define( 'POWERPUSH_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'POWERPUSH_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Post type used by the earliest single-feed versions; existing posts still have it.
define( 'POWERPUSH_CPT_SLUG', 'pod2wp_episode' );

require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-cpt.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-feed-parser.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-sync.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-powerpress.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-renderer.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-cron.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-admin.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-upgrade.php';
require_once POWERPUSH_PLUGIN_DIR . 'includes/class-powerpush-plugin.php';

register_activation_hook( __FILE__, array( '\PowerPush\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\PowerPush\Plugin', 'deactivate' ) );

// Boot the plugin.
\PowerPush\Plugin::instance();
