<?php
/**
 * WooCommerce runtime compatibility diagnostics for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides read-only compatibility diagnostics for WooCommerce product types.
 */
final class SCHR_Compatibility {
	/**
	 * Scans the managed WooCommerce catalogue for product-type compatibility issues.
	 *
	 * @return array Compatibility statistics, samples, warnings and detected extensions.
	 */
	public static function scan(): array {
		$core_types                = array( 'simple', 'variable', 'grouped', 'external' );
		$type_rows                 = array();
		$warnings                  = array();
		$samples                   = array();
		$parents                   = 0;
		$managed_rows              = 0;
		$variable_parents          = 0;
		$variation_rows            = 0;
		$custom_types              = 0;
		$subscription_parents      = 0;
		$missing_anchor_variations = 0;
		$missing_price_variations  = 0;

		SCHR_Data::walk_parent_products(
			static function ( WC_Product $product ) use (
				$core_types,
				&$type_rows,
				&$warnings,
				&$samples,
				&$parents,
				&$managed_rows,
				&$variable_parents,
				&$variation_rows,
				&$custom_types,
				&$subscription_parents,
				&$missing_anchor_variations,
				&$missing_price_variations
			) {
				$parents++;
				$type = strtolower( (string) $product->get_type() );
				if ( '' === $type ) {
					$type = 'unknown'; }

				if ( ! isset( $type_rows[ $type ] ) ) {
					$type_rows[ $type ] = array(
						'type'          => $type,
						'parents'       => 0,
						'variable_like' => 0,
						'children'      => 0,
						'managed'       => 0,
						'custom'        => ! in_array( $type, $core_types, true ),
						'subscription'  => false !== strpos( $type, 'subscription' ),
					);
				}
				$type_rows[ $type ]['parents']++;
				if ( ! isset( $samples[ $type ] ) ) {
					$samples[ $type ] = array(
						'id'   => $product->get_id(),
						'name' => $product->get_name(),
					);
				}
				if ( $type_rows[ $type ]['custom'] ) {
					$custom_types++; }
				if ( $type_rows[ $type ]['subscription'] ) {
					$subscription_parents++; }

				if ( $product->is_type( 'grouped' ) ) {
					return true; }

				if ( SCHR_Data::is_variable_like( $product ) ) {
					$variable_parents++;
					$type_rows[ $type ]['variable_like']++;
					$children = $product->get_children();
					if ( empty( $children ) ) {
						/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
						$warnings[] = sprintf( SCHR_I18n::text( static fn() => __( 'Variable item #%1$d (%2$s) has no variations.', 'web-studio-sime-sidrena-cijena-hr' ) ), $product->get_id(), $product->get_name() );
						return true;
					}
					foreach ( $children as $child_id ) {
						$child = wc_get_product( $child_id );
						if ( ! $child || 'publish' !== get_post_status( $child_id ) ) {
							continue; }
						$variation_rows++;
						$managed_rows++;
						$type_rows[ $type ]['children']++;
						$type_rows[ $type ]['managed']++;
						if ( '' === $child->get_price() ) {
							$missing_price_variations++; }
						if ( '' === SCHR_Data::anchor_price( $child ) && 'yes' !== $child->get_meta( SCHR_Data::META_INTRODUCED_LATER, true ) ) {
							$missing_anchor_variations++;
						}
					}
					return true;
				}

				$type_rows[ $type ]['managed']++;
				$managed_rows++;

				// Runtime guard is intentional for custom WooCommerce product types that may not expose child items.
				// phpcs:disable Squiz.Commenting.InlineComment.InvalidEndChar -- PHPStan directive syntax must remain unpunctuated.
				// @phpstan-ignore function.alreadyNarrowedType
				if ( method_exists( $product, 'get_children' ) ) {
					$children = $product->get_children();
					if ( ! empty( $children ) && ! in_array( $type, array( 'grouped', 'variable' ), true ) ) {
						$warnings[] = sprintf(
							/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
							SCHR_I18n::text( static fn() => __( 'Custom type "%1$s" (#%2$d) has child items but was not recognized as variable. Check the integration before public use.', 'web-studio-sime-sidrena-cijena-hr' ) ),
							$type,
							$product->get_id()
						);
					}
				}
				// phpcs:enable Squiz.Commenting.InlineComment.InvalidEndChar
				return true;
			}
		);

		ksort( $type_rows );
		$active              = (array) get_option( 'active_plugins', array() );
		$detected_extensions = array();
		foreach ( $active as $plugin_file ) {
			$slug = strtolower( (string) $plugin_file );
			if ( false !== strpos( $slug, 'flexible-subscriptions' ) ) {
				$detected_extensions[] = 'Flexible Subscriptions for WooCommerce';
			} elseif ( false !== strpos( $slug, 'woocommerce-subscriptions' ) ) {
				$detected_extensions[] = 'WooCommerce Subscriptions';
			}
		}

		return array(
			'parent_products'           => $parents,
			'managed_rows'              => $managed_rows,
			'variable_parents'          => $variable_parents,
			'variation_rows'            => $variation_rows,
			'custom_parent_products'    => $custom_types,
			'subscription_parents'      => $subscription_parents,
			'missing_anchor_variations' => $missing_anchor_variations,
			'missing_price_variations'  => $missing_price_variations,
			'types'                     => array_values( $type_rows ),
			'samples'                   => $samples,
			'warnings'                  => array_values( array_unique( $warnings ) ),
			'extensions'                => array_values( array_unique( $detected_extensions ) ),
		);
	}
}
