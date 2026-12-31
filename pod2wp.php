<?php
/**
 * Plugin Name:       Pod2WP
 * Plugin URI:        https://example.com/pod2wp
 * Description:       Proof of concept: connects an existing podcast RSS feed to WordPress and displays episodes as posts. The podcast RSS feed remains the single authoritative feed — Pod2WP never generates a podcast feed of its own.
 * Version:           0.9.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Pod2WP
 * License:            GPL v2 or later
 * License URI:        https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:        pod2wp
 *
 * @package Pod2WP
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'POD2WP_VERSION', '0.9.0' );
define( 'POD2WP_PLUGIN_FILE', __FILE__ );
define( 'POD2WP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'POD2WP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'POD2WP_CPT_SLUG', 'pod2wp_episode' );

require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-cpt.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-feed-parser.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-sync.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-powerpress.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-renderer.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-cron.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-admin.php';
require_once POD2WP_PLUGIN_DIR . 'includes/class-pod2wp-plugin.php';

register_activation_hook( __FILE__, array( '\Pod2WP\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Pod2WP\Plugin', 'deactivate' ) );

// Boot the plugin.
\Pod2WP\Plugin::instance();
