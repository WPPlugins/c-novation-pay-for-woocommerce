<?php
namespace CNovationPay\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Darf die Erstzahlung einer Bestellung als bezahlt gelten, und wenn ja: genau einmal setzen (AC-231a-4). Wie Shopware (`Bestellstand`, CNP-227)
 * und JTL (CNP-212).
 *
 * - Eine Stelle für beide Wege: Rückkehr des Kunden (`Gateway::rueckkehr`) und Anstoß des Portals (`payment.initial_paid`, `Webhook`). Der Anstoß
 *   ist **kein Beleg**: Gefragt wird immer das Portal (`GET payments/order/{id}`). Bezahlt nur bei einer bezahlten Zahlung für genau diese
 *   Bestellung über genau die Bestellsumme in derselben Währung (FK-2).
 * - Genau einmal über die Tabelle „Abschluss“ (bedingtes Update, die Datenbank entscheidet; Lehre BUG-222-2). Scheitert `payment_complete`, wird
 *   die Beanspruchung zurückgenommen (FK-AP-32); bricht der Prozess hart ab, wird sie nach fünf Minuten übernommen (QA231-1).
 * - Testzahlung ist kein Geld (BUG-227-1): bezahlt nur, wenn das Portal den Händler ausdrücklich im Testmodus meldet.
 * - Abweichung und Testzahlung bekommen höchstens einmal je Bestellung eine Notiz (sichtbar in der Bestellung) und ein Metafeld.
 *
 * Antwortvertrag an das Portal (`ErstzahlungAnShopMelden`): `erstzahlung` = bezahlt | bereits_bezahlt | offen | gescheitert | unbekannt; bei
 * Abweichung additiv `grund`, `erwartet_cent`, `erhalten_cent`.
 */
final class Bestellstand {
	public const BEZAHLT         = 'bezahlt';
	public const BEREITS_BEZAHLT = 'bereits_bezahlt';
	public const OFFEN           = 'offen';
	public const GESCHEITERT     = 'gescheitert';
	public const UNBEKANNT       = 'unbekannt';

	private const META_ABWEICHUNG  = '_cnpay_payment_mismatch';
	private const META_TESTZAHLUNG = '_cnpay_test_payment';

	/**
	 * Anstoß des Portals für eine Bestellung.
	 *
	 * @param mixed $bestell_id `initial_order_id` aus `payment.initial_paid` (bei WooCommerce eine Ganzzahl)
	 * @param bool  $wiederholen `false` auf dem Rückkehrweg des Kunden (SEC-2): keine zweite Portal-Abfrage je Seitenaufruf
	 * @return array<string, string|int>
	 */
	public static function fuer_bestellung( $bestell_id, bool $wiederholen = true ): array {
		$id = is_int( $bestell_id ) || ( is_string( $bestell_id ) && ctype_digit( $bestell_id ) ) ? (int) $bestell_id : 0;
		$bestellung = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $bestellung instanceof WC_Order ) {
			return array( 'erstzahlung' => self::UNBEKANNT );
		}
		if ( Kennung::ZAHLART !== $bestellung->get_payment_method() ) {
			return array( 'erstzahlung' => self::GESCHEITERT );
		}
		if ( $bestellung->is_paid() ) {
			return array( 'erstzahlung' => self::BEREITS_BEZAHLT );
		}
		if ( in_array( $bestellung->get_status(), array( 'cancelled', 'refunded', 'trash' ), true ) ) {
			return array( 'erstzahlung' => self::GESCHEITERT );
		}

		$antwort = Portal::bestellstand( (string) $bestellung->get_id(), $wiederholen );
		if ( 200 !== $antwort['status'] && 404 !== $antwort['status'] ) {
			// Nur 404 (Bestellung im Portal unbekannt) ist endgültig. Jede andere Nicht-200-Antwort — Netz, 429, 5xx, aber auch 401/403/408 eines
			// Proxys — ist vorübergehend: „offen“, damit das Portal weiter fragt; „gescheitert“ beendete seine Meldung für immer (Codex-Nachprüfung b).
			return array( 'erstzahlung' => self::OFFEN );
		}
		$erwartet = self::cent( $bestellung->get_total() );
		$daten    = 200 === $antwort['status'] && is_array( $antwort['body']['data'] ?? null ) ? $antwort['body']['data'] : null;
		$zahlung  = is_array( $daten['payment'] ?? null ) ? $daten['payment'] : null;
		if ( null === $daten || (string) ( $daten['order_id'] ?? '' ) !== (string) $bestellung->get_id() ) {
			return array( 'erstzahlung' => self::GESCHEITERT ); // 404 oder fremde Bestellung
		}
		if ( null === $zahlung ) {
			self::vermerken( $bestellung, self::META_ABWEICHUNG, sprintf( /* translators: %s: expected amount */ __( 'c-novation pay: The portal reports no payment for this order (expected %s).', 'c-novation-pay-for-woocommerce' ), self::betrag( $erwartet, $bestellung->get_currency() ) ) );
			return array( 'erstzahlung' => self::GESCHEITERT, 'grund' => 'keine_zahlung', 'erwartet_cent' => $erwartet, 'erhalten_cent' => 0 );
		}

		$ergebnis = (string) ( $zahlung['outcome'] ?? '' );
		if ( 'open' === $ergebnis ) {
			return array( 'erstzahlung' => self::OFFEN );
		}
		if ( 'paid' !== $ergebnis ) {
			return array( 'erstzahlung' => self::GESCHEITERT );
		}

		$erhalten = is_numeric( $zahlung['amount'] ?? null ) ? self::cent( (float) $zahlung['amount'] ) : -1;
		$abweichung = self::abgleichen(
			$bestellung,
			$erhalten,
			(string) ( $zahlung['currency'] ?? '' ),
			true === ( $zahlung['test_mode'] ?? $daten['test_mode'] ?? false ),
			is_bool( $daten['merchant_test_mode'] ?? null ) ? $daten['merchant_test_mode'] : null
		);
		if ( null !== $abweichung ) {
			return $abweichung;
		}

		return array( 'erstzahlung' => self::bezahlt_setzen( $bestellung, 'payment-' . (string) ( $zahlung['id'] ?? '' ) ) );
	}

	/**
	 * Der eine Abgleich für beide Wege (Anstoß und Rückkehr, QA231-7, FK-8): Betrag auf den Cent, Währung und Testzahlung. Bei einer Abweichung
	 * bekommt die Bestellung höchstens einmal eine Notiz, die Bestellung bleibt unbezahlt.
	 *
	 * @param int       $erhalten_cent  vom Portal gemeldeter Betrag in Cent (`-1` = nicht lesbar)
	 * @param string    $waehrung       vom Portal gemeldete Währung; leer = nicht gemeldet, das zählt als Abweichung (Abwesenheit ist keine Freigabe)
	 * @param bool      $test_zahlung   meldet das Portal die Zahlung als Testzahlung?
	 * @param bool|null $haendler_test  meldet das Portal den Händler im Testmodus? `null` = unbekannt, zählt wie „nein“
	 * @return array<string, string|int>|null `null`, wenn alles passt; sonst die Antwort an das Portal (`gescheitert` mit Grund)
	 */
	public static function abgleichen( WC_Order $bestellung, int $erhalten_cent, string $waehrung, bool $test_zahlung, ?bool $haendler_test ): ?array {
		$erwartet = self::cent( $bestellung->get_total() );
		$waehrung = strtoupper( $waehrung );
		if ( $erhalten_cent !== $erwartet || $waehrung !== strtoupper( $bestellung->get_currency() ) ) {
			self::vermerken( $bestellung, self::META_ABWEICHUNG, sprintf( /* translators: 1: expected amount, 2: received amount */ __( 'c-novation pay: The payment does not match the order (expected %1$s, received %2$s). The order stays unpaid. Please check.', 'c-novation-pay-for-woocommerce' ), self::betrag( $erwartet, $bestellung->get_currency() ), self::betrag( max( 0, $erhalten_cent ), '' !== $waehrung ? $waehrung : $bestellung->get_currency() ) ) );
			return array( 'erstzahlung' => self::GESCHEITERT, 'grund' => 'betrag_abweichend', 'erwartet_cent' => $erwartet, 'erhalten_cent' => max( 0, $erhalten_cent ) );
		}
		if ( $test_zahlung && true !== $haendler_test ) {
			self::vermerken( $bestellung, self::META_TESTZAHLUNG, __( 'c-novation pay: This was a test payment while the shop is in live mode. The order stays unpaid.', 'c-novation-pay-for-woocommerce' ) );
			return array( 'erstzahlung' => self::GESCHEITERT, 'grund' => 'testzahlung_im_livebetrieb' );
		}
		return null;
	}

	/**
	 * Bestellung genau einmal auf bezahlt setzen — für Rückkehr und Anstoß. `bereits_bezahlt`, wenn ein anderer Weg schneller war und fertig ist; `offen`, wenn er noch arbeitet.
	 */
	public static function bezahlt_setzen( WC_Order $bestellung, string $beleg ): string {
		if ( $bestellung->is_paid() ) {
			return self::BEREITS_BEZAHLT;
		}
		$hash = hash( 'sha256', 'erstzahlung|' . $bestellung->get_id() );
		if ( ! Abschluss::beanspruchen( Abschluss::ART_ERSTZAHLUNG, $hash ) ) {
			// Verloren heißt nicht „fertig“ (SEC-1): Nur eine abgeschlossene Zeile ist erledigt. Ist sie nur beansprucht, arbeitet der andere Weg noch,
			// und scheitert er, braucht es die Wiederholung des Portals (`offen`) — „bereits_bezahlt“ beendet dessen Meldung für immer.
			$zeile = Abschluss::zeile( Abschluss::ART_ERSTZAHLUNG, $hash );
			return null !== $zeile && null !== $zeile->abgeschlossen_at ? self::BEREITS_BEZAHLT : self::OFFEN;
		}
		try {
			$erfolg = $bestellung->payment_complete( $beleg );
		} catch ( \Throwable $e ) {
			Abschluss::zuruecksetzen( Abschluss::ART_ERSTZAHLUNG, $hash );
			throw $e;
		}
		if ( false === $erfolg ) {
			// NEU-1: WooCommerce fängt Exceptions in payment_complete selbst und liefert false. Das ist kein Erfolg: zurücknehmen und „offen“
			// melden, damit die Wiederholung des Portals erneut abschließt (FK-AP-32, FK-AP-93).
			Abschluss::zuruecksetzen( Abschluss::ART_ERSTZAHLUNG, $hash );
			return self::OFFEN;
		}
		// Erst jetzt „abgeschlossen“ (QA231-1). Bricht der Prozess davor hart ab, ist die Beanspruchung nach fünf Minuten wieder übernehmbar.
		Abschluss::bestell_id_setzen( Abschluss::ART_ERSTZAHLUNG, $hash, (int) $bestellung->get_id() );
		Abschluss::abschliessen( Abschluss::ART_ERSTZAHLUNG, $hash );
		return self::BEZAHLT;
	}

	private static function cent( float $betrag ): int {
		return (int) round( $betrag * 100 );
	}

	/** Betrag für eine Notiz in der Schreibweise des Shops (Dezimalzeichen, Symbol, Stelle), mit der Währung des Betrags — nicht von Hand zusammengesetzt (QA231-9). */
	private static function betrag( int $cent, string $waehrung ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $cent / 100, array( 'currency' => $waehrung ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Notiz und Metafeld höchstens einmal je Bestellung und Art. */
	private static function vermerken( WC_Order $bestellung, string $meta, string $text ): void {
		if ( '' !== (string) $bestellung->get_meta( $meta ) ) {
			return;
		}
		$bestellung->update_meta_data( $meta, gmdate( 'c' ) );
		$bestellung->add_order_note( $text );
		$bestellung->save();
	}
}
