<?php
namespace CNovationPay\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined( 'ABSPATH' ) || exit;

/**
 * Die Zahlart in der Block-Kasse (JavaScript). Serverseitig läuft die Zahlung über dasselbe `Gateway::process_payment()`
 * wie in der klassischen Kasse; diese Klasse bringt nur Beschriftung und Skript.
 */
final class Blocks extends AbstractPaymentMethodType {
	protected $name = Gateway::ID;

	public function initialize(): void {
		$this->settings = array();
	}

	public function is_active(): bool {
		return Portal::konfiguriert() && 'EUR' === get_woocommerce_currency();
	}

	public function get_payment_method_script_handles(): array {
		wp_register_script(
			'cnpay-blocks',
			plugins_url( 'assets/js/blocks.js', Kennung::datei() ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			Kennung::VERSION,
			true
		);
		return array( 'cnpay-blocks' );
	}

	public function get_payment_method_data(): array {
		return array(
			'title'       => esc_html__( 'c-novation pay', 'c-novation-pay-for-woocommerce' ),
			'description' => esc_html__( 'You pay securely on the c-novation pay payment page.', 'c-novation-pay-for-woocommerce' ),
			'supports'    => array( 'products' ),
		);
	}
}
