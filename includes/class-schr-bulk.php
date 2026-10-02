<?php
/**
 * AJAX bulk-operation helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles nonce-protected batch updates for managed WooCommerce products.
 */
final class SCHR_Bulk {
	private const BATCH_SIZE = 40;
	private const QUEUE_TTL  = 30 * MINUTE_IN_SECONDS;

	/**
	 * Registers AJAX endpoints for bulk status and processing.
	 */
	public static function init(): void {
		add_action( 'wp_ajax_schr_bulk_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_schr_bulk_process', array( __CLASS__, 'ajax_process' ) );
	}

	/**
	 * Returns current bulk-operation counts and preview data.
	 */
	public static function ajax_status(): void {
		self::authorize();
		self::clear_user_queues();
		wp_send_json_success( self::status_payload() );
	}

	/**
	 * Processes one nonce-protected batch of a selected bulk operation.
	 */
	public static function ajax_process(): void {
		self::authorize();

		// authorize() verifies both capability and AJAX nonce before request data is read.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$allowed   = array( 'populate_anchor', 'sale_name', 'mark_introduced' );
		if ( ! in_array( $operation, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Unknown bulk action.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 400 );
		}

		$sale_name = sanitize_text_field( wp_unslash( $_POST['sale_name'] ?? 'Akcijska prodaja' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === trim( $sale_name ) ) {
			$sale_name = 'Akcijska prodaja'; }

		$queue     = self::load_or_build_queue( $operation );
		$batch_ids = array_splice( $queue, 0, self::BATCH_SIZE );
		$changed   = 0;
		$skipped   = 0;

		foreach ( $batch_ids as $product_id ) {
			$product = wc_get_product( (int) $product_id );
			if ( ! $product instanceof WC_Product || ! self::matches_operation( $operation, $product ) ) {
				++$skipped;
				continue;
			}

			if ( 'populate_anchor' === $operation ) {
				$regular = $product->get_regular_price();
				$anchor  = SCHR_Data::public_retail_price( $product, $regular );
				if ( '' === $anchor ) {
					++$skipped;
					continue; }
				$product->update_meta_data( SCHR_Data::META_ANCHOR_PRICE, $anchor );
				if ( '' === $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true ) ) {
					$settings = SCHR_Plugin::get_settings();
					$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $settings['default_anchor_date'] );
				}
				$product->save_meta_data();
				++$changed;
				continue;
			}

			if ( 'sale_name' === $operation ) {
				$product->update_meta_data( SCHR_Data::META_SPECIAL_SALE_NAME, $sale_name );
				$product->save_meta_data();
				++$changed;
				continue;
			}

			$product->update_meta_data( SCHR_Data::META_INTRODUCED_LATER, 'yes' );
			if ( '' === $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true ) ) {
				$settings = SCHR_Plugin::get_settings();
				$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $settings['default_anchor_date'] );
			}
			$product->save_meta_data();
			++$changed;
		}

		if ( $queue ) {
			set_transient( self::queue_key( $operation ), $queue, self::QUEUE_TTL );
		} else {
			delete_transient( self::queue_key( $operation ) );
		}

		if ( $changed > 0 ) {
			SCHR_Exporter::after_direct_data_change(); }

		$key     = self::count_key( $operation );
		$payload = array(
			$key            => count( $queue ),
			'batch_changed' => $changed,
			'batch_skipped' => $skipped,
			'batch_size'    => self::BATCH_SIZE,
			'remaining'     => count( $queue ),
		);
		wp_send_json_success( $payload );
	}

	/**
	 * Builds current bulk-operation counts and preview labels.
	 *
	 * @return array
	 */
	public static function status_payload(): array {
		$missing_anchor        = 0;
		$missing_sale_name     = 0;
		$introduced_candidates = 0;
		$previews              = array(
			'populate_anchor' => array(),
			'sale_name'       => array(),
			'mark_introduced' => array(),
		);

		$stats = SCHR_Data::walk_managed_products(
			static function ( WC_Product $product ) use ( &$missing_anchor, &$missing_sale_name, &$introduced_candidates, &$previews ) {
				if ( self::is_missing_anchor_candidate( $product ) ) {
					$missing_anchor++;
					if ( count( $previews['populate_anchor'] ) < 5 ) {
						$previews['populate_anchor'][] = SCHR_Data::display_name( $product ); }
				}
				if ( self::is_sale_name_candidate( $product ) ) {
					$missing_sale_name++;
					if ( count( $previews['sale_name'] ) < 5 ) {
						$previews['sale_name'][] = SCHR_Data::display_name( $product ); }
				}
				if ( self::is_introduced_candidate( $product ) ) {
					$introduced_candidates++;
					if ( count( $previews['mark_introduced'] ) < 5 ) {
						$previews['mark_introduced'][] = SCHR_Data::display_name( $product ); }
				}
				return true;
			}
		);

		return array(
			'total_managed'         => (int) $stats['rows'],
			'total_export'          => SCHR_Data::count_export_products(),
			'missing_anchor'        => $missing_anchor,
			'missing_sale_name'     => $missing_sale_name,
			'introduced_candidates' => $introduced_candidates,
			'previews'              => $previews,
		);
	}

	/**
	 * Loads the current user queue or builds a fresh queue for an operation.
	 *
	 * @param string $operation Bulk-operation key.
	 *
	 * @return array
	 */
	private static function load_or_build_queue( string $operation ): array {
		$key   = self::queue_key( $operation );
		$queue = get_transient( $key );
		if ( is_array( $queue ) ) {
			return array_values( array_map( 'absint', $queue ) ); }

		$queue = array();
		SCHR_Data::walk_managed_products(
			static function ( WC_Product $product ) use ( $operation, &$queue ) {
				if ( self::matches_operation( $operation, $product ) ) {
					$queue[] = $product->get_id(); }
				return true;
			}
		);
		set_transient( $key, $queue, self::QUEUE_TTL );
		return $queue;
	}

	/**
	 * Checks whether a product currently matches a requested bulk operation.
	 *
	 * @param string     $operation Bulk-operation key.
	 * @param WC_Product $product   Product to inspect.
	 *
	 * @return bool
	 */
	private static function matches_operation( string $operation, WC_Product $product ): bool {
		if ( 'populate_anchor' === $operation ) {
			return self::is_missing_anchor_candidate( $product ); }
		if ( 'sale_name' === $operation ) {
			return self::is_sale_name_candidate( $product ); }
		if ( 'mark_introduced' === $operation ) {
			return self::is_introduced_candidate( $product ); }
		return false;
	}

	/**
	 * Returns the response count key for a bulk operation.
	 *
	 * @param string $operation Bulk-operation key.
	 *
	 * @return string
	 */
	private static function count_key( string $operation ): string {
		if ( 'populate_anchor' === $operation ) {
			return 'missing_anchor'; }
		if ( 'sale_name' === $operation ) {
			return 'missing_sale_name'; }
		return 'introduced_candidates';
	}

	/**
	 * Returns the current user's transient key for a bulk operation queue.
	 *
	 * @param string $operation Bulk-operation key.
	 *
	 * @return string
	 */
	private static function queue_key( string $operation ): string {
		return 'schr_bulkq_' . get_current_user_id() . '_' . sanitize_key( $operation );
	}

	/**
	 * Clears all bulk-operation queues for the current user.
	 */
	private static function clear_user_queues(): void {
		foreach ( array( 'populate_anchor', 'sale_name', 'mark_introduced' ) as $operation ) {
			delete_transient( self::queue_key( $operation ) );
		}
	}

	/**
	 * Checks whether a product is eligible for bulk anchor-price population.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return bool
	 */
	private static function is_missing_anchor_candidate( WC_Product $product ): bool {
		if ( '' !== SCHR_Data::anchor_price( $product ) ) {
			return false; }
		if ( 'yes' === $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ) {
			return false; }
		return '' !== $product->get_regular_price();
	}

	/**
	 * Checks whether an on-sale product is missing the special-sale name.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return bool
	 */
	private static function is_sale_name_candidate( WC_Product $product ): bool {
		return $product->is_on_sale() && '' === trim( (string) $product->get_meta( SCHR_Data::META_SPECIAL_SALE_NAME, true ) );
	}

	/**
	 * Checks whether a product is eligible to be marked as introduced after the reference date.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return bool
	 */
	private static function is_introduced_candidate( WC_Product $product ): bool {
		if ( '' !== SCHR_Data::anchor_price( $product ) ) {
			return false; }
		if ( 'yes' === $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ) {
			return false; }
		return SCHR_Data::is_introduced_after_default_reference_date( $product );
	}

	/**
	 * Verifies WooCommerce capability and AJAX nonce for bulk operations.
	 */
	private static function authorize(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'You do not have permission for this action.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 403 );
		}
		check_ajax_referer( 'schr_bulk_nonce', 'nonce' );
	}
}
