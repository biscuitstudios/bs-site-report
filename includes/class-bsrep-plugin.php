<?php
/**
 * Bootstrap and scheduling.
 *
 * @package BiscuitSiteReport
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 */
class Bsrep_Plugin {

	/**
	 * Singleton.
	 *
	 * @var Bsrep_Plugin|null
	 */
	protected static $instance = null;

	/**
	 * Options that describe this site rather than the database it came from,
	 * kept on the receiving site through a WP Migrate push or pull.
	 *
	 * A database push from Local to live on November 29, 2026 replaced live's
	 * shared secret with the Local copy's, and every push after it was refused
	 * with a 401. WP Migrate keeps a short list of the destination's own options
	 * across a migration (blog_public is on it) and lets a plugin add to that
	 * list through wpmdb_preserved_options. Jason, November 29, 2026.
	 *
	 * - The secret and receiver address: the pairing with the receiver.
	 * - The last push: what this site last sent, not what Local last sent.
	 * - The version map and install date: the versions installed on this
	 *   site's disk and when logging began here. Files do not travel with a
	 *   database push, so a migrated map would log false updates on the next
	 *   sweep.
	 * - The scan result and state: a scan of this site's own pages.
	 *
	 * Not covered: the bsrep_events table, which WP Migrate replaces whole.
	 * Leave it out of the push profile. Only options already on the receiving
	 * site are kept; a site without them takes the incoming values.
	 *
	 * @var string[]
	 */
	const MIGRATE_KEEP = array(
		Bsrep_Push::SECRET_OPTION,
		Bsrep_Push::URL_OPTION,
		Bsrep_Push::LAST_OPTION,
		Bsrep_Watcher::MAP_OPTION,
		'bsrep_installed_at',
		Bsrep_Scanner::RESULT_OPTION,
		Bsrep_Scanner::STATE_OPTION,
	);

	/**
	 * Get the instance.
	 *
	 * @return Bsrep_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Wire everything up.
	 *
	 * @return void
	 */
	public function init() {
		// The updater goes first and sits outside the gate below, deliberately.
		// Update checks run under cron, which is not an admin request, and a gate
		// that excluded cron would leave this plugin silently unable to update
		// itself. That is the documented constraint in THEME-RULES.md and it is the
		// failure the whole class exists to fix, so it must not be re-created here.
		( new Bsrep_Updater( BSREP_FILE ) )->init();

		// Also outside the gate. WP Migrate finalizes on the receiving site in an
		// admin-ajax request, which is admin today, but nothing about this filter
		// should depend on how another vendor routes its requests.
		add_filter( 'wpmdb_preserved_options', array( __CLASS__, 'keep_on_migrate' ) );

		// Registering an action is cheap and these hooks only ever fire in admin,
		// cron or CLI, so they cost a front end request nothing.
		( new Bsrep_Watcher() )->init();
		( new Bsrep_Scanner() )->init();
		( new Bsrep_Push() )->init();

		// Everything below is not cheap. The admin plugin file is a large include
		// and the schema check is an uncached option read, and a visitor loading
		// the home page should pay for neither. This plugin reports on the site and
		// must not be a reason the site got slower.
		if ( ! self::is_working_request() ) {
			return;
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		Bsrep_Log::install();

		if ( is_admin() ) {
			( new Bsrep_Admin() )->init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once BSREP_DIR . 'includes/class-bsrep-cli.php';
			WP_CLI::add_command( 'bsrep', 'Bsrep_CLI' );
		}
	}

	/**
	 * Add this site's own options to WP Migrate's keep list.
	 *
	 * @param mixed $options Option names WP Migrate will keep.
	 * @return mixed
	 */
	public static function keep_on_migrate( $options ) {
		// Another plugin returning something odd must not lose WP Migrate's own
		// list, so anything but an array goes back untouched.
		if ( ! is_array( $options ) ) {
			return $options;
		}

		return array_values( array_unique( array_merge( $options, self::MIGRATE_KEEP ) ) );
	}

	/**
	 * Is this a request where the plugin actually has work to do?
	 *
	 * Admin, cron and WP-CLI. Not a front end page view, and not a REST or AJAX
	 * request from the front end.
	 *
	 * @return bool
	 */
	public static function is_working_request() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		if ( wp_doing_cron() ) {
			return true;
		}

		return is_admin();
	}

	/**
	 * On activation: create the table, take a baseline, schedule the crons.
	 *
	 * The baseline matters. Without it the first sweep would see every installed
	 * plugin as new and write thirty-one install events on day one, which would
	 * then read as thirty-one pieces of work on a client's page.
	 *
	 * @return void
	 */
	public static function activate() {
		Bsrep_Log::install();

		if ( ! get_option( 'bsrep_installed_at' ) ) {
			add_option( 'bsrep_installed_at', current_time( 'mysql', true ), '', false );
		}

		( new Bsrep_Watcher() )->sweep();

		if ( ! wp_next_scheduled( 'bsrep_sweep_versions' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', 'bsrep_sweep_versions' );
		}

		if ( ! wp_next_scheduled( 'bsrep_push' ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', 'bsrep_push' );
		}

		if ( ! wp_next_scheduled( 'bsrep_weekly_scan' ) ) {
			wp_schedule_event( time() + 3 * HOUR_IN_SECONDS, 'weekly', 'bsrep_weekly_scan' );
		}
	}

	/**
	 * On deactivation: clear the schedule. The log stays.
	 *
	 * @return void
	 */
	public static function deactivate() {
		foreach ( array( 'bsrep_sweep_versions', 'bsrep_push', 'bsrep_weekly_scan', 'bsrep_scan_tick' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}

/**
 * WordPress ships no weekly schedule of its own.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function bsrep_add_weekly_schedule( $schedules ) {
	if ( ! isset( $schedules['weekly'] ) ) {
		$schedules['weekly'] = array(
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once Weekly', 'bs-site-report' ),
		);
	}

	return $schedules;
}
add_filter( 'cron_schedules', 'bsrep_add_weekly_schedule' ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected

/**
 * Start the weekly structure scan.
 *
 * @return void
 */
function bsrep_run_weekly_scan() {
	( new Bsrep_Scanner() )->start();
}
add_action( 'bsrep_weekly_scan', 'bsrep_run_weekly_scan' );
