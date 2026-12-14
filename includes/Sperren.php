<?php
namespace CNovationPay\WooCommerce;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

/**
 * Sperren an der Kasse (AC-231a-3), wie JTL und Shopware. Die Regeln für Abo und Einzelkauf desselben Artikels sowie das zweite Abo stehen in `Cart`;
 * hier stehen Zahlart und Gutschein.
 *
 * - **Zahlart:** Liegt ein Abo im Warenkorb, ist nur c-novation pay wählbar. Ist sie nicht verfügbar (Portal weg), bleibt keine Zahlart: Ein Abo
 *   entsteht nur über das Portal (FK-2). Ohne Abo wird c-novation pay nicht angeboten (E-3).
 * - **Beim Absenden** prüfen beide Kassen noch einmal: klassisch `woocommerce_after_checkout_validation`, Block-Kasse und Store API
 *   `woocommerce_store_api_checkout_update_order_from_request`. Das ist die eigentliche Sperre; das Ausblenden ist nur Bedienung.
 * - **Gutschein:** auf einem Warenkorb mit Abo ungültig, mit Meldung (`woocommerce_coupon_is_valid`). Wird das Abo nach dem Gutschein hineingelegt,
 *   prüft WooCommerce beim Neuberechnen erneut und nimmt den Gutschein heraus.
 * - **Miete (CNP-231 e):** Eine Miete trägt wie ein Abo einen Plan an der Position und fällt damit unter alle Regeln oben (Zahlart, Gutschein, „Bestellung
 *   bezahlen“). Dazu kommt: Ein Mietartikel ohne Vertrag (ohne Plan an der Position) kommt nicht durch die Kasse (AC-231e-1).
 */
final class Sperren {
	public static function hooks(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'zahlarten' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'klassisch_pruefen' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_api_pruefen' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'gutschein' ), 20, 2 );
	}

	/** @param array<int|string, array<string, mixed>> $positionen Positionen des Warenkorbs (`WC_Cart::get_cart()`) */
	public static function abo_im_warenkorb( array $positionen ): bool {
		foreach ( $positionen as $position ) {
			if ( is_array( $position ) && is_string( $position[ Cart::ITEM_PLAN ] ?? null ) && '' !== $position[ Cart::ITEM_PLAN ] ) {
				return true;
			}
		}
		return false;
	}

	/** Trägt eine Position der Bestellung einen Plan (Meta `_cnpay_plan_key`)? */
	public static function abo_in_bestellung( $bestellung ): bool {
		if ( ! is_object( $bestellung ) || ! method_exists( $bestellung, 'get_items' ) ) {
			return false;
		}
		foreach ( $bestellung->get_items() as $position ) {
			if ( '' !== (string) $position->get_meta( Cart::META_PLAN ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $zahlarten
	 * @return array<string, mixed>
	 */
	public static function zahlarten_filtern( array $zahlarten, bool $abo ): array {
		if ( $abo ) {
			return array_intersect_key( $zahlarten, array( Kennung::ZAHLART => true ) );
		}
		unset( $zahlarten[ Kennung::ZAHLART ] );
		return $zahlarten;
	}

	/** Meldung für den Kunden (gesiezt), wenn ein Abo mit einer fremden Zahlart abgesendet wird; sonst `null`. */
	public static function zahlart_pruefen( bool $abo, string $zahlart ): ?string {
		if ( ! $abo || Kennung::ZAHLART === $zahlart ) {
			return null;
		}
		return __( 'Subscriptions and rentals can only be paid with c-novation pay. Please choose c-novation pay as the payment method.', 'c-novation-pay-for-woocommerce' );
	}

	public static function gutschein_meldung( bool $abo ): ?string {
		return $abo ? __( 'Coupons cannot be used for subscriptions or rentals. Please remove the coupon or the subscription or rental from your cart.', 'c-novation-pay-for-woocommerce' ) : null;
	}

	/**
	 * AC-231e-1: Liegt ein Mietartikel ohne Mietvertrag im Warenkorb, ist das kein Einzelkauf, den man durchlassen dürfte. Meldung für den Kunden, sonst `null`.
	 *
	 * @param \WC_Cart|object|null $warenkorb
	 */
	public static function mietartikel_meldung( $warenkorb ): ?string {
		if ( ! is_object( $warenkorb ) || ! method_exists( $warenkorb, 'get_cart' ) ) {
			return null;
		}
		if ( ! Miete::einzelkauf_im_warenkorb( (array) $warenkorb->get_cart(), Plankatalog::lesen() ?? array(), array( Cart::class, 'plan_des_artikels' ), array( Cart::class, 'mietmarke_des_artikels' ) ) ) {
			return null;
		}
		return __( 'This item can only be rented. Please remove it from your cart and add it again.', 'c-novation-pay-for-woocommerce' );
	}

	// ------------------------------------------------------------------ Haken

	/**
	 * Kasse des Warenkorbs: nach dem Warenkorb. „Bestellung bezahlen“ (`order-pay`): nach den Positionen der Bestellung (FK-AP-89 — die Zahlart einer
	 * bestehenden Abo-Bestellung darf sich nicht auf eine fremde ändern). WooCommerce prüft beim Absenden dieser Seite gegen dieselbe Liste
	 * (`WC_Form_Handler::pay_action`), der Filter ist dort also zugleich die Sperre. Im Admin: unverändert.
	 *
	 * @param array<string, mixed> $zahlarten
	 * @return array<string, mixed>
	 */
	public static function zahlarten( $zahlarten ) {
		if ( ! is_array( $zahlarten ) || is_admin() ) {
			return $zahlarten;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$bestellung = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			return $bestellung ? self::zahlarten_filtern( $zahlarten, self::abo_in_bestellung( $bestellung ) ) : $zahlarten;
		}
		$warenkorb = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $warenkorb ) {
			return $zahlarten;
		}
		return self::zahlarten_filtern( $zahlarten, self::abo_im_warenkorb( $warenkorb->get_cart() ) );
	}

	/**
	 * @param array<string, mixed> $daten
	 * @param \WP_Error            $fehler
	 */
	public static function klassisch_pruefen( $daten, $fehler ): void {
		$warenkorb = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $warenkorb || ! is_array( $daten ) ) {
			return;
		}
		$meldung = self::zahlart_pruefen( self::abo_im_warenkorb( $warenkorb->get_cart() ), (string) ( $daten['payment_method'] ?? '' ) );
		if ( null !== $meldung ) {
			$fehler->add( 'cnpay_zahlart', $meldung );
		}
		$miete = self::mietartikel_meldung( $warenkorb );
		if ( null !== $miete ) {
			$fehler->add( 'cnpay_miete', $miete );
		}
	}

	/**
	 * @param \WC_Order        $bestellung
	 * @param \WP_REST_Request $anfrage
	 */
	public static function store_api_pruefen( $bestellung, $anfrage ): void {
		$warenkorb = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $warenkorb ) {
			return;
		}
		$zahlart = $anfrage->get_param( 'payment_method' );
		$meldung = self::zahlart_pruefen( self::abo_im_warenkorb( $warenkorb->get_cart() ), is_string( $zahlart ) ? sanitize_text_field( $zahlart ) : '' );
		if ( null !== $meldung ) {
			throw new RouteException( 'cnpay_zahlart', esc_html( $meldung ), 400 );
		}
		$miete = self::mietartikel_meldung( $warenkorb );
		if ( null !== $miete ) {
			throw new RouteException( 'cnpay_miete', esc_html( $miete ), 400 );
		}
	}

	/**
	 * @param bool       $gueltig
	 * @param \WC_Coupon $gutschein
	 */
	public static function gutschein( $gueltig, $gutschein ) {
		$warenkorb = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $gueltig || ! $warenkorb ) {
			return $gueltig;
		}
		$meldung = self::gutschein_meldung( self::abo_im_warenkorb( $warenkorb->get_cart() ) );
		if ( null !== $meldung ) {
			// WooCommerce fängt die Ausnahme in `WC_Discounts::is_coupon_valid` und zeigt die Meldung am Warenkorb.
			throw new \Exception( esc_html( $meldung ), 100 );
		}
		return $gueltig;
	}
}
