<?php
/**
 * Plugin Name: Web Studio Šime – Sidrena cijena HR for WooCommerce
 * Description: Manage anchor and reference prices, safely import/export historical prices, and publish CSV/XML price lists for WooCommerce.
 * Version: 1.0.11
 * Author:      Web Studio Šime
 * Author URI:  https://webstudiosime.hr/
 * Text Domain: web-studio-sime-sidrena-cijena-hr
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.2
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package SidrenaCijenaHR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SCHR_VERSION', '1.0.11' );
define( 'SCHR_FILE', __FILE__ );
define( 'SCHR_DIR', plugin_dir_path( __FILE__ ) );
define( 'SCHR_URL', plugin_dir_url( __FILE__ ) );

require_once __DIR__ . '/includes/class-schr-legal.php';
add_action( 'admin_notices', array( 'SCHR_Legal', 'admin_notice' ) );
require_once SCHR_DIR . 'includes/class-schr-i18n.php';
require_once SCHR_DIR . 'includes/class-schr-plugin.php';
require_once SCHR_DIR . 'includes/class-schr-data.php';
require_once SCHR_DIR . 'includes/class-schr-price-history.php';
require_once SCHR_DIR . 'includes/class-schr-product-fields.php';
require_once SCHR_DIR . 'includes/class-schr-frontend.php';
require_once SCHR_DIR . 'includes/class-schr-exporter.php';
require_once SCHR_DIR . 'includes/class-schr-scheduler.php';
require_once SCHR_DIR . 'includes/class-schr-rest.php';
require_once SCHR_DIR . 'includes/class-schr-public-catalog.php';
require_once SCHR_DIR . 'includes/class-schr-bulk.php';
require_once SCHR_DIR . 'includes/class-schr-onboarding.php';
require_once SCHR_DIR . 'includes/class-schr-import-export.php';
require_once SCHR_DIR . 'includes/class-schr-compatibility.php';
require_once SCHR_DIR . 'includes/class-schr-admin.php';
require_once SCHR_DIR . 'includes/class-schr-dashboard-widget.php';
require_once SCHR_DIR . 'includes/class-schr-cli.php';

register_activation_hook( __FILE__, array( 'SCHR_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SCHR_Plugin', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SCHR_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p><strong>Sidrena cijena HR:</strong> ' . esc_html( SCHR_I18n::text( static fn() => __( 'WooCommerce is required for this plugin.', 'web-studio-sime-sidrena-cijena-hr' ) ) ) . '</p></div>';
					}
				}
			);
			return;
		}

		SCHR_Plugin::instance()->boot();
	}
);
