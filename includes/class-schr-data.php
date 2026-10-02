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
	public const META_UNIT              = '_schr_unit';
	public const META_UNIT_PRICE        = '_schr_unit_price';
	public const META_INTRODUCED_LATER  = '_schr_introduced_later';
	public const SCAN_BATCH_SIZE        = 100;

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
	 * Returns the stored anchor price for a product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return string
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
		if ( '' === $price || ! is_numeric( $price ) ) {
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
	 * Builds a normalized public/export row from a WooCommerce product.
	 *
	 * @param WC_Product $product WooCommerce product.
	 *
	 * @return array
	 */
	public static function row_from_product( WC_Product $product ): array {
		$kind          = self::item_kind( $product );
		$current_price = self::public_retail_price( $product );
		$on_sale       = $product->is_on_sale();
		$anchor        = self::anchor_price( $product );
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
			'unit_price'          => $is_product ? (string) $product->get_meta( self::META_UNIT_PRICE, true ) : '',
			'retail_price'        => $current_price,
			'special_sale'        => $on_sale ? 'DA' : 'NE',
			'special_sale_name'   => $on_sale ? self::special_sale_name( $product ) : '',
			'lowest_30d_price'    => $on_sale ? (string) $lowest_30d['value'] : '',
			'lowest_30d_source'   => $on_sale ? (string) $lowest_30d['source'] : '',
			'lowest_30d_complete' => $on_sale ? (bool) $lowest_30d['complete'] : true,
			'anchor_price'        => '' === $anchor ? '' : wc_format_decimal( $anchor, wc_get_price_decimals() ),
			'anchor_date'         => self::anchor_date( $product ),
			'barcode'             => $is_product ? self::barcode( $product ) : '',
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
		$issues      = array();
		$kind        = self::item_kind( $product );
		$anchor      = self::anchor_price( $product );
		$introduced  = 'yes' === $product->get_meta( self::META_INTRODUCED_LATER, true );
		$anchor_date = trim( self::anchor_date( $product ) );

		if ( '' === $product->get_price() ) {
			$issues[] = SCHR_I18n::text( static fn() => __( 'A valid retail price is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
		}
		if ( '' === $anchor ) {
			if ( $introduced ) {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Anchor price is missing. The item is marked as introduced after the reference date; verify that this flag is correct.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			} else {
				$issues[] = SCHR_I18n::text( static fn() => __( 'Anchor price is missing.', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' );
			}
		}
		if ( 'service' === $kind && '2026-09-10' !== $anchor_date ) {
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

			foreach ( $ids as $id ) {
				$product = wc_get_product( (int) $id );
				if ( ! $product ) {
					continue; }
				if ( $product instanceof WC_Product_Variation || $product->is_type( 'variation' ) ) {
					continue; }
				if ( ! self::is_publicly_exposable_product( $product ) ) {
					continue; }
				++$parents;
				if ( false === $callback( $product ) ) {
					return array(
						'parents' => $parents,
						'pages'   => $pages,
						'stopped' => true,
					);
				}
			}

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
					foreach ( $product->get_children() as $variation_id ) {
						$variation = wc_get_product( $variation_id );
						if ( ! $variation || ! self::is_publicly_exposable_product( $variation ) ) {
							continue; }
						if ( ! apply_filters( 'schr_include_managed_product', true, $variation, $scope ) ) {
							continue; }
						$rows++;
						if ( false === $callback( $variation ) ) {
							$stopped = true;
							return false;
						}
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
