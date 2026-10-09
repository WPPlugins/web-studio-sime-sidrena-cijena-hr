<?php
/**
 * Uninstall handler for Sidrena cijena HR.
 *
 * Stored anchor-price metadata and price-list archives are intentionally
 * preserved on uninstall to avoid accidental loss of business records.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Keep business metadata, archives, configuration and migration/seed history.
( static function () {
	global $wpdb;

	foreach ( array( 'schr_daily_snapshot', 'schr_verify_snapshot', 'schr_retry_snapshot', 'schr_queued_snapshot', 'schr_seed_price_history' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	foreach ( array( 'schr_rewrite_version', 'schr_public_cache_version', 'schr_feed_epoch', 'schr_onboarding_draft', 'schr_snapshot_generation_lock', 'schr_execution_marker', 'schr_retry_state', 'schr_publish_receipt' ) as $key ) {
		delete_option( $key );
	}

	// Deactivation may flush while this plugin's rules are still registered.
	// Uninstall runs in the subsequent inactive-plugin request.
	flush_rewrite_rules( false );

	$remove_transient = static function ( string $key ): void {
		delete_transient( $key );
		// Also remove old database entries when an external cache is now active.
		delete_option( '_transient_' . $key );
		delete_option( '_transient_timeout_' . $key );
	};
	foreach ( array( 'schr_activation_redirect', 'schr_validation_summary_v1', 'schr_validation_summary_v2' ) as $key ) {
		$remove_transient( $key );
	}
	foreach ( array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' ) as $scope ) {
		$remove_transient( 'schr_count_' . md5( $scope ) );
		$remove_transient( 'schr_kind_counts_' . md5( $scope ) );
	}

	// Only these operational namespaces; never delete all schr_* options.
	foreach ( array( 'schr_import_preview_', 'schr_import_backup_', 'schr_import_notice_', 'schr_bulkq_', 'schr_rest_', 'schr_count_', 'schr_kind_counts_' ) as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no transient-name enumeration API; uninstall needs current names and deletes through APIs.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
			)
		);
		foreach ( $names as $name ) {
			$stem = str_starts_with( $name, '_transient_timeout_' ) ? '_transient_timeout_' : '_transient_';
			$remove_transient( substr( $name, strlen( $stem ) ) );
		}
	}

	// Known per-user keys can also be evicted from a persistent object cache.
	foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
		$remove_transient( 'schr_import_notice_' . $user_id );
		foreach ( array( 'populate_anchor', 'sale_name', 'mark_introduced' ) as $operation ) {
			$remove_transient( 'schr_bulkq_' . $user_id . '_' . $operation );
		}
		foreach ( get_user_meta( (int) $user_id, '_schr_last_import_token', false ) as $token ) {
			if ( is_string( $token ) && '' !== $token && sanitize_key( $token ) === $token ) {
				$remove_transient( 'schr_import_preview_' . $user_id . '_' . $token );
				$remove_transient( 'schr_import_backup_' . $user_id . '_' . $token );
			}
		}
	}
	// This existing key is network-global, not blog-scoped. Do not erase another site's pointer.
	if ( ! is_multisite() ) {
		delete_metadata( 'user', 0, '_schr_last_import_token', '', true );
	}

	// Cleanup I/O is best effort; restore the caller's error handler in all cases.
	$io          = static function ( callable $operation ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contain best-effort cleanup I/O warnings; finally restores the previous handler.
		set_error_handler( static fn() => true );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			return false;
		} finally {
			restore_error_handler();
		}
	};
	$remove_file = static function ( string $path ) use ( $io ): void {
		$io( static fn() => wp_delete_file( $path ) );
	};
	$remove_lock = static function ( string $path ) use ( $io, $remove_file ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Existing-inode nonblocking flock requires a native resource; WP_Filesystem has no lock API.
		$handle = $io( static fn() => fopen( $path, 'r+b' ) );
		if ( ! is_resource( $handle ) ) {
			return;
		}
		try {
			if ( ! $io( static fn() => flock( $handle, LOCK_EX | LOCK_NB ) ) ) {
				return;
			}
			clearstatcache( true, $path );
			$opened  = $io( static fn() => fstat( $handle ) );
			$current = $io( static fn() => lstat( $path ) );
			if ( is_array( $opened ) && is_array( $current ) && ! is_link( $path )
				&& ( $current['mode'] & 0170000 ) === 0100000
				&& $opened['dev'] === $current['dev'] && $opened['ino'] === $current['ino'] ) {
				$remove_file( $path );
			}
		} finally {
			$io( static fn() => flock( $handle, LOCK_UN ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Deterministically close the native lock resource even after cleanup failure.
			$io( static fn() => fclose( $handle ) );
		}
	};
	$upload      = wp_upload_dir( null, false );
	if ( ! empty( $upload['error'] ) || wp_is_stream( $upload['basedir'] ) ) {
		return;
	}
	$base = realpath( $upload['basedir'] );
	if ( false === $base ) {
		return;
	}
	$root = $base . '/sidrena-cijena-hr';
	// Exact realpath equality rejects symlinks and redirected child directories.
	$plain_path = static function ( string $path ): bool {
		$real = realpath( $path );
		return ! is_link( $path ) && false !== $real && wp_normalize_path( $real ) === wp_normalize_path( $path );
	};
	if ( ! $plain_path( $root ) || ! is_dir( $root ) ) {
		return;
	}
	$uuid     = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
	$patterns = array(
		'cache'            => '/\Acurrent-(?:proizvodi|usluge)(?:-' . $uuid . '(?:(?:-text-v[12])?\.csv|\.xml)(?:\.tmp-' . $uuid . ')?|\.(?:csv|xml)(?:\.tmp-[A-Za-z0-9]{8})?)\z/D',
		'feed-control'     => '/\A(?:state\.lock|generate-(?:product|service)-(?:csv|xml)\.lock|pending-' . $uuid . ')\z/D',
		'snapshot-control' => '/\Ageneration\.lock\z/D',
	);
	foreach ( $patterns as $directory => $pattern ) {
		$folder = $root . '/' . $directory;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local validated directory must be writable before native inode cleanup.
		if ( ! $plain_path( $folder ) || ! is_dir( $folder ) || ! is_readable( $folder ) || ! is_writable( $folder ) ) {
			continue;
		}
		$entries = $io( static fn() => scandir( $folder ) );
		if ( false === $entries ) {
			continue;
		}
		foreach ( $entries as $entry ) {
			$path = $folder . '/' . $entry;
			if ( ! $plain_path( $folder ) || ! $plain_path( $path ) || ! is_file( $path ) ) {
				continue;
			}
			if ( preg_match( $pattern, $entry ) ) {
				if ( str_ends_with( $entry, '.lock' ) ) {
					$remove_lock( $path );
				} else {
					$remove_file( $path );
				}
			}
		}
		// Remove only our exact directory placeholder, and only after all other files are gone.
		$remaining = $io( static fn() => scandir( $folder ) );
		if ( array( '.', '..', 'index.html' ) === $remaining ) {
			$index = $folder . '/index.html';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the validated local placeholder for exact ownership comparison.
			if ( $plain_path( $index ) && is_readable( $index ) && '<!doctype html><meta charset="utf-8"><title></title>' === $io( static fn() => file_get_contents( $index ) ) ) {
				$remove_file( $index );
			}
		}
		if ( $plain_path( $folder ) && array( '.', '..' ) === $io( static fn() => scandir( $folder ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only a validated empty local directory; never recurse.
			$io( static fn() => rmdir( $folder ) );
		}
	}
} )();
