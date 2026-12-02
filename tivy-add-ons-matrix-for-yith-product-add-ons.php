<?php
/**
 * Plugin Name:          Tivy Add-ons Matrix for YITH Product Add-Ons
 * Plugin URI:           https://tivy.co/yith-product-add-ons-matrix/
 * Description:          Read-only overview of YITH Product Add-Ons rules against your products: a products × rules matrix, per-product and per-rule views, health checks and CSV export. Never writes to the database.
 * Version:              1.0.3
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Tivy
 * Author URI:           https://tivy.co/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          tivy-add-ons-matrix-for-yith-product-add-ons
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package Tivy_AOM
 */

defined( 'ABSPATH' ) || exit;

define( 'TIVY_AOM_VERSION', '1.0.3' );
define( 'TIVY_AOM_FILE', __FILE__ );
define( 'TIVY_AOM_DIR', plugin_dir_path( __FILE__ ) );
define( 'TIVY_AOM_URL', plugin_dir_url( __FILE__ ) );

require_once TIVY_AOM_DIR . 'includes/class-tivy-aom-model.php';
require_once TIVY_AOM_DIR . 'includes/class-tivy-aom-admin.php';
require_once TIVY_AOM_DIR . 'includes/class-tivy-aom-csv.php';

/*
 * The plugin only reads product and add-on data, so it is safe with
 * WooCommerce's custom order tables (HPOS) and the block cart/checkout.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TIVY_AOM_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TIVY_AOM_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( is_admin() ) {
			Tivy_AOM_Admin::init();
			Tivy_AOM_CSV::init();
		}
	}
);
