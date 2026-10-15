<?php
/**
 * Rolling WooCommerce price-history helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maintains rolling product-price history for special-sale reference prices.
 *
 * The 30-day reference is intentionally kept separate from the statutory
 * CSV/XML feed because it is a storefront/special-sale requirement rather
 * than a Sidrena CSV/XML field.
 */
final class SCHR_Price_History {
	public const META_MANUAL         = '_schr_lowest_30d_price';
	public const META_HISTORY        = '_schr_price_history';
	public const META_SALE_STARTED   = '_schr_special_sale_started_at';
	public const META_AUTO_REFERENCE = '_schr_lowest_30d_auto_reference';
	private const META_HISTORY_BASIS = '_schr_price_history_basis';
	private const WINDOW_DAYS        = 30;
	private const RETENTION_DAYS     = 40;
	private const REFERENCE_VERSION  = 2;

	/**
	 * Registers WooCommerce and scheduled price-history hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'before_product_save' ), 5, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'after_product_save_id' ), 25 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'after_product_save_id' ), 25 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'after_product_save_id' ), 25 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'after_product_save_id' ), 25 );
		add_action( 'schr_daily_snapshot', array( __CLASS__, 'record_all_products' ), 5 );
		add_action( 'schr_seed_price_history', array( __CLASS__, 'seed_current_prices' ) );

		if ( ! get_option( 'schr_price_history_seeded_v1', false ) && ! wp_next_scheduled( 'schr_seed_price_history' ) ) {
			wp_schedule_single_event( time() + 20, 'schr_seed_price_history' );
		}
	}

	/**
	 * Stores the previously persisted product price before WooCommerce saves new values.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function before_product_save( WC_Product $product ): void {
		$id = (int) $product->get_id();
		if ( ! $id ) {
			return; }

		self::ensure_history_basis( $product );

		// Persist the value that was actually stored before this save. This keeps
		// the pre-sale price even when regular/sale price is changed in one save.
		$old_price        = (string) get_post_meta( $id, '_price', true );
		$old_retail_price = SCHR_Data::public_retail_price( $product, $old_price );
		if ( '' !== $old_retail_price ) {
			self::append_history( $id, (float) $old_retail_price, time() - 1 );
		}
		// A price rise interrupts progressive reductions even when Woo retains
		// the same sale dates. Begin a new reference window, not the old campaign.
		if ( $product->is_on_sale() && '' !== $old_price && (float) $product->get_sale_price() > (float) $old_price && (int) get_post_meta( $id, self::META_SALE_STARTED, true ) > 0 ) {
			update_post_meta( $id, self::META_SALE_STARTED, time() );
			delete_post_meta( $id, self::META_AUTO_REFERENCE );
		}
		$from = $product->get_date_on_sale_from();
		if ( $product->is_on_sale() && $from && $from->getTimestamp() !== (int) get_post_meta( $id, '_sale_price_dates_from', true ) ) {
			update_post_meta( $id, self::META_SALE_STARTED, $from->getTimestamp() );
			delete_post_meta( $id, self::META_AUTO_REFERENCE );
		}

		self::sync_sale_start( $product );
	}

	/**
	 * Synchronizes sale state and records the current price after a product save.
	 *
	 * @param int $product_id Saved product ID.
	 */
	public static function after_product_save_id( int $product_id ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return; }
		self::sync_sale_start( $product );
		self::record_product( $product );
	}

	/**
	 * Records current prices for all export-managed products.
	 */
	public static function record_all_products(): void {
		SCHR_Exporter::prepare_history();
	}

	/**
	 * Records one current authoritative product during resumable reconciliation.
	 *
	 * @param WC_Product $product Product being reconciled.
	 */
	public static function reconcile_product( WC_Product $product ): void {
		self::sync_sale_start( $product );
		self::record_product( $product );
	}

	/**
	 * Seeds the price-history store with current product prices.
	 */
	public static function seed_current_prices(): void {
		if ( true === SCHR_Exporter::prepare_history() ) {
			update_option( 'schr_price_history_seeded_v1', time(), false );
		}
	}

	/**
	 * Records the current price for a product.
	 *
	 * @param WC_Product $product   Product to record.
	 * @param ?int       $timestamp Optional history timestamp.
	 */
	public static function record_product( WC_Product $product, ?int $timestamp = null ): void {
		self::ensure_history_basis( $product );
		$price = SCHR_Data::public_retail_price( $product );
		if ( '' === $price ) {
			return; }
		self::append_history( (int) $product->get_id(), (float) $price, null !== $timestamp ? $timestamp : time() );
	}

	/**
	 * Returns the manually confirmed 30-day reference price when available.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return string
	 */
	public static function manual_price( WC_Product $product ): string {
		$value = (string) $product->get_meta( self::META_MANUAL, true );
		return ( '' !== $value && is_numeric( $value ) && is_finite( (float) $value ) && (float) $value >= 0 ) ? wc_format_decimal( $value, wc_get_price_decimals() ) : '';
	}

	/**
	 * Returns the current 30-day reference-price state for a product.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return array{value:string,source:string,complete:bool,coverage_days:int}
	 */
	public static function state( WC_Product $product ): array {
		self::ensure_history_basis( $product );
		$manual = self::manual_price( $product );
		if ( '' !== $manual ) {
			return array(
				'value'         => $manual,
				'source'        => 'manual',
				'complete'      => true,
				'coverage_days' => self::WINDOW_DAYS,
			);
		}

		$end = self::reference_end_timestamp( $product );

		// Once a special sale begins, freeze the automatically calculated
		// pre-sale reference. Otherwise retention cleanup during a long sale
		// could eventually remove the historical entries that defined it.
		if ( $product->is_on_sale() ) {
			$snapshot = get_post_meta( (int) $product->get_id(), self::META_AUTO_REFERENCE, true );
			if ( is_array( $snapshot ) && self::REFERENCE_VERSION === (int) ( $snapshot['version'] ?? 0 ) && (int) ( $snapshot['sale_start'] ?? 0 ) === $end ) {
				return array(
					'value'         => (string) ( $snapshot['value'] ?? '' ),
					'source'        => (string) ( $snapshot['source'] ?? 'none' ),
					'complete'      => ! empty( $snapshot['complete'] ),
					'coverage_days' => (int) ( $snapshot['coverage_days'] ?? 0 ),
				);
			}
		}

		return self::calculate_from_history( (int) $product->get_id(), $end );
	}

	/**
	 * Returns the currently resolved lowest 30-day price for a product.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return string
	 */
	public static function lowest_price( WC_Product $product ): string {
		$state = self::state( $product );
		return $state['complete'] ? (string) $state['value'] : '';
	}

	/**
	 * Converts the stored base-location retail reference to Woo's storefront basis.
	 *
	 * History and manually verified references remain gross retail amounts. Reverse
	 * only the base tax when Woo stores net prices, then let Woo apply the visitor's
	 * display rules, including tax exemption, location and inclusive/exclusive mode.
	 *
	 * @param WC_Product $product Product whose tax class applies.
	 * @param string     $retail  Verified retail reference.
	 * @param string     $context Woo display context: shop or cart.
	 * @return float
	 */
	public static function display_price( WC_Product $product, string $retail, string $context = 'shop' ): float {
		$raw = (float) $retail;
		if ( wc_tax_enabled() && $product->is_taxable() && ! wc_prices_include_tax() ) {
			$rates = WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) );
			$raw  -= array_sum( WC_Tax::calc_tax( $raw, $rates, true ) );
		}
		return (float) wc_get_price_to_display(
			$product,
			array(
				'price'           => $raw,
				'display_context' => $context,
			)
		);
	}

	/**
	 * Returns an administrator-facing explanation of the current reference-price state.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return string
	 */
	public static function admin_status_text( WC_Product $product ): string {
		$state = self::state( $product );
		if ( 'manual' === $state['source'] ) {
			return SCHR_I18n::text( static fn() => __( 'A manually verified value is being used.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		if ( 'auto' === $state['source'] ) {
			/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
			return sprintf( SCHR_I18n::text( static fn() => __( 'Automatic calculation from the full 30-day history: %1$s', 'web-studio-sime-sidrena-cijena-hr' ) ), wp_strip_all_tags( wc_price( (float) $state['value'] ) ) );
		}
		if ( 'auto_partial' === $state['source'] ) {
			/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
			return sprintf( SCHR_I18n::text( static fn() => __( 'Automatic history currently covers %1$d days. For a discount, verify the value or enter it manually.', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $state['coverage_days'] );
		}
		return SCHR_I18n::text( static fn() => __( 'The plugin does not yet have enough history. For a discount, enter the verified lowest price from the previous 30 days.', 'web-studio-sime-sidrena-cijena-hr' ) );
	}

	/**
	 * Synchronizes stored sale-start metadata and freezes the automatic reference when needed.
	 *
	 * @param WC_Product $product Product to synchronize.
	 */
	private static function sync_sale_start( WC_Product $product ): void {
		self::ensure_history_basis( $product );
		$id = (int) $product->get_id();
		if ( ! $id ) {
			return; }

		if ( ! $product->is_on_sale() ) {
			delete_post_meta( $id, self::META_SALE_STARTED );
			delete_post_meta( $id, self::META_AUTO_REFERENCE );
			return;
		}

		$from       = $product->get_date_on_sale_from();
		$stored     = (int) get_post_meta( $id, self::META_SALE_STARTED, true );
		$sale_start = $stored > 0 ? $stored : ( $from ? $from->getTimestamp() : 0 );
		if ( $sale_start <= 0 ) {
			$sale_start = time(); }

		update_post_meta( $id, self::META_SALE_STARTED, $sale_start );
		self::freeze_reference_if_needed( $id, $sale_start );
	}


	/**
	 * Ensures that stored automatic history uses the current public-retail price basis.
	 *
	 * Legacy versions stored raw WooCommerce prices. When catalog prices were entered
	 * excluding tax, those old entries cannot be safely mixed with new tax-inclusive
	 * retail history. In that case the automatic history is reset and starts collecting
	 * clean values again; administrators can use the manual verified 30-day value until
	 * sufficient new history exists.
	 *
	 * @param WC_Product $product Product whose history basis should be checked.
	 */
	private static function ensure_history_basis( WC_Product $product ): void {
		$id = (int) $product->get_id();
		if ( $id <= 0 ) {
			return;
		}

		$current_basis = self::history_basis_signature( $product );
		$stored_basis  = (string) get_post_meta( $id, self::META_HISTORY_BASIS, true );
		if ( $stored_basis === $current_basis ) {
			return;
		}

		$history        = get_post_meta( $id, self::META_HISTORY, true );
		$automatic_ref  = get_post_meta( $id, self::META_AUTO_REFERENCE, true );
		$sale_started   = (int) get_post_meta( $id, self::META_SALE_STARTED, true );
		$has_auto_state = ( is_array( $history ) && ! empty( $history ) ) || is_array( $automatic_ref ) || $sale_started > 0;
		$legacy_basis   = '' === $stored_basis;
		$must_reset     = $has_auto_state && ( ! $legacy_basis || self::legacy_history_requires_reset( $product ) );

		if ( $must_reset ) {
			delete_post_meta( $id, self::META_HISTORY );
			delete_post_meta( $id, self::META_AUTO_REFERENCE );
			delete_post_meta( $id, self::META_SALE_STARTED );
		}

		update_post_meta( $id, self::META_HISTORY_BASIS, $current_basis );
	}

	/**
	 * Returns a signature for the tax context used by automatic retail-price history.
	 *
	 * If the WooCommerce tax configuration changes later, automatic history is reset
	 * rather than mixing values calculated under two different tax bases.
	 *
	 * @param WC_Product $product Product whose tax context is being fingerprinted.
	 *
	 * @return string
	 */
	private static function history_basis_signature( WC_Product $product ): string {
		$payload = array(
			'version'        => 2,
			'tax_enabled'    => wc_tax_enabled(),
			'prices_include' => wc_prices_include_tax(),
			'tax_status'     => $product->get_tax_status(),
			'tax_class'      => $product->get_tax_class( 'unfiltered' ),
			'round_subtotal' => (string) get_option( 'woocommerce_tax_round_at_subtotal', 'no' ),
			'base_rates'     => array(),
		);

		if ( wc_tax_enabled() && $product->is_taxable() && ! wc_prices_include_tax() ) {
			$payload['base_rates'] = WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) );
		}

		return 'retail-v2-' . md5( (string) wp_json_encode( $payload ) );
	}

	/**
	 * Checks whether unversioned legacy history must be discarded before reuse.
	 *
	 * @param WC_Product $product Product whose old stored prices are being assessed.
	 *
	 * @return bool
	 */
	private static function legacy_history_requires_reset( WC_Product $product ): bool {
		$probe = SCHR_Data::public_retail_price( $product, '100' );
		if ( '' === $probe ) {
			return false;
		}

		return abs( (float) $probe - 100.0 ) > 0.00001;
	}

	/**
	 * Returns the timestamp that ends the 30-day reference window.
	 *
	 * @param WC_Product $product Product to inspect.
	 *
	 * @return int
	 */
	private static function reference_end_timestamp( WC_Product $product ): int {
		if ( $product->is_on_sale() ) {
			$stored = (int) get_post_meta( (int) $product->get_id(), self::META_SALE_STARTED, true );
			if ( $stored > 0 ) {
				return $stored; }
			$from = $product->get_date_on_sale_from();
			if ( $from ) {
				return $from->getTimestamp(); }
		}
		return time();
	}

	/**
	 * Persists the automatic 30-day reference when a special sale starts.
	 *
	 * @param int $product_id Product ID.
	 * @param int $sale_start Sale-start timestamp.
	 */
	private static function freeze_reference_if_needed( int $product_id, int $sale_start ): void {
		$existing = get_post_meta( $product_id, self::META_AUTO_REFERENCE, true );
		if ( is_array( $existing ) && self::REFERENCE_VERSION === (int) ( $existing['version'] ?? 0 ) && (int) ( $existing['sale_start'] ?? 0 ) === $sale_start ) {
			return; }
		$state = self::calculate_from_history( $product_id, $sale_start );
		update_post_meta(
			$product_id,
			self::META_AUTO_REFERENCE,
			array(
				'version'       => self::REFERENCE_VERSION,
				'sale_start'    => $sale_start,
				'value'         => (string) $state['value'],
				'source'        => (string) $state['source'],
				'complete'      => ! empty( $state['complete'] ),
				'coverage_days' => (int) $state['coverage_days'],
			)
		);
	}

	/**
	 * Calculates the lowest price and history coverage for the preceding 30-day window.
	 *
	 * @param int $product_id Product ID.
	 * @param int $end        Reference-window end timestamp.
	 *
	 * @return array{value:string,source:string,complete:bool,coverage_days:int}
	 */
	private static function calculate_from_history( int $product_id, int $end ): array {
		$end_date          = ( new DateTimeImmutable( '@' . $end ) )->setTimezone( wp_timezone() );
		$start             = $end_date->modify( '-30 days' )->getTimestamp();
		$history           = self::history( $product_id );
		$prices            = array();
		$oldest_before_end = 0;
		$carry             = null;

		foreach ( $history as $entry ) {
			$ts    = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
			$price = isset( $entry['price'] ) ? (float) $entry['price'] : -1;
			if ( $ts <= 0 || ! is_finite( $price ) || $price < 0 || $ts >= $end ) {
				continue; }
			if ( 0 === $oldest_before_end || $ts < $oldest_before_end ) {
				$oldest_before_end = $ts; }
			// The latest event at/before the boundary remains in force until the
			// next recorded change. An earlier lower price superseded before the
			// boundary must not participate in this window.
			if ( $ts <= $start ) {
				$carry = $price;
			}
			if ( $ts > $start ) {
				$prices[] = $price; }
		}
		if ( null !== $carry ) {
			$prices[] = $carry;
		}

		if ( ! $prices ) {
			return array(
				'value'         => '',
				'source'        => 'none',
				'complete'      => false,
				'coverage_days' => 0,
			);
		}

		$complete = null !== $carry;
		$coverage = $complete ? self::WINDOW_DAYS : ( $oldest_before_end ? min( self::WINDOW_DAYS - 1, max( 0, (int) floor( ( $end - $oldest_before_end ) / DAY_IN_SECONDS ) ) ) : 0 );
		return array(
			'value'         => wc_format_decimal( min( $prices ), wc_get_price_decimals() ),
			'source'        => $complete ? 'auto' : 'auto_partial',
			'complete'      => $complete,
			'coverage_days' => $coverage,
		);
	}

	/**
	 * Appends one normalized price-history entry and removes stale history.
	 *
	 * @param int   $product_id Product ID.
	 * @param float $price      Price value.
	 * @param int   $timestamp  History timestamp.
	 */
	private static function append_history( int $product_id, float $price, int $timestamp ): void {
		if ( $product_id <= 0 || ! is_finite( $price ) || $price < 0 || $timestamp <= 0 ) {
			return; }
		$history = self::history( $product_id );
		$last    = $history ? end( $history ) : null;
		if ( is_array( $last ) && isset( $last['price'], $last['ts'] ) && abs( (float) $last['price'] - $price ) < 0.00001 && abs( $timestamp - (int) $last['ts'] ) < 6 * HOUR_IN_SECONDS ) {
			return;
		}

		$history[] = array(
			'ts'    => $timestamp,
			'price' => $price,
		);
		usort( $history, static fn( $a, $b ) => (int) ( $a['ts'] ?? 0 ) <=> (int) ( $b['ts'] ?? 0 ) );
		$cutoff = time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS );
		$carry  = null;
		$recent = array();
		foreach ( $history as $entry ) {
			if ( (int) $entry['ts'] < $cutoff ) {
				$carry = $entry;
			} else {
				$recent[] = $entry;
			}
		}
		// Keep the final carry-in event as evidence of an unchanged price. The
		// bounded entry cap still makes truncated dense history explicitly partial.
		$history = null === $carry ? $recent : array_merge( array( $carry ), $recent );
		if ( count( $history ) > 180 ) {
			$history = array_slice( $history, -180 ); }
		update_post_meta( $product_id, self::META_HISTORY, $history );
	}

	/**
	 * Returns normalized price-history entries ordered by timestamp.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return array
	 */
	private static function history( int $product_id ): array {
		$history = get_post_meta( $product_id, self::META_HISTORY, true );
		if ( ! is_array( $history ) ) {
			return array(); }
		$history = array_values( array_filter( $history, static fn( $entry ) => is_array( $entry ) && isset( $entry['ts'], $entry['price'] ) && is_numeric( $entry['ts'] ) && is_numeric( $entry['price'] ) && is_finite( (float) $entry['price'] ) && (float) $entry['price'] >= 0 && (int) $entry['ts'] > 0 ) );
		usort( $history, static fn( $a, $b ) => (int) $a['ts'] <=> (int) $b['ts'] );
		return $history;
	}
}
