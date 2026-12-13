<?php

declare(strict_types=1);

namespace PV\MsOffsiteBackups;

use WP_Error;

/**
 * Network cron lifecycle for draining the shared backup queue.
 *
 * The recurring event is scheduled on the primary root site only so a multisite
 * network runs one queue worker per interval rather than one per subsite.
 */
final class Cron {

	public const string HOOK = 'pv/ms-offsite-backups/process_queue';

	private static bool $invalidScheduleLogged = false;

	/**
	 * Synchronizes the main-site recurring cron event with `Config::get()`:
	 * unschedules when `cron_enabled` is false, reschedules when `cron_schedule`
	 * changes, and schedules when missing.
	 */
	public static function maybeSchedule(): void {
		if ( is_multisite() && ! Multisite::isPrimaryRootSite( get_current_blog_id() ) ) {
			return;
		}

		$config    = Config::get();
		$scheduled = wp_next_scheduled( self::HOOK );

		if ( ! $config->cronEnabled ) {
			if ( false !== $scheduled ) {
				wp_clear_scheduled_hook( self::HOOK );
			}

			return;
		}

		$schedules = wp_get_schedules();

		if ( ! isset( $schedules[ $config->cronSchedule ] ) ) {
			if ( ! self::$invalidScheduleLogged ) {
				self::$invalidScheduleLogged = true;
				Logger::error(
					'Configured cron_schedule is not registered in WordPress.',
					[ 'cron_schedule' => $config->cronSchedule ]
				);
			}

			return;
		}

		if ( false !== $scheduled ) {
			if ( wp_get_schedule( self::HOOK ) === $config->cronSchedule ) {
				return;
			}

			wp_clear_scheduled_hook( self::HOOK );
		}

		$result = wp_schedule_event( time(), $config->cronSchedule, self::HOOK, [], true );

		if ( $result instanceof WP_Error ) {
			Logger::logWpError( $result );
		}
	}

	public static function resetState(): void {
		self::$invalidScheduleLogged = false;
	}

	/**
	 * Activation hook: creates the network queue table and schedules the cron
	 * event on the primary root site.
	 */
	public static function activate(): void {
		Schema::createTables();

		Multisite::withMainSite(
			static function (): void {
				self::maybeSchedule();
			}
		);
	}

	/**
	 * Deactivation hook: unschedules the network cron event on the primary site.
	 */
	public static function deactivate(): void {
		Multisite::withMainSite(
			static function (): void {
				wp_clear_scheduled_hook( self::HOOK );
			}
		);
	}

	/**
	 * Next scheduled cron run on the primary root site, formatted as GMT
	 * `Y-m-d H:i:s`, or null when unscheduled.
	 */
	public static function nextScheduledGmt(): ?string {
		$timestamp = Multisite::withMainSite(
			static fn (): int|false => wp_next_scheduled( self::HOOK )
		);

		return is_int( $timestamp ) ? gmdate( 'Y-m-d H:i:s', $timestamp ) : null;
	}
}
