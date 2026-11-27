<?php
/**
 * Frontend price display helpers for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles storefront price output, cart/checkout metadata and the product shortcode.
 */
final class SCHR_Frontend {
	/**
	 * Prevents recursive filtering while anchor-price HTML is being built.
	 *
	 * @var bool
	 */
	private static bool $filtering = false;

	/**
	 * Registers storefront filters, shortcode and frontend assets.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'purchasable' ), 99, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'purchasable' ), 99, 2 );
		add_filter( 'woocommerce_variation_prices_price', array( __CLASS__, 'variation_price' ), 99, 2 );
		add_filter( 'woocommerce_variation_is_visible', array( __CLASS__, 'variation_visible' ), 30, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'hide_store_api_prices' ), 10, 3 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'append_anchor_price' ), 30, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_existing_cart' ) );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'cart_item_data' ), 20, 2 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation_payload' ), 20, 3 );
		add_shortcode( 'sidrena_cijena_hr', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Localized storefront label. */
	private static function quote_label(): string {
		return '<span class="schr-price-on-request">' . esc_html( SCHR_I18n::text( static fn() => __( 'Price on request', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>';
	}

	/**
	 * Quote-only products cannot be bought at a stored placeholder amount.
	 *
	 * @param bool       $purchasable WooCommerce's existing decision.
	 * @param WC_Product $product Product.
	 */
	public static function purchasable( bool $purchasable, WC_Product $product ): bool {
		return $purchasable && ! SCHR_Data::price_on_request( $product );
	}

	/** Prevent classic checkout when an existing cart contains a newly quoted item. */
	public static function check_existing_cart(): void {
		foreach ( WC()->cart->get_cart() as $entry ) {
			$product = $entry['data'] ?? null;
			if ( $product instanceof WC_Product && SCHR_Data::price_on_request( $product ) ) {
				/* translators: %s: product name. */
				$message = sprintf( SCHR_I18n::text( static fn() => __( '%s is available on request. Remove it from your cart to continue.', 'web-studio-sime-sidrena-cijena-hr' ) ), $product->get_name() );
				if ( ! wc_has_notice( $message, 'error' ) ) {
					wc_add_notice( $message, 'error' );
				}
			}
		}
	}

	/**
	 * Exclude quotations from the parent product's numeric price range.
	 *
	 * @param string     $price Numeric variation price or empty.
	 * @param WC_Product $variation Variation.
	 */
	public static function variation_price( string $price, WC_Product $variation ): string {
		return SCHR_Data::price_on_request( $variation ) ? '' : $price;
	}

	/**
	 * Allow a published quotation-only variation to display its label.
	 *
	 * @param bool            $visible Existing visibility.
	 * @param int             $id Variation ID.
	 * @param int             $parent_id Parent product ID.
	 * @param WC_Product|null $variation Variation, on WooCommerce versions that pass it.
	 */
	public static function variation_visible( bool $visible, int $id, int $parent_id, ?WC_Product $variation = null ): bool {
		if ( $visible ) {
			return true;
		}
		$variation = $variation ?? wc_get_product( $id );
		return $variation && $parent_id === $variation->get_parent_id() && 'publish' === $variation->get_status() && SCHR_Data::price_on_request( $variation );
	}

	/**
	 * Keep WooCommerce's public product blocks and API from exposing a placeholder price.
	 *
	 * @param WP_HTTP_Response $response REST response.
	 * @param WP_REST_Server   $server REST server.
	 * @param WP_REST_Request  $request REST request.
	 */
	public static function hide_store_api_prices( WP_HTTP_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_HTTP_Response {
		if ( ! preg_match( '#^/wc/store/v1/products(?:/[0-9]+)?$#D', $request->get_route() ) || 'GET' !== $request->get_method() || 200 !== $response->get_status() ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( isset( $data['id'] ) ) {
			$data = self::store_api_product( $data );
		} elseif ( array_values( $data ) === $data ) {
			$data = array_map( array( __CLASS__, 'store_api_product' ), $data );
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Blank monetary fields while preserving a valid public API response.
	 *
	 * @param array $data Serialized WooCommerce public product.
	 */
	private static function store_api_product( array $data ): array {
		$product = ! empty( $data['id'] ) ? wc_get_product( (int) $data['id'] ) : false;
		if ( ! $product || SCHR_Data::is_variable_like( $product ) || ( ! SCHR_Data::price_on_request( $product ) && SCHR_Data::has_retail_price( $product ) ) ) {
			return $data;
		}
		if ( ! isset( $data['prices'] ) ) {
			return $data;
		}
		$prices = (array) $data['prices'];
		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
			if ( array_key_exists( $key, $prices ) ) {
				$prices[ $key ] = '';
			}
		}
		$data['prices'] = is_object( $data['prices'] ) ? (object) $prices : $prices;
		return $data;
	}

	/**
	 * Enqueues the public stylesheet and variation-handling script.
	 */
	public static function assets(): void {
		wp_enqueue_style( 'schr-frontend', SCHR_URL . 'assets/frontend.css', array(), SCHR_VERSION );
		wp_enqueue_script( 'schr-frontend', SCHR_URL . 'assets/frontend.js', array( 'jquery' ), SCHR_VERSION, true );
	}

	/**
	 * Appends anchor-price information to WooCommerce price HTML when enabled.
	 *
	 * @param string     $html    Existing WooCommerce price HTML.
	 * @param WC_Product $product Product being rendered.
	 *
	 * @return string
	 */
	public static function append_anchor_price( string $html, WC_Product $product ): string {
		if ( self::$filtering || is_admin() ) {
			return $html;
		}
		$settings = SCHR_Plugin::get_settings();
		if ( SCHR_Data::price_on_request( $product ) ) {
			return self::quote_label();
		}
		if ( '' === $html && SCHR_Data::is_variable_like( $product ) ) {
			foreach ( $product->get_children() as $id ) {
				$variation = wc_get_product( $id );
				if ( $variation && SCHR_Data::is_publicly_exposable_product( $variation ) && SCHR_Data::price_on_request( $variation ) ) {
					return self::quote_label();
				}
			}
		}
		if ( 'yes' !== $settings['frontend_enabled'] || ! self::should_show_price_filter( $settings ) ) {
			return $html;
		}
		self::$filtering = true;
		try {
			$anchor_html = self::anchor_html( $product );
		} finally {
			self::$filtering = false;
		}
		// Subscription renderers can filter the native amount, append the billing
		// period and filter again. Relocate only our exact markup to the end of
		// the completed price; preserve all native price and subscription text.
		return $anchor_html ? str_replace( $anchor_html, '', $html ) . $anchor_html : $html;
	}

	/**
	 * Checks whether filtered price HTML should be shown in the current storefront context.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return bool
	 */
	private static function should_show_price_filter( array $settings ): bool {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return false;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return false;
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			return 'yes' === $settings['frontend_single_enabled'];
		}
		return 'yes' === $settings['frontend_catalog_enabled'];
	}

	/**
	 * Adds anchor and 30-day reference prices to cart or checkout item metadata.
	 *
	 * @param array $item_data Existing cart item metadata.
	 * @param array $cart_item WooCommerce cart item.
	 *
	 * @return array
	 */
	public static function cart_item_data( array $item_data, array $cart_item ): array {
		$settings = SCHR_Plugin::get_settings();
		if ( ! is_cart() && ! is_checkout() ) {
			return $item_data;
		}
		if ( is_cart() && 'yes' !== $settings['frontend_cart_enabled'] ) {
			return $item_data;
		}
		if ( is_checkout() && 'yes' !== $settings['frontend_checkout_enabled'] ) {
			return $item_data;
		}
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof WC_Product || '' === SCHR_Data::public_retail_price( $product ) ) {
			return $item_data;
		}
		$anchor     = SCHR_Data::display_anchor_price( $product );
		$lowest_30d = $product->is_on_sale() ? SCHR_Price_History::lowest_price( $product ) : '';
		if ( '' === $anchor && '' === $lowest_30d ) {
			return $item_data;
		}
		if ( '' !== $lowest_30d ) {
			$item_data[] = array(
				'key'     => SCHR_I18n::text( static fn() => __( 'Lowest price in the previous 30 days', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'   => wp_strip_all_tags( wc_price( SCHR_Price_History::display_price( $product, $lowest_30d, 'cart' ) ) ),
				'display' => wc_price( SCHR_Price_History::display_price( $product, $lowest_30d, 'cart' ) ),
			);
		}
		if ( '' === $anchor ) {
			return $item_data;
		}
		$label = (string) $settings['frontend_label'];
		if ( 'yes' === $settings['show_anchor_date'] ) {
			$label .= ' (' . self::format_date( SCHR_Data::anchor_date( $product ) ) . ')';
		}
		$item_data[] = array(
			'key'     => $label,
			'value'   => wp_strip_all_tags( wc_price( (float) $anchor ) ),
			'display' => wc_price( (float) $anchor ),
		);
		return $item_data;
	}

	/**
	 * Adds anchor-price data to an available variation payload.
	 *
	 * @param array                $data      Existing variation payload.
	 * @param WC_Product           $product   Parent product.
	 * @param WC_Product_Variation $variation Variation being exported.
	 *
	 * @return array
	 */
	public static function variation_payload( array $data, WC_Product $product, WC_Product_Variation $variation ): array {
		if ( SCHR_Data::price_on_request( $variation ) ) {
			$data['price_html']            = self::quote_label();
			$data['display_price']         = null;
			$data['display_regular_price'] = null;
			$data['is_purchasable']        = false;
		}
		$data['schr_anchor_inner'] = self::anchor_inner_html( $variation );
		$data['schr_anchor_price'] = SCHR_Data::display_anchor_price( $variation );
		$data['schr_anchor_date']  = SCHR_Data::anchor_date( $variation );
		return $data;
	}

	/**
	 * Renders anchor-price information for a public WooCommerce product.
	 *
	 * @param array $atts Shortcode attributes.
	 *
	 * @return string
	 */
	public static function shortcode( array $atts = array() ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'sidrena_cijena_hr' );
		$id   = absint( $atts['id'] );
		if ( ! $id ) {
			// WooCommerce exposes the current catalog item through its documented $product global.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce documents the current product global.
			global $product;
			if ( $product instanceof WC_Product ) {
				$id = $product->get_id();
			}
		}
		$schr_shortcode_product = $id ? wc_get_product( $id ) : false;
		if ( ! $schr_shortcode_product || ! SCHR_Data::is_publicly_exposable_product( $schr_shortcode_product ) ) {
			return '';
		}
		return SCHR_Data::price_on_request( $schr_shortcode_product ) ? self::quote_label() : self::anchor_html( $schr_shortcode_product );
	}

	/**
	 * Builds the complete anchor-price wrapper for a product or variable product.
	 *
	 * @param WC_Product $product Product to render.
	 *
	 * @return string
	 */
	public static function anchor_html( WC_Product $product ): string {
		$settings = SCHR_Plugin::get_settings();
		$style    = in_array( $settings['frontend_style'], array( 'subtle', 'accent', 'boxed' ), true ) ? $settings['frontend_style'] : 'subtle';

		if ( SCHR_Data::is_variable_like( $product ) ) {
			$prices = array();
			$dates  = array();
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation ) {
					continue; }
				$anchor = SCHR_Data::display_anchor_price( $variation );
				if ( '' !== $anchor ) {
					$prices[] = (float) $anchor;
					$dates[]  = SCHR_Data::anchor_date( $variation );
				}
			}
			$inner = '';
			if ( $prices ) {
				$min        = min( $prices );
				$max        = max( $prices );
				$price_html = $min === $max ? wc_price( $min ) : wc_price( $min ) . ' – ' . wc_price( $max );
				$date_text  = '';
				if ( 'yes' === $settings['show_anchor_date'] ) {
					$date_text = count( array_unique( $dates ) ) === 1 ? ' (' . esc_html( self::format_date( $dates[0] ) ) . ')' : esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(different dates)', 'web-studio-sime-sidrena-cijena-hr' ), 'hr' ) );
				}
				$inner = '<span class="schr-anchor-line"><span class="schr-anchor-label">' . esc_html( (string) $settings['frontend_label'] ) . $date_text . ':</span> <strong>' . wp_kses_post( $price_html ) . '</strong></span>';
			}
			$lowest_prices = array();
			$incomplete    = false;
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || '' === SCHR_Data::public_retail_price( $variation ) || ! $variation->is_on_sale() ) {
					continue; }
				$lowest = SCHR_Price_History::lowest_price( $variation );
				if ( '' !== $lowest ) {
					$lowest_prices[] = SCHR_Price_History::display_price( $variation, $lowest );
				} else {
					$incomplete = true;
				}
			}
			if ( $lowest_prices && ! $incomplete ) {
				$lowest_min  = min( $lowest_prices );
				$lowest_max  = max( $lowest_prices );
				$lowest_html = $lowest_min === $lowest_max ? wc_price( $lowest_min ) : wc_price( $lowest_min ) . ' – ' . wc_price( $lowest_max );
				$inner      .= '<span class="schr-lowest30-line"><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Lowest price in the previous 30 days', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . ':</span> <strong>' . wp_kses_post( $lowest_html ) . '</strong></span>';
			}
			if ( $incomplete ) {
				$inner .= self::incomplete_history_html();
			}
			if ( '' === $inner ) {
				return '';
			}
			return '<span class="schr-anchor-price schr-style-' . esc_attr( $style ) . '" data-schr-variable-anchor="1" data-schr-product-id="' . esc_attr( (string) $product->get_id() ) . '">' . $inner . '</span>';
		}

		$inner = self::anchor_inner_html( $product );
		if ( '' === $inner ) {
			return ''; }
		return '<span class="schr-anchor-price schr-style-' . esc_attr( $style ) . '" data-schr-product-id="' . esc_attr( (string) $product->get_id() ) . '">' . $inner . '</span>';
	}

	/**
	 * Builds the inner anchor-price and 30-day reference-price markup.
	 *
	 * @param WC_Product $product Product to render.
	 *
	 * @return string
	 */
	public static function anchor_inner_html( WC_Product $product ): string {
		if ( '' === SCHR_Data::public_retail_price( $product ) ) {
			return '';
		}
		$anchor    = SCHR_Data::display_anchor_price( $product );
		$settings  = SCHR_Plugin::get_settings();
		$label     = esc_html( (string) $settings['frontend_label'] );
		$date_text = 'yes' === $settings['show_anchor_date'] ? ' (' . esc_html( self::format_date( SCHR_Data::anchor_date( $product ) ) ) . ')' : '';
		$html      = '';
		if ( $product->is_on_sale() ) {
			$lowest_30d = SCHR_Price_History::lowest_price( $product );
			if ( '' !== $lowest_30d ) {
				$html .= '<span class="schr-lowest30-line"><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Lowest price in the previous 30 days', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . ':</span> <strong>' . wp_kses_post( wc_price( SCHR_Price_History::display_price( $product, $lowest_30d ) ) ) . '</strong></span>';
			} else {
				$html .= self::incomplete_history_html();
			}
		}
		if ( '' !== $anchor ) {
			$html .= '<span class="schr-anchor-line"><span class="schr-anchor-label">' . $label . $date_text . ':</span> <strong>' . wp_kses_post( wc_price( (float) $anchor ) ) . '</strong></span>';
		}
		$filtered = (string) apply_filters( 'schr_anchor_inner_html', $html, $product, $anchor, $settings );
		return wp_kses_post( $filtered );
	}

	/**
	 * Explains an unavailable reference without publishing an unverified number.
	 *
	 * @return string
	 */
	private static function incomplete_history_html(): string {
		return '<span class="schr-lowest30-notice">' . esc_html( SCHR_I18n::text( static fn() => __( 'The lowest price for the previous 30 days has not been verified.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>';
	}

	/**
	 * Formats a stored Y-m-d date for public display.
	 *
	 * @param string $date Stored date value.
	 *
	 * @return string
	 */
	private static function format_date( string $date ): string {
		$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		return $d ? $d->format( 'd.m.Y.' ) : $date;
	}
}
