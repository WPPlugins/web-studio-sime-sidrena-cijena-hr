<?php
/**
 * Initial setup wizard for Sidrena cijena HR.
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Handles the six-step WooCommerce onboarding wizard and its saved state.
 */
final class SCHR_Onboarding {
	private const DRAFT_OPTION   = 'schr_onboarding_draft';
	private const PROFILE_OPTION = 'schr_onboarding_profile';
	private const DONE_OPTION    = 'schr_onboarding_completed';
	private const REDIRECT_KEY   = 'schr_activation_redirect';

	/**
	 * Registers onboarding hooks.
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_activation_redirect' ), 2 );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ), 4 );
		add_action( 'wp_ajax_schr_onboarding_scope_count', array( __CLASS__, 'ajax_scope_count' ) );
	}

	/**
	 * Returns the current public-catalogue item count for an AJAX scope preview.
	 */
	public static function ajax_scope_count(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => SCHR_I18n::text( static fn() => __( 'Insufficient permissions.', 'web-studio-sime-sidrena-cijena-hr' ) ) ), 403 );
		}
		check_ajax_referer( 'schr_bulk_nonce', 'nonce' );
		$scope   = sanitize_key( wp_unslash( $_POST['scope'] ?? 'not_hidden' ) );
		$allowed = array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' );
		if ( ! in_array( $scope, $allowed, true ) ) {
			$scope = 'not_hidden';
		}
		$count = SCHR_Data::count_products_for_scope_preview( $scope );
		wp_send_json_success( array( 'count' => $count ) );
	}

	/**
	 * Flags a fresh activation so the administrator can be redirected to setup.
	 */
	public static function flag_fresh_activation(): void {
		set_transient( self::REDIRECT_KEY, '1', MINUTE_IN_SECONDS );
	}

	/**
	 * Checks whether onboarding and the required business profile are complete.
	 *
	 * @return bool
	 */
	public static function is_complete(): bool {
		return (bool) get_option( self::DONE_OPTION, false ) && SCHR_Plugin::business_profile_complete();
	}

	/**
	 * Redirects an eligible administrator to the first setup step after activation.
	 */
	public static function maybe_activation_redirect(): void {
		if ( ! get_transient( self::REDIRECT_KEY ) ) {
			return;
		}
		delete_transient( self::REDIRECT_KEY );

		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( self::is_complete() ) {
			return;
		}

		wp_safe_redirect( self::url( 1 ) );
		exit;
	}

	/**
	 * Processes nonce-protected onboarding form actions.
	 */
	public static function handle_actions(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) || empty( $_POST['schr_onboarding_action'] ) ) {
			return;
		}
		check_admin_referer( 'schr_onboarding_action', 'schr_onboarding_nonce' );
		$action = sanitize_key( wp_unslash( $_POST['schr_onboarding_action'] ) );

		if ( 'reset' === $action ) {
			delete_option( self::DRAFT_OPTION );
			wp_safe_redirect( self::url( 1 ) );
			exit;
		}

		$step  = max( 1, min( 6, absint( $_POST['schr_onboarding_step'] ?? 1 ) ) );
		$draft = self::draft();

		if ( 'save_step' === $action ) {
			$draft = self::capture_step( $step, $draft );
			update_option( self::DRAFT_OPTION, $draft, false );
			$next = max( 1, min( 6, $step + 1 ) );
			wp_safe_redirect( self::url( $next ) );
			exit;
		}

		if ( 'finish' === $action ) {
			// Re-capture the final form if fields are added later.
			$draft = self::capture_step( 6, $draft );
			self::finish( $draft );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'sidrena-cijena-hr',
						'tab'          => 'overview',
						'schr_message' => 'onboarding_saved',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}
	}

	/**
	 * Renders the onboarding wizard.
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Read-only wizard navigation; all state-changing wizard requests use POST + nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$step      = isset( $_GET['step'] ) ? max( 1, min( 6, absint( $_GET['step'] ) ) ) : 1;
		$draft     = self::draft();
		$completed = self::is_complete();

		echo '<section class="schr-panel schr-setup-shell">';
		echo '<div class="schr-setup-header"><div><span class="schr-kicker">' . esc_html( SCHR_I18n::text( static fn() => __( 'Initial setup', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><h2>' . esc_html( SCHR_I18n::text( static fn() => __( 'Set up the plugin in 6 steps', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h2><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'First enter the business and sales/service outlet details, then configure the anchor price and digital price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		if ( $completed ) {
			echo '<span class="schr-setup-done">' . esc_html( SCHR_I18n::text( static fn() => __( '✓ Setup is already complete', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span>';
		}
		echo '</div>';

		self::progress( $step );

		echo '<div class="schr-setup-body">';
		if ( 1 === $step ) {
			self::step_business_details( $draft );
		} elseif ( 2 === $step ) {
			self::step_profile( $draft );
		} elseif ( 3 === $step ) {
			self::step_reference( $draft );
		} elseif ( 4 === $step ) {
			self::step_history( $draft );
		} elseif ( 5 === $step ) {
			self::step_output( $draft );
		} else {
			self::step_review( $draft );
		}
		echo '</div></section>';
	}

	/**
	 * Renders the business and sales/service object details step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_business_details( array $draft ): void {
		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '1. Business and outlet details', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'These details help identify the price-list publisher. The file name uses the sales/service outlet type, outlet address, outlet code, storage number and timestamp.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<form method="post" class="schr-setup-form">';
		self::security( 1 );

		echo '<div class="schr-setup-subpanel"><h4>' . esc_html( SCHR_I18n::text( static fn() => __( 'Business', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h4>';
		echo '<div class="schr-two-col">';
		self::input_field( SCHR_I18n::text( static fn() => __( 'Full business/company name', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_name', $draft['business_name'], true, SCHR_I18n::text( static fn() => __( 'Name from the official register or founding document.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::input_field( SCHR_I18n::text( static fn() => __( 'Short name', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_short_name', $draft['business_short_name'], false, SCHR_I18n::text( static fn() => __( 'Optional.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::input_field( SCHR_I18n::text( static fn() => __( 'Registered office street and number', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_street', $draft['business_street'], true );
		self::input_field( SCHR_I18n::text( static fn() => __( 'Postal code', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_postcode', $draft['business_postcode'], true );
		self::input_field( SCHR_I18n::text( static fn() => __( 'City / place', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_city', $draft['business_city'], true );
		self::input_field( SCHR_I18n::text( static fn() => __( 'Country', 'web-studio-sime-sidrena-cijena-hr' ) ), 'business_country', $draft['business_country'], true );
		self::input_field( 'OIB', 'business_oib', $draft['business_oib'], false, SCHR_I18n::text( static fn() => __( 'Optional for the profile; not used in the price-list file name.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div></div>';

		echo '<div class="schr-setup-subpanel"><h4>' . esc_html( SCHR_I18n::text( static fn() => __( 'Sales / service outlet', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h4>';
		echo '<p class="description">' . esc_html( SCHR_I18n::text( static fn() => __( 'The Decision requires the outlet type, outlet address and outlet code in the file name. If the outlet is at the registered office address, the plugin can use the address above.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p>';
		echo '<div class="schr-two-col">';
		self::input_field( SCHR_I18n::text( static fn() => __( 'Type of sales/service outlet', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_form', $draft['object_form'], true, SCHR_I18n::text( static fn() => __( 'Example: webshop, store, salon, office.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::input_field( SCHR_I18n::text( static fn() => __( 'Outlet identifier', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_code', $draft['object_code'], true, SCHR_I18n::text( static fn() => __( 'If you have one outlet and no internal code, you can use 01.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';
		echo '<label class="schr-checkline"><input type="checkbox" name="object_same_as_seat" value="yes" ' . checked( $draft['object_same_as_seat'], 'yes', false ) . '>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'Sales/service outlet address is the same as the registered office', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</label>';
		self::input_field( SCHR_I18n::text( static fn() => __( 'Different sales/service outlet address', 'web-studio-sime-sidrena-cijena-hr' ) ), 'object_address', $draft['object_address'], false, SCHR_I18n::text( static fn() => __( 'Fill in only if the outlet is not at the registered office address. Enter the full address.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';

		self::nav( 1 );
		echo '</form>';
	}

	/**
	 * Renders the business profile and default item-kind step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_profile( array $draft ): void {
		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '2. What do you sell?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'This determines the default type for new items. Each product or service can later be changed individually.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<form method="post" class="schr-setup-form">';
		self::security( 2 );
		echo '<div class="schr-choice-grid">';
		self::choice( 'business_mode', 'services', $draft['business_mode'], SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Web design, service, consulting, memberships and other services.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'business_mode', 'products', $draft['business_mode'], SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Physical or digital goods managed as products.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'business_mode', 'both', $draft['business_mode'], SCHR_I18n::text( static fn() => __( 'Both', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'The webshop contains both products and services.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';
		echo '<div class="schr-field schr-conditional-default"><label for="setup_default_item_kind"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Default type for new items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong></label><select id="setup_default_item_kind" name="default_item_kind"><option value="service" ' . selected( $draft['default_item_kind'], 'service', false ) . '>' . esc_html( SCHR_I18n::text( static fn() => __( 'Service', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</option><option value="product" ' . selected( $draft['default_item_kind'], 'product', false ) . '>' . esc_html( SCHR_I18n::text( static fn() => __( 'Product', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</option></select><small>' . esc_html( SCHR_I18n::text( static fn() => __( 'Especially useful if you choose “Both”.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></div>';
		self::nav( 2 );
		echo '</form>';
	}

	/**
	 * Renders the reference-date and public-label step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_reference( array $draft ): void {
		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '3. Reference date and public label', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Choose the default date for most items. An individual item can have its own reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<form method="post" class="schr-setup-form">';
		self::security( 3 );

		echo '<div class="schr-choice-grid schr-choice-grid-2">';
		self::choice( 'reference_mode', 'standard', $draft['reference_mode'], '10.09.2026.', SCHR_I18n::text( static fn() => __( 'General default reference for most products and services.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'reference_mode', 'legacy', $draft['reference_mode'], '02.05.2025.', SCHR_I18n::text( static fn() => __( 'For certain categories that retain the earlier reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';
		echo '<div class="schr-doc-callout"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Why is there no arbitrary date?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The current Decision sets 10.09.2026 as the standard date. Only certain product categories covered by the earlier decision retain 02.05.2025.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';

		echo '<hr class="schr-setup-sep">';
		echo '<h4>' . esc_html( SCHR_I18n::text( static fn() => __( 'What will the additional/reference price be called for the customer?', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h4>';
		echo '<div class="schr-choice-grid schr-choice-grid-2">';
		self::choice( 'label_mode', 'additional', $draft['label_mode'], SCHR_I18n::public_label_token( 'additional' ), SCHR_I18n::text( static fn() => __( 'Recommended public label, close to the terminology of the decision.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'label_mode', 'anchor', $draft['label_mode'], SCHR_I18n::public_label_token( 'anchor' ), SCHR_I18n::text( static fn() => __( 'A clear name already used in practice and documentation.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'label_mode', 'mpc', $draft['label_mode'], SCHR_I18n::public_label_token( 'mpc' ), SCHR_I18n::text( static fn() => __( 'Shorter retail label displayed with the reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::choice( 'label_mode', 'custom', $draft['label_mode'], SCHR_I18n::text( static fn() => __( 'Custom text', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Enter your own label below.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';
		$custom_label_active = 'custom' === $draft['label_mode'];
		echo '<div class="schr-field schr-conditional-field' . ( $custom_label_active ? '' : ' is-disabled' ) . '" data-schr-condition="label-custom"><label for="custom_label"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Custom label', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong></label><input type="text" id="custom_label" name="custom_label" value="' . esc_attr( $draft['custom_label'] ) . '" maxlength="80" placeholder="__SCHR_PUBLIC_LABEL_EXAMPLE__" ' . disabled( ! $custom_label_active, true, false ) . '><small>' . esc_html( SCHR_I18n::text( static fn() => __( 'Active only when you choose “Custom text”.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></div>';
		echo '<label class="schr-checkline"><input type="checkbox" name="show_anchor_date" value="yes" ' . checked( $draft['show_anchor_date'], 'yes', false ) . '>' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'Show reference date with price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</label>';
		self::nav( 3 );
		echo '</form>';
	}

	/**
	 * Renders the existing-price-history strategy step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_history( array $draft ): void {
		$status = SCHR_Bulk::status_payload();
		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '4. Existing prices', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'The plugin will not assume a historical price. Here you choose how to proceed only if some reference prices are missing.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div class="schr-setup-metrics"><div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Published items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><strong>' . esc_html( (string) $status['total_managed'] ) . '</strong></div><div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Missing reference price', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><strong>' . esc_html( (string) $status['missing_anchor'] ) . '</strong></div><div><span>' . esc_html( SCHR_I18n::text( static fn() => __( 'Possibly newer items', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</span><strong>' . esc_html( (string) $status['introduced_candidates'] ) . '</strong></div></div>';
		echo '<form method="post" class="schr-setup-form">';
		self::security( 4 );

		if ( 0 === (int) $status['missing_anchor'] ) {
			echo '<div class="schr-empty-success"><span aria-hidden="true">✓</span><div><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'All published items already have a saved reference price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'No bulk change is required. The wizard will not change existing values.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div></div>';
			echo '<input type="hidden" name="history_strategy" value="' . esc_attr( $draft['history_strategy'] ) . '">';
		} else {
			echo '<div class="schr-choice-stack">';
			self::choice( 'history_strategy', 'same', $draft['history_strategy'], SCHR_I18n::text( static fn() => __( 'Current regular prices match the reference date', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'After finishing, you can fill missing values with a single bulk action. Nothing is copied automatically.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::choice( 'history_strategy', 'different', $draft['history_strategy'], SCHR_I18n::text( static fn() => __( 'Prices have changed since then', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'Reference prices should be entered from historical data or through a future CSV import.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			self::choice( 'history_strategy', 'unsure', $draft['history_strategy'], SCHR_I18n::text( static fn() => __( 'I am not sure', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::text( static fn() => __( 'The plugin will not change prices; you will first review items that need attention.', 'web-studio-sime-sidrena-cijena-hr' ) ) );
			echo '</div>';
			echo '<div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Important', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Bulk filling from the current regular price is safe only when you know the regular price has not changed since the reference date.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		}
		self::nav( 4 );
		echo '</form>';
	}

	/**
	 * Renders the storefront and public digital-catalogue output step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_output( array $draft ): void {
		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '5. Display and public digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Choose where the customer sees the reference price and which items are included in the machine-readable CSV/XML price list.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<form method="post" class="schr-setup-form">';
		self::security( 5 );
		echo '<div class="schr-two-col">';
		echo '<div class="schr-setup-subpanel"><h4>' . esc_html( SCHR_I18n::text( static fn() => __( 'Customer display', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h4>';
		self::setup_checkbox( 'frontend_catalog_enabled', SCHR_I18n::text( static fn() => __( 'Catalog, categories and search', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['frontend_catalog_enabled'] );
		self::setup_checkbox( 'frontend_single_enabled', SCHR_I18n::text( static fn() => __( 'Product page', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['frontend_single_enabled'] );
		self::setup_checkbox( 'frontend_cart_enabled', SCHR_I18n::text( static fn() => __( 'Cart', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['frontend_cart_enabled'] );
		self::setup_checkbox( 'frontend_checkout_enabled', SCHR_I18n::text( static fn() => __( 'Checkout', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['frontend_checkout_enabled'] );
		echo '</div>';
		echo '<div class="schr-setup-subpanel"><h4>' . esc_html( SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h4>';
		self::setup_checkbox( 'public_catalog_enabled', SCHR_I18n::text( static fn() => __( 'Public Digital price list page', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['public_catalog_enabled'] );
		self::setup_checkbox( 'public_show_xml', SCHR_I18n::text( static fn() => __( 'XML price list', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['public_show_xml'] );
		self::setup_checkbox( 'public_show_csv', SCHR_I18n::text( static fn() => __( 'CSV price list', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['public_show_csv'] );
		self::setup_checkbox( 'public_show_archive', SCHR_I18n::text( static fn() => __( 'Price-list archive', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['public_show_archive'] );
		echo '</div></div>';
		echo '<div class="schr-field"><label for="catalog_scope"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Items in public CSV/XML price list', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong></label><select id="catalog_scope" name="catalog_scope">';
		$scopes = array(
			'all_published' => SCHR_I18n::text( static fn() => __( 'All published items', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'not_hidden'    => SCHR_I18n::text( static fn() => __( 'All except fully hidden', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'catalog_only'  => SCHR_I18n::text( static fn() => __( 'Only visible in catalog/shop', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'purchasable'   => SCHR_I18n::text( static fn() => __( 'Only purchasable items', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);
		foreach ( $scopes as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $draft['catalog_scope'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$scope_count = SCHR_Data::count_products_for_scope_preview( $draft['catalog_scope'] );
		echo '</select><small id="schr-scope-count" data-count="' . esc_attr( (string) $scope_count ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( 'The public price list will include', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '' . esc_html( (string) $scope_count ) . '' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'items. This does not affect reference-price validation; it is performed for all published WooCommerce items.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</small></div>';
		self::nav( 5 );
		echo '</form>';
	}

	/**
	 * Renders the final configuration review step.
	 *
	 * @param array $draft Current onboarding draft.
	 */
	private static function step_review( array $draft ): void {
		$status      = SCHR_Bulk::status_payload();
		$label       = self::resolved_label( $draft );
		$date        = self::resolved_date( $draft );
		$scope_count = SCHR_Data::count_products_for_scope_preview( $draft['catalog_scope'] );

		$frontend_places = array();
		if ( 'yes' === $draft['frontend_catalog_enabled'] ) {
			$frontend_places[] = SCHR_I18n::text( static fn() => __( 'Catalog', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'yes' === $draft['frontend_single_enabled'] ) {
			$frontend_places[] = SCHR_I18n::text( static fn() => __( 'Product page', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'yes' === $draft['frontend_cart_enabled'] ) {
			$frontend_places[] = SCHR_I18n::text( static fn() => __( 'Cart', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'yes' === $draft['frontend_checkout_enabled'] ) {
			$frontend_places[] = SCHR_I18n::text( static fn() => __( 'Checkout', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		$frontend_summary = $frontend_places ? implode( ', ', $frontend_places ) : SCHR_I18n::text( static fn() => __( 'Disabled', 'web-studio-sime-sidrena-cijena-hr' ) );

		$catalog_features = array();
		if ( 'yes' === $draft['public_catalog_enabled'] ) {
			$catalog_features[] = SCHR_I18n::text( static fn() => __( 'public page', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'yes' === $draft['public_show_xml'] ) {
			$catalog_features[] = 'XML'; }
		if ( 'yes' === $draft['public_show_csv'] ) {
			$catalog_features[] = 'CSV'; }
		if ( 'yes' === $draft['public_show_archive'] ) {
			$catalog_features[] = SCHR_I18n::text( static fn() => __( 'archive', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		$catalog_summary = $catalog_features ? implode( ', ', $catalog_features ) : SCHR_I18n::text( static fn() => __( 'disabled', 'web-studio-sime-sidrena-cijena-hr' ) );

		echo '<div class="schr-setup-copy"><h3>' . esc_html( SCHR_I18n::text( static fn() => __( '6. Review and confirm', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</h3><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Review the configuration before saving.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		echo '<div class="schr-review-grid">';
		self::review_item( SCHR_I18n::text( static fn() => __( 'Business', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['business_name'] );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Registered office', 'web-studio-sime-sidrena-cijena-hr' ) ), self::draft_registered_address( $draft ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Outlet used in file name', 'web-studio-sime-sidrena-cijena-hr' ) ), $draft['object_form'] . ' · ' . self::draft_object_address( $draft ) . ' · ' . $draft['object_code'] );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Profile', 'web-studio-sime-sidrena-cijena-hr' ) ), self::business_label( $draft['business_mode'] ) . ' · ' . SCHR_I18n::text( static fn() => __( 'Default', 'web-studio-sime-sidrena-cijena-hr' ) ) . ': ' . SCHR_I18n::text( static fn() => __( 'product', 'web-studio-sime-sidrena-cijena-hr' ) ) === $draft['default_item_kind'] ? SCHR_I18n::text( static fn() => __( 'Product', 'web-studio-sime-sidrena-cijena-hr' ) ) : SCHR_I18n::text( static fn() => __( 'Service', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Reference date', 'web-studio-sime-sidrena-cijena-hr' ) ), wp_date( 'd.m.Y.', strtotime( $date ) ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Customer label', 'web-studio-sime-sidrena-cijena-hr' ) ), SCHR_I18n::public_label_token( (string) $draft['label_mode'], $label ) . ( 'yes' === $draft['show_anchor_date'] ? SCHR_I18n::text( static fn() => ' ' . __( '+ date', 'web-studio-sime-sidrena-cijena-hr' ) ) : '' ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Existing prices', 'web-studio-sime-sidrena-cijena-hr' ) ), 0 === (int) $status['missing_anchor'] ? SCHR_I18n::text( static fn() => __( 'All reference prices are already saved', 'web-studio-sime-sidrena-cijena-hr' ) ) : self::history_label( $draft['history_strategy'] ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Customer display', 'web-studio-sime-sidrena-cijena-hr' ) ), $frontend_summary );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Digital price list', 'web-studio-sime-sidrena-cijena-hr' ) ), $catalog_summary );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Public price-list scope', 'web-studio-sime-sidrena-cijena-hr' ) ), self::scope_label( $draft['catalog_scope'] ) . ' · ' . $scope_count . SCHR_I18n::text( static fn() => ' ' . __( 'items', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		self::review_item( SCHR_I18n::text( static fn() => __( 'Current status', 'web-studio-sime-sidrena-cijena-hr' ) ), $status['missing_anchor'] . SCHR_I18n::text( static fn() => ' ' . __( 'without a reference price ·', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) . $status['total_managed'] . SCHR_I18n::text( static fn() => ' ' . __( 'published items', 'web-studio-sime-sidrena-cijena-hr' ) ) );
		echo '</div>';

		if ( 0 === (int) $status['missing_anchor'] ) {
			echo '<div class="schr-doc-callout is-info"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'No price changes', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'Saving these settings will not change WooCommerce prices or already saved reference prices.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		} elseif ( 'same' === $draft['history_strategy'] ) {
			echo '<div class="schr-doc-callout is-info"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Next safe step', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'After finishing, Overview will open. Under “Bulk actions” you will be able to start filling', 'web-studio-sime-sidrena-cijena-hr' ) . ' ' ) ) . '' . esc_html( (string) $status['missing_anchor'] ) . '' . esc_html( SCHR_I18n::text( static fn() => ' ' . __( 'missing prices from the current regular price.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		} elseif ( 'different' === $draft['history_strategy'] ) {
			echo '<div class="schr-doc-callout is-warning"><strong>' . esc_html( SCHR_I18n::text( static fn() => __( 'Do not run bulk copying', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</strong><p>' . esc_html( SCHR_I18n::text( static fn() => __( 'You indicated that prices have changed. Missing historical values must be verified and entered from actual data. After finishing, use the “Import / export” tab for bulk CSV entry.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
		}

		echo '<form method="post" class="schr-setup-form">';
		wp_nonce_field( 'schr_onboarding_action', 'schr_onboarding_nonce' );
		echo '<input type="hidden" name="schr_onboarding_action" value="finish"><input type="hidden" name="schr_onboarding_step" value="6">';
		echo '<div class="schr-setup-nav"><a class="button" href="' . esc_url( self::url( 5 ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( '← Back', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a><button type="submit" class="button button-primary button-hero">' . esc_html( SCHR_I18n::text( static fn() => __( 'Save settings and finish', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * Persists the completed onboarding configuration and schedules follow-up tasks.
	 *
	 * @param array $draft Completed onboarding draft.
	 */
	private static function finish( array $draft ): void {
		$current  = SCHR_Plugin::get_settings();
		$settings = $current;
		foreach ( array( 'business_name', 'business_short_name', 'business_oib', 'business_street', 'business_postcode', 'business_city', 'business_country', 'object_form', 'object_address', 'object_code' ) as $key ) {
			$settings[ $key ] = trim( (string) ( $draft[ $key ] ?? '' ) );
		}
		$settings['object_same_as_seat'] = 'yes' === ( $draft['object_same_as_seat'] ?? 'no' ) ? 'yes' : 'no';
		if ( 'yes' === $settings['object_same_as_seat'] ) {
			$settings['object_address'] = self::draft_registered_address( $draft );
		}
		$settings['default_item_kind']   = 'product' === $draft['default_item_kind'] ? 'product' : 'service';
		$settings['default_anchor_date'] = self::resolved_date( $draft );
		$settings['frontend_label']      = self::resolved_label( $draft );
		$settings['show_anchor_date']    = 'yes' === $draft['show_anchor_date'] ? 'yes' : 'no';
		foreach ( array( 'frontend_catalog_enabled', 'frontend_single_enabled', 'frontend_cart_enabled', 'frontend_checkout_enabled', 'public_catalog_enabled', 'public_show_xml', 'public_show_csv', 'public_show_archive' ) as $key ) {
			$settings[ $key ] = 'yes' === ( $draft[ $key ] ?? 'no' ) ? 'yes' : 'no';
		}
		$scope                     = (string) $draft['catalog_scope'];
		$settings['catalog_scope'] = in_array( $scope, array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' ), true ) ? $scope : 'not_hidden';
		$settings['currency']      = get_woocommerce_currency();

		update_option( 'schr_settings', $settings, false );
		SCHR_Exporter::invalidate_feed_cache();
		update_option(
			self::PROFILE_OPTION,
			array(
				'business_mode'    => $draft['business_mode'],
				'history_strategy' => $draft['history_strategy'],
				'completed_at'     => time(),
			),
			false
		);
		update_option( self::DONE_OPTION, time(), false );
		delete_option( self::DRAFT_OPTION );
		if ( SCHR_Plugin::file_naming_complete( $settings ) && ! wp_next_scheduled( 'schr_queued_snapshot' ) ) {
			wp_schedule_single_event( time() + 10, 'schr_queued_snapshot' );
		}
		SCHR_Plugin::reschedule_daily_snapshot();
		SCHR_REST::add_rewrite_rules();
		SCHR_Public_Catalog::add_rewrite_rules();
		flush_rewrite_rules( false );
	}

	/**
	 * Captures and sanitizes values submitted for one onboarding step.
	 *
	 * @param int   $step  Current wizard step.
	 * @param array $draft Existing onboarding draft.
	 *
	 * @return array
	 */
	private static function capture_step( int $step, array $draft ): array {
		/*
		 * This private method is called only from handle_actions(), after
		 * check_admin_referer( 'schr_onboarding_action', 'schr_onboarding_nonce' ).
		 */
        // phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( 1 === $step ) {
			foreach ( array(
				'business_name'       => 180,
				'business_short_name' => 120,
				'business_oib'        => 32,
				'business_street'     => 160,
				'business_postcode'   => 20,
				'business_city'       => 100,
				'business_country'    => 80,
				'object_form'         => 100,
				'object_address'      => 220,
				'object_code'         => 60,
			) as $key => $limit ) {
				$draft[ $key ] = self::limit_text( sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ), $limit );
			}
			$draft['object_same_as_seat'] = isset( $_POST['object_same_as_seat'] ) ? 'yes' : 'no';
			if ( '' === $draft['business_country'] ) {
				$draft['business_country'] = 'Hrvatska';
			}
			if ( '' === $draft['object_form'] ) {
				$draft['object_form'] = 'webshop';
			}
			if ( '' === $draft['object_code'] ) {
				$draft['object_code'] = '01';
			}
		}

		if ( 2 === $step ) {
			$mode = sanitize_key( wp_unslash( $_POST['business_mode'] ?? 'services' ) );
			if ( ! in_array( $mode, array( 'services', 'products', 'both' ), true ) ) {
				$mode = 'services'; }
			$draft['business_mode'] = $mode;
			if ( 'services' === $mode ) {
				$draft['default_item_kind'] = 'service';
			} elseif ( 'products' === $mode ) {
				$draft['default_item_kind'] = 'product';
			} else {
				$draft['default_item_kind'] = ( isset( $_POST['default_item_kind'] ) && 'product' === $_POST['default_item_kind'] ) ? 'product' : 'service';
			}
		}

		if ( 3 === $step ) {
			$mode = sanitize_key( wp_unslash( $_POST['reference_mode'] ?? 'standard' ) );
			if ( ! in_array( $mode, array( 'standard', 'legacy', 'custom' ), true ) ) {
				$mode = 'standard'; }
			$draft['reference_mode']     = $mode;
			$draft['custom_anchor_date'] = self::sanitize_date( sanitize_text_field( wp_unslash( (string) ( $_POST['custom_anchor_date'] ?? $draft['custom_anchor_date'] ) ) ), $draft['custom_anchor_date'] );
			$label_mode                  = sanitize_key( wp_unslash( $_POST['label_mode'] ?? 'additional' ) );
			if ( ! in_array( $label_mode, array( 'additional', 'anchor', 'mpc', 'custom' ), true ) ) {
				$label_mode = 'additional'; }
			$draft['label_mode']       = $label_mode;
			$draft['custom_label']     = wp_html_excerpt( sanitize_text_field( wp_unslash( $_POST['custom_label'] ?? '' ) ), 80, '' );
			$draft['show_anchor_date'] = isset( $_POST['show_anchor_date'] ) ? 'yes' : 'no';
		}

		if ( 4 === $step ) {
			$strategy = sanitize_key( wp_unslash( $_POST['history_strategy'] ?? 'unsure' ) );
			if ( ! in_array( $strategy, array( 'same', 'different', 'unsure' ), true ) ) {
				$strategy = 'unsure'; }
			$draft['history_strategy'] = $strategy;
		}

		if ( 5 === $step ) {
			foreach ( array( 'frontend_catalog_enabled', 'frontend_single_enabled', 'frontend_cart_enabled', 'frontend_checkout_enabled', 'public_catalog_enabled', 'public_show_xml', 'public_show_csv', 'public_show_archive' ) as $key ) {
				$draft[ $key ] = isset( $_POST[ $key ] ) ? 'yes' : 'no';
			}
			$scope                  = sanitize_key( wp_unslash( $_POST['catalog_scope'] ?? 'not_hidden' ) );
			$draft['catalog_scope'] = in_array( $scope, array( 'all_published', 'not_hidden', 'catalog_only', 'purchasable' ), true ) ? $scope : 'not_hidden';
		}

        // phpcs:enable WordPress.Security.NonceVerification.Missing
		return $draft;
	}

	/**
	 * Returns the saved onboarding draft merged with default values.
	 *
	 * @return array
	 */
	private static function draft(): array {
		$stored = get_option( self::DRAFT_OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored ) ) {
			return wp_parse_args( $stored, self::seed() );
		}
		return self::seed();
	}

	/**
	 * Builds the initial onboarding draft from current plugin settings.
	 *
	 * @return array
	 */
	private static function seed(): array {
		$s              = SCHR_Plugin::get_settings();
		$profile        = get_option( self::PROFILE_OPTION, array() );
		$profile        = is_array( $profile ) ? $profile : array();
		$date           = (string) $s['default_anchor_date'];
		$reference_mode = 'standard';
		if ( '2026-09-10' === $date ) {
			$reference_mode = 'standard'; }
		if ( '2025-05-02' === $date ) {
			$reference_mode = 'legacy'; }

		$label      = (string) $s['frontend_label'];
		$label_mode = 'custom';
		if ( 'Dodatna cijena' === $label ) {
			$label_mode = 'additional'; }
		if ( 'Sidrena cijena' === $label ) {
			$label_mode = 'anchor'; }
		if ( 'MPC na dan' === $label ) {
			$label_mode = 'mpc'; }

		return array(
			'business_name'             => $s['business_name'],
			'business_short_name'       => $s['business_short_name'],
			'business_oib'              => $s['business_oib'],
			'business_street'           => $s['business_street'],
			'business_postcode'         => $s['business_postcode'],
			'business_city'             => $s['business_city'],
			'business_country'          => $s['business_country'],
			'object_same_as_seat'       => $s['object_same_as_seat'],
			'object_form'               => $s['object_form'],
			'object_address'            => $s['object_address'],
			'object_code'               => $s['object_code'],
			'business_mode'             => $profile['business_mode'] ?? ( 'product' === $s['default_item_kind'] ? 'products' : 'services' ),
			'default_item_kind'         => $s['default_item_kind'],
			'reference_mode'            => $reference_mode,
			'custom_anchor_date'        => $date,
			'label_mode'                => $label_mode,
			'custom_label'              => 'custom' === $label_mode ? $label : '',
			'show_anchor_date'          => $s['show_anchor_date'],
			'history_strategy'          => $profile['history_strategy'] ?? 'unsure',
			'frontend_catalog_enabled'  => $s['frontend_catalog_enabled'],
			'frontend_single_enabled'   => $s['frontend_single_enabled'],
			'frontend_cart_enabled'     => $s['frontend_cart_enabled'],
			'frontend_checkout_enabled' => $s['frontend_checkout_enabled'],
			'public_catalog_enabled'    => $s['public_catalog_enabled'],
			'public_show_xml'           => $s['public_show_xml'],
			'public_show_csv'           => $s['public_show_csv'],
			'public_show_archive'       => $s['public_show_archive'],
			'catalog_scope'             => $s['catalog_scope'],
		);
	}

	/**
	 * Resolves the selected reference mode to the stored reference date.
	 *
	 * @param array $draft Current onboarding draft.
	 *
	 * @return string
	 */
	private static function resolved_date( array $draft ): string {
		if ( 'legacy' === $draft['reference_mode'] ) {
			return '2025-05-02'; }
		return '2026-09-10';
	}

	/**
	 * Resolves the selected public price label.
	 *
	 * @param array $draft Current onboarding draft.
	 *
	 * @return string
	 */
	private static function resolved_label( array $draft ): string {
		if ( 'anchor' === $draft['label_mode'] ) {
			return 'Sidrena cijena'; }
		if ( 'mpc' === $draft['label_mode'] ) {
			return 'MPC na dan'; }
		if ( 'custom' === $draft['label_mode'] ) {
			$custom = trim( (string) $draft['custom_label'] );
			return '' !== $custom ? $custom : 'Dodatna cijena';
		}
		return 'Dodatna cijena';
	}

	/**
	 * Validates a date in Y-m-d format and falls back when invalid.
	 *
	 * @param string $value    Submitted date value.
	 * @param string $fallback Fallback date.
	 *
	 * @return string
	 */
	private static function sanitize_date( string $value, string $fallback ): string {
		$value = sanitize_text_field( $value );
		$d     = DateTime::createFromFormat( 'Y-m-d', $value );
		return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : $fallback;
	}

	/**
	 * Renders the wizard progress indicator.
	 *
	 * @param int $active Active wizard step.
	 */
	private static function progress( int $active ): void {
		$labels = array(
			1 => SCHR_I18n::text( static fn() => __( 'Business', 'web-studio-sime-sidrena-cijena-hr' ) ),
			2 => SCHR_I18n::text( static fn() => __( 'Profile', 'web-studio-sime-sidrena-cijena-hr' ) ),
			3 => SCHR_I18n::text( static fn() => __( 'Reference', 'web-studio-sime-sidrena-cijena-hr' ) ),
			4 => SCHR_I18n::text( static fn() => __( 'Prices', 'web-studio-sime-sidrena-cijena-hr' ) ),
			5 => SCHR_I18n::text( static fn() => __( 'Display', 'web-studio-sime-sidrena-cijena-hr' ) ),
			6 => SCHR_I18n::text( static fn() => __( 'Confirmation', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);
		echo '<ol class="schr-setup-progress" aria-label="' . esc_attr( SCHR_I18n::text( static fn() => __( 'Initial setup progress', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '">';
		foreach ( $labels as $step => $label ) {
			$class = $step === $active ? 'is-active' : ( $step < $active ? 'is-done' : '' );
			echo '<li class="' . esc_attr( $class ) . '"' . ( $step === $active ? ' aria-current="step"' : '' ) . '><span aria-hidden="true">' . esc_html( (string) $step ) . '</span><small>' . esc_html( $label ) . '</small><span class="screen-reader-text">' . esc_html( $step === $active ? SCHR_I18n::text( static fn() => ' ' . __( '— current step', 'web-studio-sime-sidrena-cijena-hr' ) ) : ( $step < $active ? SCHR_I18n::text( static fn() => ' ' . __( '— completed', 'web-studio-sime-sidrena-cijena-hr' ) ) : ' ' . SCHR_I18n::text( static fn() => __( '— next', 'web-studio-sime-sidrena-cijena-hr' ) ) ) ) . '</span></li>';
		}
		echo '</ol>';
	}

	/**
	 * Renders a text input used by the onboarding wizard.
	 *
	 * @param string $label       Field label.
	 * @param string $name        Field name.
	 * @param string $value       Current field value.
	 * @param bool   $required    Whether the field is required.
	 * @param string $description Optional field description.
	 */
	private static function input_field( string $label, string $name, string $value, bool $required = false, string $description = '' ): void {
		echo '<div class="schr-field"><label for="setup_' . esc_attr( $name ) . '"><strong>' . esc_html( $label ) . ( $required ? ' *' : '' ) . '</strong></label>';
		echo '<input type="text" id="setup_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" maxlength="220"' . ( $required ? ' required' : '' ) . '>';
		if ( $description ) {
			echo '<small>' . esc_html( $description ) . '</small>';
		}
		echo '</div>';
	}

	/**
	 * Builds the registered business address from draft values.
	 *
	 * @param array $draft Current onboarding draft.
	 *
	 * @return string
	 */
	private static function draft_registered_address( array $draft ): string {
		$line2 = trim( (string) ( $draft['business_postcode'] ?? '' ) . ' ' . (string) ( $draft['business_city'] ?? '' ) );
		$parts = array_filter(
			array(
				trim( (string) ( $draft['business_street'] ?? '' ) ),
				$line2,
				trim( (string) ( $draft['business_country'] ?? '' ) ),
			),
			static fn( $part ) => '' !== trim( (string) $part )
		);
		return implode( ', ', $parts );
	}

	/**
	 * Returns the effective sales/service object address from draft values.
	 *
	 * @param array $draft Current onboarding draft.
	 *
	 * @return string
	 */
	private static function draft_object_address( array $draft ): string {
		if ( 'yes' === ( $draft['object_same_as_seat'] ?? 'no' ) ) {
			return self::draft_registered_address( $draft );
		}
		return trim( (string) ( $draft['object_address'] ?? '' ) );
	}

	/**
	 * Limits text to the requested maximum character length.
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
	 * Renders one radio-card choice.
	 *
	 * @param string $name        Input name.
	 * @param string $value       Choice value.
	 * @param string $selected    Currently selected value.
	 * @param string $title       Choice title.
	 * @param string $description Choice description.
	 */
	private static function choice( string $name, string $value, string $selected, string $title, string $description ): void {
		echo '<label class="schr-choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" ' . checked( $selected, $value, false ) . '><span><strong>' . esc_html( $title ) . '</strong><small>' . esc_html( $description ) . '</small></span></label>';
	}

	/**
	 * Renders one onboarding checkbox.
	 *
	 * @param string $name  Input name.
	 * @param string $label Checkbox label.
	 * @param string $value Current checkbox value.
	 */
	private static function setup_checkbox( string $name, string $label, string $value ): void {
		echo '<label class="schr-checkline"><input type="checkbox" name="' . esc_attr( $name ) . '" value="yes" ' . checked( $value, 'yes', false ) . '> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * Outputs nonce and routing fields for a wizard step form.
	 *
	 * @param int $step Current wizard step.
	 */
	private static function security( int $step ): void {
		wp_nonce_field( 'schr_onboarding_action', 'schr_onboarding_nonce' );
		echo '<input type="hidden" name="schr_onboarding_action" value="save_step"><input type="hidden" name="schr_onboarding_step" value="' . esc_attr( (string) $step ) . '">';
	}

	/**
	 * Renders previous and next controls for a wizard step.
	 *
	 * @param int $step Current wizard step.
	 */
	private static function nav( int $step ): void {
		echo '<div class="schr-setup-nav">';
		if ( $step > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $step - 1 ) ) . '">' . esc_html( SCHR_I18n::text( static fn() => __( '← Back', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</a>';
		} else {
			echo '<span></span>';
		}
		echo '<button type="submit" class="button button-primary">' . esc_html( SCHR_I18n::text( static fn() => __( 'Continue →', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</button></div>';
	}

	/**
	 * Returns the administration URL for a requested wizard step.
	 *
	 * @param int $step Requested wizard step.
	 *
	 * @return string
	 */
	public static function url( int $step = 1 ): string {
		return add_query_arg(
			array(
				'page' => 'sidrena-cijena-hr',
				'tab'  => 'setup',
				'step' => max( 1, min( 6, $step ) ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Renders one item in the final onboarding review.
	 *
	 * @param string $label Review item label.
	 * @param string $value Review item value.
	 */
	private static function review_item( string $label, string $value ): void {
		echo '<div><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong></div>';
	}

	/**
	 * Returns a human-readable label for the selected business mode.
	 *
	 * @param string $value Business mode.
	 *
	 * @return string
	 */
	private static function business_label( string $value ): string {
		if ( 'products' === $value ) {
			return SCHR_I18n::text( static fn() => __( 'Products', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'both' === $value ) {
			return SCHR_I18n::text( static fn() => __( 'Products and services', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		return SCHR_I18n::text( static fn() => __( 'Services', 'web-studio-sime-sidrena-cijena-hr' ) );
	}

	/**
	 * Returns a human-readable label for the selected history strategy.
	 *
	 * @param string $value History strategy.
	 *
	 * @return string
	 */
	private static function history_label( string $value ): string {
		if ( 'same' === $value ) {
			return SCHR_I18n::text( static fn() => __( 'Current regular prices match the reference date', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		if ( 'different' === $value ) {
			return SCHR_I18n::text( static fn() => __( 'Prices have changed', 'web-studio-sime-sidrena-cijena-hr' ) ); }
		return SCHR_I18n::text( static fn() => __( 'Additional review required', 'web-studio-sime-sidrena-cijena-hr' ) );
	}

	/**
	 * Returns a human-readable label for the selected public-catalogue scope.
	 *
	 * @param string $value Public-catalogue scope.
	 *
	 * @return string
	 */
	private static function scope_label( string $value ): string {
		$map = array(
			'all_published' => SCHR_I18n::text( static fn() => __( 'All published items', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'not_hidden'    => SCHR_I18n::text( static fn() => __( 'All except fully hidden', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'catalog_only'  => SCHR_I18n::text( static fn() => __( 'Only visible in catalog/shop', 'web-studio-sime-sidrena-cijena-hr' ) ),
			'purchasable'   => SCHR_I18n::text( static fn() => __( 'Only purchasable items', 'web-studio-sime-sidrena-cijena-hr' ) ),
		);
		return $map[ $value ] ?? $map['not_hidden'];
	}
}
