<?php
/**
 * Uninstall handler.
 *
 * Removes only PowerPush's own settings/stats options. Imported posts and
 * their meta are left untouched — uninstalling the plugin should not
 * delete the user's content.
 *
 * @package PowerPush
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pod2wp_settings' ); // Pre-multi-show legacy option.
delete_option( 'powerpush_upgraded' );
delete_option( 'powerpush_shows' );
delete_option( 'powerpush_auto_sync' );
delete_option( 'powerpush_display_options' );
delete_option( 'powerpush_sync_stats' );
delete_option( 'powerpush_subscribe_links' );
delete_option( 'powerpush_funding_links' );
