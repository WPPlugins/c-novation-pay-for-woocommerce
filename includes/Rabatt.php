<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Plan-Rabatt (AC-231a-9) wie im JTL-Plugin (`RabattService`, CNP-15): gesenkt wird der Stückpreis der Abo-Position im Warenkorb, kaufmännisch je
 * Stück auf den Cent gerundet. Alles danach (Bestellung, Bezahlseite, Folgebestellungen über die Portal-Preise) übernimmt den gesenkten Betrag.
 *
 * Leitlinie: **im Zweifel kein Rabatt.** Ein zu hoher Preis fällt auf und lässt sich erstatten, ein zu niedriger wird zum stillen Verlust.
 * Den gezeigten Satz prüft das Portal vor der Bezahlseite (`discount_percentage_shown`, 409 bei Abweichung).
 */
final class Rabatt {
	/** Höchster Satz: 100 % senkte den Betrag auf 0 und unter Stripes Mindestbetrag (wie JTL `MAX_PROZENT`). */
	public const MAX_PROZENT = 99.0;

	/** Positionsdaten im Warenkorb und Meta an der Bestellposition: der beim Hinzufügen gezeigte Satz. */
	public const ITEM = 'cnpay_discount';
	public const META = '_cnpay_discount';

	public static function hooks(): void {
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'anwenden' ), 20 );
	}

	/**
	 * Wirksamer Satz eines Plans aus dem Katalog (`discount.percentage`, `discount.has_discount`). 0 = kein Rabatt.
	 *
	 * @param array<string, mixed> $plan
	 */
	public static function satz( array $plan ): float {
		if ( Miete::ist_miete( $plan ) ) {
			return 0.0; // Miete hat keinen Plan-Rabatt (wie JTL `RabattService`); das Portal rechnet bei Miete mit 0 % und weist einen anderen Satz ab.
		}
		$rabatt = $plan['discount'] ?? null;
		if ( ! is_array( $rabatt ) || true !== ( $rabatt['has_discount'] ?? false ) ) {
			return 0.0;
		}
		$wert = $rabatt['percentage'] ?? null;
		if ( ! ( is_int( $wert ) || is_float( $wert ) || ( is_string( $wert ) && is_numeric( $wert ) ) ) ) {
			return 0.0;
		}
		$satz = round( (float) $wert, 2 );
		return ( $satz > 0.0 && $satz <= self::MAX_PROZENT ) ? $satz : 0.0;
	}

	/** Stückpreis nach Rabatt, in ganzen Cent gerechnet (keine Fließkomma-Rundung bei x,xx5): 1,05 € bei 10 % → 0,95 €. */
	public static function stueckpreis( float $preis, float $satz ): float {
		if ( $satz <= 0.0 || $satz > self::MAX_PROZENT ) {
			return $preis;
		}
		$cent      = (int) round( $preis * 100 );
		$hundertstel = (int) round( $satz * 100 ); // 12,5 % → 1250
		$neu       = (int) round( $cent * ( 10000 - $hundertstel ) / 10000, 0, PHP_ROUND_HALF_UP );
		return $neu / 100;
	}

	/**
	 * Warenkorb: Abo-Positionen mit Rabatt bekommen den gesenkten Stückpreis. Ausgangspunkt ist immer der Preis des Artikels selbst, nicht der
	 * Preis der Position — `woocommerce_before_calculate_totals` läuft je Seitenaufruf mehrfach, sonst würde der Rabatt mehrfach abgezogen.
	 *
	 * @param \WC_Cart $warenkorb
	 */
	public static function anwenden( $warenkorb ): void {
		if ( ! is_object( $warenkorb ) || ! method_exists( $warenkorb, 'get_cart' ) ) {
			return;
		}
		foreach ( $warenkorb->get_cart() as $position ) {
			$satz = isset( $position[ self::ITEM ] ) ? (float) $position[ self::ITEM ] : 0.0;
			if ( $satz <= 0.0 || ! is_string( $position[ Cart::ITEM_PLAN ] ?? null ) || ! isset( $position['data'] ) ) {
				continue;
			}
			$artikel = wc_get_product( ! empty( $position['variation_id'] ) ? (int) $position['variation_id'] : (int) $position['product_id'] );
			if ( ! $artikel ) {
				continue;
			}
			$position['data']->set_price( self::stueckpreis( (float) $artikel->get_price(), $satz ) );
		}
	}

	/** Anzeige „10 %“ bzw. „12,5 %“ (de) — Zahlformat über WordPress, nicht von Hand. */
	public static function anzeige( float $satz ): string {
		$stellen = ( $satz === floor( $satz ) ) ? 0 : ( ( $satz * 10 === floor( $satz * 10 ) ) ? 1 : 2 );
		return number_format_i18n( $satz, $stellen ) . ' %';
	}
}
