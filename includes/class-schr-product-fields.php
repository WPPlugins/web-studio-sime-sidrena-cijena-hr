<?php
/**
 * WooCommerce product and variation fields for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders, validates and saves Sidrena cijena HR metadata for products and variations.
 */
final class SCHR_Product_Fields {
	/**
	 * Registers product and variation field hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'simple_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_simple_fields' ), 10, 1 );

		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_fields' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation_fields' ), 10, 2 );
	}

	/**
	 * Renders Sidrena cijena HR fields for a simple or parent WooCommerce product.
	 */
	public static function simple_fields(): void {
		global $post;
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return; }

		echo '<div class="options_group">';
		echo '<div class="schr-product-box-title"><strong>' . esc_html( 'Sidrena cijena HR' ) . '</strong><small>' . esc_html( SCHR_I18n::text( static fn() => __( 'Data for display and the digital price list. Brand/barcode fields are shown only for Product items.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></div>';
		if ( SCHR_Data::is_variable_like( $product ) ) {
			echo '<p class="schr-variable-note"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Variable item:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong> ' . esc_html( SCHR_I18n::text( static fn() => __( 'base price and reference data are stored per variation. The parent value is not used as the source for the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		}

		woocommerce_wp_select(
			array(
				'id'          => SCHR_Data::META_ITEM_KIND,
				'label'       => SCHR_I18n::text( static fn() => __( 'Item type', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => SCHR_Data::item_kind( $product ),
				'options'     => array(
					'service' => SCHR_I18n::text( static fn() => __( 'Service', 'web-studio-sime-sidrena-cijena-hr' ) ),
					'product' => SCHR_I18n::text( static fn() => __( 'Product', 'web-studio-sime-sidrena-cijena-hr' ) ),
				),
				'desc_tip'    => true,
				'description' => SCHR_I18n::text( static fn() => __( 'Affects the data set in the CSV/XML price list.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => SCHR_Data::META_ANCHOR_PRICE,
				'label'       => SCHR_I18n::text( static fn() => __( 'Base price (€)', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => SCHR_Data::anchor_price( $product ),
				'type'        => 'text',
				'data_type'   => 'price',
				'desc_tip'    => true,
				'description' => SCHR_I18n::text( static fn() => __( 'The price that applied on the relevant reference date, excluding special forms of sale. It is not auto-filled when saving.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);

		woocommerce_wp_select(
			array(
				'id'          => SCHR_Data::META_ANCHOR_DATE,
				'label'       => SCHR_I18n::text( static fn() => __( 'Reference date', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => SCHR_Data::anchor_date( $product ),
				'options'     => self::date_options( $product ),
				'desc_tip'    => true,
				'description' => SCHR_I18n::text( static fn() => __( 'For services use 10.09.2026.; use 02.05.2025. only for the applicable product categories already covered by the earlier decision.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => SCHR_Data::META_INTRODUCED_LATER,
				'label'       => SCHR_I18n::text( static fn() => __( 'Introduced after reference date', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ),
				'description' => SCHR_I18n::text( static fn() => __( 'Select only if the item did not exist on the reference date, then enter its verified first listing date below. The base price must be its price at first listing.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);

		self::statutory_fields( $product );
		self::first_listing_field( $product );

		woocommerce_wp_text_input(
			array(
				'id'          => SCHR_Data::META_SPECIAL_SALE_NAME,
				'label'       => SCHR_I18n::text( static fn() => __( 'Name of special form of sale', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => SCHR_Data::special_sale_name( $product ),
				'placeholder' => SCHR_I18n::text( static fn() => __( 'e.g. Promotion, seasonal discount', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'desc_tip'    => true,
				'description' => SCHR_I18n::text( static fn() => __( 'Used when the WooCommerce item is currently discounted.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => SCHR_Price_History::META_MANUAL,
				'label'       => SCHR_I18n::text( static fn() => __( 'Lowest price in the previous 30 days (€)', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'       => SCHR_Price_History::manual_price( $product ),
				'type'        => 'text',
				'data_type'   => 'price',
				'desc_tip'    => true,
				'description' => SCHR_I18n::text( static fn() => __( 'If the plugin does not have complete history before the discount starts, enter the verified lowest price manually. If left blank, the plugin uses its own price history.', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		echo '<p class="form-field"><span class="description"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( '30-day tracking:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong> ' . esc_html( SCHR_Price_History::admin_status_text( $product ) ) . '</span></p>';

		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_BRAND,
				'wrapper_class' => 'schr-product-only',
				'label'         => SCHR_I18n::text( static fn() => __( 'Brand (products)', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_BRAND, true ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_BARCODE,
				'wrapper_class' => 'schr-product-only',
				'label'         => SCHR_I18n::text( static fn() => __( 'Barcode (if available)', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_BARCODE, true ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_UNIT,
				'wrapper_class' => 'schr-product-only',
				'label'         => SCHR_I18n::text( static fn() => __( 'Unit of measure', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_UNIT, true ),
				'placeholder'   => SCHR_I18n::text( static fn() => __( 'pcs, kg, l, m…', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_UNIT_PRICE,
				'wrapper_class' => 'schr-product-only',
				'label'         => SCHR_I18n::text( static fn() => __( 'Price per unit', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_UNIT_PRICE, true ),
				'type'          => 'text',
				'data_type'     => 'price',
			)
		);

		echo '</div>';
	}

	/**
	 * Validates and saves Sidrena cijena HR fields for a product.
	 *
	 * @param int $post_id Product post ID.
	 */
	public static function save_simple_fields( int $post_id ): void {
		if ( ! self::can_save_request( $post_id ) ) {
			return; }
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return; }
		// can_save_request() verifies the WooCommerce product nonce before this request array is consumed.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::save_fields_to_product( $product, $_POST );
	}

	/**
	 * Renders Sidrena cijena HR fields for one WooCommerce variation row.
	 *
	 * @param int     $loop           Variation row index.
	 * @param array   $variation_data WooCommerce variation data for the row.
	 * @param WP_Post $variation      Variation post object.
	 */
	public static function variation_fields( int $loop, array $variation_data, WP_Post $variation ): void {
		unset( $variation_data ); // Required positional hook argument; not needed by this renderer.
		$product = wc_get_product( $variation->ID );
		if ( ! $product ) {
			return; }
		$suffix = '[' . $loop . ']';

		woocommerce_wp_select(
			array(
				'id'            => SCHR_Data::META_ITEM_KIND . $suffix,
				'name'          => SCHR_Data::META_ITEM_KIND . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Item type', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => SCHR_Data::item_kind( $product ),
				'options'       => array(
					'service' => SCHR_I18n::text( static fn() => __( 'Service', 'web-studio-sime-sidrena-cijena-hr' ) ),
					'product' => SCHR_I18n::text( static fn() => __( 'Product', 'web-studio-sime-sidrena-cijena-hr' ) ),
				),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_ANCHOR_PRICE . $suffix,
				'name'          => SCHR_Data::META_ANCHOR_PRICE . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Base price', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => SCHR_Data::anchor_price( $product ),
				'data_type'     => 'price',
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		woocommerce_wp_select(
			array(
				'id'            => SCHR_Data::META_ANCHOR_DATE . $suffix,
				'name'          => SCHR_Data::META_ANCHOR_DATE . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Reference date', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => SCHR_Data::anchor_date( $product ),
				'options'       => self::date_options( $product ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_SPECIAL_SALE_NAME . $suffix,
				'name'          => SCHR_Data::META_SPECIAL_SALE_NAME . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Special form of sale', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => SCHR_Data::special_sale_name( $product ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Price_History::META_MANUAL . $suffix,
				'name'          => SCHR_Price_History::META_MANUAL . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Lowest 30-day price', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => SCHR_Price_History::manual_price( $product ),
				'data_type'     => 'price',
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_BRAND . $suffix,
				'name'          => SCHR_Data::META_BRAND . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Brand', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_BRAND, true ),
				'wrapper_class' => 'form-row form-row-first schr-product-only',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_BARCODE . $suffix,
				'name'          => SCHR_Data::META_BARCODE . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Barcode (if available)', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_BARCODE, true ),
				'wrapper_class' => 'form-row form-row-last schr-product-only',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_UNIT . $suffix,
				'name'          => SCHR_Data::META_UNIT . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Unit of measure', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_UNIT, true ),
				'wrapper_class' => 'form-row form-row-first schr-product-only',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => SCHR_Data::META_UNIT_PRICE . $suffix,
				'name'          => SCHR_Data::META_UNIT_PRICE . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Price/unit', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_UNIT_PRICE, true ),
				'data_type'     => 'price',
				'wrapper_class' => 'form-row form-row-last schr-product-only',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'            => SCHR_Data::META_INTRODUCED_LATER . $suffix,
				'name'          => SCHR_Data::META_INTRODUCED_LATER . $suffix,
				'label'         => SCHR_I18n::text( static fn() => __( 'Introduced after reference date', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'value'         => $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
		self::statutory_fields( $product, $suffix );
		self::first_listing_field( $product, $suffix );
	}

	/**
	 * Validates and saves Sidrena cijena HR fields for one variation.
	 *
	 * @param int $variation_id Variation post ID.
	 * @param int $loop         Variation row index.
	 */
	public static function save_variation_fields( int $variation_id, int $loop ): void {
		if ( ! self::can_save_variation_request( $variation_id ) ) {
			return; }
		$product = wc_get_product( $variation_id );
		if ( ! $product ) {
			return; }
		$data = array();
		foreach ( array(
			SCHR_Data::META_ITEM_KIND,
			SCHR_Data::META_ANCHOR_PRICE,
			SCHR_Data::META_ANCHOR_DATE,
			SCHR_Data::META_SPECIAL_SALE_NAME,
			SCHR_Price_History::META_MANUAL,
			SCHR_Data::META_BRAND,
			SCHR_Data::META_BARCODE,
			SCHR_Data::META_NET_QUANTITY,
			SCHR_Data::META_EAN,
			SCHR_Data::META_UNIT,
			SCHR_Data::META_UNIT_PRICE,
			SCHR_Data::META_INTRODUCED_LATER,
			'_schr_first_listing_date',
			'_schr_price_on_request',
			'_schr_reference_group',
			'_schr_reference_sale',
			'_schr_reference_sale_start',
			'_schr_base_evidence',
			'_schr_base_exception',
			'_schr_list_exception',
			'_schr_exception_note',

		) as $key ) {
			// can_save_variation_request() verifies WooCommerce's save-variations nonce first.
    		// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( isset( $_POST[ $key ][ $loop ] ) ) {
				// Values remain slashed here by design; save_fields_to_product() unslashes and sanitizes by field type.
        		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$data[ $key ] = $_POST[ $key ][ $loop ];
			}
		}
		self::save_fields_to_product( $product, $data );
	}

	/**
	 * Sanitizes and persists Sidrena cijena HR metadata on a WooCommerce product object.
	 *
	 * @param WC_Product $product Product or variation being updated.
	 * @param array      $source  Raw request-like field values.
	 */
	private static function save_fields_to_product( WC_Product $product, array $source ): void {
		if ( isset( $source[ SCHR_Data::META_ITEM_KIND ] ) ) {
			$kind = sanitize_key( wp_unslash( $source[ SCHR_Data::META_ITEM_KIND ] ) );
			if ( in_array( $kind, array( 'service', 'product' ), true ) ) {
				$product->update_meta_data( SCHR_Data::META_ITEM_KIND, $kind );
			}
		}

		$evidence        = array();
		$stored_evidence = array();
		foreach ( SCHR_Legal::item_fields() as $key ) {
			$meta                    = 'ean_barcode' === $key ? SCHR_Data::META_EAN : '_schr_' . $key;
			$stored_evidence[ $key ] = (string) $product->get_meta( $meta, true );
			if ( isset( $source[ $meta ] ) ) {
				$evidence[ $key ] = $source[ $meta ]; }
		}
		if ( '' === $stored_evidence['reference_group'] ) {
			$stored_evidence['reference_group'] = '2025-05-02' === SCHR_Data::anchor_date( $product ) ? '2025' : '2026'; }
		$group_changed = isset( $evidence['reference_group'] ) && (string) $evidence['reference_group'] !== $stored_evidence['reference_group'];
		foreach ( SCHR_Legal::item_input( $evidence, $stored_evidence ) as $key => $value ) {
			$product->update_meta_data( 'ean_barcode' === $key ? SCHR_Data::META_EAN : '_schr_' . $key, $value );
		}
		if ( $group_changed && empty( $source[ SCHR_Data::META_INTRODUCED_LATER ] ) && 'yes' !== $product->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ) {
			$source[ SCHR_Data::META_ANCHOR_DATE ] = '2025' === SCHR_Data::reference_group( $product ) ? '2025-05-02' : '2026-09-10';
		}
		self::save_date_fields( $product, $source );

		$limits = array(
			SCHR_Data::META_SPECIAL_SALE_NAME => 160,
			SCHR_Data::META_BRAND             => 160,
			SCHR_Data::META_BARCODE           => 128,
			SCHR_Data::META_NET_QUANTITY      => 64,
			SCHR_Data::META_EAN               => 32,
			SCHR_Data::META_UNIT              => 40,
		);
		foreach ( $limits as $key => $max_len ) {
			if ( isset( $source[ $key ] ) ) {
				$value = sanitize_text_field( wp_unslash( $source[ $key ] ) );
				$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max_len ) : substr( $value, 0, $max_len );
				$product->update_meta_data( $key, $value );
			}
		}

		foreach ( array( SCHR_Data::META_ANCHOR_PRICE, SCHR_Data::META_UNIT_PRICE, SCHR_Price_History::META_MANUAL ) as $key ) {
			if ( ! isset( $source[ $key ] ) ) {
				continue; }
			$raw = wc_clean( wp_unslash( $source[ $key ] ) );
			if ( '' === $raw ) {
				$product->update_meta_data( $key, '' );
				continue;
			}
			$formatted = wc_format_decimal( $raw );
			if ( '' !== $formatted && is_numeric( $formatted ) && (float) $formatted >= 0 ) {
				$product->update_meta_data( $key, $formatted );
			}
		}

		$product->save_meta_data();
		if ( isset( $evidence['price_on_request'] ) && $stored_evidence['price_on_request'] !== $product->get_meta( '_schr_price_on_request', true ) ) {
			$parent_id = $product->get_parent_id();
			wc_delete_product_transients( $parent_id ? $parent_id : $product->get_id() );
		}

		// These plugin-specific fields are saved after WooCommerce's core product
		// save hooks. Invalidate public/count caches here as well so item-kind or
		// price-list metadata changes are visible immediately.
		SCHR_Exporter::after_direct_data_change( $product->get_id() );
	}

	/**
	 * Checks capability, autosave state and WooCommerce nonce for a normal product save.
	 *
	 * @param int $post_id Product post ID.
	 *
	 * @return bool
	 */
	private static function can_save_request( int $post_id ): bool {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false; }
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return false; }
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false; }
		if ( empty( $_POST['woocommerce_meta_nonce'] ) ) {
			return false; }
		$nonce = sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) );
		return (bool) wp_verify_nonce( $nonce, 'woocommerce_save_data' );
	}

	/**
	 * Checks capability and the appropriate WooCommerce nonce for a variation save.
	 *
	 * @param int $variation_id Variation post ID.
	 *
	 * @return bool
	 */
	private static function can_save_variation_request( int $variation_id ): bool {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false; }
		if ( wp_is_post_revision( $variation_id ) || wp_is_post_autosave( $variation_id ) ) {
			return false; }

		$parent_id = (int) wp_get_post_parent_id( $variation_id );
		$cap_id    = $parent_id > 0 ? $parent_id : $variation_id;
		if ( ! current_user_can( 'edit_post', $cap_id ) ) {
			return false; }

		$doing_ajax = wp_doing_ajax();

		if ( $doing_ajax ) {
			if ( empty( $_POST['security'] ) ) {
				return false; }
			$nonce = sanitize_text_field( wp_unslash( $_POST['security'] ) );
			return (bool) wp_verify_nonce( $nonce, 'save-variations' );
		}

		// Fallback for any non-AJAX variation save path using the normal product form.
		if ( empty( $_POST['woocommerce_meta_nonce'] ) ) {
			return false; }
		$nonce = sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) );
		return (bool) wp_verify_nonce( $nonce, 'woocommerce_save_data' );
	}

	/**
	 * Include an existing date so simply opening and saving never substitutes it.
	 *
	 * @param WC_Product $product Product being edited.
	 * @return array
	 */
	private static function date_options( WC_Product $product ): array {
		$options = array(
			'2026-09-10' => SCHR_I18n::text( static fn() => __( '10.09.2026. — standard', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'2025-05-02' => SCHR_I18n::text( static fn() => __( '02.05.2025. — only product categories already covered by the earlier decision', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);

		$date = SCHR_Data::anchor_date( $product );
		if ( '' !== $date && ! isset( $options[ $date ] ) ) {
			$options[ $date ] = $date . ' — ' . SCHR_I18n::text( static fn() => __( 'Saved date', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		return $options;
	}

	/**
	 * Render a first listing editor for the existing authoritative anchor date.
	 *
	 * @param WC_Product $product Product or variation being edited.
	 * @param string     $suffix Variation field suffix, if any.
	 */

	/** Optional goods fields; EAN never overwrites the separate barcode.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $suffix Suffix.
	 */
	private static function statutory_fields( WC_Product $product, string $suffix = '' ): void {
		$hr = 'en' !== SCHR_Plugin::get_settings()['ui_language'];
		echo '<p class="form-field">' . esc_html( SCHR_Legal::evidence_help( $hr ) ) . '</p>';
		if ( ! SCHR_Data::is_variable_like( $product ) && ( SCHR_Data::price_on_request( $product ) || ! SCHR_Data::has_retail_price( $product ) ) ) {
			foreach ( SCHR_Data::validate_product( $product ) as $issue ) {
				echo '<p class="form-field">' . esc_html( $issue ) . '</p>';
			}
		}
		foreach ( SCHR_Legal::field_labels( $hr ) as $key => $label ) {
			$meta  = 'ean_barcode' === $key ? SCHR_Data::META_EAN : '_schr_' . $key;
			$value = (string) $product->get_meta( $meta, true );
			if ( 'price_on_request' === $key && SCHR_Data::is_variable_like( $product ) ) {
				continue;
			}
			if ( 'reference_group' === $key && '' === $value ) {
				$value = '2025-05-02' === SCHR_Data::anchor_date( $product ) ? '2025' : '2026'; }
			$field = array(
				'id'            => $meta . $suffix,
				'name'          => $meta . $suffix,
				'label'         => $label,
				'value'         => $value,
				'wrapper_class' => 'form-row form-row-full',
			);
			if ( 'price_on_request' === $key ) {
				$field['description'] = $hr
					? 'Odaberite za individualne ponude. Iznimku za javni cjenik odaberite i obrazložite zasebno.'
					: 'Select for individual quotations. Configure and document any public price-list exception separately.';
			}
			$options = SCHR_Legal::options( $key, $hr );
			if ( $options ) {
				$field['options'] = $options;
				woocommerce_wp_select( $field ); } else {
				if ( 'reference_sale_start' === $key ) {
					$field['type'] = 'date';
				} woocommerce_wp_text_input( $field ); }
		}
	}

	/** First listing field.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $suffix Suffix.
	 */
	private static function first_listing_field( WC_Product $product, string $suffix = '' ): void {
		$date = (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true );
		woocommerce_wp_text_input(
			array(
				'id'                => '_schr_first_listing_date' . $suffix,
				'name'              => '_schr_first_listing_date' . $suffix,
				'label'             => SCHR_I18n::text( static fn() => __( 'Date first listed for sale', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'type'              => 'date',
				'value'             => in_array( $date, array( '2026-09-10', '2025-05-02' ), true ) ? '' : $date,
				'wrapper_class'     => 'form-row form-row-full schr-first-listing-date',
				'description'       => SCHR_I18n::text( static fn() => __( 'Enter the actual first listing date, not the date of a later price change. The existing base price is not changed automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'custom_attributes' => array(
					'min' => '2025-05-03',
					'max' => wp_date( 'Y-m-d' ),
				),
			)
		);
	}

	/**
	 * Persist an explicit valid date; never erase or reset dates on bad input.
	 *
	 * The first-listing field edits META_ANCHOR_DATE directly. There is no second
	 * competing metadata value and no migration of historical prices or dates.
	 *
	 * @param WC_Product $product Product or variation being saved.
	 * @param array      $source Nonce-verified request fields.
	 */
	private static function save_date_fields( WC_Product $product, array $source ): void {
		if ( ! array_key_exists( SCHR_Data::META_ANCHOR_DATE, $source ) && ! array_key_exists( '_schr_first_listing_date', $source ) && ! array_key_exists( SCHR_Data::META_INTRODUCED_LATER, $source ) ) {
			return; }
		$stored     = (string) $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true );
		$introduced = isset( $source[ SCHR_Data::META_INTRODUCED_LATER ] ) && is_scalar( $source[ SCHR_Data::META_INTRODUCED_LATER ] ) && in_array( (string) $source[ SCHR_Data::META_INTRODUCED_LATER ], array( 'yes', '1', 'on' ), true );
		$has_first  = isset( $source['_schr_first_listing_date'] ) && is_scalar( $source['_schr_first_listing_date'] );
		$first      = $has_first ? trim( sanitize_text_field( wp_unslash( (string) $source['_schr_first_listing_date'] ) ) ) : '';
		if ( $introduced ) {
			if ( '' === $first && SCHR_Data::is_first_listing_date( $stored, SCHR_Data::reference_group( $product ) ) ) {
				// Preserve dates entered before this field existed, including stale forms.
				$product->update_meta_data( SCHR_Data::META_INTRODUCED_LATER, 'yes' );
				return;
			}
			if ( ! SCHR_Data::is_first_listing_date( $first, SCHR_Data::reference_group( $product ) ) ) {
				WC_Admin_Meta_Boxes::add_error( SCHR_I18n::text( static fn() => __( 'The first listing date must be a real date after the applicable reference date and not in the future. The previous date and introduced-later flag were preserved.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
				return;
			}
			$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $first );
		} elseif ( isset( $source[ SCHR_Data::META_ANCHOR_DATE ] ) && is_scalar( $source[ SCHR_Data::META_ANCHOR_DATE ] ) ) {
			$date = trim( sanitize_text_field( wp_unslash( (string) $source[ SCHR_Data::META_ANCHOR_DATE ] ) ) );
			// Keep an unset historical date unset when the UI shows its default.
			$unchanged_default = '' === $stored && SCHR_Data::anchor_date( $product ) === $date;
			if ( ! $unchanged_default && ( $date === $stored || in_array( $date, array( '2026-09-10', '2025-05-02' ), true ) ) ) {
				$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $date );
			}
		}
		$product->update_meta_data( SCHR_Data::META_INTRODUCED_LATER, $introduced ? 'yes' : 'no' );
	}
}
