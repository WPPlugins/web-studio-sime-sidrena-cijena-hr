<?php
/**
 * Redundant site-local morning reconciliation and bounded recovery.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps execution evidence separate from scheduled cron events. */
final class SCHR_Scheduler {
	/** Registers additional callbacks; legacy hook names remain supported. */
	public static function init(): void {
		// Keep the existing daily history work inside the recovery boundary.
		remove_action( 'schr_daily_snapshot', array( 'SCHR_Price_History', 'record_all_products' ), 5 );
		add_action( 'schr_verify_snapshot', array( __CLASS__, 'verification' ) );
		add_action( 'schr_retry_snapshot', array( __CLASS__, 'retry' ) );
		add_action( 'update_option_timezone_string', array( __CLASS__, 'reset' ), 10, 0 );
		add_action( 'update_option_gmt_offset', array( __CLASS__, 'reset' ), 10, 0 );
	}

	/** Removes only this plugin's snapshot workflow events. */
	public static function clear(): void {
		foreach ( array( 'schr_daily_snapshot', 'schr_verify_snapshot', 'schr_retry_snapshot' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/** Rebuilds the morning schedule after settings or timezone changes. */
	public static function reset(): void {
		self::clear();
		self::ensure();
	}

	/** Ensures exactly one future event per morning slot, without claiming a run. */
	public static function ensure(): void {
		$settings = SCHR_Plugin::get_settings();
		if ( 'yes' !== $settings['daily_snapshot_enabled'] ) {
			return;
		}
		if ( ! wp_next_scheduled( 'schr_daily_snapshot' ) ) {
			wp_schedule_single_event( SCHR_Plugin::next_local_timestamp( 6, 30 ), 'schr_daily_snapshot' );
		}
		foreach ( array( array( 7, 0 ), array( 7, 30 ), array( 7, 50 ), array( 10, 30 ), array( 10, 50 ) ) as $slot ) {
			$args = array( sprintf( '%02d:%02d', $slot[0], $slot[1] ) );
			if ( ! wp_next_scheduled( 'schr_verify_snapshot', $args ) ) {
				wp_schedule_single_event( SCHR_Plugin::next_local_timestamp( $slot[0], $slot[1] ), 'schr_verify_snapshot', $args );
			}
		}
	}

	/** Executes a verification slot. */
	public static function verification(): void {
		self::run( 'verification' );
	}

	/** Executes a bounded retry. */
	public static function retry(): void {
		self::run( 'retry' );
	}

	/**
	 * Executes reconciliation; writes only sanitized operational evidence.
	 *
	 * @param string $trigger Daily, verification, change or retry.
	 */
	public static function run( string $trigger ): void {
		$trigger = in_array( $trigger, array( 'daily', 'verification', 'change', 'retry' ), true ) ? $trigger : 'change';
		$started = microtime( true );
		$attempt = time();
		$prior   = (array) get_option( 'schr_execution_marker', array() );
		$result  = new WP_Error( 'schr_unexpected' );
		try {
			$history = SCHR_Exporter::prepare_history();
			if ( true !== $history ) {
				$result = is_wp_error( $history ) ? $history : new WP_Error( 'schr_history_preparing' );
				return;
			}
			$result = SCHR_Exporter::confirmed_current();
			if ( ! $result ) {
				$result = SCHR_Exporter::generate_snapshot( 'change' === $trigger ? 'queued' : $trigger );
			} else {
				$result = array(
					'skipped'  => true,
					'reason'   => 'already_current',
					'snapshot' => $result,
				);
			}
		} catch ( Throwable $error ) {
			// Do not persist an exception message, trace, path or business data.
			$result = new WP_Error( 'schr_unexpected' );
		} finally {
			$completed = time();
			// Another worker may have completed while this attempt was waiting.
			wp_cache_delete( 'schr_execution_marker', 'options' );
			$prior  = (array) get_option( 'schr_execution_marker', $prior );
			$code   = is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : '';
			$status = is_wp_error( $result ) ? 'error' : (string) ( $result['reason'] ?? 'success' );
			$failed = '' !== $code || 'busy' === $status;
			$today  = wp_date( 'Y-m-d', $completed, wp_timezone() );
			if ( $failed && SCHR_Legal::after_deadline( $completed ) ) {
				$status = 'overdue';
			}
			$snapshot = is_wp_error( $result ) ? array() : (array) ( $result['snapshot'] ?? $result );
			$marker   = array(
				'last_attempted_at'        => $attempt,
				'publication_deadline'     => '11:00',
				'completed_after_deadline' => SCHR_Legal::after_deadline( $completed ),
				'last_completed_at'        => $completed,
				'last_success_at'          => $failed ? (int) ( $prior['last_success_at'] ?? 0 ) : $completed,
				'last_result'              => $status,
				'last_error_code'          => $failed ? ( '' !== $code ? $code : 'schr_busy' ) : '',
				'last_error_at'            => $failed ? $completed : (int) ( $prior['last_error_at'] ?? 0 ),
				'local_business_date'      => $today,
				'archive_id'               => (int) ( $snapshot['sequence'] ?? $prior['archive_id'] ?? 0 ),
				'duration_ms'              => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'trigger'                  => $trigger,
			);
			try {
				update_option( 'schr_execution_marker', $marker, false );
				wp_cache_delete( 'schr_execution_marker', 'options' );
				if ( $failed || get_option( 'schr_execution_marker' ) !== $marker ) {
					self::schedule_retry( $today );
				} else {
					wp_clear_scheduled_hook( 'schr_retry_snapshot' );
					delete_option( 'schr_retry_state' );
				}
			} catch ( Throwable $error ) {
				// A failed evidence write still needs a later reconciliation attempt.
				self::schedule_retry( $today );
			} finally {
				self::ensure();
			}
		}
	}

	/**
	 * Queues one recovery event, bounded to six attempts per catalog epoch/day.
	 *
	 * @param string $day Site-local business date.
	 */
	private static function schedule_retry( string $day ): void {
		$epoch = (string) get_option( 'schr_feed_epoch', '' );
		$state = (array) get_option( 'schr_retry_state', array() );
		$key   = $day . ':' . $epoch;
		$count = ( $state['key'] ?? '' ) === $key ? (int) ( $state['attempts'] ?? 0 ) : 0;
		if ( $count >= 6 || wp_next_scheduled( 'schr_retry_snapshot' ) ) {
			return;
		}
		$local    = current_datetime();
		$deadline = $local->setTime( 11, 0, 0 )->getTimestamp();
		$delay    = $deadline > time() ? min( 15, max( 1, $deadline - time() - 1 ) ) : 300;
		$queued   = wp_schedule_single_event( time() + $delay, 'schr_retry_snapshot', array(), true );
		if ( true === $queued ) {
			update_option(
				'schr_retry_state',
				array(
					'key'      => $key,
					'attempts' => $count + 1,
				),
				false
			);
		}
	}
}
