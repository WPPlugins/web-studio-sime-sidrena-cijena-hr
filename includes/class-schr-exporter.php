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
		add_action( 'schr_daily_snapshot', array( __CLASS__, 'daily_snapshot' ) );
		add_action( 'schr_queued_snapshot', array( __CLASS__, 'queued_snapshot' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_delete_product', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'queue_snapshot' ) );
		add_action( 'woocommerce_delete_product_variation', array( __CLASS__, 'queue_snapshot' ) );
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
	 */
	public static function queue_snapshot(): void {
		self::invalidate_feed_cache();
		self::schedule_queued_snapshot();
	}

	/**
	 * Invalidates all plugin caches after direct metadata mutations.
	 *
	 * Import, rollback and bulk tools use save_meta_data(), which does not fire
	 * the WooCommerce product hooks used by the normal cache invalidators.
	 */
	public static function after_direct_data_change(): void {
		self::invalidate_feed_cache();
		SCHR_Data::invalidate_count_cache();
		SCHR_Data::invalidate_validation_cache();
		SCHR_REST::invalidate_public_cache();
		self::schedule_queued_snapshot();
	}

	/**
	 * Queues a delayed snapshot when change-triggered snapshots are enabled.
	 */
	private static function schedule_queued_snapshot(): void {
		$settings = SCHR_Plugin::get_settings();
		$local    = current_datetime();
		$morning  = $local->format( 'H:i' ) >= '06:00' && $local->format( 'H:i' ) < '08:00';
		if ( 'yes' !== $settings['generate_on_product_save'] && ! ( $morning && 'yes' === $settings['daily_snapshot_enabled'] ) ) {
			return;
		}
		// Near the morning deadline, signal immediately rather than crossing 08:00.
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
	private static function csv_headers( string $kind ): array {
		if ( 'service' === self::normalize_kind( $kind ) ) {
			return array(
				'Naziv usluge',
				'Maloprodajna cijena',
				'Poseban oblik prodaje (DA/NE)',
				'Naziv posebnog oblika prodaje',
				'Sidrena cijena',
			);
		}

		return array(
			'Naziv proizvoda',
			'Šifra',
			'Marka',
			'Jedinica mjere',
			'Cijena za jedinicu mjere (ako je primjenjivo)',
			'Maloprodajna cijena',
			'Poseban oblik prodaje (DA/NE)',
			'Naziv posebnog oblika prodaje',
			'Sidrena cijena',
			'Barkod (ako ima)',
			'Dostupnost (dostupan ili nedostupan)',
		);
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
		$row = self::public_row( $r, $kind );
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
		return array( 'naziv', 'sifra', 'marka', 'jedinica_mjere', 'posebni_oblik_prodaje', 'naziv_posebnog_oblika_prodaje', 'barkod', 'dostupnost' );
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
		$ok = true;
		SCHR_Data::walk_export_items_by_kind(
			$kind,
			static function ( WC_Product $product ) use ( $fh, $kind, &$ok ) {
				$ok = self::write_csv_record( $fh, self::csv_row( SCHR_Data::row_from_product( $product ), $kind ) );
				return $ok;
			}
		);
		return $ok && self::csv_io( static fn() => fflush( $fh ) );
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
		$length = self::csv_io( static fn() => fputcsv( $row, $fields, ';' ) );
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
	 * Writes one public item to an XML writer.
	 *
	 * @param XMLWriter $xml  XML writer instance.
	 * @param array     $r    Internal catalog row.
	 * @param string    $kind Item kind.
	 */
	private static function write_xml_item( XMLWriter $xml, array $r, string $kind ): void {
		$kind   = self::normalize_kind( $kind );
		$fields = self::public_row( $r, $kind );
		$xml->startElement( 'service' === $kind ? 'usluga' : 'proizvod' );
		foreach ( $fields as $key => $value ) {
			$xml_key = 'naziv' === $key ? ( 'service' === $kind ? 'naziv_usluge' : 'naziv_proizvoda' ) : $key;
			$xml->writeElement( $xml_key, $value );
		}
		$xml->endElement();
	}

	/**
	 * Builds the complete public XML price-list payload in memory.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return string
	 */
	private static function build_xml_string( string $kind = 'product' ): string {
		$kind      = self::normalize_kind( $kind );
		$generated = current_datetime()->format( DATE_ATOM );
		$type      = self::kind_slug( $kind );

		if ( class_exists( 'XMLWriter' ) ) {
			$xml = new XMLWriter();
			if ( ! $xml->openMemory() ) {
				return ''; }
			$xml->startDocument( '1.0', 'UTF-8' );
			$xml->setIndent( true );
			$xml->startElement( 'cjenik' );
			$xml->writeAttribute( 'tip', $type );
			$xml->writeAttribute( 'generirano', $generated );
			$xml->writeAttribute( 'valuta', get_woocommerce_currency() );
			SCHR_Data::walk_export_items_by_kind(
				$kind,
				static function ( WC_Product $product ) use ( $xml, $kind ) {
					self::write_xml_item( $xml, SCHR_Data::row_from_product( $product ), $kind );
					return true;
				}
			);
			$xml->endElement();
			$xml->endDocument();
			return $xml->outputMemory();
		}

		$e        = static function ( $value ): string {
			return htmlspecialchars( (string) $value, ENT_XML1 | ENT_COMPAT, 'UTF-8' );
		};
		$payload  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$payload .= '<cjenik tip="' . $e( $type ) . '" generirano="' . $e( $generated ) . '" valuta="' . $e( get_woocommerce_currency() ) . '">' . "\n";
		SCHR_Data::walk_export_items_by_kind(
			$kind,
			static function ( WC_Product $product ) use ( &$payload, $e, $kind ) {
				$fields   = self::public_row( SCHR_Data::row_from_product( $product ), $kind );
				$tag      = 'service' === $kind ? 'usluga' : 'proizvod';
				$payload .= '  <' . $tag . '>' . "\n";
				foreach ( $fields as $key => $value ) {
					$xml_key  = 'naziv' === $key ? ( 'service' === $kind ? 'naziv_usluge' : 'naziv_proizvoda' ) : $key;
					$payload .= '    <' . $xml_key . '>' . $e( $value ) . '</' . $xml_key . '>' . "\n";
				}
				$payload .= '  </' . $tag . '>' . "\n";
				return true;
			}
		);
		$payload .= '</cjenik>' . "\n";
		return $payload;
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
		$payload = self::build_xml_string( $kind );
		if ( '' === $payload ) {
			return false; }
		$filesystem = self::filesystem();
		if ( ! $filesystem ) {
			return false; }
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		return $filesystem->put_contents( $path, $payload, $mode );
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
		$feed     = self::ensure_feed_cache( 'csv', $kind );
		if ( is_wp_error( $feed ) ) {
			return $feed;
		}
		$result = self::feed_error( 'generation_failed' );
		try {
			$fh   = $feed['stream'];
			$stat = self::csv_io( static fn() => fstat( $fh ) );
			self::csv_io( static fn() => fgetcsv( $fh, 0, ';' ) );
			$keys   = 'service' === $kind
				? array( 'naziv', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'naziv_posebnog_oblika_prodaje', 'sidrena_cijena' )
				: array( 'naziv', 'sifra', 'marka', 'jedinica_mjere', 'cijena_za_jedinicu_mjere', 'maloprodajna_cijena', 'posebni_oblik_prodaje', 'naziv_posebnog_oblika_prodaje', 'sidrena_cijena', 'barkod', 'dostupnost' );
			$offset = ( $page - 1 ) * $per_page;
			$total  = 0;
			$items  = array();
			while ( true ) {
				$row = self::csv_io( static fn() => fgetcsv( $fh, 0, ';' ) );
				if ( false === $row ) {
					break;
				}
				if ( array( null ) === $row ) {
					continue;
				}
				if ( $total >= $offset && count( $items ) < $per_page ) {
					$row  = array_pad( $row, count( $keys ), '' );
					$item = array_combine( $keys, array_slice( array_map( 'strval', $row ), 0, count( $keys ) ) );
					foreach ( self::csv_text_keys() as $key ) {
						if ( isset( $item[ $key ] ) ) {
							$item[ $key ] = self::csv_safe_text_cell( $item[ $key ], true );
						}
					}
					$items[] = $item;
				}
				++$total;
			}
			$epoch = self::public_feed_epoch();
			if ( is_wp_error( $epoch ) ) {
				$result = $epoch;
			} elseif ( $epoch !== $feed['epoch'] ) {
				$result = self::feed_error( 'epoch_changed' );
			} elseif ( false !== $stat && feof( $fh ) && ftell( $fh ) === $stat['size'] ) {
				$result = array(
					'total' => $total,
					'items' => $items,
				);
			}
		} catch ( Throwable $error ) {
			self::log_csv_diagnostic( 'Public CSV page could not be read.' );
		} finally {
			if ( ! self::close_feed( $feed ) && ! is_wp_error( $result ) ) {
				$result = self::feed_error( 'generation_failed' );
			}
		}
		return $result;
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
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
					'schr_feed_epoch',
					$epoch
				)
			);
			if ( false === $written || self::read_feed_epoch() !== $epoch ) {
				return self::feed_error( 'state_io' );
			}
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
				$epoch = self::rotate_feed_epoch();
				if ( is_wp_error( $epoch ) ) {
					return $epoch;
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

	/** Records an intent before attempting the nonblocking state transition. */
	public static function invalidate_feed_cache(): void {
		$folder = self::feed_control_folder();
		if ( is_wp_error( $folder ) ) {
			// No filesystem journal: attempt an atomic revocation directly in the DB.
			if ( is_wp_error( self::rotate_feed_epoch() ) ) {
				self::log_csv_diagnostic( 'Feed invalidation could not persist either intent or epoch.' );
			}
			return;
		}
		$marker = $folder . '/pending-' . wp_generate_uuid4();
		// Even an empty/short file is an intent; its payload is never interpreted.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The local recovery journal must share the flock filesystem; even an empty partial local file is an intent.
		self::csv_io( static fn() => file_put_contents( $marker, 'pending' ) );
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
		$codec = 'csv' === $format ? '-text-v2' : '';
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
					$payload = self::build_xml_string( $kind );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Verify exact bytes written to the prepared spool; WP_Filesystem does not expose stream resources or byte counts.
					$ok = '' !== $payload && self::csv_io( static fn() => fwrite( $fh, $payload ) ) === strlen( $payload ) && self::csv_io( static fn() => fflush( $fh ) );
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

			$counts = self::kind_counts();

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
					$unchanged            = self::snapshot_kind_matches_current( $previous, $fingerprints, $counts, $kind );
					$daily_due            = 'product' === $kind && $product_day !== $today;
					$kind_status[ $kind ] = false === $was_nonempty ? 'became_nonempty' : ( $unchanged && ! $daily_due && self::snapshot_files_valid( $previous, $kind ) ? 'unchanged' : 'generated' );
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
				$kindbase = $base . '_' . $slug;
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
				$xml_ok = self::write_xml_to_file( $xml_path, $kind );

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

		SCHR_Data::walk_export_items_by_kind(
			$kind,
			static function ( WC_Product $product ) use ( $ctx, $kind ) {
				$values = array_map( 'strval', array_values( self::public_row( SCHR_Data::row_from_product( $product ), $kind ) ) );
				$json   = wp_json_encode( $values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				hash_update( $ctx, ( is_string( $json ) ? $json : '' ) . "\n" );
				return true;
			}
		);

		return hash_final( $ctx );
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
		if ( ! is_array( $last ) || ( ( $last['feed_epoch'] ?? '' ) !== $epoch && ! $receipt_matches ) ) {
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
			if ( ! self::snapshot_files_valid( $state, $kind ) || ( 'product' === $kind && wp_date( 'Y-m-d', (int) $state['timestamp'], wp_timezone() ) !== $today ) ) {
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
			$text_indices = 'service' === $kind ? array( 0, 2, 3 ) : array( 0, 1, 2, 3, 6, 7, 9, 10 );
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

		foreach ( $snapshots as $snapshot ) {
			if ( empty( $snapshot['timestamp'] ) || (int) $snapshot['timestamp'] >= $cutoff ) {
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
		foreach ( $expired as $snapshot ) {
			foreach ( array( 'csv_path', 'xml_path', 'product_csv_path', 'product_xml_path', 'service_csv_path', 'service_xml_path' ) as $key ) {
				if ( ! empty( $snapshot[ $key ] ) ) {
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
		$kind     = self::normalize_kind( $kind );
		$settings = SCHR_Plugin::get_settings();
		$seq      = max( 1, (int) get_option( 'schr_storage_number', 0 ) );
		$base     = self::filename_base( $settings, $seq, current_datetime() );
		return $base . '_' . self::kind_slug( $kind ) . '.' . $format;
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
