<?php
/**
 * One-time upgrade for sites that used this plugin under its old name,
 * Pod2WP: moves the saved settings, episode data and sync schedule to the
 * new names, and switches the old plugin off if it is still active.
 *
 * Custom post type slugs are left alone, since they are part of each site's
 * own content, and posts keep their [pod2wp_episode] shortcode, which
 * Renderer still supports.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Upgrade {

	/**
	 * Set once the upgrade has run (or was found not to be needed).
	 */
	const OPTION_DONE = 'powerpush_upgraded';

	/**
	 * Hook registration. Runs before anything reads the settings.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'run' ), 0 );
	}

	/**
	 * Move everything once. Each step is safe to repeat, so an upgrade that
	 * was interrupted simply finishes on the next request.
	 */
	public static function run() {
		global $wpdb;

		if ( get_option( self::OPTION_DONE ) ) {
			return;
		}

		self::deactivate_old_plugin();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bulk rename; WordPress has no API for it.
		$renamed  = (int) $wpdb->query(
			"UPDATE {$wpdb->postmeta}
			SET meta_key = CONCAT( '_powerpush_', SUBSTRING( meta_key, 9 ) )
			WHERE meta_key LIKE '\\_pod2wp\\_%'"
		);
		$renamed += (int) $wpdb->query(
			"UPDATE {$wpdb->postmeta}
			SET meta_value = CONCAT( 'powerpush-fallback-', SUBSTRING( meta_value, 17 ) )
			WHERE meta_key = '_powerpush_guid' AND meta_value LIKE 'pod2wp-fallback-%'"
		);
		// phpcs:enable
		if ( $renamed ) {
			wp_cache_flush();
		}

		foreach ( array( 'auto_sync', 'display_options', 'sync_stats', 'subscribe_links', 'funding_links', 'shows' ) as $name ) {
			$value = get_option( 'pod2wp_' . $name, null );
			if ( null !== $value ) {
				update_option( 'powerpush_' . $name, $value );
				delete_option( 'pod2wp_' . $name );
			}
		}

		wp_clear_scheduled_hook( 'pod2wp_cron_sync' );
		Admin::get_shows(); // Also converts settings from single-feed versions, including auto sync.
		if ( ! wp_next_scheduled( Cron::HOOK ) ) {
			Cron::reschedule( Admin::get_auto_sync() );
		}

		update_option( self::OPTION_DONE, '1' );
	}

	/**
	 * Switch off Pod2WP if it's still active, so the two don't both import.
	 */
	private static function deactivate_old_plugin() {
		$old = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( 'pod2wp.php' === basename( $file ) ) {
				$old[] = $file;
			}
		}
		if ( $old ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			deactivate_plugins( $old, true );
		}
	}
}
