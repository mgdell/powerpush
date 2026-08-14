<?php
/**
 * Uninstall handler.
 *
 * Removes only Pod2WP's own settings/stats options. Imported posts and
 * their meta are left untouched — uninstalling the plugin should not
 * delete the user's content.
 *
 * @package Pod2WP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pod2wp_settings' ); // Pre-multi-show legacy option.
delete_option( 'pod2wp_shows' );
delete_option( 'pod2wp_auto_sync' );
delete_option( 'pod2wp_sync_stats' );
delete_option( 'pod2wp_subscribe_links' );
delete_option( 'pod2wp_funding_links' );
