<?php
/**
 * WordPress dashboard widget for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a compact Sidrena cijena HR status widget to the WordPress dashboard.
 */
final class SCHR_Dashboard_Widget {
	/**
	 * Registers the WordPress dashboard setup hook.
	 */
	public static function init(): void {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
	}

	/**
	 * Registers the dashboard widget for users who can manage WooCommerce.
	 */
	public static function register(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return; }
		wp_add_dashboard_widget(
			'schr_dashboard_widget',
			SCHR_I18n::text( static fn() => __( 'Sidrena cijena HR — overview', 'web-studio-sime-sidrena-cijena-hr' ) ),
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Renders current validation, catalogue and snapshot status.
	 */
	public static function render(): void {
		$validation    = SCHR_Exporter::current_public_summary();
		$product_count = $validation['product'] ?? null;
		$service_count = $validation['service'] ?? null;
		$last          = get_option( 'schr_last_snapshot', array() );
		$settings      = SCHR_Plugin::get_settings();
		$next          = wp_next_scheduled( 'schr_daily_snapshot' );

		$overview_url = add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'overview',
			),
			admin_url( 'admin.php' )
		);
		$catalog_url  = add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'catalog',
			),
			admin_url( 'admin.php' )
		);

		$last_label = SCHR_I18n::text( static fn() => __( 'No snapshot', 'web-studio-sime-sidrena-cijena-hr' ) );
		if ( ! empty( $last['timestamp'] ) ) {
			$last_label = wp_date( 'd.m.Y. H:i', (int) $last['timestamp'], wp_timezone() );
		}
		$auto_label = SCHR_I18n::text( static fn() => __( 'Disabled', 'web-studio-sime-sidrena-cijena-hr' ) );
		if ( 'yes' === (string) ( $settings['daily_snapshot_enabled'] ?? 'no' ) && $next ) {
			/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
			$auto_label = sprintf( SCHR_I18n::text( static fn() => __( 'Next: %1$s', 'web-studio-sime-sidrena-cijena-hr' ) ), wp_date( 'd.m.Y. H:i', (int) $next, wp_timezone() ) );
		}

		echo '<div class="schr-dash">';
		echo '<div class="schr-dash-brand"><img src="' . esc_url( SCHR_URL . 'assets/admin-brand-icon.png' ) . '" alt=""><div><strong>Sidrena cijena HR</strong><span>v' . esc_html( SCHR_VERSION ) . '</span></div></div>';
		echo '<p class="schr-dash-lead">' . esc_html( SCHR_I18n::text( static fn() => __( 'Current public price-list status for the configured catalog scope.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		if ( null === $validation ) {
			echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Current price-list preparation is pending. Open the overview to check progress.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		}
		echo '<div class="schr-dash-grid">';
		self::metric( SCHR_I18n::text( static fn() => __( 'Public price-list items', 'web-studio-sime-sidrena-cijena-hr' ) ), null === $validation ? '—' : (string) $validation['total'] );
		self::metric( SCHR_I18n::text( static fn() => __( 'Ready', 'web-studio-sime-sidrena-cijena-hr' ) ), null === $validation ? '—' : (string) $validation['ready'], null === $validation ? 'warn' : 'ok' );
		self::metric( SCHR_I18n::text( static fn() => __( 'Needs review', 'web-studio-sime-sidrena-cijena-hr' ) ), null === $validation ? '—' : (string) $validation['review'], null === $validation || $validation['review'] > 0 ? 'warn' : 'ok' );
		self::metric( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' / ' . SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) ), null === $validation ? '— / —' : $product_count . ' / ' . $service_count );
		echo '</div>';
		echo '<div class="schr-dash-meta"><div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Latest snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><strong>' . esc_html( $last_label ) . '</strong></div>';
		echo '<div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Automatic snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><strong>' . esc_html( $auto_label ) . '</strong></div>';
		echo '</div>';
		echo '<div class="schr-dash-actions"><a class="button button-primary" href="' . esc_url( $overview_url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open overview', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a><a class="button" href="' . esc_url( $catalog_url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Price list & archive', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '</div></div>';
	}

	/**
	 * Renders one dashboard status metric.
	 *
	 * @param string $label Metric label.
	 * @param string $value Metric value.
	 * @param string $state Optional visual state.
	 */
	private static function metric( string $label, string $value, string $state = '' ): void {
		echo '<div class="schr-dash-metric' . ( $state ? ' is-' . esc_attr( $state ) : '' ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong></div>';
	}
}
