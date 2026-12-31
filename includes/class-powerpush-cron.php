<?php
/**
 * Optional automatic sync via WP-Cron. Uses WordPress's built-in
 * 'hourly', 'twicedaily', and 'daily' schedules — no custom schedule
 * needs to be registered. The manual "Sync Now" button in the admin
 * always works, independent of this schedule.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cron {

	const HOOK = 'powerpush_cron_sync';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Cron callback: run a sync for every configured show, on the single
	 * shared schedule. Failures for one show are recorded in its own sync
	 * stats (surfaced on the admin page) rather than causing a fatal error
	 * or blocking the other shows from syncing.
	 */
	public static function run() {
		foreach ( Admin::get_shows() as $show ) {
			if ( empty( $show['feed_url'] ) ) {
				continue;
			}
			Sync::run_sync( $show );
		}
	}

	/**
	 * Reconcile the scheduled event with the given auto_sync setting.
	 * Called whenever settings are saved.
	 *
	 * @param string $auto_sync One of 'disabled', 'hourly', 'twicedaily', 'daily'.
	 */
	public static function reschedule( $auto_sync ) {
		self::clear_scheduled_event();

		if ( 'disabled' === $auto_sync ) {
			return;
		}

		$valid_schedules = array( 'hourly', 'twicedaily', 'daily' );
		if ( ! in_array( $auto_sync, $valid_schedules, true ) ) {
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, $auto_sync, self::HOOK );
		}
	}

	/**
	 * Clear any scheduled PowerPush cron event.
	 */
	public static function clear_scheduled_event() {
		$timestamp = wp_next_scheduled( self::HOOK );
		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
			$timestamp = wp_next_scheduled( self::HOOK );
		}
	}
}
