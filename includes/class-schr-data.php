<?php
/**
 * WooCommerce data helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Provides product metadata, validation and catalog iteration helpers.
 */
final class SCHR_Data {
	public const META_ANCHOR_PRICE      = '_schr_anchor_price';
	public const META_ANCHOR_DATE       = '_schr_anchor_date';
	public const META_ITEM_KIND         = '_schr_item_kind';
	public const META_SPECIAL_SALE_NAME = '_schr_special_sale_name';
	public const META_BRAND             = '_schr_brand';
	public const META_BARCODE           = '_schr_barcode';
	public const META_NET_QUANTITY      = '_schr_net_quantity';
	public const META_EAN               = '_schr_ean';
	public const META_UNIT              = '_schr_unit';
	public const META_UNIT_PRICE        = '_schr_unit_price';
	public const META_INTRODUCED_LATER  = '_schr_introduced_later';
	public const SCAN_BATCH_SIZE        = 100;

	/**
	 * Prime a bounded batch without constructing all catalog objects.
	 *
	 * Woo custom metadata needs meta IDs, which the WP metadata cache omits.
	 * Raw records are passed through the native data-store filter per object.
	 *
	 * @param array $ids Current batch of product identifiers.
	 * @return array
	 * @throws RuntimeException When the metadata batch cannot be read.
	 */
	private static function prime_export_batch( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		// A direct Woo metadata save may leave a modern cached product instance stale.
		// Reload the native object before preserving any metadata changed by its read hooks.
		$cache_class   = \Automattic\WooCommerce\Internal\Caches\ProductCache::class;
		$product_cache = class_exists( $cache_class ) ? wc_get_container()->get( $cache_class ) : null;
		if ( null !== $product_cache ) {
			foreach ( $ids as $id ) {
				$product_cache->remove( (int) $id );
			}
		}
		_prime_post_caches( $ids, true, true );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only literal integer placeholders are assembled; table and all IDs are prepared. Request-local native Woo metadata hydration avoids N+1 reads and stale persistent caches.
		$records = $wpdb->get_results( $wpdb->prepare( "SELECT post_id,meta_id,meta_key,meta_value FROM %i WHERE post_id IN ($placeholders) ORDER BY meta_id", array_merge( array( $wpdb->postmeta ), $ids ) ) );
		if ( ! is_array( $records ) ) {
			throw new RuntimeException( 'schr_metadata_read' );
		}
		$out = array();
		foreach ( (array) $records as $record ) {
			$out[ (int) $record->post_id ][] = $record;
		}
		return $out;
	}

	/**
	 * Hydrate through native Woo filtering; custom non-CPT stores read normally.
	 *
	 * @param WC_Product|false|null $product Loaded native object.
	 * @param array                 $records Bounded raw metadata collection.
	 */
	private static function hydrate_export_meta( $product, array $records ): void {
		if ( ! $product instanceof WC_Product || ! isset( $records[ $product->get_id() ] ) ) {
			return;
		}
		$store = $product->get_data_store();
		if ( ! is_a( $store->get_current_class_name(), 'WC_Product_Data_Store_CPT', true ) ) {
			return;
		}
		// A read hook may already have loaded/changed metadata. Never overwrite it.
		// This closure only inspects the inherited WC_Data field, without mutation.
		static $inspect = null;
		if ( null === $inspect ) {
			$inspect = Closure::bind(
				static function ( WC_Data $product_data ): bool {
					$data = get_object_vars( $product_data );
					return ! array_key_exists( 'meta_data', $data ) || null !== $data['meta_data'];
				},
				null,
				WC_Data::class
			);
		}
		if ( $inspect( $product ) ) {
			return;
		}
		$product->init_meta_data( $store->filter_raw_meta_data( $product, $records[ $product->get_id() ] ) );
	}

	/**
	 * Drop only processed batch cache entries, never flush a site's object cache.
	 *
	 * @param array $ids Processed product identifiers.
	 */
	private static function release_export_batch( array $ids ): void {
		$cache_class   = \Automattic\WooCommerce\Internal\Caches\ProductCache::class;
		$product_cache = class_exists( $cache_class ) ? wc_get_container()->get( $cache_class ) : null;
		foreach ( $ids as $id ) {
			if ( null !== $product_cache ) {
				$product_cache->remove( (int) $id );
			}
			wp_cache_delete( (int) $id, 'posts' );
			wp_cache_delete( (int) $id, 'post_meta' );
			foreach ( array_unique( array_merge( get_object_taxonomies( 'product' ), get_object_taxonomies( 'product_variation' ) ) ) as $taxonomy ) {
				$terms = wp_cache_get( (int) $id, $taxonomy . '_relationships' );
				foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
					wp_cache_delete( (int) $term_id, 'terms' );
					wp_cache_delete( (int) $term_id, 'term_meta' );
				}
				wp_cache_delete( (int) $id, $taxonomy . '_relationships' );
			}
		}
	}

	/**
	 * Returns the plugin item type for a WooCommerce product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function item_kind( WC_Product $product ): string {
		$value = (string) $product->get_meta( self::META_ITEM_KIND, true );
		if ( in_array( $value, array( 'product', 'service' ), true ) ) {
			return $value;
		}
		$settings = SCHR_Plugin::get_settings();
		return 'product' === $settings['default_item_kind'] ? 'product' : 'service';
	}

	/**
	 * Returns the stored base price for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function reference_group( WC_Product $product ): string {
		if ( 'service' === self::item_kind( $product ) ) {
			return '2026'; }
		$group = (string) $product->get_meta( '_schr_reference_group', true );
		return '2025' === $group || ( '' === $group && '2025-05-02' === self::anchor_date( $product ) ) ? '2025' : '2026';
	}
	/** Public display respects an explicit price-level exception without changing storage.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string Display price.
	 */
	public static function display_anchor_price( WC_Product $product ): string {
		return ( self::price_on_request( $product ) || ! self::has_retail_price( $product ) || SCHR_Legal::exception( (string) $product->get_meta( '_schr_base_exception', true ) ) ) ? '' : self::anchor_price( $product );
	}
	/** Anchor price.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function anchor_price( WC_Product $product ): string {
		return (string) $product->get_meta( self::META_ANCHOR_PRICE, true );
	}

	/**
	 * Returns the effective anchor date for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function anchor_date( WC_Product $product ): string {
		$date = (string) $product->get_meta( self::META_ANCHOR_DATE, true );
		if ( $date ) {
			return $date;
		}
		$settings = SCHR_Plugin::get_settings();
		return (string) $settings['default_anchor_date'];
	}

	/**
	 * Check a merchant-entered first listing date without inferring missing history.
	 *
	 * @param string $date ISO calendar date.
	 * @return bool
	 *
	 * @param string $group Group.
	 */
	public static function is_first_listing_date( string $date, string $group = '2026' ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts ) ) {
			return false;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) && $date > ( '2025' === $group ? '2025-05-02' : '2026-09-10' ) && $date <= wp_date( 'Y-m-d' );
	}

	/**
	 * Returns the normalized special-sale name for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function special_sale_name( WC_Product $product ): string {
		return SCHR_I18n::normalize_special_sale_name( (string) $product->get_meta( self::META_SPECIAL_SALE_NAME, true ) );
	}

	/**
	 * Returns the public retail price including base-location tax when applicable.
	 *
	 * The public machine-readable price list must be deterministic and must not
	 * vary with the current visitor/customer tax location.
	 *
	 * @param WC_Product  $product   WooCommerce product.
	 * @param string|null $raw_price Optional WooCommerce-stored price to convert.
	 *
	 * @return string
	 */
	public static function public_retail_price( WC_Product $product, ?string $raw_price = null ): string {
		$price = null === $raw_price ? $product->get_price() : $raw_price;
		if ( self::price_on_request( $product ) || ( null === $raw_price && ! self::has_retail_price( $product ) ) || ! is_numeric( $price ) ) {
			return '';
		}

		$amount = (float) $price;
		if ( ! wc_tax_enabled() || ! $product->is_taxable() || wc_prices_include_tax() ) {
			return wc_format_decimal( $amount, wc_get_price_decimals() );
		}

		$tax_rates = WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) );
		if ( ! $tax_rates ) {
			return wc_format_decimal( $amount, wc_get_price_decimals() );
		}

		$taxes = WC_Tax::calc_tax( $amount, $tax_rates, false );
		if ( 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			$tax_total = array_sum( $taxes );
		} else {
			$tax_total = array_sum( array_map( 'wc_round_tax_total', $taxes ) );
		}

		return wc_format_decimal( $amount + $tax_total, wc_get_price_decimals() );
	}

	/**
	 * Whether the merchant explicitly uses individual quotations for this item.
	 *
	 * @param WC_Product $product Product or independently configured variation.
	 */
	public static function price_on_request( WC_Product $product ): bool {
		return 'yes' === $product->get_meta( '_schr_price_on_request', true ) && ! self::is_variable_like( $product );
	}

	/**
	 * A stored numeric WooCommerce price includes a genuine zero.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function has_retail_price( WC_Product $product ): bool {
		return is_numeric( $product->get_price( 'edit' ) );
	}

	/**
	 * Effective price-list exception, independent of storefront pricing mode.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function list_exception( WC_Product $product ): string {
		$reason = (string) $product->get_meta( '_schr_list_exception', true );
		if ( self::price_on_request( $product ) && ( ! in_array( $reason, array( 'personalised', 'dynamic_incomparable' ), true ) || '' === trim( (string) $product->get_meta( '_schr_exception_note', true ) ) ) ) {
			return '';
		}
		return $reason;
	}

	/**
	 * Builds a normalized public/export row from a WooCommerce product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return array
	 */
	public static function row_from_product( WC_Product $product ): array {
		$kind          = self::item_kind( $product );
		$current_price = self::public_retail_price( $product );
		$on_sale       = '' !== $current_price && $product->is_on_sale();
		$anchor        = '' === $current_price ? '' : self::anchor_price( $product );
		$lowest_30d    = SCHR_Price_History::state( $product );
		$introduced    = 'yes' === $product->get_meta( self::META_INTRODUCED_LATER, true );

		$is_product = 'product' === $kind;

		return array(
			'id'                  => $product->get_id(),
			'parent_id'           => $product->get_parent_id(),
			'item_kind'           => $kind,
			'name'                => self::display_name( $product ),
			// Product-only identifiers and unit data must not leak into service rows.
			// A WooCommerce product may still contain old metadata after the item kind
			// is changed from Product to Service, so blank these fields at export time.
			'sku'                 => $is_product ? (string) $product->get_sku() : '',
			'brand'               => $is_product ? self::brand( $product ) : '',
			'unit'                => $is_product ? (string) $product->get_meta( self::META_UNIT, true ) : '',
			'unit_price'          => $is_product && '' !== $current_price ? (string) $product->get_meta( self::META_UNIT_PRICE, true ) : '',
			'retail_price'        => $current_price,
			'price_state'         => self::price_on_request( $product ) ? 'on_request' : ( '' === $current_price ? 'missing' : 'fixed' ),
			'special_sale'        => $on_sale ? 'DA' : 'NE',
			'special_sale_name'   => $on_sale ? self::special_sale_name( $product ) : '',
			'lowest_30d_price'    => $on_sale ? (string) $lowest_30d['value'] : '',
			'lowest_30d_source'   => $on_sale ? (string) $lowest_30d['source'] : '',
			'lowest_30d_complete' => $on_sale ? (bool) $lowest_30d['complete'] : true,
			'anchor_price'        => '' === $anchor ? '' : wc_format_decimal( $anchor, wc_get_price_decimals() ),
			'anchor_date'         => self::anchor_date( $product ),
			'barcode'             => $is_product ? self::barcode( $product ) : '',
			'base_exception'      => (string) $product->get_meta( '_schr_base_exception', true ),
			'list_exception'      => self::list_exception( $product ),
			'net_quantity'        => $is_product ? (string) $product->get_meta( self::META_NET_QUANTITY, true ) : '',
			'ean_barcode'         => $is_product ? (string) $product->get_meta( self::META_EAN, true ) : '',
			'availability'        => $is_product ? ( $product->is_in_stock() ? 'dostupno' : 'nedostupno' ) : '',
			'introduced_later'    => $introduced ? 'DA' : 'NE',
			'url'                 => get_permalink( 0 < $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ),
			'currency'            => get_woocommerce_currency(),
			'validation'          => self::validate_product( $product ),
		);
	}

	/**
	 * Returns a human-readable product or variation name.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function display_name( WC_Product $product ): string {
		$variation = null;
		if ( $product instanceof WC_Product_Variation ) {
			$variation = $product;
		} elseif ( $product->is_type( 'variation' ) ) {
			$resolved = wc_get_product( $product->get_id() );
			if ( $resolved instanceof WC_Product_Variation ) {
				$variation = $resolved;
			}
		}

		if ( $variation instanceof WC_Product_Variation ) {
			$parent = wc_get_product( $variation->get_parent_id() );
			$base   = $parent ? $parent->get_name() : $variation->get_name();
			$attrs  = wc_get_formatted_variation( $variation, true, false, false );
			return trim( $base . ( $attrs ? ' – ' . wp_strip_all_tags( $attrs ) : '' ) );
		}

		return $product->get_name();
	}

	/**
	 * Validates the price-list metadata for a WooCommerce product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return array
	 */
	public static function validate_product( WC_Product $product ): array {
		if ( self::price_on_request( $product ) ) {
			$reason = self::list_exception( $product );
			if ( '' !== $reason ) {
				return array();
			}
			$message = sprintf(
				/* translators: 1: product name, 2: product ID. */
				SCHR_I18n::text( static fn() => __( '%1$s (#%2$d): Price on request requires a documented price-list exception or a published numerical price.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				self::display_name( $product ),
				$product->get_id()
			);
			return array( $message );
		}
		$issues      = array();
		$kind        = self::item_kind( $product );
		$anchor      = self::anchor_price( $product );
		$introduced  = 'yes' === $product->get_meta( self::META_INTRODUCED_LATER, true );
		$anchor_date = trim( self::anchor_date( $product ) );
		$rule        = SCHR_Legal::base_rule( self::reference_group( $product ), $kind, $introduced, $anchor_date, 'yes' === $product->get_meta( '_schr_reference_sale', true ) );
		if ( str_contains( $rule['source'], 'before_sale' ) || 'previous_retail_price' === $rule['source'] ) {
			if ( '' === trim( (string) $product->get_meta( '_schr_base_evidence', true ) ) ) {
				$issues[] = SCHR_Legal::evidence_help( 'en' !== SCHR_Plugin::get_settings()['ui_language'] ); }
		}

		if ( ! self::has_retail_price( $product ) && ! SCHR_Legal::exception( self::list_exception( $product ) ) ) {
			$issues[] = sprintf(
				/* translators: 1: product name, 2: product ID. */
				SCHR_I18n::text( static fn() => __( '%1$s (#%2$d): A valid retail price is missing.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				self::display_name( $product ),
				$product->get_id()
			);
		}
		if ( '' === $anchor && ! SCHR_Legal::exception( (string) $product->get_meta( '_schr_base_exception', true ) ) ) {
			if ( $introduced ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Base price is missing. The item is marked as introduced after the reference date; verify that this flag is correct.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			} else {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Base price is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			}
		}
		if ( $introduced ) {
			if ( ! self::is_first_listing_date( $anchor_date, self::reference_group( $product ) ) ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Verify the first listing date for the item introduced after the reference date.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			}
		} elseif ( 'service' === $kind && '2026-09-10' !== $anchor_date ) {
			$issues[] = SCHR_I18n::text( static fn() => __( 'For a service, the reference date under the current Decision should be 10.09.2026.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		} elseif ( 'product' === $kind && ! in_array( $anchor_date, array( '2026-09-10', '2025-05-02' ), true ) ) {
			$issues[] = SCHR_I18n::text( static fn() => __( 'The product reference date is not one of the currently prescribed dates (10.09.2026. or, only for previously covered product categories, 02.05.2025.).', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		}
		if ( $product->is_on_sale() && '' === trim( self::special_sale_name( $product ) ) ) {
			$issues[] = SCHR_I18n::text( static fn() => __( 'The item is discounted, but the name of the special form of sale is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		}
		if ( $product->is_on_sale() && 'product' === $kind ) {
			$lowest = SCHR_Price_History::state( $product );
			if ( '' === (string) $lowest['value'] ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'The discounted product is missing the lowest price from the previous 30 days.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			} elseif ( 'auto_partial' === (string) $lowest['source'] ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Automatic price history does not yet cover a full 30 days; verify or enter the value manually.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			}
		}
		if ( 'product' === $kind ) {
			if ( '' === trim( (string) $product->get_sku() ) ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Product SKU is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ); }
			if ( '' === trim( self::brand( $product ) ) ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Product brand is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ); }
			$unit       = trim( (string) $product->get_meta( self::META_UNIT, true ) );
			$unit_price = trim( (string) $product->get_meta( self::META_UNIT_PRICE, true ) );
			if ( '' !== $unit_price && '' === $unit ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'A unit price is entered, but the unit of measure is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ); }
			if ( '' !== $unit && '' === $unit_price ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'A unit of measure is entered, but the unit price is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ); }
		}
		return $issues;
	}


	/**
	 * Returns a cached summary of technical validation for published items.
	 *
	 * @param bool $fresh Whether to bypass the cached summary.
	 *
	 * @return array
	 */
	public static function validation_summary( bool $fresh = false ): array {
		$cache_key = 'schr_validation_summary_v2';
		if ( ! $fresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$summary = array(
			'total'          => 0,
			'ready'          => 0,
			'review'         => 0,
			'missing_anchor' => 0,
		);

		self::walk_products_for_scope(
			'all_published',
			static function ( WC_Product $product ) use ( &$summary ) {
				$summary['total']++;
				$issues = self::validate_product( $product );
				if ( $issues ) {
					$summary['review']++;
				} else {
					$summary['ready']++;
				}
				if ( '' === trim( self::anchor_price( $product ) ) ) {
					$summary['missing_anchor']++;
				}
				return true;
			},
			self::SCAN_BATCH_SIZE
		);

		set_transient( $cache_key, $summary, MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Clears cached validation summaries.
	 */
	public static function invalidate_validation_cache(): void {
		delete_transient( 'schr_validation_summary_v1' );
		delete_transient( 'schr_validation_summary_v2' );
	}

	/**
	 * Returns the custom or taxonomy-based brand for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function brand( WC_Product $product ): string {
		$custom = trim( (string) $product->get_meta( self::META_BRAND, true ) );
		if ( '' !== $custom ) {
			return $custom; }
		if ( taxonomy_exists( 'product_brand' ) ) {
			$terms = get_the_terms( 0 < $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), 'product_brand' );
			if ( is_array( $terms ) && $terms ) {
				return implode( ', ', wp_list_pluck( $terms, 'name' ) ); }
		}
		return '';
	}

	/**
	 * Returns the custom or WooCommerce global unique identifier for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
	 */
	public static function barcode( WC_Product $product ): string {
		$custom = trim( (string) $product->get_meta( self::META_BARCODE, true ) );
		if ( '' !== $custom ) {
			return $custom; }

		// Runtime compatibility guard for WooCommerce releases where this method may be unavailable.
		// phpcs:disable Squiz.Commenting.InlineComment.InvalidEndChar -- PHPStan directive syntax must remain unpunctuated.
		// @phpstan-ignore function.alreadyNarrowedType
		if ( is_callable( array( $product, 'get_global_unique_id' ) ) ) {
			return trim( (string) $product->get_global_unique_id() );
		}
		// phpcs:enable Squiz.Commenting.InlineComment.InvalidEndChar

		// @phpstan-ignore deadCode.unreachable (Current analysis stubs include the getter; supported older WooCommerce without it uses this fallback, covered by the existing isolated compatibility test)
		return trim( (string) $product->get_meta( '_global_unique_id', true ) );
	}

	/**
	 * Checks whether a product may be exposed through public plugin output.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return bool
	 */
	public static function is_publicly_exposable_product( WC_Product $product ): bool {
		$id = $product->get_id();
		if ( $id < 1 || 'publish' !== get_post_status( $id ) ) {
			return false;
		}

		$parent_id      = $product->get_parent_id();
		$public_post_id = 0 < $parent_id ? $parent_id : $id;

		if ( $parent_id && 'publish' !== get_post_status( $parent_id ) ) {
			return false;
		}

		$password = (string) get_post_field( 'post_password', $public_post_id );
		return '' === $password;
	}

	/**
	 * Iterates through published parent products in bounded batches.
	 *
	 * @param callable $callback   Callback invoked for each product.
	 * @param int      $batch_size Batch size.
	 *
	 * @return array
	 */
	public static function walk_parent_products( callable $callback, int $batch_size = self::SCAN_BATCH_SIZE ): array {
		$batch_size = max( 20, min( 500, $batch_size ) );
		$page       = 1;
		$parents    = 0;
		$pages      = 0;

		do {
			$result = wc_get_products(
				array(
					'status'   => 'publish',
					'limit'    => $batch_size,
					'page'     => $page,
					'paginate' => true,
					'return'   => 'ids',
					'orderby'  => 'ID',
					'order'    => 'ASC',
				)
			);

			$ids       = array();
			$max_pages = $page;
			if ( is_object( $result ) && isset( $result->products ) ) {
				$ids       = (array) $result->products;
				$max_pages = max( 1, (int) ( $result->max_num_pages ?? 1 ) );
			} elseif ( is_array( $result ) ) {
				$ids       = $result;
				$max_pages = count( $ids ) < $batch_size ? $page : $page + 1;
			}

			if ( empty( $ids ) ) {
				break; }
			++$pages;
			$raw_meta = self::prime_export_batch( $ids );

			foreach ( $ids as $id ) {
				$product = wc_get_product( (int) $id );
				self::hydrate_export_meta( $product, $raw_meta );
				if ( ! $product ) {
					continue; }
				if ( $product instanceof WC_Product_Variation || $product->is_type( 'variation' ) ) {
					continue; }
				if ( ! self::is_publicly_exposable_product( $product ) ) {
					continue; }
				++$parents;
				if ( false === $callback( $product ) ) {
					self::release_export_batch( $ids );
					return array(
						'parents' => $parents,
						'pages'   => $pages,
						'stopped' => true,
					);
				}
			}
			self::release_export_batch( $ids );

			if ( $page >= $max_pages ) {
				break; }
			++$page;
		} while ( true );

		return array(
			'parents' => $parents,
			'pages'   => $pages,
			'stopped' => false,
		);
	}

	/**
	 * Iterates through managed products and variations for a catalog scope.
	 *
	 * @param string   $scope      Catalog scope.
	 * @param callable $callback   Callback invoked for each item.
	 * @param int      $batch_size Batch size.
	 *
	 * @return array
	 */
	public static function walk_products_for_scope( string $scope, callable $callback, int $batch_size = self::SCAN_BATCH_SIZE ): array {
		$scope   = self::normalize_scope( $scope );
		$rows    = 0;
		$parents = 0;
		$stopped = false;

		$parent_stats = self::walk_parent_products(
			static function ( WC_Product $product ) use ( $scope, $callback, &$rows, &$parents, &$stopped ) {
				$parents++;

				if ( $product->is_type( 'grouped' ) ) {
					return true; }
				if ( ! self::is_in_scope( $product, $scope ) ) {
					return true; }

				if ( self::is_variable_like( $product ) ) {
					foreach ( array_chunk( $product->get_children(), self::SCAN_BATCH_SIZE ) as $variation_ids ) {
						$variation_meta = self::prime_export_batch( $variation_ids );
						foreach ( $variation_ids as $variation_id ) {
							$variation = wc_get_product( $variation_id );
							self::hydrate_export_meta( $variation, $variation_meta );
							if ( ! $variation || ! self::is_publicly_exposable_product( $variation ) ) {
								continue; }
							if ( ! apply_filters( 'schr_include_managed_product', true, $variation, $scope ) ) {
								continue; }
							$rows++;
							if ( false === $callback( $variation ) ) {
								$stopped = true;
								self::release_export_batch( $variation_ids );
								return false;
							}
						}
						self::release_export_batch( $variation_ids );
					}
					return true;
				}

				if ( apply_filters( 'schr_include_managed_product', true, $product, $scope ) ) {
					$rows++;
					if ( false === $callback( $product ) ) {
						$stopped = true;
						return false;
					}
				}
				return true;
			},
			$batch_size
		);

		return array(
			'parents' => $parents,
			'rows'    => $rows,
			'pages'   => (int) ( $parent_stats['pages'] ?? 0 ),
			'stopped' => $stopped || ! empty( $parent_stats['stopped'] ),
		);
	}

	/**
	 * Resumes a bounded export scan without replaying previously completed rows.
	 *
	 * Cursor checkpoints are committed together with derivative spool lengths.
	 * Parent query ordering and every existing public/scope filter are preserved.
	 *
	 * @param array    $cursor Last committed scan cursor.
	 * @param callable $callback Receives each authoritative Woo product.
	 * @return array Updated cursor, completion and processed row count.
	 * @throws RuntimeException When the derivative consumer cannot commit a row.
	 */
	public static function export_chunk( array $cursor, callable $callback ): array {
		$page     = max( 1, (int) ( $cursor['page'] ?? 1 ) );
		$offset   = max( 0, (int) ( $cursor['offset'] ?? 0 ) );
		$child    = max( 0, (int) ( $cursor['child'] ?? 0 ) );
		$settings = SCHR_Plugin::get_settings();
		$scope    = self::normalize_scope( (string) $settings['catalog_scope'] );
		$result   = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => 100,
				'page'     => $page,
				'paginate' => true,
				'return'   => 'ids',
				'orderby'  => 'ID',
				'order'    => 'ASC',
			)
		);
		$ids      = is_object( $result ) ? (array) $result->products : (array) $result;
		$more     = is_object( $result ) ? $page < (int) $result->max_num_pages : count( $ids ) === 100;
		$raw      = self::prime_export_batch( $ids );
		$start    = microtime( true );
		$rows     = 0;
		$total    = count( $ids );
		try {
			while ( $offset < $total ) {
				$product = wc_get_product( (int) $ids[ $offset ] );
				self::hydrate_export_meta( $product, $raw );
				if ( ! $product || $product instanceof WC_Product_Variation || ! self::is_publicly_exposable_product( $product ) || $product->is_type( 'grouped' ) || ! self::is_in_scope( $product, $scope ) ) {
					++$offset;
					$child = 0;
					continue;
				}
				if ( self::is_variable_like( $product ) ) {
					$children = $product->get_children();
					$batch    = array_slice( $children, $child, min( 100, 200 - $rows ) );
					$meta     = self::prime_export_batch( $batch );
					try {
						foreach ( $batch as $id ) {
							$variation = wc_get_product( $id );
							self::hydrate_export_meta( $variation, $meta );
							if ( $variation && self::is_publicly_exposable_product( $variation ) && apply_filters( 'schr_include_managed_product', true, $variation, $scope ) ) {
								if ( false === $callback( $variation ) ) {
									throw new RuntimeException( 'schr_derivative_write' );
								}
								++$rows;
							}
							++$child;
							if ( $rows >= 200 || microtime( true ) - $start >= 3.0 ) {
								break;
							}
						}
					} finally {
						self::release_export_batch( $batch );
					}
					if ( $child >= count( $children ) ) {
						++$offset;
						$child = 0;
					}
				} else {
					if ( apply_filters( 'schr_include_managed_product', true, $product, $scope ) ) {
						if ( false === $callback( $product ) ) {
							throw new RuntimeException( 'schr_derivative_write' );
						}
						++$rows;
					}
					++$offset;
				}
				if ( $rows >= 200 || microtime( true ) - $start >= 3.0 ) {
					break;
				}
			}
		} finally {
			self::release_export_batch( $ids );
		}
		$done = $offset >= count( $ids ) && ! $more;
		if ( $offset >= count( $ids ) && $more ) {
			++$page;
			$offset = 0;
			$child  = 0;
		}
		return array(
			'page'   => $page,
			'offset' => $offset,
			'child'  => $child,
			'done'   => $done,
			'rows'   => $rows,
		);
	}

	/**
	 * Revalidates a previously exported identity through Woo and scope filters.
	 *
	 * @param int $id Existing exported product or variation ID.
	 * @return array|null Current row, or null requiring full membership reconciliation.
	 */
	public static function current_export_row( int $id ): ?array {
		$rows = self::current_export_rows( array( $id ) );
		return $rows[ $id ] ?? null;
	}

	/** Revalidates a bounded set of identities with native metadata priming.
	 *
	 * @param array $ids Existing product or variation identities.
	 * @return array|null Current rows, or null requiring membership reconciliation.
	 */
	public static function current_export_rows( array $ids ): ?array {
		$rows     = array();
		$settings = SCHR_Plugin::get_settings();
		$scope    = self::normalize_scope( (string) $settings['catalog_scope'] );
		foreach ( array_chunk( array_map( 'absint', $ids ), 100 ) as $batch ) {
			$raw = self::prime_export_batch( $batch );
			try {
				foreach ( $batch as $id ) {
					$product = wc_get_product( $id );
					self::hydrate_export_meta( $product, $raw );
					if ( ! $product || ! self::is_publicly_exposable_product( $product ) || $product->is_type( 'grouped' ) || self::is_variable_like( $product ) ) {
						return null;
					}
					$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
					if ( ! $parent || ! self::is_in_scope( $parent, $scope ) || ! apply_filters( 'schr_include_managed_product', true, $product, $scope ) ) {
						return null;
					}
					$rows[ $id ] = self::row_from_product( $product );
				}
			} finally {
				self::release_export_batch( $batch );
			}
		}
		return $rows;
	}

	/**
	 * Iterates through all published products managed by the plugin.
	 *
	 * @param callable $callback   Callback invoked for each item.
	 * @param int      $batch_size Batch size.
	 *
	 * @return array
	 */
	public static function walk_managed_products( callable $callback, int $batch_size = self::SCAN_BATCH_SIZE ): array {
		return self::walk_products_for_scope( 'all_published', $callback, $batch_size );
	}

	/**
	 * Iterates through products included in the configured export scope.
	 *
	 * @param callable $callback   Callback invoked for each item.
	 * @param int      $batch_size Batch size.
	 *
	 * @return array
	 */
	public static function walk_export_products( callable $callback, int $batch_size = self::SCAN_BATCH_SIZE ): array {
		$settings = SCHR_Plugin::get_settings();
		return self::walk_products_for_scope( (string) $settings['catalog_scope'], $callback, $batch_size );
	}

	/**
	 * Iterates through export items of a requested item kind.
	 *
	 * @param string   $kind       Item kind.
	 * @param callable $callback   Callback invoked for each item.
	 * @param int      $batch_size Batch size.
	 *
	 * @return array
	 */
	public static function walk_export_items_by_kind( string $kind, callable $callback, int $batch_size = self::SCAN_BATCH_SIZE ): array {
		$kind             = 'service' === $kind ? 'service' : 'product';
		$matched          = 0;
		$stats            = self::walk_export_products(
			static function ( WC_Product $product ) use ( $kind, $callback, &$matched ) {
				if ( self::item_kind( $product ) !== $kind ) {
					return true;
				}
				$matched++;
				return false === $callback( $product ) ? false : true;
			},
			$batch_size
		);
		$stats['matched'] = $matched;
		return $stats;
	}

	/**
	 * Returns cached counts of exported products and services.
	 *
	 * @return array
	 */
	public static function export_kind_counts(): array {
		$settings = SCHR_Plugin::get_settings();
		$scope    = self::normalize_scope( (string) ( $settings['catalog_scope'] ?? 'not_hidden' ) );
		$key      = 'schr_kind_counts_' . md5( $scope );
		$cached   = get_transient( $key );

		if ( is_array( $cached ) && isset( $cached['product'], $cached['service'] ) ) {
			return array(
				'product' => absint( $cached['product'] ),
				'service' => absint( $cached['service'] ),
			);
		}

		$counts = array(
			'product' => 0,
			'service' => 0,
		);
		self::walk_products_for_scope(
			$scope,
			static function ( WC_Product $product ) use ( &$counts ) {
				$kind = self::item_kind( $product );
				if ( isset( $counts[ $kind ] ) ) {
					$counts[ $kind ]++;
				}
				return true;
			}
		);

		set_transient( $key, $counts, 5 * MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * Counts exported items of a requested kind.
	 *
	 * @param string $kind Item kind.
	 *
	 * @return int
	 */
	public static function count_export_items_by_kind( string $kind ): int {
		$kind   = 'service' === $kind ? 'service' : 'product';
		$counts = self::export_kind_counts();
		return (int) $counts[ $kind ];
	}

	/**
	 * Counts all published products managed by the plugin.
	 *
	 * @return int
	 */
	public static function count_managed_products(): int {
		return self::count_products_for_scope_preview( 'all_published' );
	}

	/**
	 * Counts products in the configured export scope.
	 *
	 * @return int
	 */
	public static function count_export_products(): int {
		$settings = SCHR_Plugin::get_settings();
		return self::count_products_for_scope_preview( (string) $settings['catalog_scope'] );
	}

	/**
	 * Counts products for a requested scope preview.
	 *
	 * @param string $scope Catalog scope.
	 *
	 * @return int
	 */
	public static function count_products_for_scope_preview( string $scope ): int {
		$scope  = self::normalize_scope( $scope );
		$key    = 'schr_count_' . md5( $scope );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return absint( $cached ); }
		$stats = self::walk_products_for_scope(
			$scope,
			static function () {
				return true;
			}
		);
		$count = (int) $stats['rows'];
		set_transient( $key, $count, 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Clears cached catalog-scope counts.
	 */
	public static function invalidate_count_cache(): void {
		foreach ( array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' ) as $scope ) {
			delete_transient( 'schr_count_' . md5( $scope ) );
			delete_transient( 'schr_kind_counts_' . md5( $scope ) );
		}
	}

	/**
	 * Returns all managed products as an array for backward compatibility.
	 *
	 * @return array
	 */
	public static function get_managed_products(): array {
		$rows = array();
		self::walk_managed_products(
			static function ( WC_Product $product ) use ( &$rows ) {
				$rows[] = $product;
				return true;
			}
		);
		return $rows;
	}

	/**
	 * Returns export-scope products as an array.
	 *
	 * @return array
	 */
	public static function get_export_products(): array {
		$rows = array();
		self::walk_export_products(
			static function ( WC_Product $product ) use ( &$rows ) {
				$rows[] = $product;
				return true;
			}
		);
		return $rows;
	}

	/**
	 * Returns catalog products using the current export scope.
	 *
	 * @return array
	 */
	public static function get_catalog_products(): array {
		return self::get_export_products(); }

	/**
	 * Returns products for a requested scope preview.
	 *
	 * @param string $scope Catalog scope.
	 *
	 * @return array
	 */
	public static function get_products_for_scope_preview( string $scope ): array {
		$rows = array();
		self::walk_products_for_scope(
			self::normalize_scope( $scope ),
			static function ( WC_Product $product ) use ( &$rows ) {
				$rows[] = $product;
				return true;
			}
		);
		return $rows;
	}

	/**
	 * Normalizes a requested catalog scope.
	 *
	 * @param string $scope Requested scope.
	 *
	 * @return string
	 */
	private static function normalize_scope( string $scope ): string {
		$allowed = array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' );
		return in_array( $scope, $allowed, true ) ? $scope : 'not_hidden';
	}

	/**
	 * Checks whether a product should be treated as a variable product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return bool
	 */
	public static function is_variable_like( WC_Product $product ): bool {
		$type        = strtolower( (string) $product->get_type() );
		$is_variable = $product->is_type( 'variable' ) || ( false !== strpos( $type, 'variable' ) && ! ( $product instanceof WC_Product_Variation ) );
		return (bool) apply_filters( 'schr_is_variable_like', $is_variable, $product );
	}

	/**
	 * Checks whether a product was published after the configured reference date.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return bool
	 */
	public static function is_introduced_after_default_reference_date( WC_Product $product ): bool {
		$settings  = SCHR_Plugin::get_settings();
		$reference = (string) $settings['default_anchor_date'];
		$post_id   = 0 < $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$published = get_post_datetime( $post_id, 'date' );
		if ( ! $published || ! $reference ) {
			return false; }
		try {
			$ref = new DateTimeImmutable( $reference . ' 23:59:59', wp_timezone() );
		} catch ( Exception $e ) {
			return false;
		}
		return $published->getTimestamp() > $ref->getTimestamp();
	}

	/**
	 * Checks whether a product belongs to the requested catalog scope.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @param string     $scope   Catalog scope.
	 *
	 * @return bool
	 */
	private static function is_in_scope( WC_Product $product, string $scope ): bool {
		if ( 'all_published' === $scope ) {
			return true; }
		$visibility = $product->get_catalog_visibility();
		if ( 'not_hidden' === $scope ) {
			return 'hidden' !== $visibility; }
		if ( 'catalog_only' === $scope ) {
			return in_array( $visibility, array( 'visible', 'catalog' ), true ); }
		if ( 'purchasable' === $scope ) {
			return $product->is_purchasable(); }
		return true;
	}
}
