<?php
/**
 * Core bootstrap class. Wires up the other components and handles
 * activation / deactivation. Contains no business logic itself.
 *
 * @package Pod2WP
 */

namespace Pod2WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance, constructing it (and wiring hooks) on first call.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->setup();
		}
		return self::$instance;
	}

	/**
	 * Wire up the components. Runs on every request (plugins_loaded).
	 */
	private function setup() {
		CPT::init();
		Renderer::init();
		Cron::init();
		PowerPress::init();

		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * Activation callback.
	 *
	 * Registers each configured show's custom post type (if any) so
	 * rewrite rules can be flushed, migrates any pre-multi-show settings
	 * found from an earlier version, and deliberately does NOT create any
	 * feed or schedule automatic sync (auto sync defaults to disabled).
	 */
	public static function activate() {
		// Triggers the one-time legacy-settings migration if needed, and
		// makes sure the shows/stats options exist.
		Admin::get_shows();

		CPT::register_post_types();

		flush_rewrite_rules();
	}

	/**
	 * Deactivation callback.
	 *
	 * Clears any scheduled Pod2WP cron event. Does not delete posts,
	 * post meta, or settings — deactivation is not uninstall.
	 */
	public static function deactivate() {
		Cron::clear_scheduled_event();
		flush_rewrite_rules();
	}
}
