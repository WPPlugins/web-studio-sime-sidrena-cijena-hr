<?php
/**
 * CSV/XML export, public feed and snapshot helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Handles machine-readable price lists, feed caching and archived snapshots.
 */
final class SCHR_Exporter {
	/*
	 * CSV/XML generation and legacy snapshot fingerprinting are streamed so large
	 * catalogs are not duplicated in PHP memory. WordPress Filesystem does not
	 * provide CSV stream handles, so these PHP stream calls are intentional.
	 */
	private const FEED_CACHE_MAX_AGE = 300;


	/**
	 * Request-scoped reader or bounded PRO writer lease.
	 *
	 * @var resource|null
	 */
	private static $pro_lease = null;

	/**
	 * Holds a shared read lease until request shutdown. PRO writers never wait
	 * for readers; a reader waits only for an already running bounded batch.
	 * External Woo saves still use epoch validation and are never suppressed.
	 *
	 * @return bool The request can prepare or serve a consistent current view.
	 */
	public static function acquire_current_reader(): bool {
		if ( is_resource( self::$pro_lease ) ) {
			return true;
		}
		$folder = self::derivative_folder();
		if ( is_wp_error( $folder ) ) {
			return false;
		}
		$started = microtime( true );
		do {
			$intent = self::feed_lock( $folder . '/reader-intent.lock', LOCK_SH );
			if ( ! is_wp_error( $intent ) ) {
				break;
			}
			if ( 'schr_feed_busy' !== $intent->get_error_code() || microtime( true ) - $started >= 8.0 ) {
				return false;
			}
			usleep( 10000 );
		} while ( true );
		// A waiting FREE reader prevents another PRO batch from overtaking it.
		// Allow the current native Woo save and deferred parent sync to finish.
		try {
			do {
				$lease = self::feed_lock( $folder . '/pro-write.lock', LOCK_SH );
				if ( ! is_wp_error( $lease ) ) {
					self::$pro_lease = $lease;
					register_shutdown_function( array( __CLASS__, 'release_pro_lease' ) );
					return true;
				}
				if ( 'schr_feed_busy' !== $lease->get_error_code() ) {
					return false;
				}
				usleep( 10000 );
			} while ( microtime( true ) - $started < 8.0 );
			return false;
		} finally {
			self::release_feed_lock( $intent );
		}
	}

	/**
	 * Attempts a writer lease for one cooperative PRO step, never the whole job.
	 * Shared readers win: callers yield without changing data if it is busy.
	 *
	 * @return bool Writer lease acquired.
	 */
	public static function acquire_pro_writer(): bool {
		self::release_pro_lease();
		$folder = self::derivative_folder();
		if ( is_wp_error( $folder ) ) {
			return false;
		}
		$intent = self::feed_lock( $folder . '/reader-intent.lock', LOCK_EX );
		if ( is_wp_error( $intent ) ) {
			return false;
		}
		try {
			$lease = self::feed_lock( $folder . '/pro-write.lock', LOCK_EX );
		} finally {
			self::release_feed_lock( $intent );
		}
		if ( is_wp_error( $lease ) ) {
			return false;
		}
		self::$pro_lease = $lease;
		register_shutdown_function( array( __CLASS__, 'release_pro_lease' ) );
		return true;
	}

	/**
	 * Signals waiting FREE readers to an already running cooperative writer.
	 *
	 * @return bool Finish the current item and native sync, then yield.
	 */
	public static function pro_should_yield(): bool {
		$folder = self::derivative_folder();
		if ( is_wp_error( $folder ) ) {
			return true;
		}
		$intent = self::feed_lock( $folder . '/reader-intent.lock', LOCK_EX );
		if ( is_wp_error( $intent ) ) {
			return true;
		}
		self::release_feed_lock( $intent );
		return false;
	}

	/** Releases only this process's lease, including after a PHP fatal/shutdown. */
	public static function release_pro_lease(): void {
		if ( is_resource( self::$pro_lease ) ) {
			self::release_feed_lock( self::$pro_lease );
			self::$pro_lease = null;
		}
	}

	/** Returns a site-specific private derivative workspace outside the web root.
	 *
	 * @return string|WP_Error
	 */
	private static function derivative_folder(): string|WP_Error {
		$base = wp_normalize_path( (string) realpath( sys_get_temp_dir() ) );
		$root = trailingslashit( wp_normalize_path( (string) realpath( ABSPATH ) ) );
		if ( '' === $base || str_starts_with( trailingslashit( $base ), $root ) ) {
			return self::feed_error( 'private_storage' );
		}
		$folder = trailingslashit( $base ) . 'schr-' . hash( 'sha256', $root . get_current_blog_id() . wp_salt( 'auth' ) );
		if ( ! self::csv_io( static fn() => wp_mkdir_p( $folder ) ) ) {
			return self::feed_error( 'private_storage' );
		}
		// Private OS directory permissions protect derivative business data on shared hosts.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict private OS workspace independently of WP upload-file modes; a failed restriction aborts generation.
		if ( ! self::csv_io( static fn() => chmod( $folder, 0700 ) ) ) {
			return self::feed_error( 'private_storage' );
		}
		return $folder;
	}

	/** Atomically replaces a generation checkpoint.
	 *
	 * @param string $path Owned checkpoint path.
	 * @param array  $state Verified state.
	 * @return bool
	 */
	private static function derivative_checkpoint( string $path, array $state ): bool {
		unset( $state['_integrity'] );
		$payload = wp_json_encode( $state );
		if ( ! is_string( $payload ) ) {
			return false;
		}
		$state['_integrity'] = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
		$bytes               = wp_json_encode( $state );
		if ( ! is_string( $bytes ) ) {
			return false;
		}
		$tmp = $path . '.tmp-' . wp_generate_uuid4();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Exact byte check and same-filesystem atomic checkpoint replacement require local I/O.
		$ok = self::csv_io( static fn() => file_put_contents( $tmp, $bytes, LOCK_EX ) ) === strlen( $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Partial checkpoint must never be authoritative.
		$ok = $ok && self::csv_io( static fn() => rename( $tmp, $path ) );
		if ( ! $ok ) {
			wp_delete_file( $tmp );
		}
		return (bool) $ok;
	}

	/** Reclaims old owned derivative files without touching price-list archives.
	 *
	 * @param string $folder Private generation workspace.
	 * @param string $active Prefix of the current generation files.
	 */
	private static function derivative_cleanup( string $folder, string $active ): void {
		$started = microtime( true );
		$removed = 0;
		foreach ( new DirectoryIterator( $folder ) as $entry ) {
			$name = $entry->getFilename();
			if ( ! $entry->isFile() || ! preg_match( '/^(catalog|lineage)-[a-f0-9]{64}\.(json|rows)(\.tmp-[a-f0-9-]+)?$/D', $name ) || str_starts_with( wp_normalize_path( $entry->getPathname() ), wp_normalize_path( $active ) . '.' ) || $entry->getMTime() >= time() - 15 * MINUTE_IN_SECONDS ) {
				continue;
			}
			// An open Windows reader may retain an old file; later cleanup retries it.
			self::csv_io( static fn() => wp_delete_file( $entry->getPathname() ) );
			++$removed;
			if ( $removed >= 20 || microtime( true ) - $started >= 0.05 ) {
				break;
			}
		}
	}

	/** Reads a small owned derivative checkpoint.
	 *
	 * @param string $path Local checkpoint.
	 * @return array
	 */
	private static function derivative_read( string $path ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Private, bounded JSON checkpoint, not the catalog payload.
		$json  = is_file( $path ) ? self::csv_io( static fn() => file_get_contents( $path ) ) : false;
		$value = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $value ) || ! is_string( $value['_integrity'] ?? null ) ) {
			return array();
		}
		$integrity = $value['_integrity'];
		unset( $value['_integrity'] );
		$payload = wp_json_encode( $value );
		return is_string( $payload ) && hash_equals( $integrity, hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ) ) ? $value : array();
	}

	/** Refreshes existing identities only when a complete mutation chain is proven.
	 * New/deleted membership falls back to the full resumable scan.
	 *
	 * @param string $folder Private workspace.
	 * @param string $path New epoch candidate prefix.
	 * @param string $epoch Current verified epoch.
	 * @return array|null Complete new derivative, or null requiring reconciliation.
	 */
	private static function derivative_delta( string $folder, string $path, string $epoch ): ?array {
		$old = self::derivative_read( $folder . '/complete.json' );
		if ( empty( $old['complete'] ) || ( $old['day'] ?? '' ) !== wp_date( 'Y-m-d', time(), wp_timezone() ) || ! is_readable( (string) ( $old['path'] ?? '' ) ) ) {
			return null;
		}
		$old_hash = self::csv_io( static fn() => hash_file( 'sha256', $old['path'] ) );
		if ( ! is_string( $old_hash ) || ! hash_equals( (string) ( $old['hash'] ?? '' ), $old_hash ) ) {
			return null;
		}
		$cursor = $epoch;
		$ids    = array();
		for ( $step = 0; $step < 128 && $cursor !== $old['epoch']; ++$step ) {
			$link = self::derivative_read( $folder . '/lineage-' . hash( 'sha256', $cursor ) . '.json' );
			if ( ! $link || ! empty( $link['full'] ) || empty( $link['previous'] ) || count( $ids ) > 500 ) {
				return null;
			}
			$ids    = array_unique( array_merge( $ids, (array) $link['ids'] ) );
			$cursor = $link['previous'];
		}
		if ( $cursor !== $old['epoch'] || ! $ids || count( $ids ) > 500 ) {
			return null;
		}
		$containers = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );
			if ( $product && SCHR_Data::is_variable_like( $product ) ) {
				// Native deferred parent sync also invalidates its inherited name,
				// SKU and metadata. Revalidate every child, never suppress that save.
				$children = $product->get_children();
				if ( ! $children ) {
					return null;
				}
				$containers[ $id ] = true;
				$ids               = array_unique( array_merge( $ids, $children ) );
				if ( count( array_diff( $ids, array_keys( $containers ) ) ) > 500 ) {
					return null;
				}
			}
		}
		$ids          = array_diff( $ids, array_keys( $containers ) );
		$replacements = SCHR_Data::current_export_rows( $ids );
		if ( ! $replacements ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream a proven complete private derivative to a separate unpublished candidate.
		$input = self::csv_io( static fn() => fopen( $old['path'], 'rb' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- New candidate never changes the prior complete derivative.
		$output = self::csv_io( static fn() => fopen( $path . '.rows', 'wb' ) );
		$counts = array(
			'product' => 0,
			'service' => 0,
		);
		$found  = array();
		try {
			if ( ! $input || ! $output ) {
				return null;
			}
			while ( ! feof( $input ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- One bounded private derivative record.
				$line = self::csv_io( static fn() => fgets( $input ) );
				if ( false === $line ) {
					if ( ! feof( $input ) ) {
						return null;
					}
					break;
				}
				$row = json_decode( $line, true );
				if ( is_array( $row ) && SCHR_Legal::exception( $row['list_exception'] ?? '' ) ) {
					continue; }
				if ( ! is_array( $row ) || ! isset( $row['id'], $row['item_kind'] ) ) {
					return null;
				}
				if ( isset( $containers[ $row['id'] ] ) ) {
					return null;
				}
				if ( isset( $replacements[ $row['id'] ] ) ) {
					$found[ $row['id'] ] = true;
					$row                 = $replacements[ $row['id'] ];
					$line                = wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Exact candidate byte count; incomplete data never publishes.
				if ( self::csv_io( static fn() => fwrite( $output, $line ) ) !== strlen( $line ) ) {
					return null;
				}
				++$counts[ $row['item_kind'] ];
			}
			if ( count( $found ) !== count( $replacements ) || array_sum( $counts ) !== array_sum( $old['counts'] ) || ! self::csv_io( static fn() => fflush( $output ) ) || self::feed_state() !== $epoch ) {
				return null;
			}
			$state = array(
				'epoch'    => $epoch,
				'cursor'   => array(),
				'length'   => self::csv_io( static fn() => ftell( $output ) ),
				'counts'   => $counts,
				'complete' => true,
				'hash'     => self::csv_io( static fn() => hash_file( 'sha256', $path . '.rows' ) ),
			);
			return self::derivative_checkpoint( $path . '.json', $state ) ? $state : null;
		} finally {
			foreach ( array( $input, $output ) as $handle ) {
				if ( is_resource( $handle ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Deterministic closure of owned candidate and source streams.
					self::csv_io( static fn() => fclose( $handle ) );
				}
			}
		}
	}

	/** Discards an untrusted derived checkpoint; authoritative archives are untouched.
	 *
	 * @param string $path Owned derivative generation prefix.
	 * @param string $epoch Current catalog epoch.
	 */
	private static function derivative_reset( string $path, string $epoch ): void {
		$empty = array(
			'epoch'    => $epoch,
			'cursor'   => array(),
			'length'   => 0,
			'counts'   => array(
				'product' => 0,
				'service' => 0,
			),
			'complete' => false,
		);
		if ( self::derivative_checkpoint( $path . '.json', $empty ) && ! wp_next_scheduled( 'schr_prepare_current' ) ) {
			wp_schedule_single_event( time() + 1, 'schr_prepare_current' );
		}
	}

	/** Prepares one bounded current-catalog batch; incomplete work is never LIVE.
	 *
	 * @return array|WP_Error Complete private derivative or explicit retry/error.
	 */
	public static function prepare_current_rows(): array|WP_Error {
		if ( ! self::acquire_current_reader() ) {
			return self::feed_error( 'busy' );
		}
		$epoch  = self::feed_state();
		$folder = self::derivative_folder();
		if ( is_wp_error( $epoch ) || is_wp_error( $folder ) ) {
			return is_wp_error( $epoch ) ? $epoch : $folder;
		}
		$key          = hash( 'sha256', $epoch . wp_date( 'Y-m-d', time(), wp_timezone() ) );
		$path         = $folder . '/catalog-' . $key;
		$lock_started = microtime( true );
		do {
			$lock = self::feed_lock( $folder . '/generation.lock', LOCK_EX );
			if ( ! is_wp_error( $lock ) || 'schr_feed_busy' !== $lock->get_error_code() ) {
				break;
			}
			usleep( 10000 );
		} while ( microtime( true ) - $lock_started < 4.0 );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$stream = false;
		try {
			$state = self::derivative_read( $path . '.json' );
			if ( ! $state && is_file( $path . '.json' ) ) {
				self::derivative_reset( $path, $epoch );
				return self::feed_error( 'derivative_integrity' );
			}
			if ( ( $state['epoch'] ?? '' ) !== $epoch ) {
				$state = self::derivative_delta( $folder, $path, $epoch );
				if ( ! is_array( $state ) ) {
					$state = array(
						'epoch'    => $epoch,
						'cursor'   => array(),
						'length'   => 0,
						'counts'   => array(
							'product' => 0,
							'service' => 0,
						),
						'complete' => false,
					);
				}
			}
			if ( ! isset( $state['length'], $state['counts']['product'], $state['counts']['service'], $state['cursor'], $state['complete'] ) || ! is_int( $state['length'] ) || $state['length'] < 0 || ! is_bool( $state['complete'] ) || ! is_array( $state['cursor'] ) ) {
				self::derivative_reset( $path, $epoch );
				return self::feed_error( 'derivative_integrity' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusively locked private resumable derivative stream.
			$stream = self::csv_io( static fn() => fopen( $path . '.rows', 'c+b' ) );
			if ( ! $stream ) {
				return self::feed_error( 'derivative_io' );
			}
			$stat = self::csv_io( static fn() => fstat( $stream ) );
			if ( ! is_array( $stat ) || $stat['size'] < $state['length'] ) {
				self::derivative_reset( $path, $epoch );
				return self::feed_error( 'derivative_integrity' );
			}
			if ( ! $state['complete'] ) {
				if ( ! self::csv_io( static fn() => ftruncate( $stream, (int) $state['length'] ) ) || 0 !== self::csv_io( static fn() => fseek( $stream, (int) $state['length'] ) ) ) {
					return self::feed_error( 'derivative_io' );
				}
				if ( $state['length'] > 0 ) {
					$prefix_hash = self::csv_io( static fn() => hash_file( 'sha256', $path . '.rows' ) );
					if ( ! is_string( $prefix_hash ) || ! hash_equals( (string) ( $state['hash'] ?? '' ), $prefix_hash ) ) {
						self::derivative_reset( $path, $epoch );
						return self::feed_error( 'derivative_integrity' );
					}
				}
				$batch_started = microtime( true );
				do {
					$cursor          = SCHR_Data::export_chunk(
						(array) $state['cursor'],
						static function ( WC_Product $product ) use ( $stream, &$state ): bool {
							$row     = SCHR_Data::row_from_product( $product );
							$encoded = wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
							if ( ! is_string( $encoded ) ) {
								return false;
							}
							$line = $encoded . "\n";
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Check exact bytes before checkpointing.
							if ( self::csv_io( static fn() => fwrite( $stream, $line ) ) !== strlen( $line ) ) {
								return false;
							}
							++$state['counts'][ $row['item_kind'] ];
							return true;
						}
					);
					$state['cursor'] = $cursor;
				} while ( empty( $cursor['done'] ) && microtime( true ) - $batch_started < 3.0 );
				if ( ! self::csv_io( static fn() => fflush( $stream ) ) || self::feed_state() !== $epoch ) {
					return self::feed_error( 'epoch_changed' );
				}
				$state['cursor']   = $cursor;
				$state['length']   = self::csv_io( static fn() => ftell( $stream ) );
				$state['complete'] = ! empty( $cursor['done'] );
				$state['hash']     = self::csv_io( static fn() => hash_file( 'sha256', $path . '.rows' ) );
				if ( ! self::derivative_checkpoint( $path . '.json', $state ) ) {
					return self::feed_error( 'derivative_checkpoint' );
				}
			}
			if ( self::feed_state() !== $epoch ) {
				return self::feed_error( 'epoch_changed' );
			}
			if ( ! $state['complete'] ) {
				if ( ! wp_next_scheduled( 'schr_prepare_current' ) ) {
					wp_schedule_single_event( time() + 1, 'schr_prepare_current' );
				}
				return new WP_Error( 'schr_preparing', SCHR_I18n::text( static fn() => __( 'Current price list preparation is incomplete. Please try again shortly.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}
			$stat = self::csv_io( static fn() => fstat( $stream ) );
			$hash = self::csv_io( static fn() => hash_file( 'sha256', $path . '.rows' ) );
			if ( ! is_array( $stat ) || $stat['size'] !== $state['length'] || ! is_string( $hash ) || ! hash_equals( (string) ( $state['hash'] ?? '' ), $hash ) ) {
				self::derivative_reset( $path, $epoch );
				return self::feed_error( 'derivative_integrity' );
			}
			$state['path'] = $path . '.rows';
			$state['day']  = wp_date( 'Y-m-d', time(), wp_timezone() );
			if ( self::derivative_checkpoint( $folder . '/complete.json', $state ) ) {
				self::derivative_cleanup( $folder, $path );
			}
			return $state;
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Current catalog preparation failed; prior checkpoint retained.' );
			return self::feed_error( 'derivative_failed' );
		} finally {
			if ( is_resource( $stream ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned stream on all exits.
				self::csv_io( static fn() => fclose( $stream ) );
			}
			self::release_feed_lock( $lock );
		}
	}

	/** Reconciles price history in bounded, idempotent batches.
	 *
	 * @return bool|WP_Error True only after all managed rows have been reconciled.
	 */
	public static function prepare_history(): bool|WP_Error {
		if ( ! self::acquire_current_reader() ) {
			return self::feed_error( 'busy' );
		}
		$folder = self::derivative_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$lock = self::feed_lock( $folder . '/history.lock', LOCK_EX );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$day   = wp_date( 'Y-m-d', time(), wp_timezone() );
			$path  = $folder . '/history-' . $day . '.json';
			$state = self::derivative_read( $path );
			if ( ! $state ) {
				// Revoke derived feeds before daily history can change a row's reference.
				self::invalidate_feed_cache();
				$state = array(
					'cursor'   => array(),
					'complete' => false,
				);
				if ( ! self::derivative_checkpoint( $path, $state ) ) {
					return self::feed_error( 'history_checkpoint' );
				}
			}
			if ( ! $state['complete'] ) {
				$started = microtime( true );
				do {
					$state['cursor'] = SCHR_Data::export_chunk(
						(array) $state['cursor'],
						static function ( WC_Product $product ): bool {
							SCHR_Price_History::reconcile_product( $product );
							return true;
						}
					);
				} while ( empty( $state['cursor']['done'] ) && microtime( true ) - $started < 3.0 );
				$state['complete'] = ! empty( $state['cursor']['done'] );
				if ( ! self::derivative_checkpoint( $path, $state ) ) {
					return self::feed_error( 'history_checkpoint' );
				}
			}
			if ( ! $state['complete'] ) {
				if ( ! wp_next_scheduled( 'schr_prepare_history' ) ) {
					wp_schedule_single_event( time() + 1, 'schr_prepare_history' );
				}
				return new WP_Error( 'schr_history_preparing', SCHR_I18n::text( static fn() => __( 'Price history reconciliation is still in progress.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}
			return true;
		} catch ( Throwable $error ) {
			return self::feed_error( 'history_failed' );
		} finally {
			self::release_feed_lock( $lock );
		}
	}

	/** Continues history preparation and retries archive reconciliation after completion. */
	public static function history_background(): void {
		if ( true === self::prepare_history() ) {
			update_option( 'schr_price_history_seeded_v1', time(), false );
			SCHR_Scheduler::run( 'retry' );
		}
	}

	/** Resumes preparation; scheduler records success only after archive commit. */
	public static function prepare_background(): void {
		$prepared = self::prepare_current_rows();
		if ( ! is_wp_error( $prepared ) ) {
			SCHR_Scheduler::run( 'retry' );
		}
	}

	/** Replays only a complete current derivative with bounded memory.
	 *
	 * @param string   $kind Item kind.
	 * @param callable $callback Normalized row consumer.
	 * @return bool
	 */
	private static function walk_export_rows( string $kind, callable $callback ): bool {
		$prepared = self::prepare_current_rows();
		if ( is_wp_error( $prepared ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream one row at a time from a complete private derivative.
		$stream = self::csv_io( static fn() => fopen( $prepared['path'], 'rb' ) );
		if ( ! $stream ) {
			return false;
		}
		try {
			while ( true ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- Bounded JSONL record reader.
				$line = self::csv_io( static fn() => fgets( $stream ) );
				if ( false === $line ) {
					return feof( $stream ) && self::feed_state() === $prepared['epoch'];
				}
				$row = json_decode( $line, true );
				if ( is_array( $row ) && SCHR_Legal::exception( $row['list_exception'] ?? '' ) ) {
					continue; }
				if ( ! is_array( $row ) || ( $row['item_kind'] === $kind && false === $callback( $row ) ) ) {
					return false;
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned reader.
			self::csv_io( static fn() => fclose( $stream ) );
		}
	}

	/** Summarizes the current public derivative without hydrating the catalog again.
	 *
	 * @return array|null Public-scope totals, or null while preparation is incomplete.
	 */
	public static function current_public_summary(): ?array {
		$summary = array(
			'total'   => 0,
			'ready'   => 0,
			'review'  => 0,
			'product' => 0,
			'service' => 0,
		);
		foreach ( array( 'product', 'service' ) as $kind ) {
			$complete = self::walk_export_rows(
				$kind,
				static function ( array $row ) use ( &$summary, $kind ): bool {
					++$summary['total'];
					++$summary[ $kind ];
					++$summary[ empty( $row['validation'] ) ? 'ready' : 'review' ];
					return true;
				}
			);
			if ( ! $complete ) {
				return null;
			}
		}
		return $summary;
	}

	/**
	 * Snapshot mutex owned by this PHP process; its persistent file is never deleted.
	 *
	 * @var resource|null
	 */
	private static $snapshot_lock_handle = null;

	/**
	 * Identity of the operation owning the snapshot mutex.
	 *
	 * @var string
	 */
	private static string $snapshot_lock_owner = '';

	/**
	 * Safe diagnostic for a failed lock setup, distinct from contention.
	 *
	 * @var string
	 */
	private static string $snapshot_lock_error = '';

	/**
	 * Registers exporter and snapshot hooks.
	 */
	public static function init(): void {
		add_action( 'schr_prepare_history', array( __CLASS__, 'history_background' ) );
		add_action( 'schr_prepare_current', array( __CLASS__, 'prepare_background' ) );
		add_action( 'schr_daily_snapshot', array( __CLASS__, 'daily_snapshot' ) );
		add_action( 'schr_queued_snapshot', array( __CLASS__, 'queued_snapshot' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'publication_changed' ), 10, 3 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_delete_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_delete_product_variation', array( __CLASS__, 'queue_snapshot' ) );
	}

	/**
	 * Reconcile visibility changes made outside WooCommerce's CRUD hooks.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Changed product or variation.
	 */
	public static function publication_changed( string $new_status, string $old_status, WP_Post $post ): void {
		if ( ! in_array( $post->post_type, array( 'product', 'product_variation' ), true )
			|| ( 'publish' === $new_status ) === ( 'publish' === $old_status ) ) {
			return;
		}
		self::after_direct_data_change( (int) $post->ID );
	}

	/**
	 * Generates the scheduled daily snapshot and schedules the next run.
	 */
	public static function daily_snapshot(): void {
		SCHR_Scheduler::run( 'daily' );
	}

	/**
	 * Generates a queued snapshot after a catalog change.
	 */
	public static function queued_snapshot(): void {
		SCHR_Scheduler::run( 'change' );
	}

	/**
	 * Invalidates feed caches and queues a delayed snapshot when enabled.
	 *
	 * @param int $product_id Changed product identity, zero means full reconciliation.
	 */
	public static function queue_snapshot( int $product_id = 0 ): void {
		self::invalidate_feed_cache( $product_id );
		self::schedule_queued_snapshot();
	}

	/**
	 * Invalidates plugin caches after direct metadata mutations.
	 *
	 * @param int $product_id Saved identity; zero retains full reconciliation.
	 *
	 * Import, rollback and bulk tools use save_meta_data(), which does not fire
	 * the WooCommerce product hooks used by the normal cache invalidators.
	 */
	public static function after_direct_data_change( int $product_id = 0 ): void {
		self::invalidate_feed_cache( $product_id );
		SCHR_Data::invalidate_count_cache();
		SCHR_Data::invalidate_validation_cache();
		SCHR_REST::invalidate_public_cache();
		self::schedule_queued_snapshot();
	}


	/**
	 * Gives derived current data and due automation priority over PRO steps.
	 * Never suppresses invalidation or treats an incomplete derivative as current.
	 * A caller yields without holding FREE locks when this returns false.
	 *
	 * @return bool Current data is complete and due automation has committed.
	 */
	public static function prepare_before_pro_step(): bool {
		$settings = SCHR_Plugin::get_settings();
		$due      = false;
		$ran      = false;
		$local    = current_datetime()->format( 'H:i' );
		if ( 'yes' === $settings['daily_snapshot_enabled'] ) {
			$due    = $local >= '06:20' && $local < '11:05';
			$events = array(
				array( 'schr_daily_snapshot', array() ),
				array( 'schr_queued_snapshot', array() ),
				array( 'schr_retry_snapshot', array() ),
			);
			foreach ( array( '07:00', '07:30', '07:50', '10:30', '10:50' ) as $slot ) {
				$events[] = array( 'schr_verify_snapshot', array( $slot ) );
			}
			foreach ( $events as $event ) {
				list( $hook, $args ) = $event;
				$next                = wp_next_scheduled( $hook, $args );
				if ( $next && $next <= time() ) {
					$due = true;
					// Claim the exact due event like WP-Cron before its callback.
					// Leaving it overdue would re-archive every following Bulk batch.
					$removed = wp_unschedule_event( $next, $hook, $args, true );
					if ( true !== $removed ) {
						return false;
					}
					if ( 'schr_verify_snapshot' === $hook ) {
						do_action( 'schr_verify_snapshot', $args[0] );
					} elseif ( 'schr_daily_snapshot' === $hook ) {
						do_action( 'schr_daily_snapshot' );
					} elseif ( 'schr_queued_snapshot' === $hook ) {
						do_action( 'schr_queued_snapshot' );
					} elseif ( 'schr_retry_snapshot' === $hook ) {
						do_action( 'schr_retry_snapshot' );
					}
					$ran = true;
				}
			}
		}
		if ( $due ) {
			if ( ! $ran ) {
				SCHR_Scheduler::run( 'verification' );
			}
			if ( ! self::confirmed_current() ) {
				return false;
			}
		}
		if ( is_wp_error( self::prepare_current_rows() ) ) {
			return false;
		}
		// Reserve the morning window after progressing FREE work, not before it.
		return ! ( $local >= '06:20' && $local < '11:05' );
	}

	/**
	 * Queues a delayed snapshot when change-triggered snapshots are enabled.
	 */
	private static function schedule_queued_snapshot(): void {
		$settings = SCHR_Plugin::get_settings();
		$local    = current_datetime();
		$morning  = $local->format( 'H:i' ) >= '06:00' && $local->format( 'H:i' ) < '11:00';
		if ( 'yes' !== $settings['generate_on_product_save'] && ! ( $morning && 'yes' === $settings['daily_snapshot_enabled'] ) ) {
			return;
		}
		// Near the morning deadline, signal immediately rather than crossing 11:00.
		$delay = $morning ? 0 : 60;
		$run   = time() + $delay;
		$next  = wp_next_scheduled( 'schr_queued_snapshot' );
		if ( $next && $next > $run ) {
			wp_clear_scheduled_hook( 'schr_queued_snapshot' );
			$next = false;
		}
		if ( ! $next ) {
			wp_schedule_single_event( $run, 'schr_queued_snapshot' );
		}
	}

	/**
	 * Normalizes an item kind to product or service.
	 *
	 * @param string $kind Requested item kind.
	 *
	 * @return string
	 */
	public static function normalize_kind( string $kind ): string {
		return 'service' === $kind ? 'service' : 'product';
	}

	/**
	 * Returns the public slug for an item kind.
	 *
	 * @param string $kind Requested item kind.
	 *
	 * @return string
	 */
	public static function kind_slug( string $kind ): string {
		return 'service' === self::normalize_kind( $kind ) ? 'usluge' : 'proizvodi';
	}

	/**
	 * Returns exported product and service counts.
	 *
	 * @return array
	 */
	public static function kind_counts(): array {
		return SCHR_Data::export_kind_counts();
	}

	/**
	 * Returns normalized catalog rows for a requested item kind.
	 *
	 * @param string $kind Optional item kind.
	 *
	 * @return array
	 */
	public static function catalog_rows( string $kind = '' ): array {
		$rows = array();
		if ( in_array( $kind, array( 'product', 'service' ), true ) ) {
			SCHR_Data::walk_export_items_by_kind(
				$kind,
				static function ( WC_Product $product ) use ( &$rows ) {
					$rows[] = SCHR_Data::row_from_product( $product );
					return true;
				}
			);
			return $rows;
		}

		// Backward-compatible internal helper. Public CSV/XML feeds always pass a kind.
		SCHR_Data::walk_export_products(
			static function ( WC_Product $product ) use ( &$rows ) {
				$rows[] = SCHR_Data::row_from_product( $product );
				return true;
			}
		);
		return $rows;
	}

	/**
	 * Returns CSV headers for a product or service price list.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return array
	 */

	/** NN 132/2026 ordered row; original public_row() remains available for integrations.
	 *
	 * @param array  $row Row.
	 * @param string $kind Kind.
	 */
	public static function statutory_row( array $row, string $kind ): array {
		return SCHR_Legal::row(
			array(
				'naziv'                    => $row['name'] ?? '',
				'sifra'                    => $row['sku'] ?? '',
				'marka'                    => $row['brand'] ?? '',
				'neto_kolicina'            => $row['net_quantity'] ?? '',
				'jedinica_mjere'           => $row['unit'] ?? '',
				'maloprodajna_cijena'      => $row['retail_price'] ?? '',
				'posebni_oblik_prodaje'    => $row['special_sale'] ?? 'NE',
				'cijena_za_jedinicu_mjere' => $row['unit_price'] ?? '',
				'barkod'                   => $row['barcode'] ?? '',
				'ean_barkod'               => $row['ean_barcode'] ?? '',
				'bazna_cijena'             => SCHR_Legal::exception( $row['base_exception'] ?? '' ) ? '' : ( $row['anchor_price'] ?? '' ),
			),
			$kind
		);
	}

	/** Csv headers.
	 *
	 * @param string $kind Kind.
	 */
	private static function csv_headers( string $kind ): array {
		return SCHR_Legal::columns( self::normalize_kind( $kind ) );
	}

	/**
	 * Maps an internal row to the public machine-readable schema.
	 *
	 * @param array  $r    Internal catalog row.
	 * @param string $kind Item kind.
	 *
	 * @return array
	 */
	public static function public_row( array $r, string $kind ): array {
		$kind = self::normalize_kind( $kind );
		if ( 'service' === $kind ) {
			return array(
				'naziv'                         => (string) $r['name'],
				'maloprodajna_cijena'           => (string) $r['retail_price'],
				'price_state'                   => (string) ( $r['price_state'] ?? ( '' === $r['retail_price'] ? 'missing' : 'fixed' ) ),
				'posebni_oblik_prodaje'         => (string) $r['special_sale'],
				'naziv_posebnog_oblika_prodaje' => (string) $r['special_sale_name'],
				'sidrena_cijena'                => (string) $r['anchor_price'],
			);
		}

		$availability = 'nedostupno' === (string) $r['availability'] ? 'nedostupan' : 'dostupan';
		return array(
			'naziv'                         => (string) $r['name'],
			'sifra'                         => (string) $r['sku'],
			'marka'                         => (string) $r['brand'],
			'jedinica_mjere'                => (string) $r['unit'],
			'cijena_za_jedinicu_mjere'      => (string) $r['unit_price'],
			'maloprodajna_cijena'           => (string) $r['retail_price'],
			'price_state'                   => (string) ( $r['price_state'] ?? ( '' === $r['retail_price'] ? 'missing' : 'fixed' ) ),
			'posebni_oblik_prodaje'         => (string) $r['special_sale'],
			'naziv_posebnog_oblika_prodaje' => (string) $r['special_sale_name'],
			'sidrena_cijena'                => (string) $r['anchor_price'],
			'barkod'                        => (string) $r['barcode'],
			'dostupnost'                    => $availability,
		);
	}

	/**
	 * Returns an ordered CSV row for the requested item kind.
	 *
	 * @param array  $r    Internal catalog row.
	 * @param string $kind Item kind.
	 *
	 * @return array
	 */
	private static function csv_row( array $r, string $kind ): array {
		$row = self::statutory_row( $r, $kind );
		foreach ( self::csv_text_keys() as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$row[ $key ] = self::csv_safe_text_cell( $row[ $key ] );
			}
		}
		return array_values( $row );
	}

	/**
	 * Returns textual public columns; numeric prices are deliberately excluded.
	 *
	 * @return string[]
	 */
	private static function csv_text_keys(): array {
		return array( 'naziv', 'sifra', 'marka', 'jedinica_mjere', 'posebni_oblik_prodaje', 'naziv_posebnog_oblika_prodaje', 'barkod', 'dostupnost', 'neto_kolicina', 'ean_barkod' );
	}

	/**
	 * Encodes spreadsheet-sensitive text, or decodes our versioned CSV cache.
	 *
	 * Every original leading zero-width space is escaped, making decoding
	 * unambiguous. Decode only text written with this codec, never legacy CSV.
	 *
	 * @param string $value  Text cell.
	 * @param bool   $decode Whether to decode a cell from our versioned cache.
	 * @return string
	 */
	private static function csv_safe_text_cell( string $value, bool $decode = false ): string {
		$guard = "\u{200B}";
		if ( $decode ) {
			return str_starts_with( $value, $guard ) ? substr( $value, strlen( $guard ) ) : $value;
		}
		if ( str_starts_with( $value, $guard ) || preg_match( '/^[\x00-\x20]*[=+\-@＝＋－＠]/u', $value ) ) {
			return $guard . $value;
		}
		return $value;
	}

	/**
	 * Writes a CSV price list to an open local or PHP stream.
	 *
	 * @param resource $fh   Writable stream handle.
	 * @param string   $kind Item kind.
	 *
	 * @return bool
	 */
	public static function write_csv_to_handle( $fh, string $kind = 'product' ): bool {
		if ( ! is_resource( $fh ) ) {
			return false; }
		$kind = self::normalize_kind( $kind );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing to an already opened local/php:// CSV stream.
		if ( 3 !== self::csv_io( static fn() => fwrite( $fh, "\xEF\xBB\xBF" ) ) ) {
			return false;
		}
		if ( ! self::write_csv_record( $fh, self::csv_headers( $kind ) ) ) {
			return false;
		}
		$ok       = true;
		$complete = self::walk_export_rows(
			$kind,
			static function ( array $row ) use ( $fh, $kind, &$ok ) {
				$ok = self::write_csv_record( $fh, self::csv_row( $row, $kind ) );
				return $ok;
			}
		);
		return $ok && $complete && self::csv_io( static fn() => fflush( $fh ) );
	}

	/**
	 * Runs one CSV I/O operation without leaking warnings into the response.
	 *
	 * The previous handler is restored even when the operation throws.
	 * WooCommerce receives the warning through its existing server-side logger.
	 *
	 * @template T
	 * @param callable(): T $operation Local I/O operation.
	 * @return T
	 */
	private static function csv_io( callable $operation ) {
		$message = '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Collect one bounded I/O diagnostic; finally restores the previous handler before logging.
		set_error_handler(
			static function ( int $severity, string $diagnostic ) use ( &$message ): bool {
				if ( '' === $message ) {
					$message = substr( $diagnostic, 0, 2048 );
				}
				return true;
			},
			E_WARNING | E_NOTICE
		);
		try {
			return $operation();
		} finally {
			restore_error_handler();
			if ( '' !== $message ) {
				self::log_csv_diagnostic( $message );
			}
		}
	}

	/**
	 * Attempts logging without allowing logger failures to affect CSV I/O.
	 *
	 * @param string $message Bounded diagnostic collected outside the logger.
	 */
	private static function log_csv_diagnostic( string $message ): void {
		static $logging = false;
		if ( $logging || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$logging = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Best-effort logger warnings must not enter the response; finally restores the previous handler.
		set_error_handler( static fn() => true, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE );
		try {
			wc_get_logger()->error( $message, array( 'source' => 'sidrena-cijena-hr' ) );
		} catch ( Throwable $error ) {
			// Do not retry a failed logger or replace the original I/O result/exception.
			return;
		} finally {
			restore_error_handler();
			$logging = false;
		}
	}

	/**
	 * Writes one complete CSV record, rejecting short writes.
	 *
	 * @param resource $fh     Destination stream.
	 * @param array    $fields CSV fields.
	 * @return bool
	 */
	private static function write_csv_record( $fh, array $fields ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$row = self::csv_io( static fn() => fopen( 'php://memory', 'w+' ) );
		if ( ! $row ) {
			return false;
		}
		$length = self::csv_io( static fn() => fputcsv( $row, $fields, ';', '"', '' ) );
		$line   = false !== $length && self::csv_io( static fn() => rewind( $row ) ) ? self::csv_io( static fn() => stream_get_contents( $row ) ) : false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$closed = self::csv_io( static fn() => fclose( $row ) );
		if ( ! $closed || ! is_string( $line ) || strlen( $line ) !== $length ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		return self::csv_io( static fn() => fwrite( $fh, $line ) ) === $length;
	}

	/**
	 * Builds a CSV price list in a temporary PHP stream.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	public static function csv_string( string $kind = 'product' ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is a local PHP stream, not a remote URI.
		$fh = self::csv_io( static fn() => fopen( 'php://temp/maxmemory:5242880', 'w+' ) );
		if ( ! $fh ) {
			return ''; }
		$ok       = self::write_csv_to_handle( $fh, $kind );
		$stat     = $ok ? self::csv_io( static fn() => fstat( $fh ) ) : false;
		$contents = $ok && self::csv_io( static fn() => rewind( $fh ) ) ? self::csv_io( static fn() => stream_get_contents( $fh ) ) : false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a local/php:// stream opened by this class.
		$closed = self::csv_io( static fn() => fclose( $fh ) );
		return $closed && false !== $stat && is_string( $contents ) && strlen( $contents ) === $stat['size'] ? $contents : '';
	}

	/**
	 * Builds the complete public XML price-list payload in memory.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	private static function build_xml_string( string $kind = 'product' ): string {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Owned spool; legacy callers explicitly request the final string.
		$fh = self::csv_io( static fn() => fopen( 'php://temp/maxmemory:1048576', 'w+b' ) );
		if ( ! $fh ) {
			return ''; }
		try {
			if ( ! self::write_xml_to_handle( $fh, $kind ) || ! self::csv_io( static fn() => rewind( $fh ) ) ) {
				return ''; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_get_contents -- Compatibility string API only; HTTP/archive generation stays bounded.
			$payload = self::csv_io( static fn() => stream_get_contents( $fh ) );
			return is_string( $payload ) ? $payload : '';
		} finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Owned spool closure.
			self::csv_io( static fn() => fclose( $fh ) );
		}
	}

	/**
	 * Write XML one row at a time to a checked unpublished spool.
	 *
	 * @param resource $fh Writable stream.
	 * @param string   $kind Requested item kind.
	 * @return bool
	 */
	public static function write_xml_to_handle( $fh, string $kind = 'product' ): bool {
		if ( ! is_resource( $fh ) ) {
			return false; }
		$kind  = self::normalize_kind( $kind );
		$write = static function ( string $bytes ) use ( $fh ): bool {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Exact byte counts are required before integrity validation.
			return self::csv_io( static fn() => fwrite( $fh, $bytes ) ) === strlen( $bytes );
		};
		$e     = static fn( $value ): string => htmlspecialchars( (string) $value, ENT_XML1 | ENT_COMPAT, 'UTF-8' );
		$head  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<cjenik tip="' . $e( self::kind_slug( $kind ) ) . '" generirano="' . $e( current_datetime()->format( DATE_ATOM ) ) . '" valuta="' . $e( get_woocommerce_currency() ) . '">' . "\n";
		if ( ! $write( $head ) ) {
			return false; }
		$complete = self::walk_export_rows(
			$kind,
			static function ( array $row ) use ( $kind, $write, $e ): bool {
				$tag  = 'service' === $kind ? 'usluga' : 'proizvod';
				$part = '  <' . $tag . '>' . "\n";
				foreach ( self::statutory_row( $row, $kind ) as $key => $value ) {
					$xml_key = 'naziv' === $key ? ( 'service' === $kind ? 'naziv_usluge' : 'naziv_proizvoda' ) : $key;
					$part   .= '    <' . $xml_key . '>' . $e( $value ) . '</' . $xml_key . '>' . "\n";
				}
				return $write( $part . '  </' . $tag . '>' . "\n" );
			}
		);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush -- Flush the complete spool before validation/publish.
		return $complete && $write( '</cjenik>' . "\n" ) && self::csv_io( static fn() => fflush( $fh ) );
	}

	/**
	 * Writes an XML payload to a validated local file through WordPress Filesystem.
	 *
	 * @param string $path Local destination path.
	 * @param string $kind Item kind.
	 *
	 * @return bool
	 */
	private static function write_xml_to_file( string $path, string $kind = 'product' ): bool {
		if ( '' === $path || wp_is_stream( $path ) ) {
			return false; }
		$filesystem = self::filesystem();
		$mode       = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		if ( ! $filesystem || ! $filesystem->put_contents( $path, '', $mode ) ) {
			return false; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Owned unpublished candidate under uploads, just like CSV; never served as complete before validation.
		$fh = self::csv_io( static fn() => fopen( $path, 'wb' ) );
		if ( ! $fh ) {
			return false; }
		$ok = self::write_xml_to_handle( $fh, $kind );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Check candidate closure before atomic commit.
		return self::csv_io( static fn() => fclose( $fh ) ) && $ok;
	}

	/**
	 * Returns the public XML price-list payload.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	public static function xml_string( string $kind = 'product' ): string {
		return self::build_xml_string( $kind );
	}

	/**
	 * Streams the current CSV price list to the HTTP response.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return bool Whether preparation and transmission completed.
	 */
	public static function stream_csv( string $kind = 'product' ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$fh = self::csv_io( static fn() => fopen( 'php://temp/maxmemory:5242880', 'w+' ) );
		if ( ! $fh ) {
			return false;
		}
		if ( ! self::write_csv_to_handle( $fh, $kind ) || ! self::csv_io( static fn() => rewind( $fh ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
			self::csv_io( static fn() => fclose( $fh ) );
			return false;
		}
		$stat = self::csv_io( static fn() => fstat( $fh ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$out = self::csv_io( static fn() => fopen( 'php://output', 'w' ) );
		if ( false === $stat || ! $out ) {
			if ( $out ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
				self::csv_io( static fn() => fclose( $out ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
			self::csv_io( static fn() => fclose( $fh ) );
			return false;
		}
		$copied = self::csv_io( static fn() => stream_copy_to_stream( $fh, $out ) );
		$flush  = self::csv_io( static fn() => fflush( $out ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$closed = self::csv_io( static fn() => fclose( $out ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local CSV streams require PHP resource I/O, which WP_Filesystem does not expose.
		$source_closed = self::csv_io( static fn() => fclose( $fh ) );
		return $copied === $stat['size'] && $flush && $closed && $source_closed;
	}

	/**
	 * Streams the current XML price list to the HTTP response.
	 *
	 * @param string $kind Item kind.
	 */
	public static function stream_xml( string $kind = 'product' ): void {
		// XML values are escaped while the payload is built above; output must remain raw XML.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- xml_string() returns a complete machine-readable XML document with escaped values.
		echo self::xml_string( $kind );
	}

	/**
	 * Reads one paginated REST page from the local canonical CSV cache.
	 *
	 * @param string $kind     Item kind.
	 * @param int    $page     Page number.
	 * @param int    $per_page Items per page.
	 *
	 * @return array|WP_Error
	 */
	public static function cached_public_page( string $kind, int $page, int $per_page ): array|WP_Error {
		$kind     = self::normalize_kind( $kind );
		$page     = max( 1, $page );
		$per_page = max( 1, min( 200, $per_page ) );
		$epoch    = self::public_feed_epoch();
		if ( is_wp_error( $epoch ) ) {
			return $epoch;
		}
		$offset = ( $page - 1 ) * $per_page;
		$total  = 0;
		$items  = array();
		// Read the prepared internal rows, preserving every legacy REST field.
		$complete = self::walk_export_rows(
			$kind,
			static function ( array $row ) use ( $kind, $offset, $per_page, &$total, &$items ) {
				if ( $total >= $offset && count( $items ) < $per_page ) {
					$items[] = self::public_row( $row, $kind );
				}
				++$total;
				return true;
			}
		);
		$after    = self::public_feed_epoch();
		if ( ! $complete || is_wp_error( $after ) || $after !== $epoch ) {
			return self::feed_error( 'epoch_changed' );
		}
		return array(
			'total' => $total,
			'items' => $items,
		);
	}

	/**
	 * Streams a complete, epoch-checked cache or protected fallback.
	 *
	 * @param string $format Feed format.
	 * @param string $kind Item kind.
	 * @return bool|WP_Error Transmission result.
	 */
	public static function stream_cached_feed( string $format, string $kind ): bool|WP_Error {
		$format = in_array( $format, array( 'csv', 'xml' ), true ) ? $format : 'csv';
		$feed   = self::ensure_feed_cache( $format, self::normalize_kind( $kind ) );
		if ( is_wp_error( $feed ) ) {
			return $feed;
		}
		$result = self::feed_error( 'generation_failed' );
		try {
			$fh    = $feed['stream'];
			$stat  = self::csv_io( static fn() => fstat( $fh ) );
			$epoch = self::public_feed_epoch();
			if ( is_wp_error( $epoch ) ) {
				$result = $epoch;
			} elseif ( $epoch !== $feed['epoch'] ) {
				$result = self::feed_error( 'epoch_changed' );
			} elseif ( false !== $stat ) {
				$sent   = self::csv_io( static fn() => fpassthru( $fh ) );
				$result = $sent === $stat['size'] ? true : self::feed_error( 'generation_failed' );
			}
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Public feed transmission failed.' );
		} finally {
			if ( ! self::close_feed( $feed ) && ! is_wp_error( $result ) ) {
				$result = self::feed_error( 'generation_failed' );
			}
		}
		return $result;
	}

	/**
	 * Returns a public error without internal I/O diagnostics.
	 *
	 * @param string $reason Failure category.
	 * @return WP_Error
	 */
	private static function feed_error( string $reason ): WP_Error {
		return new WP_Error( 'schr_feed_' . $reason, SCHR_I18n::text( static fn() => __( 'The price list is temporarily unavailable. Please try again.', 'web-studio-sime-sidrena-cijena-hr' ) ), array( 'status' => 503 ) );
	}

	/** Keeps coordination writable when only the cache subdirectory fails. */
	private static function feed_control_folder(): string|WP_Error {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return self::feed_error( 'state_io' );
		}
		$folder = trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr/feed-control';
		if ( ! self::csv_io( static fn() => wp_mkdir_p( $folder ) ) ) {
			return self::feed_error( 'state_io' );
		}
		self::csv_io( static fn() => self::protect_directory( dirname( $folder ) ) );
		self::csv_io( static fn() => self::protect_directory( $folder ) );
		return $folder;
	}

	/**
	 * Acquires a nonblocking lock on a persistent inode.
	 *
	 * @param string $path Local lock path.
	 * @param int    $mode Shared or exclusive lock mode.
	 * @return resource|WP_Error
	 */
	private static function feed_lock( string $path, int $mode ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
		$fh = self::csv_io( static fn() => fopen( $path, 'c+' ) );
		if ( ! $fh ) {
			return self::feed_error( 'lock_io' );
		}
		$blocked = 0;
		$ok      = self::csv_io(
			static function () use ( $fh, $mode, &$blocked ) {
				return flock( $fh, $mode | LOCK_NB, $blocked );
			}
		);
		if ( ! $ok ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
			self::csv_io( static fn() => fclose( $fh ) );
			return self::feed_error( $blocked ? 'busy' : 'lock_io' );
		}
		return $fh;
	}

	/**
	 * Attempts both unlock and close without masking the primary failure.
	 *
	 * @param resource $lock Lock owned by this process.
	 */
	private static function release_feed_lock( $lock ): void {
		try {
			self::csv_io( static fn() => flock( $lock, LOCK_UN ) );
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Feed lock release failed; attempting handle close.' );
		} finally {
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
				self::csv_io( static fn() => fclose( $lock ) );
			} catch ( Throwable $error ) {
				self::log_csv_diagnostic( 'Feed lock handle could not be closed.' );
			}
		}
	}

	/** Reads authoritative state; WordPress's request-local option cache is bypassed. */
	private static function read_feed_epoch(): string|WP_Error {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the authoritative epoch without request-local cache; get_option can retain a retired epoch.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'schr_feed_epoch' ) );
			if ( '' !== $wpdb->last_error ) {
				return self::feed_error( 'state_io' );
			}
			return is_string( $value ) && preg_match( '/^[a-f0-9-]{36}$/D', $value ) ? $value : '';
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Persists a unique epoch; only state-lock owners may subsequently remove intents. */
	private static function rotate_feed_epoch(): string|WP_Error {
		global $wpdb;
		$epoch    = wp_generate_uuid4();
		$previous = $wpdb->suppress_errors( true );
		try {
			$retired = self::read_feed_epoch();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic epoch upsert requires uncached SQL; update_option compares cached state before writing.
			$written = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no'), (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
					'schr_feed_epoch',
					$epoch,
					'schr_feed_epoch_published',
					$epoch . ':' . time()
				)
			);
			if ( false === $written || self::read_feed_epoch() !== $epoch ) {
				return self::feed_error( 'state_io' );
			}
			wp_cache_delete( 'schr_feed_epoch_published', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			// Best-effort cleanup of only the four files of the retired epoch.
			if ( is_string( $retired ) && '' !== $retired && $retired !== $epoch ) {
				foreach ( array( 'product', 'service' ) as $kind ) {
					foreach ( array( 'csv', 'xml' ) as $format ) {
						$path = self::feed_cache_file( $format, $kind, $retired );
						if ( '' !== $path && is_file( $path ) ) {
							self::csv_io( static fn() => wp_delete_file( $path ) );
						}
					}
				}
			}
			return $epoch;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Locate a catalog version's publication time independently of its archive write time.
	 *
	 * @param string|WP_Error $epoch Requested catalog version.
	 */
	private static function publication_time( string|WP_Error $epoch ): DateTimeImmutable {
		if ( is_string( $epoch ) && '' !== $epoch ) {
			wp_cache_delete( 'schr_feed_epoch_published', 'options' );
			$published = (string) get_option( 'schr_feed_epoch_published', '' );
			if ( str_starts_with( $published, $epoch . ':' ) ) {
				$stamp = absint( substr( $published, strlen( $epoch ) + 1 ) );
				if ( $stamp ) {
					return current_datetime()->setTimestamp( $stamp );
				}
			}
		}
		return current_datetime();
	}

	/**
	 * Resolves durable invalidation intents under a separate, short state lock.
	 * Marker contents/age are irrelevant. Only this lock authorizes resolution.
	 * $force is used after a product mutation, even if another process helped first.
	 *
	 * @param bool $force Whether to require a new epoch after a mutation.
	 * @return string|WP_Error
	 */
	private static function feed_state( bool $force = false ): string|WP_Error {
		$folder = self::feed_control_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$lock = self::feed_lock( $folder . '/state.lock', LOCK_SH );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$pending = self::csv_io( static fn() => glob( $folder . '/pending-*' ) );
			$epoch   = self::read_feed_epoch();
			if ( false === $pending || is_wp_error( $epoch ) ) {
				return self::feed_error( 'state_io' );
			}
			if ( ! $force && empty( $pending ) && '' !== $epoch ) {
				return $epoch;
			}
		} finally {
			self::release_feed_lock( $lock );
		}
		// No lock upgrade while retaining SH: avoid a two-reader upgrade deadlock.
		$lock = self::feed_lock( $folder . '/state.lock', LOCK_EX );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$pending = self::csv_io( static fn() => glob( $folder . '/pending-*' ) );
			$epoch   = self::read_feed_epoch();
			if ( false === $pending || is_wp_error( $epoch ) ) {
				return self::feed_error( 'state_io' );
			}
			if ( $force || ! empty( $pending ) || '' === $epoch ) {
				$previous_epoch = $epoch;
				$changed_ids    = array();
				$full           = empty( $pending );
				foreach ( $pending as $intent ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Small captured intent, never trusted unless its positive ID is valid.
					$payload = self::csv_io( static fn() => file_get_contents( $intent ) );
					$change  = is_string( $payload ) ? json_decode( $payload, true ) : null;
					$id      = is_array( $change ) ? absint( $change['id'] ?? 0 ) : 0;
					$full    = $full || ! $id;
					if ( $id ) {
						$changed_ids[] = $id;
					}
				}
				$epoch = self::rotate_feed_epoch();
				if ( is_wp_error( $epoch ) ) {
					return $epoch;
				}
				$private = self::derivative_folder();
				if ( ! is_wp_error( $private ) ) {
					self::derivative_checkpoint(
						$private . '/lineage-' . hash( 'sha256', $epoch ) . '.json',
						array(
							'previous' => $previous_epoch,
							'ids'      => array_values( array_unique( $changed_ids ) ),
							'full'     => $full,
						)
					);
				}
				foreach ( $pending as $marker ) {
					// Only the captured intents are covered by this confirmed rotation.
					self::csv_io( static fn() => wp_delete_file( $marker ) );
					clearstatcache( true, $marker );
					if ( file_exists( $marker ) ) {
						return self::feed_error( 'state_io' );
					}
				}
			}
			$remaining = self::csv_io( static fn() => glob( $folder . '/pending-*' ) );
			return false === $remaining || ! empty( $remaining ) ? self::feed_error( 'busy' ) : $epoch;
		} finally {
			self::release_feed_lock( $lock );
		}
	}

	/** Pins this request; never relabel already loaded products with a new epoch. */
	public static function public_feed_epoch(): string|WP_Error {
		static $initial = null;
		$epoch          = self::feed_state();
		if ( is_wp_error( $epoch ) ) {
			return $epoch;
		}
		if ( null === $initial ) {
			$initial = $epoch;
		}
		return $initial === $epoch ? $epoch : self::feed_error( 'epoch_changed' );
	}

	/**
	 * Records an intent before attempting the nonblocking state transition.
	 *
	 * @param int $product_id Known changed identity, zero means full reconciliation.
	 */
	public static function invalidate_feed_cache( int $product_id = 0 ): void {
		$folder = self::feed_control_folder();
		if ( is_wp_error( $folder ) ) {
			// No filesystem journal: attempt an atomic revocation directly in the DB.
			if ( is_wp_error( self::rotate_feed_epoch() ) ) {
				self::log_csv_diagnostic( 'Feed invalidation could not persist either intent or epoch.' );
			}
			return;
		}
		$marker = $folder . '/pending-' . wp_generate_uuid4();
		// Empty, partial or unknown intents always force full reconciliation.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The local recovery journal must share the flock filesystem; even an empty partial local file is an intent.
		self::csv_io( static fn() => file_put_contents( $marker, wp_json_encode( array( 'id' => $product_id ) ) ) );
		clearstatcache( true, $marker );
		if ( ! file_exists( $marker ) ) {
			// No durable intent to recover: revoke directly, without waiting for a lock.
			if ( is_wp_error( self::rotate_feed_epoch() ) ) {
				self::log_csv_diagnostic( 'Feed invalidation could not persist either intent or epoch.' );
			}
			return;
		}
		$result = self::feed_state( true );
		if ( is_wp_error( $result ) ) {
			self::log_csv_diagnostic( 'Feed invalidation deferred: ' . $result->get_error_code() );
		}
	}

	/**
	 * Builds a cache path belonging only to the supplied epoch.
	 *
	 * @param string $format Feed format.
	 * @param string $kind Item kind.
	 * @param string $epoch Confirmed epoch.
	 * @return string
	 */
	private static function feed_cache_file( string $format, string $kind, string $epoch ): string {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return '';
		}
		$folder = trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr/cache';
		// Separate encoded CSV from legacy raw cells; keep XML and epoch semantics.
		$codec = '-nn132-v2';
		return trailingslashit( $folder ) . 'current-' . self::kind_slug( $kind ) . '-' . $epoch . $codec . '.' . $format;
	}

	/**
	 * Opens a complete published cache without a generation lock.
	 *
	 * @param string $path Local cache path.
	 * @return resource|false
	 */
	private static function open_feed_cache( string $path ) {
		clearstatcache( true, $path );
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
		$fh = self::csv_io( static fn() => fopen( $path, 'rb' ) );
		if ( ! $fh ) {
			return false;
		}
		$stat = self::csv_io( static fn() => fstat( $fh ) );
		if ( false !== $stat && $stat['size'] > 0 && time() - $stat['mtime'] <= self::FEED_CACHE_MAX_AGE ) {
			return $fh;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
		self::csv_io( static fn() => fclose( $fh ) );
		return false;
	}

	/**
	 * Publishes a complete spool without deleting the previous destination first.
	 *
	 * @param resource $source Complete, verified spool; never rebuild for cache I/O failure.
	 * @param string   $path Local destination path.
	 * @param string   $epoch Confirmed generation epoch.
	 * @return bool|WP_Error False means cache I/O only; the spool remains usable.
	 */
	private static function publish_feed_cache( $source, string $path, string $epoch ): bool|WP_Error {
		if ( '' === $path || ! self::csv_io( static fn() => wp_mkdir_p( dirname( $path ) ) ) ) {
			return false;
		}
		self::csv_io( static fn() => self::protect_directory( dirname( $path ) ) );
		$tmp = $path . '.tmp-' . wp_generate_uuid4();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
		$out = self::csv_io( static fn() => fopen( $tmp, 'x+b' ) );
		if ( ! $out ) {
			return false;
		}
		try {
			$stat = self::csv_io( static fn() => fstat( $source ) );
			if ( false === $stat || ! self::csv_io( static fn() => rewind( $source ) ) ) {
				return self::feed_error( 'generation_failed' );
			}
			$copied  = self::csv_io( static fn() => stream_copy_to_stream( $source, $out ) );
			$flushed = self::csv_io( static fn() => fflush( $out ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
			$closed = self::csv_io( static fn() => fclose( $out ) );
			if ( $copied !== $stat['size'] || ! $flushed || ! $closed ) {
				return false;
			}
			$current = self::public_feed_epoch();
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( $current !== $epoch ) {
				return self::feed_error( 'epoch_changed' );
			}
			// Never delete the previous destination first, for either format.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic replacement must preserve the old cache on failure; WP_Filesystem move may delete it first.
			return self::csv_io( static fn() => rename( $tmp, $path ) );
		} finally {
			if ( is_resource( $out ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
				self::csv_io( static fn() => fclose( $out ) );
			}
			if ( file_exists( $tmp ) ) {
				self::csv_io( static fn() => wp_delete_file( $tmp ) );
			}
		}
	}

	/**
	 * Closes a prepared stream and always attempts generation-lock cleanup.
	 *
	 * @param array $feed Prepared stream and optional generation-lock ownership.
	 * @return bool Whether the stream was closed successfully.
	 */
	private static function close_feed( array $feed ): bool {
		$ok = false;
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
			$ok = self::csv_io( static fn() => fclose( $feed['stream'] ) );
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Feed stream close failed; attempting lock cleanup.' );
		} finally {
			if ( null !== $feed['lock'] ) {
				self::release_feed_lock( $feed['lock'] );
			}
		}
		return $ok;
	}

	/**
	 * Prepares a current feed with generation ownership only when necessary.
	 *
	 * @param string $format Feed format.
	 * @param string $kind Item kind.
	 * @return array{stream: resource, lock: resource|null, epoch: string, status: string}|WP_Error
	 * Status cache_io is a complete protected fallback, not failed generation.
	 */
	private static function ensure_feed_cache( string $format, string $kind ): array|WP_Error {
		$epoch = self::public_feed_epoch();
		if ( is_wp_error( $epoch ) ) {
			return $epoch;
		}
		$path = self::feed_cache_file( $format, $kind, $epoch );
		$fh   = self::open_feed_cache( $path );
		if ( $fh ) {
			$current = self::public_feed_epoch();
			if ( $current === $epoch ) {
				return array(
					'stream' => $fh,
					'lock'   => null,
					'epoch'  => $epoch,
					'status' => 'cache',
				);
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local stream and flock handles require native resource I/O and deterministic closure; WP_Filesystem has no resource API.
			self::csv_io( static fn() => fclose( $fh ) );
			return is_wp_error( $current ) ? $current : self::feed_error( 'epoch_changed' );
		}
		$folder = self::feed_control_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$lock = self::feed_lock( $folder . '/generate-' . $kind . '-' . $format . '.lock', LOCK_EX );
		if ( is_wp_error( $lock ) ) {
			return 'schr_feed_busy' === $lock->get_error_code() ? self::feed_error( 'generation_busy' ) : $lock;
		}
		$transfer = false;
		$fh       = false;
		try {
			$current = self::public_feed_epoch();
			if ( $current !== $epoch ) {
				return is_wp_error( $current ) ? $current : self::feed_error( 'epoch_changed' );
			}
			// A previous owner may have published between our first read and lock.
			$fh     = self::open_feed_cache( $path );
			$status = 'cache';
			if ( ! $fh ) {
				$fh = self::csv_io( static fn() => fopen( 'php://temp/maxmemory:5242880', 'w+b' ) );
				if ( ! $fh ) {
					return self::feed_error( 'generation_failed' );
				}
				if ( 'csv' === $format ) {
					$ok = self::write_csv_to_handle( $fh, $kind );
				} else {
					$ok = self::write_xml_to_handle( $fh, $kind );
				}
				if ( ! $ok ) {
					return self::feed_error( 'generation_failed' );
				}
				$published = self::publish_feed_cache( $fh, $path, $epoch );
				if ( is_wp_error( $published ) ) {
					return $published;
				}
				$status = $published ? 'generated' : 'cache_io';
				if ( ! $published ) {
					self::log_csv_diagnostic( 'Cache storage failed; using complete protected feed spool.' );
				}
			}
			$current = self::public_feed_epoch();
			if ( $current !== $epoch ) {
				return is_wp_error( $current ) ? $current : self::feed_error( 'epoch_changed' );
			}
			if ( ! self::csv_io( static fn() => rewind( $fh ) ) ) {
				return self::feed_error( 'generation_failed' );
			}
			$transfer = true;
			return array(
				'stream' => $fh,
				'lock'   => $lock,
				'epoch'  => $epoch,
				'status' => $status,
			);
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Public feed generation failed.' );
			return self::feed_error( 'generation_failed' );
		} finally {
			if ( ! $transfer ) {
				if ( is_resource( $fh ) ) {
					self::close_feed(
						array(
							'stream' => $fh,
							'lock'   => $lock,
						)
					);
				} else {
					self::release_feed_lock( $lock );
				}
			}
		}
	}

	/**
	 * Generates and archives the current machine-readable price lists.
	 *
	 * @param string $trigger Snapshot trigger.
	 *
	 * @return array|WP_Error
	 */
	public static function generate_snapshot( string $trigger = 'manual' ): array|WP_Error {
		// Establish the consistent catalog view before capturing its epoch or
		// acquiring the separate archive commit lock.
		if ( ! self::acquire_current_reader() ) {
			return self::feed_error( 'busy' );
		}
		$trigger = in_array( $trigger, array( 'manual', 'queued', 'daily', 'cli', 'verification', 'retry' ), true ) ? $trigger : 'manual';

		// A manual snapshot supersedes any delayed save-triggered snapshot that
		// has not started yet. This prevents a pending cron event from creating
		// another archive entry immediately after the administrator clicks the
		// manual button.
		if ( 'manual' === $trigger ) {
			wp_clear_scheduled_hook( 'schr_queued_snapshot' );
		}

		$owner = self::acquire_snapshot_lock();
		if ( false === $owner ) {
			if ( '' !== self::$snapshot_lock_error ) {
				return new WP_Error( self::$snapshot_lock_error );
			}
			return array(
				'skipped' => true,
				'reason'  => 'busy',
				'trigger' => $trigger,
			);
		}

		$staging   = '';
		$published = '';
		$committed = false;
		try {
			$epoch = self::feed_state();
			if ( is_wp_error( $epoch ) ) {
				return $epoch;
			}
			$upload = wp_upload_dir();
			if ( ! empty( $upload['error'] ) ) {
				return new WP_Error( 'schr_upload_dir', $upload['error'] );
			}

			$settings = SCHR_Plugin::get_settings();
			if ( ! SCHR_Plugin::file_naming_complete( $settings ) ) {
				return new WP_Error(
					'schr_filename_profile_missing',
					SCHR_I18n::text( static fn() => __( 'Data required for the price-list file name is missing. Complete the sales/service outlet details in initial setup or basic settings.', 'web-studio-sime-sidrena-cijena-hr' ) )
				);
			}

			$prepared = self::prepare_current_rows();
			if ( is_wp_error( $prepared ) ) {
				return $prepared;
			}
			$summary = self::current_public_summary();
			if ( null === $summary ) {
				return new WP_Error( 'schr_summary_unavailable' ); }
			$counts = array(
				'product' => $summary['product'],
				'service' => $summary['service'],
			);

			$fingerprints = self::current_fingerprints( $counts );
			$snapshots    = get_option( 'schr_snapshots', array() );
			$snapshots    = is_array( $snapshots ) ? array_values( $snapshots ) : array();
			$last         = $snapshots ? end( $snapshots ) : array();

			$previous_states = array(
				'product' => self::last_kind_state( $snapshots, 'product' ),
				'service' => self::last_kind_state( $snapshots, 'service' ),
			);
			if ( 0 === $counts['product'] && 0 === $counts['service'] && ! $previous_states['product'] && ! $previous_states['service'] ) {
				return new WP_Error( 'schr_empty_catalog', SCHR_I18n::text( static fn() => __( 'There are no items included in the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}

			$last        = is_array( $last ) ? $last : array();
			$today       = wp_date( 'Y-m-d', time(), wp_timezone() );
			$product_day = '';
			foreach ( array_reverse( $snapshots ) as $previous ) {
				if ( ! empty( $previous['product_csv_path'] ) || ( ! empty( $previous['csv_path'] ) && ! empty( $previous['product_count'] ) && empty( $previous['service_count'] ) ) ) {
					$timestamp   = absint( $previous['timestamp'] ?? 0 );
					$product_day = $timestamp ? wp_date( 'Y-m-d', $timestamp, wp_timezone() ) : '';
					break;
				}
			}

			$kind_status = array();
			$write_kinds = array();
			$record      = false;
			foreach ( array( 'product', 'service' ) as $kind ) {
				$previous             = $previous_states[ $kind ];
				$was_nonempty         = $previous
					? ( array_key_exists( $kind . '_count', $previous ) ? (int) $previous[ $kind . '_count' ] > 0 : true )
					: null;
				$write_kinds[ $kind ] = false;
				if ( empty( $counts[ $kind ] ) ) {
					$kind_status[ $kind ] = true === $was_nonempty ? 'became_empty' : 'empty_unchanged';
				} else {
					$unchanged            = self::snapshot_kind_matches_current( $previous, $fingerprints, $counts, $kind ) && ( $previous['identity_hash'] ?? '' ) === hash( 'sha256', (string) wp_json_encode( SCHR_Legal::identity( $settings ) ) );
					$kind_status[ $kind ] = false === $was_nonempty ? 'became_nonempty' : ( $unchanged && self::snapshot_files_valid( $previous, $kind ) ? 'unchanged' : 'generated' );
					$write_kinds[ $kind ] = 'unchanged' !== $kind_status[ $kind ];
				}
				$record = $record || ! in_array( $kind_status[ $kind ], array( 'unchanged', 'empty_unchanged' ), true );
			}
			if ( ! $record ) {
				// An epoch can change without changing public rows (e.g. a private
				// setting or save of the same price). Confirm the examined state
				// separately, without rewriting historical snapshot metadata.
				self::save_publish_receipt( $last, $epoch );
				// Repair compatibility mirrors after an interrupted post-commit hook.
				update_option( 'schr_last_snapshot', $last, false );
				update_option( 'schr_storage_number', (int) ( $last['sequence'] ?? 0 ), false );
				return array(
					'skipped'  => true,
					'reason'   => 'unchanged',
					'trigger'  => $trigger,
					'snapshot' => $last,
				);
			}

			$now    = time();
			$local  = current_datetime();
			$root   = trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr';
			$folder = trailingslashit( $root ) . $local->format( 'Y/m' );
			if ( is_link( $root ) || is_link( dirname( $folder ) ) || is_link( $folder ) ) {
				return new WP_Error( 'schr_archive_symlink' );
			}
			if ( ! wp_mkdir_p( $folder ) ) {
				return new WP_Error( 'schr_mkdir', SCHR_I18n::text( static fn() => __( 'Could not create the price-list archive directory.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}
			self::protect_directory( $root );
			self::protect_directory( dirname( $folder ) );
			self::protect_directory( $folder );

			$seq       = max( (int) get_option( 'schr_storage_number', 0 ), (int) ( $last['sequence'] ?? 0 ) ) + 1;
			$token     = wp_generate_uuid4();
			$staging   = trailingslashit( $folder ) . '.candidate-' . $token;
			$published = trailingslashit( $folder ) . 'snapshot-' . $seq . '-' . $token;
			if ( ! wp_mkdir_p( $staging ) ) {
				return new WP_Error( 'schr_candidate_directory' );
			}

			$base     = self::filename_base( $settings, $seq, $local );
			$rel      = 'sidrena-cijena-hr/' . $local->format( 'Y/m' ) . '/' . basename( $published ) . '/';
			$snapshot = array(
				'timestamp'           => $now,
				'created'             => $local->format( DATE_ATOM ),
				'sequence'            => $seq,
				'product_count'       => (int) $counts['product'],
				'service_count'       => (int) $counts['service'],
				'format'              => 'split-v1',
				'schema_version'      => 132,
				'identity_hash'       => hash( 'sha256', (string) wp_json_encode( SCHR_Legal::identity( $settings ) ) ),
				// Counts and fingerprints describe current state, including empty transitions.
				'kind_status'         => $kind_status,
				'trigger'             => $trigger,
				// Version 2 hashes canonical public row values only. Earlier RCs
				// stored a hash of the complete CSV file (including header/BOM),
				// which is not directly comparable with the canonical hash.
				'fingerprint_version' => 2,
				'feed_epoch'          => $epoch,
				'product_fingerprint' => (string) ( $fingerprints['product'] ?? '' ),
				'service_fingerprint' => (string) ( $fingerprints['service'] ?? '' ),
			);

			foreach ( array( 'product', 'service' ) as $kind ) {
				if ( ! $write_kinds[ $kind ] ) {
					continue; }

				$slug     = self::kind_slug( $kind );
				$kindbase = SCHR_Legal::filename( SCHR_Legal::identity( $settings ), $kind, $seq, self::publication_time( $epoch ) );
				if ( is_wp_error( $kindbase ) ) {
					return $kindbase; }
				$csv_path = trailingslashit( $staging ) . $kindbase . '.csv';
				$xml_path = trailingslashit( $staging ) . $kindbase . '.xml';

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- $csv_path is a plugin-generated local archive path under wp_upload_dir().
				$csv_handle = self::csv_io( static fn() => fopen( $csv_path, 'w' ) );
				if ( ! $csv_handle ) {
					self::cleanup_partial_snapshot_files( $snapshot );
					return new WP_Error( 'schr_write_csv', SCHR_I18n::text( static fn() => __( 'Could not open the CSV file for writing.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
				}
				$csv_ok = self::write_csv_to_handle( $csv_handle, $kind );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a local/php:// stream opened by this class.
				$closed = self::csv_io( static fn() => fclose( $csv_handle ) );
				$csv_ok = $closed && $csv_ok;
				// Public archives must not inherit a restrictive CLI/server umask.
				// Match XML permissions before the completed pair becomes public.
				$filesystem = self::filesystem();
				$mode       = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
				$csv_ok     = $csv_ok && $filesystem && $filesystem->chmod( $csv_path, $mode );
				$xml_ok     = self::write_xml_to_file( $xml_path, $kind );

				if ( ! $csv_ok || ! $xml_ok || ! self::validate_candidate( $csv_path, $xml_path, $kind, $fingerprints[ $kind ] ) ) {
					self::safe_unlink_snapshot( $csv_path );
					self::safe_unlink_snapshot( $xml_path );
					self::cleanup_partial_snapshot_files( $snapshot );
					return new WP_Error( 'schr_write', SCHR_I18n::text( static fn() => __( 'Could not write the CSV/XML files.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
				}

				$snapshot[ $kind . '_csv_url' ]    = trailingslashit( $upload['baseurl'] ) . $rel . rawurlencode( $kindbase ) . '.csv';
				$snapshot[ $kind . '_xml_url' ]    = trailingslashit( $upload['baseurl'] ) . $rel . rawurlencode( $kindbase ) . '.xml';
				$snapshot[ $kind . '_csv_path' ]   = trailingslashit( $published ) . basename( $csv_path );
				$snapshot[ $kind . '_csv_sha256' ] = hash_file( 'sha256', $csv_path );
				$snapshot[ $kind . '_xml_path' ]   = trailingslashit( $published ) . basename( $xml_path );
				$snapshot[ $kind . '_xml_sha256' ] = hash_file( 'sha256', $xml_path );
			}

			// Compatibility aliases are safe only when the catalog contains a
			// single type. A mixed catalog must never expose a third combined file.
			if ( $write_kinds['product'] && 0 === $counts['service'] ) {
				$snapshot['csv_url']  = $snapshot['product_csv_url'];
				$snapshot['xml_url']  = $snapshot['product_xml_url'];
				$snapshot['csv_path'] = $snapshot['product_csv_path'];
				$snapshot['xml_path'] = $snapshot['product_xml_path'];
			} elseif ( $write_kinds['service'] && 0 === $counts['product'] ) {
				$snapshot['csv_url']  = $snapshot['service_csv_url'];
				$snapshot['xml_url']  = $snapshot['service_xml_url'];
				$snapshot['csv_path'] = $snapshot['service_csv_path'];
				$snapshot['xml_path'] = $snapshot['service_xml_path'];
			}

			// A unique directory rename publishes the whole completed pair at once.
			if ( self::read_feed_epoch() !== $epoch ) {
				return new WP_Error( 'schr_snapshot_changed' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-filesystem directory rename provides atomic visibility; WP_Filesystem::move may copy recursively.
			if ( ! self::csv_io( static fn() => rename( $staging, $published ) ) ) {
				return new WP_Error( 'schr_snapshot_publish' );
			}
			$staging                  = '';
			$snapshot['completed_at'] = time();
			$snapshots[]              = $snapshot;
			update_option( 'schr_snapshots', $snapshots, false );
			wp_cache_delete( 'schr_snapshots', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			if ( get_option( 'schr_snapshots' ) !== $snapshots ) {
				return new WP_Error( 'schr_index_commit' );
			}
			$committed = true;
			self::save_publish_receipt( $snapshot, $epoch );
			update_option( 'schr_storage_number', $seq, false );
			update_option( 'schr_last_snapshot', $snapshot, false );
			self::cleanup_old_snapshots_locked();

			// A successfully archived current state makes any still-pending
			// save-triggered snapshot redundant.
			wp_clear_scheduled_hook( 'schr_queued_snapshot' );

			return $snapshot;
		} finally {
			self::remove_candidate( $staging );
			if ( ! $committed ) {
				// update_option() callbacks can throw after the database write.
				// Never delete a directory which the authoritative index owns.
				wp_cache_delete( 'schr_snapshots', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$owned = false;
				foreach ( (array) get_option( 'schr_snapshots', array() ) as $entry ) {
					foreach ( array( 'product_csv_path', 'service_csv_path' ) as $key ) {
						$owned = $owned || ( '' !== $published && dirname( (string) ( $entry[ $key ] ?? '' ) ) === $published );
					}
				}
				if ( ! $owned ) {
					self::remove_candidate( $published );
				}
			}
			self::release_snapshot_lock( $owner );
		}
	}

	/**
	 * Returns deterministic fingerprints for current public rows.
	 *
	 * @param array $counts Current item counts.
	 *
	 * @return array
	 */
	private static function current_fingerprints( array $counts ): array {
		$out = array(
			'product' => '',
			'service' => '',
		);
		foreach ( array( 'product', 'service' ) as $kind ) {
			if ( empty( $counts[ $kind ] ) ) {
				continue; }
			$out[ $kind ] = self::current_kind_fingerprint( $kind );
		}
		return $out;
	}

	/**
	 * Returns the deterministic fingerprint for one item kind.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	private static function current_kind_fingerprint( string $kind ): string {
		$kind = self::normalize_kind( $kind );
		$ctx  = hash_init( 'sha256' );
		hash_update( $ctx, $kind . "\n" );

		$complete = self::walk_export_rows(
			$kind,
			static function ( array $row ) use ( $ctx, $kind ) {
				$values = array_map( 'strval', array_values( self::statutory_row( $row, $kind ) ) );
				$json   = wp_json_encode( $values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				hash_update( $ctx, ( is_string( $json ) ? $json : '' ) . "\n" );
				return true;
			}
		);

		return $complete ? hash_final( $ctx ) : '';
	}

	/**
	 * Calculates a canonical fingerprint from a local archived CSV.
	 *
	 * @param string $path Local archived CSV path.
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	private static function archived_csv_fingerprint( string $path, string $kind ): string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return ''; }

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- $path is a plugin-generated local archived CSV path under wp_upload_dir().
		$fh = fopen( $path, 'r' );
		if ( ! $fh ) {
			return ''; }

		$first_line = fgets( $fh );
		if ( false === $first_line ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a local/php:// stream opened by this class.
			fclose( $fh );
			return '';
		}

		$semicolon = substr_count( $first_line, ';' );
		$comma     = substr_count( $first_line, ',' );
		$tab       = substr_count( $first_line, "\t" );
		$delimiter = ';';
		if ( $comma > $semicolon && $comma >= $tab ) {
			$delimiter = ',';
		} elseif ( $tab > $semicolon && $tab > $comma ) {
			$delimiter = "\t";
		}

		rewind( $fh );
		// Header is not part of the canonical data fingerprint.
		fgetcsv( $fh, 0, $delimiter );

		$ctx  = hash_init( 'sha256' );
		$kind = self::normalize_kind( $kind );
		hash_update( $ctx, $kind . "\n" );

		while ( true ) {
			$row = fgetcsv( $fh, 0, $delimiter );
			if ( false === $row ) {
				break;
			}
			if ( array( null ) === $row ) {
				continue;
			}
			$values = array_map(
				static function ( $value ): string {
					return (string) $value;
				},
				$row
			);
			$json   = wp_json_encode( $values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			hash_update( $ctx, ( is_string( $json ) ? $json : '' ) . "\n" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a local/php:// stream opened by this class.
		fclose( $fh );

		return hash_final( $ctx );
	}

	/**
	 * Checks a completed pair, including its stored integrity hashes.
	 *
	 * @param array  $snapshot Authoritative entry.
	 * @param string $kind Item kind.
	 * @return bool
	 */
	private static function snapshot_files_valid( array $snapshot, string $kind ): bool {
		if ( empty( $snapshot[ $kind . '_csv_path' ] ) && ! empty( $snapshot[ $kind . '_count' ] ) ) {
			foreach ( array_reverse( (array) get_option( 'schr_snapshots', array() ) ) as $entry ) {
				if ( ! empty( $entry[ $kind . '_csv_path' ] ) ) {
					if ( ( $snapshot[ $kind . '_fingerprint' ] ?? '' ) !== ( $entry[ $kind . '_fingerprint' ] ?? '' ) ) {
						return false;
					}
					$snapshot = $entry;
					break;
				}
			}
		}
		foreach ( array( 'csv', 'xml' ) as $format ) {
			$path = (string) ( $snapshot[ $kind . '_' . $format . '_path' ] ?? '' );
			if ( '' === $path && empty( $snapshot[ ( 'product' === $kind ? 'service' : 'product' ) . '_count' ] ) ) {
				$path = (string) ( $snapshot[ $format . '_path' ] ?? '' );
			}
			if ( '' === $path || is_link( $path ) || ! is_readable( $path ) || ! is_file( $path ) || filesize( $path ) < 1 ) {
				return false;
			}
			$hash = (string) ( $snapshot[ $kind . '_' . $format . '_sha256' ] ?? '' );
			if ( '' !== $hash && hash_file( 'sha256', $path ) !== $hash ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Cheap verification: confirmed index, same mutation epoch/day, valid files.
	 *
	 * @return array Empty when reconciliation is required.
	 */
	public static function confirmed_current(): array {
		$epoch = self::feed_state();
		if ( is_wp_error( $epoch ) ) {
			return array();
		}
		wp_cache_delete( 'schr_snapshots', 'options' );
		$snapshots = (array) get_option( 'schr_snapshots', array() );
		$last      = $snapshots ? end( $snapshots ) : array();
		if ( get_option( 'schr_last_snapshot', array() ) !== $last ) {
			return array();
		}
		$receipt         = (array) get_option( 'schr_publish_receipt', array() );
		$receipt_matches = ( $receipt['epoch'] ?? '' ) === $epoch && (int) ( $receipt['archive_id'] ?? 0 ) === (int) ( $last['sequence'] ?? 0 );
		if ( ! is_array( $last ) || (int) ( $last['schema_version'] ?? 0 ) !== 132 || ( ( $last['feed_epoch'] ?? '' ) !== $epoch && ! $receipt_matches ) ) {
			return array();
		}
		$today = wp_date( 'Y-m-d', time(), wp_timezone() );
		foreach ( array( 'product', 'service' ) as $kind ) {
			if ( empty( $last[ $kind . '_count' ] ) ) {
				continue;
			}
			$state = self::last_kind_state( $snapshots, $kind );
			// A split entry can carry an unchanged kind with no newly written path.
			if ( empty( $state[ $kind . '_csv_path' ] ) ) {
				foreach ( array_reverse( $snapshots ) as $entry ) {
					if ( ! empty( $entry[ $kind . '_csv_path' ] ) ) {
						$state = $entry;
						break;
					}
				}
			}
			if ( ! self::snapshot_files_valid( $state, $kind ) ) {
				return array();
			}
		}
		return $last;
	}

	/**
	 * Records a confirmed unchanged state without altering archive metadata.
	 *
	 * @param array  $snapshot Last authoritative entry.
	 * @param string $epoch Mutation epoch examined under the snapshot lock.
	 */
	private static function save_publish_receipt( array $snapshot, string $epoch ): void {
		if ( self::read_feed_epoch() !== $epoch ) {
			return;
		}
		update_option(
			'schr_publish_receipt',
			array(
				'epoch'      => $epoch,
				'archive_id' => (int) ( $snapshot['sequence'] ?? 0 ),
			),
			false
		);
	}

	/**
	 * Validates candidate CSV and XML against the same canonical row fingerprint.
	 *
	 * @param string $csv CSV candidate.
	 * @param string $xml XML candidate.
	 * @param string $kind Item kind.
	 * @param string $expected Current public fingerprint.
	 * @return bool
	 */
	private static function validate_candidate( string $csv, string $xml, string $kind, string $expected ): bool {
		if ( ! class_exists( 'XMLReader' ) || ! is_readable( $csv ) || ! is_readable( $xml ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Canonical validation requires a local CSV resource.
		$fh = self::csv_io( static fn() => fopen( $csv, 'r' ) );
		if ( ! $fh ) {
			return false;
		}
		$reader = new XMLReader();
		$errors = libxml_use_internal_errors( true );
		try {
			$ctx = hash_init( 'sha256' );
			hash_update( $ctx, $kind . "\n" );
			fgetcsv( $fh, 0, ';' );
			$text_indices = 'service' === $kind ? array( 0, 2 ) : array( 0, 1, 2, 3, 4, 6, 8, 9 );
			while ( true ) {
				$row = fgetcsv( $fh, 0, ';' );
				if ( false === $row ) {
					break;
				}
				foreach ( $text_indices as $index ) {
					$row[ $index ] = self::csv_safe_text_cell( (string) ( $row[ $index ] ?? '' ), true );
				}
				$values = array_map( 'strval', $row );
				hash_update( $ctx, (string) wp_json_encode( $values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
			}
			if ( hash_final( $ctx ) !== $expected || ! $reader->open( $xml, null, LIBXML_NONET ) ) {
				return false;
			}
			$ctx = hash_init( 'sha256' );
			hash_update( $ctx, $kind . "\n" );
			$values = array();
			$root   = false;
			while ( $reader->read() ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native XMLReader property name.
				$node_type = $reader->nodeType;
				if ( XMLReader::DOC_TYPE === $node_type ) {
					return false;
				}
				if ( XMLReader::ELEMENT === $node_type && 0 === $reader->depth ) {
					$root = 'cjenik' === $reader->name && self::kind_slug( $kind ) === $reader->getAttribute( 'tip' );
				} elseif ( XMLReader::ELEMENT === $node_type && 2 === $reader->depth ) {
					$values[] = $reader->readString();
				} elseif ( XMLReader::END_ELEMENT === $node_type && 1 === $reader->depth ) {
					hash_update( $ctx, (string) wp_json_encode( $values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
					$values = array();
				}
			}
			return $root && ! libxml_get_errors() && hash_final( $ctx ) === $expected;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $errors );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the local CSV validation resource.
			fclose( $fh );
		}
	}

	/**
	 * Removes only this operation's generated candidate/publish directory.
	 *
	 * @param string $directory Unique generated directory; never a user path.
	 */
	private static function remove_candidate( string $directory ): void {
		if ( '' === $directory || ! is_dir( $directory ) || is_link( $directory ) || ! preg_match( '/^(?:\.candidate-|snapshot-)[a-z0-9-]+$/', basename( $directory ) ) ) {
			return;
		}
		$upload = wp_upload_dir();
		$root   = realpath( trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr' );
		$real   = realpath( $directory );
		if ( ! $root || ! $real || ! str_starts_with( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $root ) ) ) ) {
			return;
		}
		foreach ( (array) glob( trailingslashit( $real ) . '*' ) as $path ) {
			self::safe_unlink_snapshot( $path );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Only remove the verified, now-empty directory owned by this operation.
		self::csv_io( static fn() => rmdir( $real ) );
	}

	/**
	 * Finds the last recorded state, including explicit zero counts.
	 *
	 * @param array  $snapshots Archive index in insertion order.
	 * @param string $kind      Product or service.
	 * @return array
	 */
	private static function last_kind_state( array $snapshots, string $kind ): array {
		$other = 'product' === $kind ? 'service' : 'product';
		foreach ( array_reverse( $snapshots ) as $snapshot ) {
			if ( ! is_array( $snapshot ) ) {
				continue;
			}
			if ( isset( $snapshot[ $kind . '_count' ] ) && is_numeric( $snapshot[ $kind . '_count' ] ) && (int) $snapshot[ $kind . '_count' ] >= 0 ) {
				return $snapshot;
			}
			// A kind-specific hash/path proves presence, but cannot prove its count.
			if ( ! empty( $snapshot[ $kind . '_fingerprint' ] ) || ! empty( $snapshot[ $kind . '_csv_path' ] ) || ! empty( $snapshot[ $kind . '_xml_path' ] ) ) {
				unset( $snapshot[ $kind . '_count' ] );
				return $snapshot;
			}
			// A generic legacy path is attributable only with an explicit empty other kind.
			if ( ! empty( $snapshot['csv_path'] ) && isset( $snapshot[ $other . '_count' ] ) && is_numeric( $snapshot[ $other . '_count' ] ) && 0 === (int) $snapshot[ $other . '_count' ] ) {
				unset( $snapshot[ $kind . '_count' ] );
				return $snapshot;
			}
		}
		return array();
	}

	/**
	 * Checks one kind against the last observed catalog state.
	 *
	 * @param array  $snapshot     Snapshot metadata.
	 * @param array  $fingerprints Current fingerprints.
	 * @param array  $counts       Current item counts.
	 * @param string $kind         Product or service.
	 *
	 * @return bool
	 */
	private static function snapshot_kind_matches_current( array $snapshot, array $fingerprints, array $counts, string $kind ): bool {
		if ( (int) ( $snapshot[ $kind . '_count' ] ?? 0 ) !== (int) $counts[ $kind ] ) {
			return false;
		}
		$current = (string) ( $fingerprints[ $kind ] ?? '' );
		if ( '' === $current ) {
			return false;
		}

		// Legacy hashes include CSV headers/BOM; rebuild their canonical hash.
		$saved = '';
		if ( (int) ( $snapshot['fingerprint_version'] ?? 0 ) >= 2 ) {
			$saved = (string) ( $snapshot[ $kind . '_fingerprint' ] ?? '' );
		}
		if ( '' === $saved ) {
			$path  = (string) ( $snapshot[ $kind . '_csv_path' ] ?? '' );
			$other = 'product' === $kind ? 'service' : 'product';
			if ( '' === $path && empty( $snapshot[ $other . '_count' ] ) ) {
				$path = (string) ( $snapshot['csv_path'] ?? '' );
			}
			$saved = self::archived_csv_fingerprint( $path, $kind );
		}
		return '' !== $saved && hash_equals( $saved, $current );
	}

	/**
	 * Removes files created by a partially failed snapshot.
	 *
	 * @param array $snapshot Partial snapshot metadata.
	 */
	private static function cleanup_partial_snapshot_files( array $snapshot ): void {
		foreach ( array( 'product_csv_path', 'product_xml_path', 'service_csv_path', 'service_xml_path' ) as $key ) {
			if ( ! empty( $snapshot[ $key ] ) ) {
				self::safe_unlink_snapshot( (string) $snapshot[ $key ] );
			}
		}
	}

	/**
	 * Deletes archived snapshots older than the retention period.
	 */
	public static function cleanup_old_snapshots(): void {
		$owner = self::acquire_snapshot_lock();
		if ( false === $owner ) {
			return;
		}
		try {
			self::cleanup_old_snapshots_locked();
		} finally {
			self::release_snapshot_lock( $owner );
		}
	}

	/** Deletes expired entries only while the caller owns the snapshot mutex. */
	private static function cleanup_old_snapshots_locked(): void {
		$settings  = SCHR_Plugin::get_settings();
		$days      = max( 30, absint( $settings['retention_days'] ) );
		$cutoff    = time() - ( DAY_IN_SECONDS * $days );
		$snapshots = get_option( 'schr_snapshots', array() );
		$snapshots = is_array( $snapshots ) ? $snapshots : array();
		$keep      = array();
		$expired   = array();

		foreach ( $snapshots as $position => $snapshot ) {
			$replaced     = 0;
			$all_replaced = true;
			foreach ( array( 'product', 'service' ) as $kind ) {
				if ( empty( $snapshot[ $kind . '_csv_path' ] ) && empty( $snapshot['csv_path'] ) ) {
					continue; }
				$kind_replaced = 0;
				foreach ( array_slice( $snapshots, $position + 1 ) as $later ) {
					if ( ! empty( $later[ $kind . '_csv_path' ] ) || 'became_empty' === ( $later['kind_status'][ $kind ] ?? '' ) ) {
						$kind_replaced = (int) ( $later['completed_at'] ?? $later['timestamp'] ?? 0 );
						break;
					}
				}
				if ( ! $kind_replaced ) {
					$all_replaced = false; }
				$replaced = max( $replaced, $kind_replaced );
			}
			if ( ! $all_replaced ) {
				$replaced = 0; }
			if ( ! SCHR_Legal::can_expire( $replaced, time(), $days ) || empty( $snapshot['timestamp'] ) || (int) $snapshot['timestamp'] >= $cutoff ) {
				$keep[] = $snapshot;
				continue;
			}
			$expired[] = $snapshot;
		}
		update_option( 'schr_snapshots', $keep, false );
		wp_cache_delete( 'schr_snapshots', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( get_option( 'schr_snapshots' ) !== $keep ) {
			return;
		}
		$referenced = array();
		foreach ( $keep as $kept ) {
			foreach ( array( 'csv_path', 'xml_path', 'product_csv_path', 'product_xml_path', 'service_csv_path', 'service_xml_path' ) as $key ) {
				if ( ! empty( $kept[ $key ] ) ) {
					$referenced[ (string) $kept[ $key ] ] = true; }
			}
		}
		foreach ( $expired as $snapshot ) {
			foreach ( array( 'csv_path', 'xml_path', 'product_csv_path', 'product_xml_path', 'service_csv_path', 'service_xml_path' ) as $key ) {
				if ( ! empty( $snapshot[ $key ] ) && ! isset( $referenced[ (string) $snapshot[ $key ] ] ) ) {
					self::safe_unlink_snapshot( (string) $snapshot[ $key ] );
				}
			}
		}
	}

	/**
	 * Acquires a process-lifetime snapshot mutex, without an expiring lease.
	 *
	 * @return string|false Unique owner token, or false when unavailable.
	 */
	private static function acquire_snapshot_lock(): string|false {
		self::$snapshot_lock_error = '';
		if ( is_resource( self::$snapshot_lock_handle ) ) {
			return false;
		}
		$handle   = null;
		$retained = false;
		try {
			$upload = wp_upload_dir();
			if ( ! empty( $upload['error'] ) ) {
				self::$snapshot_lock_error = 'schr_upload_dir';
				return false;
			}
			$root   = trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr';
			$folder = $root . '/snapshot-control';
			if ( is_link( $root ) || is_link( $folder ) ) {
				self::$snapshot_lock_error = 'schr_lock_symlink';
				return false;
			}
			if ( ! self::csv_io( static fn() => wp_mkdir_p( $folder ) ) ) {
				self::$snapshot_lock_error = 'schr_lock_directory';
				return false;
			}
			self::csv_io( static fn() => self::protect_directory( $root ) );
			self::csv_io( static fn() => self::protect_directory( $folder ) );
			// Never truncate, replace or unlink the mutex inode, even after release.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A native local resource is required for a process-lifetime flock; WP_Filesystem has no equivalent.
			$handle = self::csv_io( static fn() => fopen( $folder . '/generation.lock', 'c+b' ) );
			if ( ! is_resource( $handle ) ) {
				self::$snapshot_lock_error = 'schr_lock_open';
				return false;
			}
			if ( ! self::csv_io( static fn() => flock( $handle, LOCK_EX | LOCK_NB ) ) ) {
				return false;
			}
			$owner = wp_generate_uuid4();
			// Discard values this request may have read before obtaining ownership.
			foreach ( array( 'schr_snapshots', 'schr_storage_number', 'schr_last_snapshot', 'alloptions', 'notoptions' ) as $key ) {
				wp_cache_delete( $key, 'options' );
			}
			self::$snapshot_lock_handle = $handle;
			self::$snapshot_lock_owner  = $owner;
			$retained                   = true;
			return $owner;
		} catch ( Throwable $error ) {
			self::$snapshot_lock_error = 'schr_lock_setup';
			self::log_csv_diagnostic( 'Snapshot mutex could not be acquired.' );
			return false;
		} finally {
			if ( ! $retained && is_resource( $handle ) ) {
				self::close_snapshot_lock_handle( $handle );
			}
		}
	}

	/**
	 * Releases only the resource belonging to this operation's token.
	 *
	 * @param string $owner Token returned by acquire_snapshot_lock().
	 */
	private static function release_snapshot_lock( string $owner ): void {
		if ( '' === $owner || self::$snapshot_lock_owner !== $owner || ! is_resource( self::$snapshot_lock_handle ) ) {
			return;
		}
		$handle                     = self::$snapshot_lock_handle;
		self::$snapshot_lock_handle = null;
		self::$snapshot_lock_owner  = '';
		self::close_snapshot_lock_handle( $handle );
	}

	/**
	 * Attempts unlock and close without masking the primary snapshot failure.
	 *
	 * @param resource $handle Local snapshot mutex handle.
	 */
	private static function close_snapshot_lock_handle( $handle ): void {
		try {
			self::csv_io( static fn() => flock( $handle, LOCK_UN ) );
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Snapshot mutex unlock failed; attempting handle close.' );
		} finally {
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The native flock handle must be closed even when unlocking throws.
				self::csv_io( static fn() => fclose( $handle ) );
			} catch ( Throwable $error ) {
				self::log_csv_diagnostic( 'Snapshot mutex handle could not be closed.' );
			}
		}
	}

	/**
	 * Returns the active WordPress Filesystem transport.
	 *
	 * @return ?WP_Filesystem_Base
	 */
	private static function filesystem(): ?WP_Filesystem_Base {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP_Filesystem() exposes its active transport via this WordPress core global.
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem && ! WP_Filesystem() ) {
			return null;
		}
		return $wp_filesystem instanceof WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * Creates a minimal index file in a plugin-managed local directory.
	 *
	 * @param string $directory Local directory path.
	 */
	private static function protect_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return; }
		$index = trailingslashit( $directory ) . 'index.html';
		if ( ! file_exists( $index ) ) {
			$filesystem = self::filesystem();
			if ( $filesystem ) {
				$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
				$filesystem->put_contents( $index, '<!doctype html><meta charset="utf-8"><title></title>', $mode );
			}
		}
	}

	/**
	 * Deletes a snapshot only when it resolves inside the plugin upload directory.
	 *
	 * @param string $path Snapshot file path.
	 *
	 * @return bool
	 */
	private static function safe_unlink_snapshot( string $path ): bool {
		if ( '' === $path || ! is_file( $path ) ) {
			return false; }
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'xml' ), true ) ) {
			return false; }

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return false; }
		$base = realpath( trailingslashit( $upload['basedir'] ) . 'sidrena-cijena-hr' );
		$real = realpath( $path );
		if ( false === $base || false === $real ) {
			return false; }

		$base = trailingslashit( wp_normalize_path( $base ) );
		$real = wp_normalize_path( $real );
		if ( 0 !== strpos( $real, $base ) ) {
			return false; }
		$deleted = wp_delete_file( $real );
		clearstatcache( true, $real );

		return false !== $deleted && ! file_exists( $real );
	}

	/**
	 * Builds the public download filename for a price-list feed.
	 *
	 * @param string $format File format.
	 * @param string $kind   Item kind.
	 *
	 * @return string
	 */
	public static function public_filename( string $format, string $kind = 'product' ): string {
		$format = strtolower( $format );
		if ( ! in_array( $format, array( 'csv', 'xml' ), true ) ) {
			$format = 'csv';
		}
		$kind      = self::normalize_kind( $kind );
		$settings  = SCHR_Plugin::get_settings();
		$identity  = SCHR_Legal::identity( $settings );
		$receipt   = self::confirmed_current();
		$snapshots = (array) get_option( 'schr_snapshots', array() );
		$last      = $snapshots ? end( $snapshots ) : array();
		// A live change precedes its archival commit. Reserve the next sequence in the title,
		// using the same catalog-epoch time that the archive writer uses.
		$seq = max( (int) get_option( 'schr_storage_number', 0 ), (int) ( $last['sequence'] ?? 0 ) ) + 1;
		if ( $receipt ) {
			foreach ( array_reverse( $snapshots ) as $entry ) {
				$path = $entry[ $kind . '_' . $format . '_path' ] ?? '';
				if ( '' === $path ) {
					continue;
				}
				if ( ( $entry[ $kind . '_fingerprint' ] ?? '' ) === ( $receipt[ $kind . '_fingerprint' ] ?? '' ) && ( $entry['identity_hash'] ?? '' ) === hash( 'sha256', (string) wp_json_encode( $identity ) ) ) {
					return wp_basename( $path );
				}
				break;
			}
		}
		$base = SCHR_Legal::filename( $identity, $kind, $seq, self::publication_time( self::feed_state() ) );
		return ( is_wp_error( $base ) ? 'cjenik-nepotvrden-identifikator-' . self::kind_slug( $kind ) : $base ) . '.' . $format;
	}

	/**
	 * Builds the base portion of an archive filename.
	 *
	 * @param array             $settings Plugin settings.
	 * @param int               $seq      Storage sequence number.
	 * @param DateTimeImmutable $local    Local timestamp.
	 *
	 * @return string
	 */
	private static function filename_base( array $settings, int $seq, DateTimeImmutable $local ): string {
		$address = SCHR_Plugin::effective_object_address( $settings );
		$parts   = array(
			sanitize_title( '' !== trim( (string) ( $settings['object_form'] ?? '' ) ) ? trim( (string) ( $settings['object_form'] ?? '' ) ) : 'webshop' ),
			sanitize_title( '' !== $address ? $address : 'adresa-nije-postavljena' ),
			sanitize_title( '' !== trim( (string) ( $settings['object_code'] ?? '' ) ) ? trim( (string) ( $settings['object_code'] ?? '' ) ) : '01' ),
			str_pad( (string) $seq, 6, '0', STR_PAD_LEFT ),
			$local->format( 'Ymd_His' ),
		);
		return implode( '_', array_filter( $parts ) );
	}
}
