<?php
/**
 * Plugin Name:       c-novation pay for WooCommerce
 * Description:       Subscriptions and rentals with recurring payments through c-novation pay. Plans, payments and contracts live in the c-novation pay portal; the shop shows the offer, passes the order on and creates follow-up orders.
 * Version:           2.1.4
 * Requires at least: 6.7
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Author:            flendermedia
 * Author URI:        https://c-novation-pay.de
 * Text Domain:       c-novation-pay-for-woocommerce
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * WC requires at least: 10.0
 * WC tested up to:      11.3
 *
 * The plugin does not calculate: plans, prices, subscriptions, payments and fees are decided by the portal (ADR 0037, 0040).
 * Names (slug, prefix, REST namespace, version) are defined in one place: `includes/Kennung.php`.
 */

namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

define( 'CNPAY_FILE', __FILE__ );
define( 'CNPAY_DIR', plugin_dir_path( __FILE__ ) );

require_once CNPAY_DIR . 'includes/Autoloader.php';
Autoloader::registrieren( CNPAY_DIR . 'includes/' );

// Neue Bestelltabellen (HPOS) und Block-Kasse: Das Plugin schreibt nur über die CRUD-Schnittstellen von WooCommerce und
// bringt eine Block-Zahlart mit. Beides wird hier ausdrücklich erklärt, sonst warnt WooCommerce im Admin.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CNPAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CNPAY_FILE, true );
		}
	}
);

// Übersetzungen erst ab `init` laden (WordPress 6.7 meldet frühere Aufrufe als Fehler).
add_action(
	'init',
	static function () {
		load_plugin_textdomain( Kennung::SLUG, false, dirname( plugin_basename( CNPAY_FILE ) ) . '/languages' );
	}
);

register_activation_hook( CNPAY_FILE, array( Install::class, 'aktivieren' ) );
register_deactivation_hook( CNPAY_FILE, array( Install::class, 'deaktivieren' ) );

add_action(
	'plugins_loaded',
	static function () {
		// Das Plugin tut ohne WooCommerce nichts (kein Fehler, kein halber Betrieb).
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		// WooCommerce nach der Aktivierung auf eine Fassung unter 10.0 zurückgestuft: nichts einhängen, nur ein Hinweis im Admin.
		if ( defined( 'WC_VERSION' ) && Install::woocommerce_zu_alt( (string) constant( 'WC_VERSION' ) ) ) {
			add_action(
				'admin_notices',
				static function () {
					Settings::zu_alt_hinweis( (string) constant( 'WC_VERSION' ) );
				}
			);
			return;
		}

		Install::aktualisieren();
		Webhook::hooks();
		Hintergrund::hooks();
		Selbstauskunft::hooks();
		Kuendigungsseite::hooks();
		Kundenkonto::hooks();
		Datenschutz::hooks();
		Settings::hooks();
		Cart::hooks();
		Rabatt::hooks();
		Sperren::hooks();
		Gateway::hooks();
	},
	20
);
