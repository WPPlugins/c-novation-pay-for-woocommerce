<?php
namespace CNovationPay\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Mollie an der Kasse (AC-231d-1/2). Wie bei Shopware (CNP-227): Das Portal startet die Erstzahlung und liefert nur `redirect_url`
 * (`session_id` ist bei Mollie leer, I-231-12); zurück kommt der Kunde ohne Sitzung. Entschieden wird allein über den Bestellstand des
 * Portals (`GET payments/order/{id}`, `Bestellstand`) — nie über die Rückkehradresse.
 *
 * - **Start** (`start_auswerten`): nimmt die Antwort des Portals an oder lehnt sie ab. Ohne Sitzung nur, wenn das Portal ausdrücklich
 *   `mollie` meldet; eine Stripe-Antwort ohne Sitzung bleibt abgelehnt (FK-2).
 * - **Rückkehr** (`rueckkehr`): `paid` → bezahlt, genau einmal (dieselbe Stelle wie der Anstoß des Portals); `open` → Hinweis „wird noch
 *   bestätigt“ genau einmal; gescheitert (`failed`, `canceled`, `expired`, unbekannt) → zurück zur Zahlseite dieser Bestellung. Testzahlung im
 *   Livebetrieb und abweichender Betrag oder Währung bleiben unbezahlt, mit höchstens einem Vermerk (`Bestellstand`).
 * - Das Kennzeichen steht an der Bestellung (`_cnpay_mollie`), gesetzt beim Start aus der Antwort des Portals. Ohne Kennzeichen bleibt der
 *   Stripe-Weg des Gateways unberührt.
 */
final class Mollie {
	public const META         = '_cnpay_mollie';
	private const META_HINWEIS = '_cnpay_mollie_open_notice';

	public static function hooks(): void {
		add_action( 'woocommerce_before_thankyou', array( __CLASS__, 'meldungen_drucken' ), 5 );
	}

	/**
	 * WooCommerce druckt auf der Abschlussseite keine Meldungen (in der Matrix gemessen): Ein nur gemerkter Hinweis erschiene erst auf der nächsten Seite, die
	 * Meldungen zeigt. Darum druckt das Plugin sie hier selbst — für jede Bestellung der eigenen Zahlart (Mollie und Stripe: beide Rückkehrwege
	 * merken Hinweise wie „noch nicht bestätigt“); fremde Zahlarten bleiben unberührt.
	 *
	 * @param mixed $bestell_id
	 */
	public static function meldungen_drucken( $bestell_id ): void {
		$bestellung = wc_get_order( $bestell_id );
		if ( $bestellung instanceof WC_Order && Kennung::ZAHLART === $bestellung->get_payment_method() ) {
			wc_print_notices();
		}
	}

	/**
	 * Antwort des Portals auf `POST payments/checkout-session` auswerten.
	 *
	 * @param array{status:int, body:?array, fehler?:?string} $antwort
	 * @return array{ziel:string, sitzung:?string, mollie:bool}|null `null`: nicht annehmen
	 */
	public static function start_auswerten( array $antwort ): ?array {
		$daten = $antwort['body']['data'] ?? array();
		if ( 200 !== $antwort['status'] || true !== ( $antwort['body']['success'] ?? false ) || ! is_array( $daten ) ) {
			return null;
		}
		$mollie  = 'mollie' === ( $daten['provider'] ?? null );
		$ziel    = $daten['checkout_url'] ?? $daten['redirect_url'] ?? null;
		$sitzung = $daten['session_id'] ?? null;
		if ( ! is_string( $ziel ) || 0 !== strpos( $ziel, 'https://' ) || ( ! $mollie && ! is_string( $sitzung ) ) ) {
			return null;
		}
		return array(
			'ziel'    => $ziel,
			'sitzung' => is_string( $sitzung ) ? $sitzung : null,
			'mollie'  => $mollie,
		);
	}

	public static function ist( WC_Order $bestellung ): bool {
		return '1' === (string) $bestellung->get_meta( self::META ) && Kennung::ZAHLART === $bestellung->get_payment_method();
	}

	/**
	 * Rückkehr des Kunden von Mollie.
	 *
	 * @return array{aktion:string, url?:string} `none` (nicht zuständig oder schon erledigt), `finish` (Abschlussseite bleibt),
	 *                                          `pay_page` (zurück zur Zahlseite, `url`)
	 */
	public static function rueckkehr( WC_Order $bestellung ): array {
		if ( ! self::ist( $bestellung ) || ! $bestellung->needs_payment() ) {
			return array( 'aktion' => 'none' );
		}

		if ( ! Besucherdrossel::erlaubt_rueckkehr( (int) $bestellung->get_id() ) ) {
			self::einmal_hinweisen( $bestellung ); // gedrosselt (SEC-2): kein Portal-Aufruf, die Bestätigung kommt über den Anstoß des Portals
			return array( 'aktion' => 'finish' );
		}
		$stand  = Bestellstand::fuer_bestellung( $bestellung->get_id(), false );
		$status = (string) ( $stand['erstzahlung'] ?? '' );
		$grund  = (string) ( $stand['grund'] ?? '' );

		if ( Bestellstand::BEZAHLT === $status || Bestellstand::BEREITS_BEZAHLT === $status ) {
			return array( 'aktion' => 'finish' );
		}
		if ( Bestellstand::OFFEN === $status ) {
			self::einmal_hinweisen( $bestellung );
			return array( 'aktion' => 'finish' );
		}
		if ( Bestellstand::UNBEKANNT === $status ) {
			return array( 'aktion' => 'none' );
		}
		if ( 'betrag_abweichend' === $grund || 'testzahlung_im_livebetrieb' === $grund ) {
			// Der Kunde hat gezahlt, die Bestellung bleibt offen und wird geprüft (Vermerk steht an der Bestellung): kein Rücksprung zur Kasse.
			wc_add_notice( __( 'Your payment is still being checked. We will get in touch if something is missing.', 'c-novation-pay-for-woocommerce' ), 'notice' );
			return array( 'aktion' => 'finish' );
		}

		wc_add_notice( __( 'The payment was not completed. You can try again or choose another payment method.', 'c-novation-pay-for-woocommerce' ), 'error' );
		return array( 'aktion' => 'pay_page', 'url' => $bestellung->get_checkout_payment_url() );
	}

	/** Hinweis „wird noch bestätigt“ höchstens einmal je Bestellung (Neuladen der Seite zeigt ihn nicht erneut). */
	private static function einmal_hinweisen( WC_Order $bestellung ): void {
		if ( '' !== (string) $bestellung->get_meta( self::META_HINWEIS ) ) {
			return;
		}
		$bestellung->update_meta_data( self::META_HINWEIS, gmdate( 'c' ) );
		$bestellung->save();
		wc_add_notice( __( 'Your payment is still being confirmed. As soon as it arrives, the order is updated automatically.', 'c-novation-pay-for-woocommerce' ), 'notice' );
	}
}
