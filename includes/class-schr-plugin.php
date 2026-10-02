<?php
/**
 * Core plugin bootstrap, settings, migration and scheduling helpers.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates plugin modules, settings, migrations, rewrite rules and scheduled snapshots.
 */
final class SCHR_Plugin {
	/**
	 * Singleton plugin instance.
	 *
	 * @var SCHR_Plugin|null
	 */
	private static ?SCHR_Plugin $instance = null;

	/**
	 * Returns the singleton plugin instance.
	 *
	 * @return SCHR_Plugin
	 */
	public static function instance(): SCHR_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Bootstraps plugin modules and registers cache invalidation hooks.
	 */
	public function boot(): void {
		self::maybe_migrate_settings();
		SCHR_Price_History::init();
		SCHR_Product_Fields::init();
		SCHR_Frontend::init();
		SCHR_Exporter::init();
		SCHR_REST::init();
		SCHR_Public_Catalog::init();
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite_rules' ), 99 );
		SCHR_Bulk::init();
		SCHR_Onboarding::init();
		SCHR_Import_Export::init();
		SCHR_Admin::init();
		SCHR_Dashboard_Widget::init();
		SCHR_CLI::init();
		add_action( 'woocommerce_update_product', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );
		add_action( 'woocommerce_new_product', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );
		add_action( 'woocommerce_delete_product', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );
		add_action( 'woocommerce_save_product_variation', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );
		add_action( 'woocommerce_new_product_variation', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );
		add_action( 'woocommerce_delete_product_variation', array( 'SCHR_Data', 'invalidate_count_cache' ), 1 );

		foreach ( array(
			'woocommerce_update_product',
			'woocommerce_new_product',
			'woocommerce_delete_product',
			'woocommerce_save_product_variation',
			'woocommerce_new_product_variation',
			'woocommerce_delete_product_variation',
		) as $hook ) {
			add_action( $hook, array( 'SCHR_Data', 'invalidate_validation_cache' ), 2 );
			add_action( $hook, array( 'SCHR_REST', 'invalidate_public_cache' ), 3 );
		}
		// Custom Sidrena cijena fields are saved on this hook after the core
		// WooCommerce product save, so invalidate once more after our fields.
		add_action( 'woocommerce_process_product_meta', array( 'SCHR_Data', 'invalidate_validation_cache' ), 99, 0 );
		add_action( 'update_option_schr_settings', array( 'SCHR_Data', 'invalidate_validation_cache' ), 20, 0 );
		add_action( 'update_option_schr_settings', array( 'SCHR_Data', 'invalidate_count_cache' ), 21, 0 );
		add_action( 'update_option_schr_settings', array( 'SCHR_Exporter', 'invalidate_feed_cache' ), 22, 0 );
		add_action( 'update_option_schr_settings', array( 'SCHR_REST', 'invalidate_public_cache' ), 23, 0 );
	}

	/**
	 * Returns the default plugin settings.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'ui_language'               => 'hr',
			'default_item_kind'         => 'service',
			'default_anchor_date'       => '2026-09-10',
			'frontend_enabled'          => 'yes', // Legacy compatibility.
			'frontend_catalog_enabled'  => 'yes',
			'frontend_single_enabled'   => 'yes',
			'frontend_cart_enabled'     => 'no',
			'frontend_checkout_enabled' => 'no',
			'frontend_label'            => 'Dodatna cijena',
			'frontend_style'            => 'subtle',
			'show_anchor_date'          => 'yes',
			'retention_days'            => 35,
			'business_name'             => '',
			'business_short_name'       => '',
			'business_oib'              => '',
			'business_street'           => '',
			'business_postcode'         => '',
			'business_city'             => '',
			'business_country'          => 'Hrvatska',
			'object_same_as_seat'       => 'yes',
			'object_form'               => 'webshop',
			'object_address'            => '',
			'object_code'               => '01',
			'currency'                  => get_option( 'woocommerce_currency', 'EUR' ),
			'generate_on_product_save'  => 'yes',
			'daily_snapshot_enabled'    => 'yes',
			'snapshot_time'             => '07:45',
			'catalog_scope'             => 'not_hidden',
			'public_catalog_enabled'    => 'yes',
			'public_catalog_slug'       => 'digitalni-cjenik',
			'public_catalog_title'      => 'Digitalni cjenik',
			'public_show_csv'           => 'yes',
			'public_show_xml'           => 'yes',
			'public_show_archive'       => 'yes',
			'public_archive_days'       => 35,
		);
	}

	/**
	 * Returns normalized plugin settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings(): array {
		$stored   = get_option( 'schr_settings', array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$settings = wp_parse_args( $stored, self::defaults() );
		if ( ! in_array( (string) ( $settings['default_anchor_date'] ?? '' ), array( '2026-09-10', '2025-05-02' ), true ) ) {
			$settings['default_anchor_date'] = '2026-09-10';
		}
		$settings['frontend_label']       = SCHR_I18n::normalize_public_label( (string) $settings['frontend_label'] );
		$settings['public_catalog_title'] = SCHR_I18n::normalize_public_catalog_title( (string) $settings['public_catalog_title'] );

		// Preserve v0.1 behavior on upgrade.
		if ( isset( $stored['frontend_enabled'] ) && ! isset( $stored['frontend_catalog_enabled'] ) ) {
			$settings['frontend_catalog_enabled'] = $stored['frontend_enabled'];
			$settings['frontend_single_enabled']  = $stored['frontend_enabled'];
		}

		return $settings;
	}

	/**
	 * Runs lightweight in-place settings migrations when the plugin version changes.
	 */
	public static function maybe_migrate_settings(): void {
		$version = (string) get_option( 'schr_db_version', '' );
		if ( SCHR_VERSION === $version ) {
			return;
		}

		/*
		 * Keep in-place upgrades deliberately lightweight. Previous beta builds
		 * flushed rewrite rules and rebuilt the daily schedule during the first
		 * request after every update. On some shared hosts that one-time work can
		 * make the immediately opened wp-admin request time out or appear to fail.
		 *
		 * Rewrite rules are still registered normally on `init`, the public catalog
		 * has a path fallback, and activation/settings changes perform a real flush
		 * when it is actually needed. An ordinary version upgrade therefore only
		 * migrates options and ensures the next daily event exists.
		 */
		$settings = self::get_settings();

		// RC6: older builds used the generic placeholder "online" in the file name.
		// The current Decision requires an address element in the published file name,
		// so remove that placeholder and let the setup wizard request the real data.
		if ( isset( $settings['object_address'] ) && 'online' === strtolower( trim( (string) $settings['object_address'] ) ) ) {
			$settings['object_address'] = '';
		}

		// 1.0.1 hardening: older builds defaulted public exports to
		// "all_published", which also includes WooCommerce catalog-hidden items.
		// New installs and one-time upgrades use the safer "not_hidden" default.
		// Administrators can still explicitly select "all_published" afterwards.
		if ( version_compare( '' !== $version ? $version : '0.0.0', '1.0.1', '<' ) && 'all_published' === (string) ( $settings['catalog_scope'] ?? '' ) ) {
			$settings['catalog_scope'] = 'not_hidden';
		}

		update_option( 'schr_settings', $settings, false );
		update_option( 'schr_db_version', SCHR_VERSION, false );
		self::schedule_next_daily_snapshot();
	}

	/**
	 * Flushes rewrite rules once when the stored rewrite version is outdated.
	 */
	public static function maybe_flush_rewrite_rules(): void {
		if ( SCHR_VERSION === (string) get_option( 'schr_rewrite_version', '' ) ) {
			return;
		}
		// rc.20 introduces separate public product/service feed routes. Flush once
		// after the update so users do not have to re-save permalinks manually.
		SCHR_REST::add_rewrite_rules();
		SCHR_Public_Catalog::add_rewrite_rules();
		flush_rewrite_rules( false );
		update_option( 'schr_rewrite_version', SCHR_VERSION, false );
	}

	/**
	 * Initializes settings, rewrite rules, scheduling and onboarding on activation.
	 */
	public static function activate(): void {
		$is_fresh_install = '' === (string) get_option( 'schr_db_version', '' );
		update_option( 'schr_settings', self::get_settings(), false );
		update_option( 'schr_db_version', SCHR_VERSION, false );
		update_option( 'schr_rewrite_version', SCHR_VERSION, false );
		SCHR_REST::add_rewrite_rules();
		SCHR_Public_Catalog::add_rewrite_rules();
		flush_rewrite_rules( false );
		self::reschedule_daily_snapshot();
		if ( $is_fresh_install && ! SCHR_Onboarding::is_complete() ) {
			SCHR_Onboarding::flag_fresh_activation();
		}
	}

	/**
	 * Clears scheduled plugin events and refreshes rewrite rules on deactivation.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'schr_daily_snapshot' );
		wp_clear_scheduled_hook( 'schr_queued_snapshot' );
		wp_clear_scheduled_hook( 'schr_seed_price_history' );
		flush_rewrite_rules( false );
	}

	/**
	 * Clears and schedules the next daily snapshot according to current settings.
	 */
	public static function reschedule_daily_snapshot(): void {
		wp_clear_scheduled_hook( 'schr_daily_snapshot' );
		$settings = self::get_settings();
		if ( 'yes' !== $settings['daily_snapshot_enabled'] ) {
			return;
		}
		list( $hour, $minute ) = self::parse_time( (string) $settings['snapshot_time'] );
		wp_schedule_single_event( self::next_local_timestamp( $hour, $minute ), 'schr_daily_snapshot' );
	}

	/**
	 * Schedules the next daily snapshot when one is not already scheduled.
	 */
	public static function schedule_next_daily_snapshot(): void {
		$settings = self::get_settings();
		if ( 'yes' !== $settings['daily_snapshot_enabled'] ) {
			return;
		}
		if ( wp_next_scheduled( 'schr_daily_snapshot' ) ) {
			return;
		}
		list( $hour, $minute ) = self::parse_time( (string) $settings['snapshot_time'] );
		wp_schedule_single_event( self::next_local_timestamp( $hour, $minute ), 'schr_daily_snapshot' );
	}

	/**
	 * Returns the next site-local timestamp for the requested hour and minute.
	 *
	 * @param int $hour   Hour in 24-hour format.
	 * @param int $minute Minute value.
	 *
	 * @return int
	 */
	public static function next_local_timestamp( int $hour, int $minute ): int {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );
		$run = $now->setTime( $hour, $minute, 0 );
		if ( $run <= $now ) {
			$run = $run->modify( '+1 day' );
		}
		return $run->getTimestamp();
	}


	/**
	 * Builds the registered business address from plugin settings.
	 *
	 * @param ?array $settings Optional settings array.
	 *
	 * @return string
	 */
	public static function registered_address( ?array $settings = null ): string {
		$settings = is_array( $settings ) ? $settings : self::get_settings();
		$parts    = array_filter(
			array(
				trim( (string) ( $settings['business_street'] ?? '' ) ),
				trim( (string) ( $settings['business_postcode'] ?? '' ) ) . ( ! empty( $settings['business_city'] ) ? ' ' . trim( (string) $settings['business_city'] ) : '' ),
				trim( (string) ( $settings['business_country'] ?? '' ) ),
			),
			static fn( $part ) => '' !== trim( (string) $part )
		);
		return implode( ', ', $parts );
	}

	/**
	 * Returns the effective sales or service object address.
	 *
	 * @param ?array $settings Optional settings array.
	 *
	 * @return string
	 */
	public static function effective_object_address( ?array $settings = null ): string {
		$settings = is_array( $settings ) ? $settings : self::get_settings();
		if ( 'yes' === ( $settings['object_same_as_seat'] ?? 'no' ) ) {
			return self::registered_address( $settings );
		}
		return trim( (string) ( $settings['object_address'] ?? '' ) );
	}

	/**
	 * Checks whether the required business profile fields are complete.
	 *
	 * @param ?array $settings Optional settings array.
	 *
	 * @return bool
	 */
	public static function business_profile_complete( ?array $settings = null ): bool {
		$settings = is_array( $settings ) ? $settings : self::get_settings();
		foreach ( array( 'business_name', 'business_street', 'business_postcode', 'business_city', 'object_form', 'object_code' ) as $key ) {
			if ( '' === trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				return false;
			}
		}
		return '' !== self::effective_object_address( $settings );
	}

	/**
	 * Checks whether the fields required for compliant public filenames are complete.
	 *
	 * @param ?array $settings Optional settings array.
	 *
	 * @return bool
	 */
	public static function file_naming_complete( ?array $settings = null ): bool {
		$settings = is_array( $settings ) ? $settings : self::get_settings();
		return '' !== trim( (string) ( $settings['object_form'] ?? '' ) )
			&& '' !== self::effective_object_address( $settings )
			&& '' !== trim( (string) ( $settings['object_code'] ?? '' ) );
	}

	/**
	 * Parses a 24-hour time string and falls back to the default snapshot time.
	 *
	 * @param string $value Time in H:i format.
	 *
	 * @return array
	 */
	public static function parse_time( string $value ): array {
		if ( preg_match( '/^(2[0-3]|[01]?\d):([0-5]\d)$/', trim( $value ), $m ) ) {
			return array( (int) $m[1], (int) $m[2] );
		}
		return array( 7, 45 );
	}

	/**
	 * Returns the configured WordPress timezone label.
	 *
	 * @return string
	 */
	public static function site_timezone_label(): string {
		$timezone_string = (string) get_option( 'timezone_string', '' );
		if ( $timezone_string ) {
			return $timezone_string;
		}
		$offset = (float) get_option( 'gmt_offset', 0 );
		/* translators: %1$+g: signed UTC offset in hours. */
		return sprintf( SCHR_I18n::text( static fn() => __( 'UTC%1$+g (fixed offset)', 'web-studio-sime-sidrena-cijena-hr' ) ), $offset );
	}

	/**
	 * Returns a warning when WordPress uses a fixed UTC offset instead of a named timezone.
	 *
	 * @return string
	 */
	public static function timezone_warning(): string {
		$timezone_string = (string) get_option( 'timezone_string', '' );
		if ( '' === $timezone_string ) {
			return SCHR_I18n::text( static fn() => __( 'WordPress uses a fixed UTC offset. Because of daylight saving time, the Europe/Zagreb time zone is recommended under Settings → General.', 'web-studio-sime-sidrena-cijena-hr' ) );
		}
		return '';
	}
}
