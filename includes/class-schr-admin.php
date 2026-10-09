<?php
/**
 * WordPress administration screens and actions for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Handles the plugin administration UI, settings and administrative actions.
 */
final class SCHR_Admin {
	/**
	 * Registers administration hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SCHR_FILE ), array( __CLASS__, 'plugin_action_links' ) );
	}

	/**
	 * Adds settings and documentation links to the Plugins screen.
	 *
	 * @param array $links Existing plugin action links.
	 *
	 * @return array
	 */
	public static function plugin_action_links( array $links ): array {
		$settings_url = add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'settings',
			),
			admin_url( 'admin.php' )
		);
		$docs_url     = add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'docs',
			),
			admin_url( 'admin.php' )
		);
		array_unshift(
			$links,
			'<a href="' . esc_url( $settings_url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Settings', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>',
			'<a href="' . esc_url( $docs_url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Documentation', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>'
		);
		return $links;
	}

	/**
	 * Registers the WooCommerce submenu page.
	 */
	public static function menu(): void {
		add_submenu_page(
			'woocommerce',
			'Sidrena cijena HR',
			'Sidrena cijena HR',
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
			'manage_woocommerce',
			'sidrena-cijena-hr',
			array( __CLASS__, 'page' )
		);
	}

	/**
	 * Enqueues plugin administration assets on relevant screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function assets( string $hook ): void {
		$screen          = get_current_screen();
		$is_plugin_page  = 'woocommerce_page_sidrena-cijena-hr' === $hook || ( $screen && 'woocommerce_page_sidrena-cijena-hr' === $screen->id );
		$is_product_page = $screen && in_array( $screen->id, array( 'product', 'edit-product' ), true );
		$is_dashboard    = $screen && 'dashboard' === $screen->id;
		if ( ! $is_plugin_page && ! $is_product_page && ! $is_dashboard ) {
			return;
		}
		wp_enqueue_style( 'schr-admin', SCHR_URL . 'assets/admin.css', array(), SCHR_VERSION );
		if ( $is_dashboard ) {
			return;
		}
		wp_enqueue_script( 'schr-admin', SCHR_URL . 'assets/admin.js', array(), SCHR_VERSION, true );
		if ( $is_plugin_page ) {
			wp_localize_script(
				'schr-admin',
				'SCHRBulk',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'schr_bulk_nonce' ),
				)
			);
			wp_localize_script(
				'schr-admin',
				'SCHRImport',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'schr_import_nonce' ),
				)
			);
		}
		wp_localize_script( 'schr-admin', 'SCHRI18n', SCHR_I18n::js_strings() );
	}

	/**
	 * Processes nonce-protected administration form actions.
	 */
	public static function handle_actions(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) || empty( $_POST['schr_action'] ) ) {
			return;
		}
		check_admin_referer( 'schr_admin_action', 'schr_nonce' );
		$action = sanitize_key( wp_unslash( $_POST['schr_action'] ) );
		$tab    = isset( $_POST['schr_tab'] ) ? sanitize_key( wp_unslash( $_POST['schr_tab'] ) ) : 'overview';

		if ( 'save_settings' === $action ) {
			$defaults = SCHR_Plugin::defaults();
			$current  = SCHR_Plugin::get_settings();
			$style    = sanitize_key( wp_unslash( $_POST['frontend_style'] ?? 'subtle' ) );
			if ( ! in_array( $style, array( 'subtle', 'accent', 'boxed' ), true ) ) {
				$style = 'subtle';
			}
			$scope = sanitize_key( wp_unslash( $_POST['catalog_scope'] ?? 'not_hidden' ) );
			if ( ! in_array( $scope, array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' ), true ) ) {
				$scope = 'not_hidden';
			}
			$ui_language = sanitize_key( wp_unslash( $_POST['ui_language'] ?? ( $current['ui_language'] ?? 'hr' ) ) );
			if ( ! in_array( $ui_language, array( 'hr', 'en' ), true ) ) {
				$ui_language = 'hr';
			}
			$settings = array(
				'ui_language'               => $ui_language,
				'default_item_kind'         => ( isset( $_POST['default_item_kind'] ) && 'product' === sanitize_key( wp_unslash( $_POST['default_item_kind'] ) ) ) ? 'product' : 'service',
				'default_anchor_date'       => self::sanitize_date( sanitize_text_field( wp_unslash( (string) ( $_POST['default_anchor_date'] ?? '2026-09-10' ) ) ) ),
				'frontend_enabled'          => 'yes',
				'frontend_catalog_enabled'  => isset( $_POST['frontend_catalog_enabled'] ) ? 'yes' : 'no',
				'frontend_single_enabled'   => isset( $_POST['frontend_single_enabled'] ) ? 'yes' : 'no',
				'frontend_cart_enabled'     => isset( $_POST['frontend_cart_enabled'] ) ? 'yes' : 'no',
				'frontend_checkout_enabled' => isset( $_POST['frontend_checkout_enabled'] ) ? 'yes' : 'no',
				'frontend_label'            => SCHR_I18n::normalize_public_label( self::limit_text( sanitize_text_field( wp_unslash( $_POST['frontend_label'] ?? $defaults['frontend_label'] ) ), 80 ) ),
				'frontend_style'            => $style,
				'show_anchor_date'          => isset( $_POST['show_anchor_date'] ) ? 'yes' : 'no',
				'retention_days'            => min( 3650, max( 30, absint( $_POST['retention_days'] ?? 35 ) ) ),
				'business_name'             => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_name'] ?? ( $current['business_name'] ?? '' ) ) ), 180 ),
				'business_short_name'       => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_short_name'] ?? ( $current['business_short_name'] ?? '' ) ) ), 120 ),
				'business_oib'              => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_oib'] ?? ( $current['business_oib'] ?? '' ) ) ), 32 ),
				'business_street'           => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_street'] ?? ( $current['business_street'] ?? '' ) ) ), 160 ),
				'business_postcode'         => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_postcode'] ?? ( $current['business_postcode'] ?? '' ) ) ), 20 ),
				'business_city'             => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_city'] ?? ( $current['business_city'] ?? '' ) ) ), 100 ),
				'business_country'          => self::limit_text( sanitize_text_field( wp_unslash( $_POST['business_country'] ?? ( $current['business_country'] ?? 'Hrvatska' ) ) ), 80 ),
				'object_same_as_seat'       => ( isset( $_POST['object_same_as_seat'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['object_same_as_seat'] ) ) ) ? 'yes' : 'no',
				'object_form'               => self::limit_text( sanitize_text_field( wp_unslash( $_POST['object_form'] ?? ( $current['object_form'] ?? 'webshop' ) ) ), 100 ),
				'object_address'            => self::limit_text( sanitize_text_field( wp_unslash( $_POST['object_address'] ?? ( $current['object_address'] ?? '' ) ) ), 220 ),
				'object_code'               => self::limit_text( sanitize_text_field( wp_unslash( $_POST['object_code'] ?? ( $current['object_code'] ?? '01' ) ) ), 60 ),
				'currency'                  => get_woocommerce_currency(),
				'generate_on_product_save'  => isset( $_POST['generate_on_product_save'] ) ? 'yes' : 'no',
				'daily_snapshot_enabled'    => isset( $_POST['daily_snapshot_enabled'] ) ? 'yes' : 'no',
				'snapshot_time'             => self::sanitize_time( sanitize_text_field( wp_unslash( (string) ( $_POST['snapshot_time'] ?? '07:45' ) ) ) ),
				'catalog_scope'             => $scope,
				'public_catalog_enabled'    => isset( $_POST['public_catalog_enabled'] ) ? 'yes' : 'no',
				'public_catalog_slug'       => SCHR_Public_Catalog::sanitize_slug( sanitize_text_field( wp_unslash( (string) ( $_POST['public_catalog_slug'] ?? $current['public_catalog_slug'] ?? 'digitalni-cjenik' ) ) ) ),
				'public_catalog_title'      => SCHR_I18n::normalize_public_catalog_title( self::limit_text( sanitize_text_field( wp_unslash( $_POST['public_catalog_title'] ?? $current['public_catalog_title'] ?? 'Digitalni cjenik' ) ), 120 ) ),
				'public_show_csv'           => isset( $_POST['public_show_csv'] ) ? 'yes' : 'no',
				'public_show_xml'           => isset( $_POST['public_show_xml'] ) ? 'yes' : 'no',
				'public_show_archive'       => isset( $_POST['public_show_archive'] ) ? 'yes' : 'no',
				'public_archive_days'       => min( 3650, max( 30, absint( $_POST['public_archive_days'] ?? $current['public_archive_days'] ?? 35 ) ) ),
			);
			if ( 'yes' === $settings['object_same_as_seat'] ) {
				$settings['object_address'] = SCHR_Plugin::registered_address( $settings );
			}

			$rewrite_changed = ( $current['public_catalog_slug'] ?? '' ) !== $settings['public_catalog_slug'] || ( $current['public_catalog_enabled'] ?? 'yes' ) !== $settings['public_catalog_enabled'];
			update_option( 'schr_settings', $settings, false );
			SCHR_Exporter::invalidate_feed_cache();
			if ( SCHR_Plugin::file_naming_complete( $settings ) && ! wp_next_scheduled( 'schr_queued_snapshot' ) ) {
				wp_schedule_single_event( time() + 10, 'schr_queued_snapshot' );
			}
			SCHR_Plugin::reschedule_daily_snapshot();
			if ( $rewrite_changed ) {
				SCHR_REST::add_rewrite_rules();
				SCHR_Public_Catalog::add_rewrite_rules();
				flush_rewrite_rules( false );
			}
			self::redirect( 'settings_saved', array( 'tab' => $tab ) );
		}

		if ( 'import_preview' === $action ) {
			$result = SCHR_Import_Export::handle_preview_upload();
			if ( is_wp_error( $result ) ) {
				SCHR_Import_Export::set_notice( $result->get_error_message() );
				self::redirect( 'import_preview_error', array( 'tab' => 'import' ) );
			}
			self::redirect(
				'import_preview_ok',
				array(
					'tab'     => 'import',
					'preview' => $result,
				)
			);
		}

		if ( 'generate_snapshot' === $action ) {
			$result = SCHR_Exporter::generate_snapshot( 'manual' );
			if ( is_wp_error( $result ) ) {
				$message = 'snapshot_error';
			} elseif ( ! empty( $result['skipped'] ) ) {
				$message = 'busy' === (string) ( $result['reason'] ?? '' ) ? 'snapshot_busy' : 'snapshot_unchanged';
			} else {
				$message = 'snapshot_ok';
			}
			self::redirect( $message, array( 'tab' => $tab ) );
		}

		if ( 'populate_missing' === $action ) {
			$count = self::populate_missing_anchors();
			self::redirect(
				'populated',
				array(
					'count' => $count,
					'tab'   => $tab,
				)
			);
		}
	}

	/**
	 * Redirects back to the plugin administration page with a status message.
	 *
	 * @param string $message Status message key.
	 * @param array  $extra   Additional query arguments.
	 */
	private static function redirect( string $message, array $extra = array() ): void {
		$args = array_merge(
			array(
				'page'         => 'sidrena-cijena-hr',
				'schr_message' => $message,
			),
			$extra
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Renders plugin administration notices.
	 */
	public static function notices(): void {
		// Read-only admin routing values; no state-changing action is performed here.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || 'sidrena-cijena-hr' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg                 = isset( $_GET['schr_message'] ) ? sanitize_key( wp_unslash( $_GET['schr_message'] ) ) : '';
		$import_error_notice = SCHR_Import_Export::pull_notice();
		$map                 = array(
			'settings_saved'       => array( 'success', SCHR_I18n::text( static fn() => __( 'Settings saved.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'snapshot_ok'          => array( 'success', SCHR_I18n::text( static fn() => __( 'CSV and XML snapshot generated and added to the archive.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'snapshot_unchanged'   => array( 'info', SCHR_I18n::text( static fn() => __( 'No changes since the latest saved state. A duplicate was not added to the archive.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'snapshot_busy'        => array( 'info', SCHR_I18n::text( static fn() => __( 'Snapshot generation is already running in the background. A second parallel run was not started.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'snapshot_error'       => array( 'error', SCHR_I18n::text( static fn() => __( 'Snapshot generation failed. Check the log and write permissions for the uploads directory.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'populated'            => array( 'warning', SCHR_I18n::text( static fn() => __( 'Missing anchor prices were filled from the CURRENT regular price. Be sure to verify historical values.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'onboarding_saved'     => array( 'success', SCHR_I18n::text( static fn() => __( 'Initial setup is complete. Settings were saved; historical prices were not changed automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'import_preview_ok'    => array( 'success', SCHR_I18n::text( static fn() => __( 'CSV analyzed. Review the rows before applying the import.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'import_preview_error' => array( 'error', $import_error_notice ? $import_error_notice : SCHR_I18n::text( static fn() => __( 'CSV could not be analyzed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $map[ $msg ][0] ), esc_html( (string) $map[ $msg ][1] ) );
		}
	}

	/**
	 * Renders the main plugin administration page.
	 */
	public static function page(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return; }
		// Read-only tab selection; state-changing requests use POST + nonce in handle_actions().
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! in_array( $tab, array( 'setup', 'overview', 'display', 'catalog', 'import', 'compat', 'settings', 'pro', 'docs' ), true ) ) {
			$tab = 'overview';
		}
		$settings = SCHR_Plugin::get_settings();

		ob_start();
		echo '<div class="wrap schr-wrap">';
		echo '<div id="schr-a11y-status" class="screen-reader-text" aria-live="polite" aria-atomic="true"></div>';
		// Keep the canonical WP admin page heading outside the branded hero. WordPress moves admin notices after the first .wrap h1.
		echo '<h1 class="screen-reader-text schr-page-title">Web Studio Šime – Sidrena cijena HR for WooCommerce</h1>';
		echo '<div class="schr-header"><div class="schr-brand"><img class="schr-brand-icon" src="' . esc_url( SCHR_URL . 'assets/admin-brand-icon.png' ) . '" alt="" width="56" height="56"><div><h2 class="schr-brand-title">Web Studio Šime – Sidrena cijena HR for WooCommerce</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'WooCommerce tool for anchor prices and machine-readable price lists.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><small class="schr-brand-byline">Web Studio Šime</small></div></div><div class="schr-version">' . esc_html( SCHR_VERSION ) . '</div></div>';
		echo '<div class="schr-legal-note"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Important notice.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'This technical tool does not constitute legal advice, a legal opinion, or a guarantee of compliance. The user is responsible for verifying applicable rules, actual historical prices, and official interpretations.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</div>';
		self::tabs( $tab );
		self::context_help( $tab );
		echo '<main id="schr-plugin-content" class="schr-plugin-content" tabindex="-1">';

		if ( 'setup' === $tab ) {
			SCHR_Onboarding::render();
		} elseif ( 'overview' === $tab ) {
			self::overview_tab( $settings );
		} elseif ( 'display' === $tab ) {
			self::display_tab( $settings );
		} elseif ( 'catalog' === $tab ) {
			self::catalog_tab( $settings );
		} elseif ( 'import' === $tab ) {
			SCHR_Import_Export::render_tab();
		} elseif ( 'compat' === $tab ) {
			self::compatibility_tab();
		} elseif ( 'settings' === $tab ) {
			self::settings_tab( $settings );
		} elseif ( 'pro' === $tab ) {
			self::pro_tab();
		} else {
			self::docs_tab( $settings );
		}
		echo '</main>';
		echo '</div>';
		echo SCHR_I18n::resolve_public_tokens( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Renders the administration tab navigation.
	 *
	 * @param string $active Active tab key.
	 */
	private static function tabs( string $active ): void {
		$tabs = array(
			'setup'    => SCHR_I18n::text( static fn() => __( 'Initial setup', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'overview' => SCHR_I18n::text( static fn() => __( 'Overview', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'display'  => SCHR_I18n::text( static fn() => __( 'Price display', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'catalog'  => SCHR_I18n::text( static fn() => __( 'Price list & archive', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'import'   => SCHR_I18n::text( static fn() => __( 'Import / export', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'compat'   => SCHR_I18n::text( static fn() => __( 'Compatibility', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'settings' => SCHR_I18n::text( static fn() => __( 'Settings', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'pro'      => 'PRO',
			'docs'     => SCHR_I18n::text( static fn() => __( 'Help / guide', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);
		echo '<nav id="schr-plugin-nav" class="schr-tabs" aria-label="Sidrena cijena HR">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			echo '<a class="' . ( $active === $key ? 'is-active' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $active === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		echo '<div class="schr-mobile-nav">';
		echo '<label class="screen-reader-text" for="schr-tabs-mobile">' . esc_html( SCHR_I18n::text( static fn() => __( 'Choose plugin section', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</label>';
		echo '<select id="schr-tabs-mobile" class="schr-tabs-mobile" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Choose plugin section', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			echo '<option value="' . esc_url( $url ) . '" ' . selected( $active, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
	}

	/**
	 * Renders contextual help for the active administration tab.
	 *
	 * @param string $tab Active tab key.
	 */
	private static function context_help( string $tab ): void {
		if ( in_array( $tab, array( 'docs', 'pro' ), true ) ) {
			return; }
		$messages = array(
			'setup'    => array( SCHR_I18n::text( static fn() => __( 'Initial setup', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Follow the steps in order. The setup wizard must not guess historical prices without your confirmation.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'overview' => array( SCHR_I18n::text( static fn() => __( 'Overview', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Here you can see the basic price-list data and the latest snapshot. Detailed item review tasks are shown by the PRO technical audit.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'display'  => array( SCHR_I18n::text( static fn() => __( 'Price display', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Choose where the anchor price is shown to the customer. The plugin does not change the main WooCommerce price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'catalog'  => array( SCHR_I18n::text( static fn() => __( 'Price list & archive', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Check the public Digital price list, CSV/XML feeds and the archive of saved versions.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'import'   => array( SCHR_I18n::text( static fn() => __( 'Import / export', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'For larger quantities, use CSV. Review the import first, then apply the changes.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'compat'   => array( SCHR_I18n::text( static fn() => __( 'Compatibility', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Here you can review product types, variations and extensions detected by the plugin on the actual store.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			'settings' => array( SCHR_I18n::text( static fn() => __( 'Settings', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'This is where you change global labels, business details and automation. Historical prices are edited on products or through the safe import tools.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
		);
		if ( empty( $messages[ $tab ] ) ) {
			return; }
		$url = add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'docs',
			),
			admin_url( 'admin.php' )
		);
		echo '<aside class="schr-context-help" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Quick help', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '"><div><strong>' . esc_html( $messages[ $tab ][0] . ' — ' . SCHR_I18n::text( static fn() => __( 'quick help', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . esc_html( $messages[ $tab ][1] ) . '</span></div><a href="' . esc_url( $url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open full guide →', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></aside>';
	}

	/**
	 * Renders the overview tab.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function overview_tab( array $settings ): void {
		if ( ! SCHR_Onboarding::is_complete() ) {
			echo '<section class="schr-panel schr-onboarding-cta"><div><span class="schr-kicker">' . esc_html( SCHR_I18n::text( static fn() => __( 'Recommended before continuing', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Complete initial setup', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'In 6 short steps, enter the business and outlet details, business type, reference date, public price label and digital price-list scope. The wizard does not change historical prices without your confirmation.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><a class="button button-primary" href="' . esc_url( SCHR_Onboarding::url( 1 ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Start setup', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></section>';
		}
		$last       = get_option( 'schr_last_snapshot', array() );
		$last_label = SCHR_I18n::text( static fn() => __( 'Not generated', 'web-studio-sime-sidrena-cijena-hr' ) );
		if ( ! empty( $last['timestamp'] ) ) {
			$last_label = wp_date( 'd.m.Y. H:i', (int) $last['timestamp'], wp_timezone() );
		}
		$export_count   = SCHR_Data::count_export_products();
		$product_count  = SCHR_Data::count_export_items_by_kind( 'product' );
		$service_count  = SCHR_Data::count_export_items_by_kind( 'service' );
		$validation     = SCHR_Data::validation_summary();
		$managed_count  = (int) $validation['total'];
		$snapshot_count = count( (array) get_option( 'schr_snapshots', array() ) );

		echo '<div class="schr-grid schr-stats">';
		self::stat_card( SCHR_I18n::text( static fn() => __( 'WooCommerce items', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $managed_count, SCHR_I18n::text( static fn() => __( 'All published items managed by the plugin.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Ready', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $validation['ready'] . ' / ' . $managed_count, SCHR_I18n::text( static fn() => __( 'Items with no detected technical issues.', 'web-studio-sime-sidrena-cijena-hr' ) ), 0 === (int) $validation['review'] ? 'success' : 'warning' );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Needs review', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $validation['review'], (int) $validation['missing_anchor'] > 0 ? (string) $validation['missing_anchor'] . SCHR_I18n::text( static fn() => ' ' . __( 'without an anchor price.', 'web-studio-sime-sidrena-cijena-hr' ) ) : ( (int) $validation['review'] > 0 ? SCHR_I18n::text( static fn() => __( 'Some items require data review.', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'No issues detected.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), (int) $validation['review'] > 0 ? 'warning' : 'success' );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Public price lists', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $export_count, ( SCHR_I18n::text( static fn() => __( 'Products:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . $product_count . ( ( ' ' . SCHR_I18n::text( static fn() => __( '· Services:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . ' ' ) . $service_count . '.' );
		echo '</div>';

		echo '<div class="schr-two-col">';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'System status', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Quick technical check of the main functions.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-status-list">';
		self::status_row( SCHR_I18n::text( static fn() => __( 'Price data', 'web-studio-sime-sidrena-cijena-hr' ) ), 0 === (int) $validation['review'], 0 === (int) $validation['review'] ? SCHR_I18n::text( static fn() => __( 'All published items pass the basic technical check.', 'web-studio-sime-sidrena-cijena-hr' ) ) : (string) $validation['review'] . SCHR_I18n::text( static fn() => ' ' . __( 'items need a data review.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::status_row( SCHR_I18n::text( static fn() => __( 'CSV and XML endpoints', 'web-studio-sime-sidrena-cijena-hr' ) ), true, SCHR_I18n::text( static fn() => __( 'Separate price lists · products:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $product_count . SCHR_I18n::text( static fn() => ' ' . __( '· services:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $service_count );
		$next = wp_next_scheduled( 'schr_daily_snapshot' );
		if ( 'yes' === $settings['daily_snapshot_enabled'] ) {
			self::status_row( SCHR_I18n::text( static fn() => __( 'Automatic snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ), (bool) $next, $next ? SCHR_I18n::text( static fn() => __( 'Next:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . wp_date( 'd.m.Y. H:i', $next, wp_timezone() ) : SCHR_I18n::text( static fn() => __( 'Not scheduled', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		} else {
			self::status_row( SCHR_I18n::text( static fn() => __( 'Automatic snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ), true, SCHR_I18n::text( static fn() => __( 'Disabled in settings', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		}
		self::status_row( SCHR_I18n::text( static fn() => __( 'Latest snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ), ! empty( $last['timestamp'] ), $last_label );
		$marker    = (array) get_option( 'schr_execution_marker', array() );
		$completed = (int) ( $marker['last_completed_at'] ?? 0 );
		$result    = (string) ( $marker['last_result'] ?? '' );
		$execution = $completed ? wp_date( 'd.m.Y. H:i:s', $completed, wp_timezone() ) . ' · ' . $result . ' · ' . (string) ( $marker['trigger'] ?? '' ) : SCHR_I18n::text( static fn() => __( 'Unknown: no automatic callback has completed yet.', 'web-studio-sime-sidrena-cijena-hr' ) );
		self::status_row( SCHR_I18n::text( static fn() => __( 'Last automatic execution', 'web-studio-sime-sidrena-cijena-hr' ) ), $completed > 0 && in_array( $result, array( 'success', 'unchanged', 'already_current' ), true ), $execution );
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Visitor-triggered WP-Cron is disabled. An external runner is required; this setting alone does not prove whether server cron works. The execution record shows completed callbacks.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		}
		$tz_warning = SCHR_Plugin::timezone_warning();
		self::status_row( SCHR_I18n::text( static fn() => __( 'Time zone', 'web-studio-sime-sidrena-cijena-hr' ) ), '' === $tz_warning, SCHR_Plugin::site_timezone_label() );
		echo '</div>';
		if ( $tz_warning ) {
			echo '<div class="schr-inline-warning">' . esc_html( $tz_warning ) . '</div>';
		}
		echo '</section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Quick actions', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Export and links to the main tools.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-actions">';
		self::action_form( 'generate_snapshot', SCHR_I18n::text( static fn() => __( 'Generate new snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ), 'button-primary', 'overview' );
		echo '<a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => 'catalog',
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open price list & archive', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '<a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => 'import',
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Import / export prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '<a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => 'compat',
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Check compatibility', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		echo '</div></section></div>';

		echo '<section class="schr-panel schr-anchor-explainer"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'How the anchor price works', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The reference price is not a monthly average and does not move automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-doc-callout"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Reference date:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '' . esc_html( wp_date( 'd.m.Y.', strtotime( $settings['default_anchor_date'] ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Under the current Decision, the anchor price is the price without a special form of sale that applied on the prescribed reference date. Changing the current price does not change the saved anchor price. It remains the reference until the regulation is amended or repealed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<p><a class="button button-primary" href="' . esc_url(
			add_query_arg(
				array(
					'page' => 'sidrena-cijena-hr',
					'tab'  => 'docs',
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open documentation', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></p></section>';

		if ( (int) $validation['review'] > 0 ) {
			echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Items to review', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The Free overview detects technically incomplete items, but does not provide direct issue resolution here.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-inline-warning"><strong>' . esc_html( (string) $validation['review'] ) . '</strong> ' . esc_html( 1 === (int) $validation['review'] ? SCHR_I18n::text( static fn() => __( 'item requires review.', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'items require review.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . ( (int) $validation['missing_anchor'] > 0 ? ' ' . esc_html( (string) $validation['missing_anchor'] . ( ' ' . SCHR_I18n::text( static fn() => __( 'has no anchor price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) ) : '' ) . '</div></section>';
		}

		self::bulk_panel();
	}

	/**
	 * Renders the public price-display settings tab.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function display_tab( array $settings ): void {
		echo '<div class="schr-two-col">';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Where to display the anchor price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Cart and checkout are disabled by default.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<form method="post" class="schr-settings-form">';
		self::form_security( 'save_settings', 'display' );
		self::hidden_all_settings_except_display( $settings );
		self::toggle( 'frontend_catalog_enabled', SCHR_I18n::text( static fn() => __( 'Catalog, categories and search', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['frontend_catalog_enabled'], SCHR_I18n::text( static fn() => __( 'Display below the WooCommerce price in product lists.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'frontend_single_enabled', SCHR_I18n::text( static fn() => __( 'Product page', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['frontend_single_enabled'], SCHR_I18n::text( static fn() => __( 'Display on the individual product/service page.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'frontend_cart_enabled', SCHR_I18n::text( static fn() => __( 'Cart', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['frontend_cart_enabled'], SCHR_I18n::text( static fn() => __( 'Optional; disabled by default.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'frontend_checkout_enabled', SCHR_I18n::text( static fn() => __( 'Checkout', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['frontend_checkout_enabled'], SCHR_I18n::text( static fn() => __( 'Optional; disabled by default.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'show_anchor_date', SCHR_I18n::text( static fn() => __( 'Show reference date', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['show_anchor_date'], SCHR_I18n::text( static fn() => __( 'Example: 10.09.2026.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Price label', 'web-studio-sime-sidrena-cijena-hr' ) ), 'frontend_label', SCHR_I18n::public_label_token_for_value( (string) $settings['frontend_label'] ) );
		self::select_field(
			SCHR_I18n::text( static fn() => __( 'Display style', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'frontend_style',
			$settings['frontend_style'],
			array(
				'subtle' => SCHR_I18n::text( static fn() => __( 'Subtle', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'accent' => SCHR_I18n::text( static fn() => __( 'Highlighted', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'boxed'  => SCHR_I18n::text( static fn() => __( 'Boxed', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		echo '<p><button class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Save display', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p></form></section>';

		$preview_date = 'yes' === $settings['show_anchor_date'] ? ' (10.09.2026.)' : '';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Live preview', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Example of the appearance below the WooCommerce price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-preview"><div class="schr-preview-price">99,00 €</div><span class="schr-anchor-price schr-style-' . esc_attr( $settings['frontend_style'] ) . '"><span class="schr-anchor-label">' . esc_html( SCHR_I18n::public_label_token_for_value( (string) $settings['frontend_label'] ) . $preview_date ) . ':</span> <strong>120,00 €</strong></span></div>';
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'Appearance can be further customized with theme CSS. The plugin does not change the main WooCommerce price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></section></div>';
	}

	/**
	 * Renders the digital catalogue and archive tab.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function catalog_tab( array $settings ): void {
		$product_count = SCHR_Data::count_export_items_by_kind( 'product' );
		$service_count = SCHR_Data::count_export_items_by_kind( 'service' );
		$product_csv   = home_url( '/sidrena-cijena-hr/proizvodi.csv' );
		$product_xml   = home_url( '/sidrena-cijena-hr/proizvodi.xml' );
		$service_csv   = home_url( '/sidrena-cijena-hr/usluge.csv' );
		$service_xml   = home_url( '/sidrena-cijena-hr/usluge.xml' );
		$product_json  = rest_url( 'sidrena-cijena-hr/v1/cjenik/proizvodi' );
		$service_json  = rest_url( 'sidrena-cijena-hr/v1/cjenik/usluge' );
		$manifest      = rest_url( 'sidrena-cijena-hr/v1/manifest' );

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Public machine-readable price lists', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Products and services are published as two separate price lists. Real-time feeds use the current WooCommerce state.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><div class="schr-snapshot-actions">';
		self::action_form( 'generate_snapshot', SCHR_I18n::text( static fn() => __( 'Generate snapshot now', 'web-studio-sime-sidrena-cijena-hr' ) ), 'button-primary', 'catalog' );
		do_action( 'schr_catalog_primary_actions' );
		echo '<small class="schr-snapshot-note">' . esc_html( SCHR_I18n::text( static fn() => __( 'After a price change, the snapshot is prepared automatically in the background. Use the manual button only if you want to check the current state immediately. If nothing changed, no new archive entry will be created.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small>';
		echo '</div></div>';

		if ( $product_count > 0 ) {
			echo '<h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Product price list', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<small>(' . esc_html( (string) $product_count ) . ')</small></h3><div class="schr-endpoints">';
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Products CSV', 'web-studio-sime-sidrena-cijena-hr' ) ), $product_csv, SCHR_I18n::text( static fn() => __( '11 columns using the product price list structure.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Products XML', 'web-studio-sime-sidrena-cijena-hr' ) ), $product_xml, SCHR_I18n::text( static fn() => __( 'Machine-readable product price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Products JSON', 'web-studio-sime-sidrena-cijena-hr' ) ), $product_json, SCHR_I18n::text( static fn() => __( 'Additional API endpoint for integrations.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			echo '</div>';
		}
		if ( $service_count > 0 ) {
			echo '<h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Service price list', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<small>(' . esc_html( (string) $service_count ) . ')</small></h3><div class="schr-endpoints">';
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Services CSV', 'web-studio-sime-sidrena-cijena-hr' ) ), $service_csv, SCHR_I18n::text( static fn() => __( '5 columns using the service price list structure.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Services XML', 'web-studio-sime-sidrena-cijena-hr' ) ), $service_xml, SCHR_I18n::text( static fn() => __( 'Machine-readable service price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::endpoint( SCHR_I18n::text( static fn() => __( 'Services JSON', 'web-studio-sime-sidrena-cijena-hr' ) ), $service_json, SCHR_I18n::text( static fn() => __( 'Additional API endpoint for integrations.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			echo '</div>';
		}
		if ( 0 === $product_count && 0 === $service_count ) {
			echo '<div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'There are no items in the public price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Check the price-list scope and published WooCommerce items.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		}
		echo '<div class="schr-endpoints">';
		self::endpoint( 'Manifest', $manifest, SCHR_I18n::text( static fn() => __( 'List of archived snapshots and separate files.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div></section>';

		$public_url = SCHR_Public_Catalog::public_url();
		echo '<section class="schr-panel schr-public-admin-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Public Digital price list page', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The human-readable public page shows product and service price lists separately, depending on what exists in the catalog.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		if ( 'yes' === $settings['public_catalog_enabled'] ) {
			echo '<a class="button button-primary" href="' . esc_url( $public_url ) . '" target="_blank" rel="noopener">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open public page', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '<span class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(opens in a new tab)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></a>';
		}
		echo '</div>';
		echo '<form method="post" class="schr-settings-form">';
		self::form_security( 'save_settings', 'catalog' );
		self::hidden_all_settings_except_public_page( $settings );
		self::toggle( 'public_catalog_enabled', SCHR_I18n::text( static fn() => __( 'Enable public page', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['public_catalog_enabled'], SCHR_I18n::text( static fn() => __( 'Publishes a virtual page at the selected URL; it does not create a WordPress page in the database.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Page title', 'web-studio-sime-sidrena-cijena-hr' ) ), 'public_catalog_title', $settings['public_catalog_title'] );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Slug / URL', 'web-studio-sime-sidrena-cijena-hr' ) ), 'public_catalog_slug', $settings['public_catalog_slug'], 'text', SCHR_I18n::text( static fn() => __( 'Example: digitalni-cjenik → /digitalni-cjenik/', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'public_show_xml', SCHR_I18n::text( static fn() => __( 'Show XML', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['public_show_xml'], SCHR_I18n::text( static fn() => __( 'Shows an XML button within each available price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'public_show_csv', SCHR_I18n::text( static fn() => __( 'Show CSV', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['public_show_csv'], SCHR_I18n::text( static fn() => __( 'Shows a CSV button within each available price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'public_show_archive', SCHR_I18n::text( static fn() => __( 'Show archive', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['public_show_archive'], SCHR_I18n::text( static fn() => __( 'Shows archived snapshots within the selected period.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Archive visible (days)', 'web-studio-sime-sidrena-cijena-hr' ) ), 'public_archive_days', (string) $settings['public_archive_days'], 'number', SCHR_I18n::text( static fn() => __( 'Minimum 30 days.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '<div class="schr-public-url-preview"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Public URL:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong> <code>' . esc_html( $public_url ) . '</code></div>';
		echo '<p><button class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Save public page', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p></form>';
		echo '<div class="schr-doc-callout is-info"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Publishing on the website', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'For a catalogue with products and services, the public page displays two separate price lists. If there is only one item type, only its price list is displayed. The shortcode remains', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<code>[sidrena_cijena_hr_cjenik]</code>.</p></div>';
		echo '</section>';

		echo '<div class="schr-two-col">';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Price-list scope', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Determines which items are included in public CSV/XML exports. The item type then determines whether the item goes into the product or service price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<form method="post" class="schr-settings-form">';
		self::form_security( 'save_settings', 'catalog' );
		self::hidden_all_settings_except_catalog_core( $settings );
		self::select_field(
			SCHR_I18n::text( static fn() => __( 'Items in the public price list', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'catalog_scope',
			$settings['catalog_scope'],
			array(
				'all_published' => SCHR_I18n::text( static fn() => __( 'All published items', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'not_hidden'    => SCHR_I18n::text( static fn() => __( 'All except fully hidden', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'catalog_only'  => SCHR_I18n::text( static fn() => __( 'Only visible in catalog/shop', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'purchasable'   => SCHR_I18n::text( static fn() => __( 'Only purchasable items', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		self::toggle( 'generate_on_product_save', SCHR_I18n::text( static fn() => __( 'Snapshot after item change', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['generate_on_product_save'], SCHR_I18n::text( static fn() => __( 'Schedules a check about 60 seconds after a change. If the public price list is identical to the latest saved state, a duplicate is not stored.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::toggle( 'daily_snapshot_enabled', SCHR_I18n::text( static fn() => __( 'Daily automatic snapshot', 'web-studio-sime-sidrena-cijena-hr' ) ), $settings['daily_snapshot_enabled'], SCHR_I18n::text( static fn() => __( 'At most one unchanged saved state per day is kept for products; additional identical states are skipped. For stable exact timing, server cron/WP-CLI is recommended.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::hidden( 'snapshot_time', $settings['snapshot_time'] );
		echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Morning reconciliation: 06:30, 07:00, 07:30 and 07:50 in the WordPress time zone. The previous time setting is retained for compatibility. For reliable timing, run server cron every minute.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		self::text_field( SCHR_I18n::text( static fn() => __( 'Archive retention (days)', 'web-studio-sime-sidrena-cijena-hr' ) ), 'retention_days', (string) $settings['retention_days'], 'number', SCHR_I18n::text( static fn() => __( 'Minimum 30 days.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '<p><button class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Save price-list settings', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p></form></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Public price-list summary', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Products and services are managed separately.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<dl class="schr-summary"><div><dt>' . esc_html( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</dt><dd>' . esc_html( (string) $product_count ) . '</dd></div><div><dt>' . esc_html( SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</dt><dd>' . esc_html( (string) $service_count ) . '</dd></div><div><dt>' . esc_html( SCHR_I18n::text( static fn() => __( 'Archive', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</dt><dd>' . esc_html( (string) count( (array) get_option( 'schr_snapshots', array() ) ) ) . '</dd></div><div><dt>' . esc_html( SCHR_I18n::text( static fn() => __( 'Time zone', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</dt><dd>' . esc_html( SCHR_Plugin::site_timezone_label() ) . '</dd></div></dl>';
		echo '</section></div>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Snapshot archive', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'A saved state can contain the product price list, the service price list, or both.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		self::archive_table();
		echo '</section>';
	}

	/**
	 * Renders the main settings tab.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function settings_tab( array $settings ): void {
		echo '<section class="schr-panel schr-panel-narrow"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Basic settings', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Settings that affect all items and archive file names.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<form method="post" class="schr-settings-form">';
		self::form_security( 'save_settings', 'settings' );
		self::hidden_all_settings_except_core( $settings );
		self::select_field(
			SCHR_I18n::text( static fn() => __( 'Plugin interface language', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'ui_language',
			$settings['ui_language'],
			array(
				'hr' => SCHR_I18n::text( static fn() => __( 'Croatian', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'en' => SCHR_I18n::text( static fn() => __( 'English', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'The language of this plugin is independent of the WordPress admin language. Public price labels and the Digital price list remain in Croatian.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		echo '<h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Business', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3>';
		self::text_field( SCHR_I18n::text( static fn() => __( 'Full business/company name', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_name', $settings['business_name'], 'text', SCHR_I18n::text( static fn() => __( 'Name from the official register or founding document.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Short name', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_short_name', $settings['business_short_name'], 'text', SCHR_I18n::text( static fn() => __( 'Optional.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Registered office street and number', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_street', $settings['business_street'] );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Postal code', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_postcode', $settings['business_postcode'] );
		self::text_field( SCHR_I18n::text( static fn() => __( 'City / place', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_city', $settings['business_city'] );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Country', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_country', $settings['business_country'] );
		self::text_field( 'OIB', 'business_oib', $settings['business_oib'], 'text', SCHR_I18n::text( static fn() => __( 'Optional for the profile; not used in the price-list file name.', 'web-studio-sime-sidrena-cijena-hr' ) ) );

		echo '<h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Sales / service outlet and file name', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3>';
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'Under the Decision, the file name includes the outlet type, outlet address, outlet code, storage number and timestamp. The plugin adds the storage number and timestamp automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		self::text_field( SCHR_I18n::text( static fn() => __( 'Type of sales/service outlet', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_form', $settings['object_form'], 'text', SCHR_I18n::text( static fn() => __( 'Example: webshop, store, salon, office.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '<label class="schr-checkline"><input type="checkbox" name="object_same_as_seat" value="yes" ' . checked( $settings['object_same_as_seat'], 'yes', false ) . '>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'Sales/service outlet address is the same as the registered office', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</label>';
		self::text_field( SCHR_I18n::text( static fn() => __( 'Sales/service outlet address', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_address', $settings['object_address'], 'text', SCHR_I18n::text( static fn() => __( 'If marked as the same as the registered office, the plugin uses the registered office address.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::text_field( SCHR_I18n::text( static fn() => __( 'Outlet identifier', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_code', $settings['object_code'], 'text', SCHR_I18n::text( static fn() => __( 'If you have one outlet and no internal code, you can use 01.', 'web-studio-sime-sidrena-cijena-hr' ) ) );

		self::select_field(
			SCHR_I18n::text( static fn() => __( 'Default item type', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'default_item_kind',
			$settings['default_item_kind'],
			array(
				'service' => SCHR_I18n::text( static fn() => __( 'Service', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'product' => SCHR_I18n::text( static fn() => __( 'Product', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		self::select_field(
			SCHR_I18n::text( static fn() => __( 'Default reference date', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'default_anchor_date',
			$settings['default_anchor_date'],
			array(
				'2026-09-10' => SCHR_I18n::text( static fn() => __( '10.09.2026. — standard', 'web-studio-sime-sidrena-cijena-hr' ) ),
				'2025-05-02' => SCHR_I18n::text( static fn() => __( '02.05.2025. — only product categories already covered by the earlier decision', 'web-studio-sime-sidrena-cijena-hr' ) ),
			)
		);
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'For services, use 10.09.2026. The date 02.05.2025 applies only to the relevant product categories already covered by the earlier decision.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Save basic settings', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></p></form>';
		echo '<hr><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Automation', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'WP-Cron is not guaranteed to run at the exact minute when the site has no visits. For strict timing, use a real server cron with the WP-CLI command:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><code>wp sidrena-cijena-hr snapshot</code>';
		echo '<h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Time zone', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Current:', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<strong>' . esc_html( SCHR_Plugin::site_timezone_label() ) . '</strong></p>';
		$warn = SCHR_Plugin::timezone_warning();
		if ( $warn ) {
			echo '<div class="schr-inline-warning">' . esc_html( $warn ) . '</div>'; }
		echo '</section>';
	}


	/**
	 * Renders the PRO information and integration tab.
	 */
	private static function pro_tab(): void {
		$pro_installed = (bool) apply_filters( 'schr_pro_installed', defined( 'SCHR_PRO_VERSION' ) );
		$pro_active    = (bool) apply_filters( 'schr_pro_active', false );
		echo '<section class="schr-panel schr-pro-offer-panel"><div class="schr-panel-head"><div><h2>Sidrena cijena HR PRO</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The Free version provides the core functionality. PRO adds automation, advanced control and a more professional workspace.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		if ( $pro_active ) {
			do_action( 'schr_pro_panel' );
			echo '</section>';
			return;
		}

		if ( $pro_installed ) {
			echo '<div class="schr-doc-callout"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'The PRO add-on is installed, but the license is not activated.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Activate the annual license to unlock PRO tools. Free features continue to work unchanged.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
			do_action( 'schr_pro_panel' );
			echo '</section>';
			return;
		}

		echo '<div class="schr-pro-free-note"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'The Free version remains fully functional.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'PRO is not required for anchor prices, the public Digital price list, CSV/XML, archive or basic import/export. Automatic item checks and resolution tasks are available in the PRO add-on.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></div>';
		echo '<div class="schr-pro-offer-hero"><div><span class="schr-pro-offer-kicker">SIDRENA CIJENA HR PRO</span><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'More control. Less manual work.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'For stores that want advanced reports, change history, automated monitoring and a premium administration experience.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><div class="schr-pro-price"><strong>59 €</strong><span>' . esc_html( SCHR_I18n::text( static fn() => __( '/ year · 1 store', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></div></div><div class="schr-pro-offer-badge"><span>PRO</span><small>' . esc_html( SCHR_I18n::text( static fn() => __( 'annual license', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></div></div>';

		echo '<div class="schr-pro-benefits">';
		$benefits = array(
			array( '01', SCHR_I18n::text( static fn() => __( 'Premium XLSX / Excel', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Structured Excel reports with multiple worksheets, filters, frozen headers and a summary.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '02', SCHR_I18n::text( static fn() => __( 'Price history', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Chronological record of actual changes to regular, sale, current and anchor prices by product.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '03', SCHR_I18n::text( static fn() => __( 'Snapshot comparison', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Compare two saved states and immediately see what increased, decreased, was added or removed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '04', SCHR_I18n::text( static fn() => __( 'Email monitoring', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Alerts when a saved state has not been created or products require administrative review.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '05', SCHR_I18n::text( static fn() => __( 'Advanced bulk editor', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Filter and bulk-edit large catalogs without opening products one by one.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '06', SCHR_I18n::text( static fn() => __( 'Technical audit dashboard', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Concise overview of catalog status and items requiring attention, without making a legal-compliance claim.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( '07', SCHR_I18n::text( static fn() => __( 'Premium UX design', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Enhanced navy/gold admin design with clearer hierarchy, statuses and work screens.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
		);
		foreach ( $benefits as $benefit ) {
			echo '<article class="schr-pro-benefit"><span class="schr-pro-benefit-num">' . esc_html( $benefit[0] ) . '</span><h3>' . esc_html( $benefit[1] ) . '</h3><p>' . esc_html( $benefit[2] ) . '</p></article>';
		}
		echo '</div>';

		echo '<div class="schr-pro-compare"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Free or PRO?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><div class="schr-table-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html( SCHR_I18n::text( static fn() => __( 'Feature', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th>FREE</th><th>PRO</th></tr></thead><tbody>';
		$compare = array(
			array( SCHR_I18n::text( static fn() => __( 'Anchor price + reference date', 'web-studio-sime-sidrena-cijena-hr' ) ), '✓', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Public Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ), '✓', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'CSV / XML + archive', 'web-studio-sime-sidrena-cijena-hr' ) ), '✓', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Basic import / export and checks', 'web-studio-sime-sidrena-cijena-hr' ) ), '✓', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Premium XLSX / Excel', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Price history by product', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Snapshot comparison', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Email monitoring', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Advanced bulk editor', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Technical audit dashboard', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
			array( SCHR_I18n::text( static fn() => __( 'Premium UX design', 'web-studio-sime-sidrena-cijena-hr' ) ), '—', '✓' ),
		);
		foreach ( $compare as $row ) {
			echo '<tr><td>' . esc_html( $row[0] ) . '</td><td class="schr-plan-free">' . esc_html( $row[1] ) . '</td><td class="schr-plan-pro">' . esc_html( $row[2] ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
		echo '<div class="schr-pro-cta"><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( '59 € per year for 1 store', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'The annual license is valid for 12 months and does not renew automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></div><a class="button button-primary" href="https://webstudiosime.hr/sidrena-cijena-hr/" target="_blank" rel="noopener">' . esc_html( SCHR_I18n::text( static fn() => __( 'View Sidrena cijena HR PRO', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '<span class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(opens in a new tab)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></a></div>';
		echo '</section>';
	}

	/**
	 * Renders the built-in documentation tab.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function docs_tab( array $settings ): void {
		$anchor_date     = ! empty( $settings['default_anchor_date'] ) ? $settings['default_anchor_date'] : '2026-09-10';
		$anchor_label    = wp_date( 'd.m.Y.', strtotime( $anchor_date ) );
		$product_csv_url = home_url( '/sidrena-cijena-hr/proizvodi.csv' );
		$product_xml_url = home_url( '/sidrena-cijena-hr/proizvodi.xml' );
		$service_csv_url = home_url( '/sidrena-cijena-hr/usluge.csv' );
		$service_xml_url = home_url( '/sidrena-cijena-hr/usluge.xml' );
		$public_url      = SCHR_Public_Catalog::public_url();
		$pro_active      = defined( 'SCHR_PRO_VERSION' );
		$pro_version     = $pro_active ? (string) constant( 'SCHR_PRO_VERSION' ) : '';
		$diagnostics     = implode(
			"\n",
			array(
				'Sidrena cijena HR WooCommerce: ' . SCHR_VERSION,
				'PRO: ' . ( $pro_active ? $pro_version : SCHR_I18n::text( static fn() => __( 'not active', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				'WordPress: ' . get_bloginfo( 'version' ),
				'WooCommerce: ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : SCHR_I18n::text( static fn() => __( 'not active', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				'PHP: ' . PHP_VERSION,
				( SCHR_I18n::text( static fn() => __( 'Website:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . home_url( '/' ),
				( SCHR_I18n::text( static fn() => __( 'Time zone:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . SCHR_Plugin::site_timezone_label(),
				( SCHR_I18n::text( static fn() => __( 'Digital price list:', 'web-studio-sime-sidrena-cijena-hr' ) ) . ' ' ) . $public_url,
			)
		);

		echo '<section class="schr-help-hero"><div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'HELP AND GUIDE', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'From WooCommerce products to a public price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'This guide is also intended for users without technical knowledge. Follow the steps in order and use advanced tools only when needed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><div class="schr-help-links"><a class="button button-primary" href="#schr-start">' . esc_html( SCHR_I18n::text( static fn() => __( 'Start here', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a><a class="button" href="#schr-support">' . esc_html( SCHR_I18n::text( static fn() => __( 'Support', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></div></section>';

		echo '<div class="schr-docs-layout"><main class="schr-docs-main">';

		echo '<section class="schr-panel" id="schr-start"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Start here — recommended order', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'If this is your first time using the plugin, follow these 8 steps.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><ol class="schr-doc-steps">';
		$steps = array(
			array( SCHR_I18n::text( static fn() => __( 'Complete Initial setup.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Enter the business and outlet details, reference date, public label and price-list scope.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Review WooCommerce products.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'The plugin uses existing WooCommerce prices as current prices. The anchor price is stored separately.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Enter the anchor price and reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Enter real historical data on an individual product or through the safe bulk/CSV tools.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Review sale products.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'If you use a special form of sale, verify its name, the lowest price in the previous 30 days, and the relationship between the regular, sale and anchor prices.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Open Overview and resolve warnings.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Review items marked for attention before publishing the price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Review the customer display.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Under Price display choose the catalog, categories and/or individual product page.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Open the Digital price list and CSV/XML.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Check the item count, prices and business details on the public endpoints.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Review snapshots and automation.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Create a manual snapshot, then verify that the daily schedule is active.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
		);
		foreach ( $steps as $step ) {
			echo '<li><strong>' . esc_html( $step[0] ) . '</strong><span>' . esc_html( $step[1] ) . '</span></li>'; }
		echo '</ol></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Four prices that should not be confused', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'WooCommerce and Sidrena cijena HR use different data for different purposes.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-doc-grid">';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Regular price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The WooCommerce regular product price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Sale price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The WooCommerce sale price currently in effect while a sale is active.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		/* translators: Numbered placeholders contain the item identifier, count, date or formatted price described by this message. */
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Anchor price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( sprintf( SCHR_I18n::text( static fn() => __( 'Historical reference price for the selected date, e.g. %1$s', 'web-studio-sime-sidrena-cijena-hr' ) ), $anchor_label ) ) . '</p></div>';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Lowest price in the previous 30 days', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'For a discounted product, it is used as a separate 30-day reference. The plugin tracks it automatically, and until complete history is available you can enter a verified value manually.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '</div><div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Important', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Changing today’s WooCommerce price must not automatically overwrite the historical anchor price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'How to enter anchor prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Choose a method based on the number of products and the quality of the data you already have.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-doc-grid">';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'One product', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Open the product in WooCommerce and fill in the Sidrena cijena HR fields. This is the safest method for individual changes.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Multiple products', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Use Bulk actions only when you know the data being applied is correct for the selected products.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'CSV import', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'First load the file into preview. The plugin will show what will change before applying the import.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '</div></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Customer display and Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The visual storefront display and the public machine-readable price list are different, but they use the same data.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-doc-grid"><div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'On the product', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The plugin can show the anchor price below the WooCommerce price in the catalog, categories and on the individual product page.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><div><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'A public page with a readable price overview, archive and links to current data.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><div><h3>CSV / XML</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Machine-readable sources for automated retrieval. They are not edited manually.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
		echo '<div class="schr-help-endpoints"><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><code>' . esc_html( $public_url ) . '</code><a href="' . esc_url( $public_url ) . '" target="_blank" rel="noopener">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></div><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Products CSV/XML', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><code>' . esc_html( $product_csv_url ) . '</code><code>' . esc_html( $product_xml_url ) . '</code></div><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Services CSV/XML', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><code>' . esc_html( $service_csv_url ) . '</code><code>' . esc_html( $service_xml_url ) . '</code></div></div></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Snapshots and automation', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'A snapshot is a saved version of the price list. The daily schedule depends on WordPress cron and visits unless the host runs server cron.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><ul class="schr-doc-list"><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'After installation, create one manual snapshot and review the archive.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'Changing a WooCommerce product can schedule a new snapshot according to settings.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'For strict timing use server cron or WP-CLI if your hosting supports it.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li></ul></section>';

		if ( $pro_active ) {
			echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'PRO — guide to additional tools', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'PRO extends the same WooCommerce data source; it does not create a second price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-doc-grid">';
			$pro = array(
				array( 'XLSX / Excel', SCHR_I18n::text( static fn() => __( 'For advanced reporting and data analysis.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				array( SCHR_I18n::text( static fn() => __( 'Price history', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Tracks real price changes from the moment PRO is active.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				array( SCHR_I18n::text( static fn() => __( 'Snapshot comparison', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Shows what changed between two saved versions.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				array( SCHR_I18n::text( static fn() => __( 'Email monitoring', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Sends alerts and summaries according to PRO settings.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				array( SCHR_I18n::text( static fn() => __( 'Advanced bulk editor', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'For safe bulk editing of larger catalogs.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
				array( SCHR_I18n::text( static fn() => __( 'Technical audit', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Checks technical status, data and automation without claiming legal compliance.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			);
			foreach ( $pro as $item ) {
				echo '<div><h3>' . esc_html( $item[0] ) . '</h3><p>' . esc_html( $item[1] ) . '</p></div>'; }
			echo '</div><p><a class="button button-primary" href="' . esc_url(
				add_query_arg(
					array(
						'page' => 'sidrena-cijena-hr',
						'tab'  => 'pro',
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open PRO tools', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></p></section>';
		}

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'FAQ and troubleshooting', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Common situations to check before contacting support.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-faq">';
		$faq = array(
			array( SCHR_I18n::text( static fn() => __( 'I changed the price, but the customer still sees the old one.', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Check that the product was saved, then clear WordPress, theme, CDN or cache-plugin caches. The anchor price must not change just because today’s price changed.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Why does the plugin not fill historical prices automatically?', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Because today’s price is not proof of the price that applied on the reference date. Historical data must come from real records.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Why is an expected item missing from CSV/XML?', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Check the public price-list scope, product publication status and availability settings.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'What if I use variations or a custom product type?', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Open Compatibility and review how the actual webshop was detected before public use.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
			array( SCHR_I18n::text( static fn() => __( 'Does deactivation delete data?', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Deactivation does not delete WooCommerce products or stored anchor-price metadata. Still create a backup before major changes.', 'web-studio-sime-sidrena-cijena-hr' ) ) ),
		);
		foreach ( $faq as $i => $item ) {
			echo '<details' . ( 0 === $i ? ' open' : '' ) . '><summary>' . esc_html( $item[0] ) . '</summary><p>' . esc_html( $item[1] ) . '</p></details>'; }
		echo '</div></section>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Legal framework and limitations', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The plugin technically assists with data handling but does not replace legal interpretation.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><ul class="schr-doc-list"><li><a href="https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1212.html" target="_blank" rel="noopener noreferrer">' . esc_html( SCHR_I18n::text( static fn() => __( 'NN 101/2026 — Decision on displaying the additional price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></li><li><a href="https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1213.html" target="_blank" rel="noopener noreferrer">' . esc_html( SCHR_I18n::text( static fn() => __( 'NN 101/2026 — Decision on publishing product and service price lists', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></li></ul><div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Disclaimer', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Plugin results are technical in nature and do not constitute legal advice, a legal opinion or a compliance guarantee.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></section>';

		echo '</main><aside class="schr-docs-aside">';
		echo '<section class="schr-panel schr-sticky-card" id="schr-support"><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Support', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Primary channel:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><br><a href="mailto:podrska@webstudiosime.hr">podrska@webstudiosime.hr</a></p><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'In your message include the webshop URL, WordPress/WooCommerce version, plugin version, steps that reproduce the problem and a screenshot.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		if ( $pro_active ) {
			echo '<div class="schr-support-pro"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'PRO user', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><span>' . wp_kses_post( '' . esc_html( SCHR_I18n::text( static fn() => __( 'Include in the subject line', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<code>[PRO]</code>' . esc_html( SCHR_I18n::text( static fn() => __( '. PRO requests receive priority support.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '' ) . '</span></div>'; }
		echo '<p><a href="https://webstudiosime.hr/kontakt/" target="_blank" rel="noopener">' . esc_html( SCHR_I18n::text( static fn() => __( 'Web Studio Šime — contact', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></p></section>';
		echo '<section class="schr-panel"><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'What does support cover?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><ul class="schr-doc-list"><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'plugin installation and activation', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'using existing features', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'bug reports and verification', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'CSV/XML, snapshots and the Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li><li>' . esc_html( SCHR_I18n::text( static fn() => __( 'PRO features when the license is active', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</li></ul><p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'Custom theme development, third-party plugin development, server administration and legal advice are not part of standard support.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></section>';
		echo '<section class="schr-panel"><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Support diagnostics', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Copy this text when reporting a technical problem. It contains no passwords or license key.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><pre class="schr-diagnostics">' . esc_html( $diagnostics ) . '</pre><button type="button" class="button schr-copy" data-copy="' . esc_attr( $diagnostics ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Copy diagnostics', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></section>';
		echo '</aside></div>';
	}

	/**
	 * Renders the WooCommerce compatibility diagnostics tab.
	 */
	private static function compatibility_tab(): void {
		$scan = SCHR_Compatibility::scan();

		echo '<div class="schr-grid schr-stats">';
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Published products', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $scan['parent_products'], SCHR_I18n::text( static fn() => __( 'Parent WooCommerce items.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Items managed by the plugin', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $scan['managed_rows'], SCHR_I18n::text( static fn() => __( 'Simple/custom items + variations.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Variable parents', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $scan['variable_parents'], SCHR_I18n::text( static fn() => __( 'Standard and custom variable types.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::stat_card( SCHR_I18n::text( static fn() => __( 'Variations', 'web-studio-sime-sidrena-cijena-hr' ) ), (string) $scan['variation_rows'], SCHR_I18n::text( static fn() => __( 'Published child variations.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';

		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'WooCommerce product types', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Runtime view of the actual store. The plugin does not assume only standard WooCommerce product types.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><a class="button button-primary" href="' . esc_url(
			add_query_arg(
				array(
					'page'   => 'sidrena-cijena-hr',
					'tab'    => 'compat',
					'rescan' => time(),
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Scan again', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a></div>';
		echo '<div class="schr-table-wrap"><table class="schr-type-table"><caption class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'WooCommerce product types and compatibility status', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</caption><thead><tr><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Type', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Parents', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Variable', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Child variations', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Managed items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Example', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th></tr></thead><tbody>';
		foreach ( $scan['types'] as $row ) {
			$type   = (string) $row['type'];
			$sample = $scan['samples'][ $type ] ?? array();
			$edit   = ! empty( $sample['id'] ) ? get_edit_post_link( (int) $sample['id'] ) : '';
			$flags  = array();
			if ( ! empty( $row['subscription'] ) ) {
				$flags[] = '<span class="schr-badge">subscription</span>'; }
			if ( ! empty( $row['custom'] ) ) {
				$flags[] = '<span class="schr-badge">custom</span>'; }
			echo '<tr>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Type', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '"><code>' . esc_html( $type ) . '</code> ' . wp_kses_post( implode( ' ', $flags ) ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Parents', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( (string) $row['parents'] ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Variable', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . ( $row['variable_like'] ? '<span class="schr-badge is-success">' . esc_html( SCHR_I18n::text( static fn() => __( 'YES', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>' : esc_html( SCHR_I18n::text( static fn() => __( 'NO', 'web-studio-sime-sidrena-cijena-hr' ) ) ) ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Child variations', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( (string) $row['children'] ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Managed items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( (string) $row['managed'] ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Example', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">';
			if ( $edit ) {
				echo '<a href="' . esc_url( $edit ) . '">' . esc_html( (string) ( $sample['name'] ?? '' ) ) . '</a>';
			} else {
				echo '—'; }
			echo '</td></tr>';
		}
		echo '</tbody></table></div></section>';

		echo '<div class="schr-two-col">';
		echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Variations and subscriptions', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Compatibility status for variations, subscriptions and custom product types.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><div class="schr-status-list">';
		self::status_row( SCHR_I18n::text( static fn() => __( 'Variations without anchor price', 'web-studio-sime-sidrena-cijena-hr' ) ), 0 === (int) $scan['missing_anchor_variations'], (string) $scan['missing_anchor_variations'] . SCHR_I18n::text( static fn() => ' ' . __( 'items', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::status_row( SCHR_I18n::text( static fn() => __( 'Variations without current price', 'web-studio-sime-sidrena-cijena-hr' ) ), 0 === (int) $scan['missing_price_variations'], (string) $scan['missing_price_variations'] . SCHR_I18n::text( static fn() => ' ' . __( 'items', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::status_row( SCHR_I18n::text( static fn() => __( 'Subscription/custom types', 'web-studio-sime-sidrena-cijena-hr' ) ), true, $scan['subscription_parents'] . SCHR_I18n::text( static fn() => ' ' . __( 'subscription parents;', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $scan['custom_parent_products'] . SCHR_I18n::text( static fn() => ' ' . __( 'custom parent items', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';
		if ( $scan['extensions'] ) {
			echo '<p><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Detected extensions:', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong> ' . esc_html( implode( ', ', $scan['extensions'] ) ) . '</p>';
		}
		echo '<div class="schr-doc-callout is-info"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Dynamic variation display: active', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The anchor price follows the selected variation on the product page.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></section>';

		echo '</div>';

		if ( $scan['warnings'] ) {
			echo '<section class="schr-panel"><div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Compatibility warnings', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'These items require manual review.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div><ul class="schr-doc-list">';
			foreach ( $scan['warnings'] as $warning ) {
				echo '<li>' . esc_html( $warning ) . '</li>'; }
			echo '</ul></section>';
		}
	}

	/**
	 * Renders the FREE bulk-actions panel.
	 */
	private static function bulk_panel(): void {
		echo '<section class="schr-panel schr-bulk-panel" id="schr-bulk-panel">';
		echo '<div class="schr-panel-head"><div><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Bulk actions', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'For stores with dozens or thousands of products. Processing runs in smaller batches to avoid hosting timeouts.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div><button type="button" class="button button-primary" id="schr-bulk-refresh">' . esc_html( SCHR_I18n::text( static fn() => __( 'Check again', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';
		echo '<div class="schr-bulk-message" id="schr-bulk-message" role="status" aria-live="polite" aria-atomic="true"></div>';
		echo '<div class="schr-bulk-grid">';

		echo '<div class="schr-bulk-card" data-operation="populate_anchor"><div><span class="schr-bulk-count" data-count="missing_anchor">…</span><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Missing anchor price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Fills only empty fields with the current', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'final retail', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'price according to the WooCommerce tax configuration. Existing anchor prices are unchanged.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><details><summary>' . esc_html( SCHR_I18n::text( static fn() => __( 'Show sample items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</summary><ul data-preview="populate_anchor"></ul></details></div><button type="button" class="button button-primary schr-bulk-run" data-operation="populate_anchor" data-confirm="' . esc_attr( SCHR_I18n::text( static fn() => __( 'The current final retail price will be saved as the historical anchor price. Continue only if you know it applied on the reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Fill all missing', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';

		echo '<div class="schr-bulk-card" data-operation="sale_name"><div><span class="schr-bulk-count" data-count="missing_sale_name">…</span><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Sale items without a label', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Enter the name of the special form of sale in one step only where it is currently missing.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><label class="schr-inline-input">' . esc_html( SCHR_I18n::text( static fn() => __( 'Name', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '<input type="text" id="schr-bulk-sale-name" value="Akcijska prodaja"></label><details><summary>' . esc_html( SCHR_I18n::text( static fn() => __( 'Show sample items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</summary><ul data-preview="sale_name"></ul></details></div><button type="button" class="button schr-bulk-run" data-operation="sale_name">' . esc_html( SCHR_I18n::text( static fn() => __( 'Apply to all', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';

		echo '<div class="schr-bulk-card" data-operation="mark_introduced"><div><span class="schr-bulk-count" data-count="introduced_candidates">…</span><h3>' . esc_html( SCHR_I18n::text( static fn() => __( 'Possible new items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Items published after the selected reference date without an anchor price. The WordPress publication date is not legal proof of the start of sale, so use this action only after verification.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p><details><summary>' . esc_html( SCHR_I18n::text( static fn() => __( 'Show sample items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</summary><ul data-preview="mark_introduced"></ul></details></div><button type="button" class="button schr-bulk-run" data-operation="mark_introduced" data-confirm="' . esc_attr( SCHR_I18n::text( static fn() => __( 'All displayed candidate items will be marked as introduced after the reference date. Verify that the WordPress publication date matches the actual start of the offer.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Mark verified candidates', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';

		echo '</div>';
		echo '<div class="schr-progress" id="schr-bulk-progress" hidden role="progressbar" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Bulk processing progress', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="schr-progress-track" aria-hidden="true"><span></span></div><div class="schr-progress-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'Preparing…', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</div></div>';
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'Bulk actions process up to 40 items per request and repeat until no candidates remain. A snapshot is scheduled after changes.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		echo '</section>';
	}

	/**
	 * Renders the recent snapshot archive table.
	 */
	private static function archive_table(): void {
		$snapshots = array_reverse( (array) get_option( 'schr_snapshots', array() ) );
		$snapshots = array_slice( $snapshots, 0, 10 );
		if ( ! $snapshots ) {
			echo '<p>' . esc_html( SCHR_I18n::text( static fn() => __( 'No saved snapshots.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
			return;
		}
		echo '<div class="schr-table-wrap"><table class="widefat striped schr-mobile-cards"><caption class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => __( 'Generated price-list archive', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</caption><thead><tr><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Date and time', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Storage number', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th><th scope="col">' . esc_html( SCHR_I18n::text( static fn() => __( 'Legacy format', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</th></tr></thead><tbody>';
		foreach ( $snapshots as $s ) {
			$timestamp = ! empty( $s['timestamp'] ) ? (int) $s['timestamp'] : 0;
			$when      = $timestamp ? wp_date( 'd.m.Y. H:i:s', $timestamp, wp_timezone() ) : (string) ( $s['created'] ?? '' );
			echo '<tr><td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Date and time', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . esc_html( $when ) . '</td><td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Storage number', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">#' . esc_html( (string) ( $s['sequence'] ?? '' ) ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . wp_kses_post( self::snapshot_links_html( $s, 'product' ) ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . wp_kses_post( self::snapshot_links_html( $s, 'service' ) ) . '</td>';
			echo '<td data-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Legacy format', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">' . wp_kses_post( self::legacy_snapshot_links_html( $s ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Builds links for a product or service snapshot.
	 *
	 * @param array  $snapshot Snapshot metadata.
	 * @param string $kind     Item kind.
	 *
	 * @return string
	 */
	private static function snapshot_links_html( array $snapshot, string $kind ): string {
		$links = array();
		if ( ! empty( $snapshot[ $kind . '_csv_url' ] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot[ $kind . '_csv_url' ] ) . '" target="_blank" rel="noopener">CSV<span class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(opens in a new tab)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></a>'; }
		if ( ! empty( $snapshot[ $kind . '_xml_url' ] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot[ $kind . '_xml_url' ] ) . '" target="_blank" rel="noopener">XML<span class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(opens in a new tab)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></a>'; }
		return $links ? implode( ' ', $links ) : '—';
	}

	/**
	 * Builds links for a legacy combined snapshot.
	 *
	 * @param array $snapshot Snapshot metadata.
	 *
	 * @return string
	 */
	private static function legacy_snapshot_links_html( array $snapshot ): string {
		if ( ! empty( $snapshot['format'] ) && 'split-v1' === $snapshot['format'] ) {
			return '—'; }
		$links = array();
		if ( ! empty( $snapshot['csv_url'] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot['csv_url'] ) . '" target="_blank" rel="noopener">CSV</a>'; }
		if ( ! empty( $snapshot['xml_url'] ) ) {
			$links[] = '<a href="' . esc_url( $snapshot['xml_url'] ) . '" target="_blank" rel="noopener">XML</a>'; }
		return $links ? implode( ' ', $links ) : '—';
	}

	/**
	 * Renders one machine-readable endpoint card.
	 *
	 * @param string $type        Endpoint type label.
	 * @param string $url         Endpoint URL.
	 * @param string $description Endpoint description.
	 */
	private static function endpoint( string $type, string $url, string $description ): void {
		echo '<div class="schr-endpoint"><div class="schr-endpoint-type">' . esc_html( $type ) . '</div><div class="schr-endpoint-main"><code>' . esc_html( $url ) . '</code><small>' . esc_html( $description ) . '</small></div><div class="schr-endpoint-actions"><button type="button" class="button schr-copy" data-copy="' . esc_attr( $url ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'Copy', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button><a class="button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( SCHR_I18n::text( static fn() => __( 'Open', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '<span class="screen-reader-text">' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( '(opens in a new tab)', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span></a></div></div>';
	}

	/**
	 * Renders a dashboard statistic card.
	 *
	 * @param string $label       Statistic label.
	 * @param string $value       Statistic value.
	 * @param string $description Statistic description.
	 * @param string $tone        Optional visual tone.
	 */
	private static function stat_card( string $label, string $value, string $description, string $tone = '' ): void {
		echo '<div class="schr-stat ' . esc_attr( $tone ? 'is-' . $tone : '' ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small>' . esc_html( $description ) . '</small></div>';
	}

	/**
	 * Renders one system-status row.
	 *
	 * @param string $label Status label.
	 * @param bool   $ok    Whether the status is healthy.
	 * @param string $text  Status detail text.
	 */
	private static function status_row( string $label, bool $ok, string $text ): void {
		echo '<div class="schr-status-row"><span class="schr-dot ' . ( $ok ? 'is-ok' : 'is-warn' ) . '" aria-hidden="true"></span><div><strong>' . esc_html( $label ) . '</strong><span class="screen-reader-text"> — ' . esc_html( $ok ? SCHR_I18n::text( static fn() => __( 'status OK', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'review needed', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '.</span><small>' . esc_html( $text ) . '</small></div></div>';
	}

	/**
	 * Renders a nonce-protected administrative action form.
	 *
	 * @param string $action    Action key.
	 * @param string $label     Button label.
	 * @param string $css_class Additional button CSS class.
	 * @param string $tab       Return tab key.
	 * @param string $confirm   Optional confirmation message.
	 */
	private static function action_form( string $action, string $label, string $css_class, string $tab, string $confirm = '' ): void {
		echo '<form method="post"' . ( $confirm ? ' data-schr-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		self::form_security( $action, $tab );
		echo '<button class="button ' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Outputs nonce and hidden routing fields for an administrative form.
	 *
	 * @param string $action Action key.
	 * @param string $tab    Return tab key.
	 */
	private static function form_security( string $action, string $tab ): void {
		wp_nonce_field( 'schr_admin_action', 'schr_nonce' );
		echo '<input type="hidden" name="schr_action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="schr_tab" value="' . esc_attr( $tab ) . '">';
	}

	/**
	 * Populates missing anchor prices from current regular prices after explicit admin action.
	 *
	 * @return int
	 */
	private static function populate_missing_anchors(): int {
		$count = 0;
		SCHR_Data::walk_managed_products(
			static function ( WC_Product $product ) use ( &$count ) {
				if ( '' !== SCHR_Data::anchor_price( $product ) ) {
					return true; }
				$regular = $product->get_regular_price();
				$anchor  = SCHR_Data::public_retail_price( $product, $regular );
				if ( '' === $anchor ) {
					return true; }
				$product->update_meta_data( SCHR_Data::META_ANCHOR_PRICE, $anchor );
				if ( '' === $product->get_meta( SCHR_Data::META_ANCHOR_DATE, true ) ) {
					$settings = SCHR_Plugin::get_settings();
					$product->update_meta_data( SCHR_Data::META_ANCHOR_DATE, $settings['default_anchor_date'] );
				}
				$product->save_meta_data();
				$count++;
				return true;
			}
		);
		if ( $count > 0 ) {
			SCHR_Exporter::after_direct_data_change();
		}
		return $count;
	}

	/**
	 * Renders a checkbox toggle field.
	 *
	 * @param string $name        Field name.
	 * @param string $label       Field label.
	 * @param string $value       Current field value.
	 * @param string $description Field description.
	 */
	private static function toggle( string $name, string $label, string $value, string $description ): void {

		$desc_id = 'schr-desc-' . sanitize_html_class( $name );
		echo '<label class="schr-toggle-row"><span><strong>' . esc_html( $label ) . '</strong><small id="' . esc_attr( $desc_id ) . '">' . esc_html( $description ) . '</small></span><span class="schr-switch"><input type="checkbox" name="' . esc_attr( $name ) . '" value="yes" aria-describedby="' . esc_attr( $desc_id ) . '" ' . checked( $value, 'yes', false ) . '><span class="schr-switch-ui" aria-hidden="true"></span></span></label>';
	}

	/**
	 * Renders a text-like settings field.
	 *
	 * @param string $label       Field label.
	 * @param string $name        Field name.
	 * @param string $value       Current field value.
	 * @param string $type        HTML input type.
	 * @param string $description Optional field description.
	 */
	private static function text_field( string $label, string $name, string $value, string $type = 'text', string $description = '' ): void {
		echo '<div class="schr-field"><label for="' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . '</strong></label><input type="' . esc_attr( $type ) . '" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( 'number' === $type ? ' min="30"' : '' ) . '>';
		if ( $description ) {
			echo '<small>' . esc_html( $description ) . '</small>'; }
		echo '</div>';
	}

	/**
	 * Renders a select settings field.
	 *
	 * @param string $label   Field label.
	 * @param string $name    Field name.
	 * @param string $value   Current field value.
	 * @param array  $options Select options.
	 */
	private static function select_field( string $label, string $name, string $value, array $options ): void {
		echo '<div class="schr-field"><label for="' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . '</strong></label><select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $value, $key, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></div>';
	}

	/**
	 * Preserves settings outside the display tab during a tab-specific save.
	 *
	 * @param array $s Current plugin settings.
	 */
	private static function hidden_all_settings_except_display( array $s ): void {
		self::hidden( 'ui_language', $s['ui_language'] );
		self::hidden( 'default_item_kind', $s['default_item_kind'] );
		self::hidden( 'default_anchor_date', $s['default_anchor_date'] );
		self::hidden( 'business_name', $s['business_name'] );
		self::hidden( 'business_short_name', $s['business_short_name'] );
		self::hidden( 'business_oib', $s['business_oib'] );
		self::hidden( 'business_street', $s['business_street'] );
		self::hidden( 'business_postcode', $s['business_postcode'] );
		self::hidden( 'business_city', $s['business_city'] );
		self::hidden( 'business_country', $s['business_country'] );
		self::hidden( 'object_same_as_seat', $s['object_same_as_seat'] );
		self::hidden( 'retention_days', $s['retention_days'] );
		self::hidden( 'object_form', $s['object_form'] );
		self::hidden( 'object_address', $s['object_address'] );
		self::hidden( 'object_code', $s['object_code'] );
		self::hidden( 'catalog_scope', $s['catalog_scope'] );
		self::hidden( 'snapshot_time', $s['snapshot_time'] );
		self::hidden( 'public_catalog_slug', $s['public_catalog_slug'] );
		self::hidden( 'public_catalog_title', $s['public_catalog_title'] );
		self::hidden( 'public_archive_days', $s['public_archive_days'] );
		foreach ( array( 'generate_on_product_save', 'daily_snapshot_enabled', 'public_catalog_enabled', 'public_show_csv', 'public_show_xml', 'public_show_archive' ) as $k ) {
			self::hidden_checkbox( $k, $s[ $k ] ); }
	}
	/**
	 * Preserves settings outside the core catalogue controls during a tab-specific save.
	 *
	 * @param array $s Current plugin settings.
	 */
	private static function hidden_all_settings_except_catalog_core( array $s ): void {
		self::hidden( 'ui_language', $s['ui_language'] );
		self::hidden( 'default_item_kind', $s['default_item_kind'] );
		self::hidden( 'default_anchor_date', $s['default_anchor_date'] );
		self::hidden( 'business_name', $s['business_name'] );
		self::hidden( 'business_short_name', $s['business_short_name'] );
		self::hidden( 'business_oib', $s['business_oib'] );
		self::hidden( 'business_street', $s['business_street'] );
		self::hidden( 'business_postcode', $s['business_postcode'] );
		self::hidden( 'business_city', $s['business_city'] );
		self::hidden( 'business_country', $s['business_country'] );
		self::hidden( 'object_same_as_seat', $s['object_same_as_seat'] );
		self::hidden( 'frontend_label', $s['frontend_label'] );
		self::hidden( 'frontend_style', $s['frontend_style'] );
		self::hidden( 'object_form', $s['object_form'] );
		self::hidden( 'object_address', $s['object_address'] );
		self::hidden( 'object_code', $s['object_code'] );
		self::hidden( 'public_catalog_slug', $s['public_catalog_slug'] );
		self::hidden( 'public_catalog_title', $s['public_catalog_title'] );
		self::hidden( 'public_archive_days', $s['public_archive_days'] );
		foreach ( array( 'frontend_catalog_enabled', 'frontend_single_enabled', 'frontend_cart_enabled', 'frontend_checkout_enabled', 'show_anchor_date', 'public_catalog_enabled', 'public_show_csv', 'public_show_xml', 'public_show_archive' ) as $k ) {
			self::hidden_checkbox( $k, $s[ $k ] ); }
	}
	/**
	 * Preserves settings outside the public-page controls during a tab-specific save.
	 *
	 * @param array $s Current plugin settings.
	 */
	private static function hidden_all_settings_except_public_page( array $s ): void {
		self::hidden( 'ui_language', $s['ui_language'] );
		self::hidden( 'default_item_kind', $s['default_item_kind'] );
		self::hidden( 'default_anchor_date', $s['default_anchor_date'] );
		self::hidden( 'business_name', $s['business_name'] );
		self::hidden( 'business_short_name', $s['business_short_name'] );
		self::hidden( 'business_oib', $s['business_oib'] );
		self::hidden( 'business_street', $s['business_street'] );
		self::hidden( 'business_postcode', $s['business_postcode'] );
		self::hidden( 'business_city', $s['business_city'] );
		self::hidden( 'business_country', $s['business_country'] );
		self::hidden( 'object_same_as_seat', $s['object_same_as_seat'] );
		self::hidden( 'frontend_label', $s['frontend_label'] );
		self::hidden( 'frontend_style', $s['frontend_style'] );
		self::hidden( 'object_form', $s['object_form'] );
		self::hidden( 'object_address', $s['object_address'] );
		self::hidden( 'object_code', $s['object_code'] );
		self::hidden( 'retention_days', $s['retention_days'] );
		self::hidden( 'catalog_scope', $s['catalog_scope'] );
		self::hidden( 'snapshot_time', $s['snapshot_time'] );
		foreach ( array( 'frontend_catalog_enabled', 'frontend_single_enabled', 'frontend_cart_enabled', 'frontend_checkout_enabled', 'show_anchor_date', 'generate_on_product_save', 'daily_snapshot_enabled' ) as $k ) {
			self::hidden_checkbox( $k, $s[ $k ] ); }
	}
	/**
	 * Preserves non-core settings during a core-settings save.
	 *
	 * @param array $s Current plugin settings.
	 */
	private static function hidden_all_settings_except_core( array $s ): void {
		self::hidden( 'frontend_label', $s['frontend_label'] );
		self::hidden( 'frontend_style', $s['frontend_style'] );
		self::hidden( 'retention_days', $s['retention_days'] );
		self::hidden( 'catalog_scope', $s['catalog_scope'] );
		self::hidden( 'snapshot_time', $s['snapshot_time'] );
		self::hidden( 'public_catalog_slug', $s['public_catalog_slug'] );
		self::hidden( 'public_catalog_title', $s['public_catalog_title'] );
		self::hidden( 'public_archive_days', $s['public_archive_days'] );
		foreach ( array( 'frontend_catalog_enabled', 'frontend_single_enabled', 'frontend_cart_enabled', 'frontend_checkout_enabled', 'show_anchor_date', 'generate_on_product_save', 'daily_snapshot_enabled', 'public_catalog_enabled', 'public_show_csv', 'public_show_xml', 'public_show_archive' ) as $k ) {
			self::hidden_checkbox( $k, $s[ $k ] ); }
	}
	/**
	 * Renders a hidden settings field.
	 *
	 * @param string $name  Field name.
	 * @param mixed  $value Field value.
	 */
	private static function hidden( string $name, $value ): void {
		if ( 'frontend_label' === $name ) {
			$value = SCHR_I18n::public_label_token_for_value( (string) $value );
		}
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
	}
	/**
	 * Preserves an enabled checkbox as a hidden field.
	 *
	 * @param string $name  Field name.
	 * @param string $value Current checkbox value.
	 */
	private static function hidden_checkbox( string $name, string $value ): void {
		if ( 'yes' === $value ) {
			self::hidden( $name, 'yes' ); } }

	/**
	 * Limits a text value to a maximum length.
	 *
	 * @param string $value   Text value.
	 * @param int    $max_len Maximum character length.
	 *
	 * @return string
	 */
	private static function limit_text( string $value, int $max_len ): string {
		$value = trim( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max_len ) : substr( $value, 0, $max_len );
	}

	/**
	 * Sanitizes the supported anchor-date setting.
	 *
	 * @param string $value Submitted date.
	 *
	 * @return string
	 */
	private static function sanitize_date( string $value ): string {
		$value = sanitize_text_field( $value );
		return in_array( $value, array( '2026-09-10', '2025-05-02' ), true ) ? $value : '2026-09-10';
	}

	/**
	 * Sanitizes the daily snapshot time.
	 *
	 * @param string $value Submitted time.
	 *
	 * @return string
	 */
	private static function sanitize_time( string $value ): string {
		$value = sanitize_text_field( $value );
		return preg_match( '/^(2[0-3]|[01]\d):[0-5]\d$/', $value ) ? $value : '07:45';
	}
}
