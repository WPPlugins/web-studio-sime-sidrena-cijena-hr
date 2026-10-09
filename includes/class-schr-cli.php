<?php
/**
 * WP-CLI commands for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers snapshot, validation and read-only benchmark commands for WP-CLI.
 */
final class SCHR_CLI {
	/**
	 * Registers the plugin's WP-CLI commands when WP-CLI is available.
	 */
	public static function init(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'sidrena-cijena-hr snapshot', array( __CLASS__, 'snapshot' ) );
			WP_CLI::add_command( 'sidrena-cijena-hr validate', array( __CLASS__, 'validate' ) );
			WP_CLI::add_command( 'sidrena-cijena-hr benchmark', array( __CLASS__, 'benchmark' ) );
		}
	}

	/**
	 * Generates a price-list snapshot from WP-CLI.
	 */
	public static function snapshot(): void {
		$result = SCHR_Exporter::generate_snapshot( 'cli' );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() ); }
		if ( ! empty( $result['skipped'] ) ) {
			if ( 'busy' === ( $result['reason'] ?? '' ) ) {
				WP_CLI::error( SCHR_I18n::text( static fn() => __( 'Snapshot generation is busy. Try again after the active operation completes.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			}
			WP_CLI::success( SCHR_I18n::text( static fn() => __( 'No changes; no duplicate was added to the archive.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			return;
		}
		WP_CLI::success( ( SCHR_I18n::text( static fn() => __( 'Snapshot generated:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . ( $result['created'] ?? '' ) );
	}

	/**
	 * Validates all exportable products and reports items that need review.
	 */
	public static function validate(): void {
		$bad   = 0;
		$stats = SCHR_Data::walk_export_products(
			static function ( WC_Product $product ) use ( &$bad ) {
				$issues = SCHR_Data::validate_product( $product );
				if ( $issues ) {
					$bad++;
					WP_CLI::warning( SCHR_Data::display_name( $product ) . ': ' . implode( ' | ', $issues ) );
				}
				return true;
			}
		);
		/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
		WP_CLI::success( sprintf( SCHR_I18n::text( static fn() => __( 'Checked %1$d items; %2$d require review.', 'web-studio-sime-sidrena-cijena-hr' ) ), (int) $stats['rows'], $bad ) );
	}

	/**
	 * Runs a read-only benchmark over the managed WooCommerce catalogue.
	 */
	public static function benchmark(): void {
		$start        = microtime( true );
		$memory_start = memory_get_usage( true );
		$issues       = 0;
		$stats        = SCHR_Data::walk_managed_products(
			static function ( WC_Product $product ) use ( &$issues ) {
				if ( SCHR_Data::validate_product( $product ) ) {
					$issues++; }
				return true;
			}
		);
		$elapsed      = microtime( true ) - $start;
		$memory_delta = max( 0, memory_get_peak_usage( true ) - $memory_start );

		WP_CLI::line( SCHR_I18n::text( static fn() => __( 'Parent products:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . (int) $stats['parents'] );
		WP_CLI::line( SCHR_I18n::text( static fn() => __( 'Managed items:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . (int) $stats['rows'] );
		WP_CLI::line( ( SCHR_I18n::text( static fn() => __( 'Scan pages:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . (int) $stats['pages'] );
		WP_CLI::line( SCHR_I18n::text( static fn() => __( 'Items requiring review:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $issues );
		WP_CLI::line( SCHR_I18n::text( static fn() => __( 'Time:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . number_format( $elapsed, 3, '.', '' ) . ' s' );
		WP_CLI::line( ( SCHR_I18n::text( static fn() => __( 'Additional peak memory:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . size_format( $memory_delta, 2 ) );
		WP_CLI::success( SCHR_I18n::text( static fn() => __( 'Read-only benchmark completed. No products were changed.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
	}
}
