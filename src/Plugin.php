<?php
/**
 * Wires everything together.
 *
 * @package MGIO
 */

namespace MGIO;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** Version of the stored data. */
	private const SCHEMA = 4;

	/** Next time (Unix) to try moving old backups again. Only there while some are left. */
	public const RETRY = 'mgio_backups_retry';

	public static function boot(): void {
		Queue::init();
		Found::init();
		MediaHooks::init();
		Integrations::init();
		Rewriter::init();
		self::maybe_upgrade();
		add_action( 'switch_theme', [ Sizes::class, 'forget' ] );
		Abilities::init();
		add_action( 'rest_api_init', [ Rest::class, 'register' ] );
		if ( is_admin() ) {
			Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mgio', Cli::class );
		}
	}

	/**
	 * Once after an update: start the width measurements again (older ones came from visitors) and
	 * move backups out of the folder with the fixed name. A move that could not finish is tried
	 * again every ten minutes, from the dashboard, WP-Cron or WP-CLI, until nothing is left.
	 */
	private static function maybe_upgrade(): void {
		$schema = (int) get_option( 'mgio_schema', 0 );
		if ( self::SCHEMA !== $schema ) {
			update_option( 'mgio_schema', self::SCHEMA, true );
			if ( $schema < 3 ) {
				delete_option( 'mgio_sizes_schema' );
				Sizes::forget();
			}
			self::move_backups();
			return;
		}
		$retry = (int) get_option( self::RETRY, 0 );
		if ( $retry && time() >= $retry && ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			self::move_backups();
		}
	}

	private static function move_backups(): void {
		if ( Backups::upgrade() ) {
			delete_option( self::RETRY );
			return;
		}
		update_option( self::RETRY, time() + 10 * MINUTE_IN_SECONDS, true );
	}

	public static function activate(): void {
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::DEFAULTS, '', true );
		}
		Capabilities::get( true );
		Htaccess::sync();
		set_transient( 'mgio_welcome', 1, HOUR_IN_SECONDS );
	}

	public static function deactivate(): void {
		Queue::stop();
		foreach ( [ Queue::SINGLE, Found::HOOK ] as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, [], 'mgio' );
			}
			wp_unschedule_hook( $hook );
		}
		Htaccess::remove();
	}
}
