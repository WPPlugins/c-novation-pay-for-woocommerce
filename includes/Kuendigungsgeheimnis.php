<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Der eine Schlüssel für Drossel, Formularzeichen und Fingerabdruck der Kündigungsseite: abgeleitet aus dem WordPress-Salz (`wp_salt`, je Installation
 * verschieden, nie leer). Eine leere Zeichenfolge als HMAC-Schlüssel wäre für jeden Besucher berechenbar.
 */
final class Kuendigungsgeheimnis {
	public static function wert(): string {
		return hash( 'sha256', 'cnpay-cancellation|' . wp_salt( 'auth' ) );
	}
}
