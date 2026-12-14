<?php
namespace CNovationPay\WooCommerce;

use WC_Customer;
use WC_Order;
use WC_Order_Item_Shipping;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;
use WC_Product;
use WC_Tax;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Folgebestellung aus `order.created` anlegen (Spike CNP-222 AC-4) — mit den Preisen des Portals, nicht denen des Shops.
 *
 * - **Idempotent über die Tabelle „Abschluss“** (`Abschluss`, Primärschlüssel = Art + SHA-256 des Schlüssels): Wer die Zeile
 *   einträgt, legt an; wer am Schlüssel scheitert, wartet auf die Bestellung des anderen und liefert deren Nummer. Das gilt auch über mehrere
 *   PHP-Prozesse und Server (Lehre aus CNP-224 SEC-1: die Garantie liefert die Datenbank, keine Sperre im Programm). Scheitert das Anlegen,
 *   wird die Reservierung gelöscht, damit die Wiederholung anlegen kann; eine Reservierung ohne Bestellung, die älter als fünf Minuten ist
 *   (Prozess abgestürzt), wird übernommen. Zusätzlich steht der Schlüssel als Bestell-Metafeld `_cnpay_idempotency_key`.
 * - **Kunde nur über die Kunden-ID** (`customer_external_id` = WordPress-Benutzer-ID, die `customer_id` der Bestellung). E-Mail ist nie Schlüssel.
 * - **Preise aus dem Portal:** Position = Artikel, Liefermenge, fester Bruttopreis und Steuersatz der Meldung; Versand fest. Ein Betrag, der fehlt,
 *   0, negativ oder kein Zahlwert ist, ist kein Preis (FK-2). Gerechnet wird in ganzen Cent: Brutto der Zeile → Netto gerundet → Steuer = Rest,
 *   so stimmt die Summe immer auf den Cent (Lehre aus CNP-224 Grenze 1).
 * - **Summenprüfung doppelt:** vor dem Anlegen (Summe der Meldung = Positionen + Versand) und **nach dem Anlegen am Ergebnis von WooCommerce**
 *   (`get_total()`, FK-29). Abweichung → Bestellung wieder löschen, 422 `TOTAL_MISMATCH`.
 * - Bestellung nur über die WooCommerce-Schnittstellen (`wc_create_order`, CRUD): läuft mit den neuen Bestelltabellen (HPOS) und mit Beitragstabellen.
 */
final class Folgebestellung {
	public const SUMME_PASST_NICHT        = 'TOTAL_MISMATCH';
	public const VERSAND_NICHT_ABBILDBAR  = 'SHIPPING_NOT_MAPPABLE';
	public const SATZ_UNGUELTIG           = 'TAX_RATE_INVALID';
	public const MENGE_UNGUELTIG          = 'DELIVERY_QUANTITY_INVALID';
	public const PRODUKT_NICHT_LIEFERBAR  = 'PRODUCT_NOT_AVAILABLE';
	public const KUNDE_UNBEKANNT          = 'CUSTOMER_NOT_FOUND';

	public const SCHLUESSEL_MAX = 191;
	private const WARTEN        = 60;
	private const VERWAIST      = 300;
	private const CENT_MAX      = 10000000000000; // 100 Mrd. Euro: darüber ist es kein Betrag, den wir abbilden

	/**
	 * @param array<string,mixed> $daten `data` aus der Portal-Meldung
	 * @return array{bestellnummer:?string, fehler:?string}
	 */
	public static function anlegen( array $daten ): array {
		$auftrag   = is_array( $daten['order'] ?? null ) ? $daten['order'] : array();
		$schluessel = $auftrag['idempotency_key'] ?? null;
		if ( ! is_string( $schluessel ) || '' === trim( $schluessel ) || strlen( $schluessel ) > self::SCHLUESSEL_MAX ) {
			throw new \InvalidArgumentException( 'idempotency_key missing or too long' );
		}
		$hash  = hash( 'sha256', $schluessel );
		$frist = time() + self::WARTEN;

		while ( true ) {
			$vorhanden = self::nach_schluessel( $hash, $schluessel );
			if ( $vorhanden instanceof WC_Order ) {
				self::abschliessen( $vorhanden->get_id(), $auftrag, $schluessel );
				return array( 'bestellnummer' => (string) $vorhanden->get_order_number(), 'fehler' => null );
			}
			if ( self::reservieren( $hash ) ) {
				$angelegt = false;
				try {
					return self::anlegen_reserviert( $daten, $schluessel, $hash, $angelegt );
				} finally {
					if ( ! $angelegt ) {
						self::freigeben( $hash ); // nichts angelegt (abgelehnt oder Ausnahme): die Wiederholung darf anlegen
					}
				}
			}
			self::verwaiste_freigeben( $hash );
			if ( time() > $frist ) {
				throw new \RuntimeException( 'Reservation of the follow-up order stayed occupied' );
			}
			usleep( 250000 );
		}
	}

	// ------------------------------------------------------------------ Reservierung

	private static function reservieren( string $hash ): bool {
		return Abschluss::reservieren( Abschluss::ART_FOLGEBESTELLUNG, $hash );
	}

	private static function freigeben( string $hash ): void {
		Abschluss::freigeben( Abschluss::ART_FOLGEBESTELLUNG, $hash );
	}

	private static function verwaiste_freigeben( string $hash ): void {
		Abschluss::verwaiste_freigeben( Abschluss::ART_FOLGEBESTELLUNG, $hash );
	}

	private static function nach_schluessel( string $hash, string $schluessel ): ?WC_Order {
		$zeile = Abschluss::zeile( Abschluss::ART_FOLGEBESTELLUNG, $hash );
		$id    = null !== $zeile ? (int) $zeile->order_id : 0;
		if ( $id > 0 && ( $bestellung = wc_get_order( $id ) ) instanceof WC_Order ) {
			return $bestellung;
		}
		// BUG-222-3: Solange die Reservierung ohne Bestell-ID steht, baut ein anderer Prozess die Bestellung noch. `calculate_totals()` speichert
		// sie schon zwischendurch, mit Metafeld, aber Positionen ohne Werte; wer sie jetzt lädt und abschließt, schreibt Artikel 0 / Menge 0 zurück
		// (gemessen auf A: 7 von 20 Durchgängen). Also warten — die Bestell-ID steht erst nach dem letzten `save()`.
		if ( null !== $zeile ) {
			return null;
		}
		// Reservierung weg (Prozess abgestürzt zwischen Anlegen und Eintragen der Bestell-ID, nach fünf Minuten freigegeben): die Bestellung trägt
		// den Schlüssel selbst.
		$treffer = wc_get_orders( array( 'limit' => 1, 'type' => 'shop_order', 'status' => 'any', 'meta_key' => '_cnpay_idempotency_key', 'meta_value' => $schluessel, 'return' => 'objects' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return isset( $treffer[0] ) && $treffer[0] instanceof WC_Order ? $treffer[0] : null;
	}

	// ------------------------------------------------------------------ Anlegen

	/**
	 * @param array<string,mixed> $daten
	 * @return array{bestellnummer:?string, fehler:?string}
	 */
	private static function anlegen_reserviert( array $daten, string $schluessel, string $hash, bool &$angelegt ): array {
		$auftrag = is_array( $daten['order'] ?? null ) ? $daten['order'] : array();
		$abo     = is_array( $daten['subscription'] ?? null ) ? $daten['subscription'] : array();

		// Alles Prüfbare, bevor irgendetwas geschrieben wird.
		$meldung = self::meldung_lesen( $auftrag );
		if ( is_string( $meldung ) ) {
			return self::abgelehnt( $meldung, $auftrag );
		}
		$kunden_id = $abo['customer_external_id'] ?? null;
		$nutzer    = is_string( $kunden_id ) && 1 === preg_match( '/^[1-9][0-9]{0,9}$/', $kunden_id ) ? get_userdata( (int) $kunden_id ) : false;
		if ( ! $nutzer instanceof WP_User ) {
			return self::abgelehnt( self::KUNDE_UNBEKANNT, $auftrag );
		}

		$produkte = array();
		foreach ( $meldung['positionen'] as $position ) {
			$produkt = wc_get_product( $position['produkt'] );
			if ( ! $produkt instanceof WC_Product || 'publish' !== $produkt->get_status() || ! $produkt->is_purchasable() || ! $produkt->is_in_stock()
				|| ( $produkt->managing_stock() && ! $produkt->backorders_allowed() && (float) $produkt->get_stock_quantity() < $position['menge'] ) ) {
				return self::abgelehnt( self::PRODUKT_NICHT_LIEFERBAR, $auftrag );
			}
			$produkte[] = $produkt;
		}

		$bestellung = wc_create_order( array( 'customer_id' => $nutzer->ID, 'status' => 'pending', 'created_via' => 'cnpay_folgebestellung' ) );
		if ( ! $bestellung instanceof WC_Order ) {
			throw new \RuntimeException( 'wc_create_order failed' );
		}
		$angelegt = true; // ab hier steht eine Bestellung; Aufräumen übernimmt der Fehlerzweig unten
		try {
			$kunde = new WC_Customer( $nutzer->ID );
			$bestellung->set_address( $kunde->get_billing(), 'billing' );
			$bestellung->set_address( $kunde->get_shipping(), 'shipping' );
			$bestellung->set_currency( 'EUR' );
			$bestellung->set_prices_include_tax( true );
			$bestellung->set_payment_method( Gateway::ID );
			$bestellung->set_payment_method_title( 'c-novation pay' );
			$bestellung->update_meta_data( '_cnpay_idempotency_key', $schluessel );
			$bestellung->update_meta_data( '_cnpay_portal_order_id', (string) ( $auftrag['id'] ?? '' ) );
			$bestellung->update_meta_data( '_cnpay_portal_total_gross', (string) ( $auftrag['total_gross'] ?? '' ) );

			$steuern = array(); // Satz (Text) => [rate_id, steuer_cent, versandsteuer_cent]
			foreach ( $meldung['positionen'] as $i => $position ) {
				$brutto = $position['preis'] * $position['menge'];
				$netto  = (int) round( $brutto / ( 1 + $position['satz'] / 100 ) );
				$steuer = $brutto - $netto;
				$rid    = self::steuer_kennung( $position['satz'] );
				$posten = new WC_Order_Item_Product();
				$posten->set_product( $produkte[ $i ] );
				$posten->set_quantity( $position['menge'] );
				$posten->set_subtotal( self::euro( $netto ) );
				$posten->set_total( self::euro( $netto ) );
				$posten->set_subtotal_tax( self::euro( $steuer ) );
				$posten->set_total_tax( self::euro( $steuer ) );
				$posten->set_taxes( array( 'subtotal' => array( $rid => self::euro( $steuer ) ), 'total' => array( $rid => self::euro( $steuer ) ) ) );
				$bestellung->add_item( $posten );
				self::steuer_sammeln( $steuern, $position['satz'], $rid, $steuer, 0 );
			}
			if ( $meldung['versand'] > 0 ) {
				$vnetto  = (int) round( $meldung['versand'] / ( 1 + $meldung['versandSatz'] / 100 ) );
				$vsteuer = $meldung['versand'] - $vnetto;
				$rid     = self::steuer_kennung( $meldung['versandSatz'] );
				$lieferung = new WC_Order_Item_Shipping();
				$lieferung->set_method_title( __( 'Shipping', 'c-novation-pay-for-woocommerce' ) );
				$lieferung->set_method_id( 'cnpay_folgebestellung' );
				$lieferung->set_total( self::euro( $vnetto ) );
				$lieferung->set_taxes( array( 'total' => array( $rid => self::euro( $vsteuer ) ) ) );
				$bestellung->add_item( $lieferung );
				self::steuer_sammeln( $steuern, $meldung['versandSatz'], $rid, 0, $vsteuer );
			}
			foreach ( $steuern as $satz => $zeile ) {
				$posten = new WC_Order_Item_Tax();
				$posten->set_rate_id( $zeile[0] );
				$posten->set_label( __( 'VAT', 'c-novation-pay-for-woocommerce' ) );
				$posten->set_rate_code( 'CNP-' . $satz );
				$posten->set_compound( false );
				$posten->set_tax_total( self::euro( $zeile[1] ) );
				$posten->set_shipping_tax_total( self::euro( $zeile[2] ) );
				$posten->set_rate_percent( (float) $satz );
				$bestellung->add_item( $posten );
			}
			// Ohne Steuerberechnung des Shops: Sätze und Beträge stehen schon an den Positionen, `calculate_taxes()` würde sie überschreiben.
			// Gemessen (WooCommerce 11.3.1 und 10.9.4): `calculate_totals( false )` liest die Steuerzeilen NICHT, sondern die Felder `cart_tax` und
			// `shipping_tax` — ohne sie kommt die Nettosumme heraus (24,12 statt 28,70). Deshalb hier ausdrücklich setzen.
			$bestellung->set_cart_tax( self::euro( array_sum( array_column( $steuern, 1 ) ) ) );
			$bestellung->set_shipping_tax( self::euro( array_sum( array_column( $steuern, 2 ) ) ) );
			$bestellung->calculate_totals( false );

			// Prüfung am Ergebnis von WooCommerce (FK-29), nicht an der eigenen Rechnung.
			if ( (int) round( (float) $bestellung->get_total() * 100 ) !== $meldung['summe'] ) {
				$bestellung->delete( true );
				$angelegt = false;
				return self::abgelehnt( self::SUMME_PASST_NICHT, $auftrag );
			}
			$bestellung->save();
		} catch ( \Throwable $e ) {
			$bestellung->delete( true ); // halb gebaute Bestellung nicht liegen lassen; das Portal wiederholt (Serverfehler)
			$angelegt = false;
			wc_get_logger()->error( 'Follow-up order not created: ' . get_class( $e ), array( 'source' => Kennung::SLUG ) );
			throw $e;
		}

		// Bestell-ID an die Reservierung (Auskunft; die Suche läuft zusätzlich über das Metafeld).
		Abschluss::bestell_id_setzen( Abschluss::ART_FOLGEBESTELLUNG, $hash, $bestellung->get_id() );
		self::abschliessen( $bestellung->get_id(), $auftrag, $schluessel );
		$bestellung = wc_get_order( $bestellung->get_id() );

		return array( 'bestellnummer' => $bestellung instanceof WC_Order ? (string) $bestellung->get_order_number() : null, 'fehler' => null );
	}

	/**
	 * Zahlung sofort als bezahlt markieren (die Folgezahlung hat das Portal schon eingezogen). Idempotent: Es schließt nur ab, wer den Vermerk
	 * die Beanspruchung der Tabelle „Abschluss“ per bedingtem Update als Erster setzt.
	 *
	 * BUG-222-2: Der Status allein trägt nicht — `wc_get_order()` liefert im selben Prozess das vorher geladene Objekt (Bestell-Cache, mit und ohne HPOS),
	 * es meldete weiter „pending“, und `payment_complete` lief bis zu sechsmal (Mails, Lagerabgang). Entschieden wird in der Datenbank.
	 */
	private static function abschliessen( int $bestell_id, array $auftrag, string $schluessel ): void {
		$hash = hash( 'sha256', $schluessel );
		if ( ! Abschluss::beanspruchen( Abschluss::ART_FOLGEBESTELLUNG, $hash ) ) {
			return; // schon abgeschlossen: kein zweites payment_complete
		}
		try {
			$bestellung = wc_get_order( $bestell_id );
			if ( $bestellung instanceof WC_Order && $bestellung->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
				$erfolg = $bestellung->payment_complete( 'cnp-' . mb_substr( preg_replace( '/[^0-9A-Za-z_-]/', '', (string) ( $auftrag['id'] ?? '' ) ), 0, 40 ) );
				if ( false === $erfolg ) {
					// NEU-1: WooCommerce fängt Exceptions selbst und liefert false — als Fehlschlag behandeln, damit das Portal wiederholt.
					throw new \RuntimeException( 'payment_complete returned false' );
				}
			}
		} catch ( \Throwable $e ) {
			// Abschluss gescheitert: Vermerk zurücknehmen, damit die Wiederholung des Portals abschließen kann (FK-AP-32).
			Abschluss::zuruecksetzen( Abschluss::ART_FOLGEBESTELLUNG, $hash );
			throw $e;
		}
		Abschluss::abschliessen( Abschluss::ART_FOLGEBESTELLUNG, $hash ); // QA231-1: erst nach getaner Arbeit; vorher ist die Beanspruchung nach fünf Minuten übernehmbar
	}

	// ------------------------------------------------------------------ Meldung lesen (rein, ohne WooCommerce)

	/**
	 * @param array<string,mixed> $auftrag
	 * @return array{positionen: list<array{produkt:int,menge:int,preis:int,satz:float}>, versand:int, versandSatz:?float, summe:int}|string Kennwort bei Ablehnung
	 */
	public static function meldung_lesen( array $auftrag ) {
		$zeilen = is_array( $auftrag['items'] ?? null ) ? $auftrag['items'] : array();
		if ( array() === $zeilen ) {
			return self::MENGE_UNGUELTIG;
		}
		$positionen = array();
		foreach ( $zeilen as $zeile ) {
			if ( ! is_array( $zeile ) ) {
				return self::MENGE_UNGUELTIG;
			}
			$produkt = self::ganzzahl( $zeile['product_external_id'] ?? null );
			$menge   = self::ganzzahl( $zeile['delivery_quantity'] ?? null );
			// Liefermenge = Abo-Menge (Lieferzeitraum gibt es noch nicht). Eine fehlende Menge ist keine Freigabe (FK-2).
			if ( null === $produkt || $produkt < 1 || null === $menge || $menge < 1 || self::ganzzahl( $zeile['quantity'] ?? null ) !== $menge ) {
				return self::MENGE_UNGUELTIG;
			}
			$preis = self::cent( $zeile['price_gross'] ?? null );
			$satz  = self::satz( $zeile['tax_rate'] ?? null );
			if ( null === $preis || $preis <= 0 || null === $satz ) {
				return self::SATZ_UNGUELTIG;
			}
			$positionen[] = array( 'produkt' => $produkt, 'menge' => $menge, 'preis' => $preis, 'satz' => $satz );
		}

		// Versand: fehlt oder 0 → versandkostenfrei. Unlesbar oder negativ → nicht abbildbar. Der Satz fehlt nie bei Versand > 0.
		$versand     = 0;
		$versandSatz = null;
		if ( null !== ( $auftrag['shipping_gross'] ?? null ) ) {
			$versand = self::cent( $auftrag['shipping_gross'] );
			if ( null === $versand || $versand < 0 ) {
				return self::VERSAND_NICHT_ABBILDBAR;
			}
		}
		if ( $versand > 0 ) {
			$versandSatz = self::satz( $auftrag['shipping_tax_rate'] ?? null );
			if ( null === $versandSatz ) {
				return self::VERSAND_NICHT_ABBILDBAR;
			}
		}

		$summe = self::cent( $auftrag['total_gross'] ?? null );
		if ( null === $summe || $summe <= 0 ) {
			return self::SUMME_PASST_NICHT;
		}
		// Summe vor dem Anlegen: Positionen + Versand = total_gross, auf den Cent. Sonst nichts anlegen.
		$rechnung = $versand;
		foreach ( $positionen as $p ) {
			$rechnung += $p['preis'] * $p['menge'];
		}
		if ( $rechnung !== $summe ) {
			return self::SUMME_PASST_NICHT;
		}
		return array( 'positionen' => $positionen, 'versand' => $versand, 'versandSatz' => $versandSatz, 'summe' => $summe );
	}

	/** Ein Betrag mit höchstens zwei Nachkommastellen als ganze Cent; alles andere (auch Text wie „abc") → null. */
	private static function cent( $wert ): ?int {
		$cent = null;
		if ( is_string( $wert ) && 1 === preg_match( '/^-?\d+(\.\d{1,2})?$/', trim( $wert ) ) ) {
			$cent = round( (float) trim( $wert ) * 100 );
		} elseif ( is_int( $wert ) ) {
			$cent = (float) $wert * 100;
		} elseif ( is_float( $wert ) && is_finite( $wert ) && abs( $wert * 100 - round( $wert * 100 ) ) < 0.0001 ) {
			$cent = round( $wert * 100 );
		}
		return null !== $cent && abs( $cent ) <= self::CENT_MAX ? (int) $cent : null;
	}

	private static function satz( $wert ): ?float {
		if ( ! is_int( $wert ) && ! is_float( $wert ) && ! ( is_string( $wert ) && 1 === preg_match( '/^\d+(\.\d{1,3})?$/', trim( $wert ) ) ) ) {
			return null;
		}
		$satz = (float) $wert;
		return is_finite( $satz ) && $satz >= 0 && $satz <= 100 ? $satz : null;
	}

	private static function ganzzahl( $wert ): ?int {
		if ( is_int( $wert ) ) {
			return $wert;
		}
		if ( is_string( $wert ) && 1 === preg_match( '/^\d{1,9}$/', $wert ) ) {
			return (int) $wert;
		}
		return is_float( $wert ) && floor( $wert ) === $wert && abs( $wert ) < 1e9 ? (int) $wert : null;
	}

	// ------------------------------------------------------------------ Hilfen

	/** Ganze Cent als Betrag mit zwei Nachkommastellen (Text, damit keine Gleitkomma-Reste entstehen). */
	private static function euro( int $cent ): string {
		return number_format( $cent / 100, 2, '.', '' );
	}

	/** Kennung der Steuerzeile: die Zeile der Steuertabelle mit diesem Satz (Standardklasse), sonst eine feste, nie vergebene Zahl je Satz. */
	private static function steuer_kennung( float $satz ): int {
		foreach ( WC_Tax::get_rates_for_tax_class( '' ) as $zeile ) {
			if ( abs( (float) $zeile->tax_rate - $satz ) < 0.001 ) {
				return (int) $zeile->tax_rate_id;
			}
		}
		return 900000000 + (int) round( $satz * 100 );
	}

	/** @param array<string,array{0:int,1:int,2:int}> $steuern */
	private static function steuer_sammeln( array &$steuern, float $satz, int $rid, int $steuer, int $versandsteuer ): void {
		$schluessel = rtrim( rtrim( number_format( $satz, 3, '.', '' ), '0' ), '.' );
		$steuern[ $schluessel ]     = $steuern[ $schluessel ] ?? array( $rid, 0, 0 );
		$steuern[ $schluessel ][1] += $steuer;
		$steuern[ $schluessel ][2] += $versandsteuer;
	}

	/**
	 * @param array<string,mixed> $auftrag
	 * @return array{bestellnummer:null, fehler:string}
	 */
	private static function abgelehnt( string $kennwort, array $auftrag ): array {
		// Nur Portal-Bestellnummer und Kennwort — keine Kundendaten.
		wc_get_logger()->warning(
			'Follow-up order rejected: ' . $kennwort . ' (portal order ' . mb_substr( (string) preg_replace( '/[^0-9A-Za-z_-]/', '', (string) ( $auftrag['id'] ?? '' ) ), 0, 40 ) . ')',
			array( 'source' => Kennung::SLUG )
		);
		return array( 'bestellnummer' => null, 'fehler' => $kennwort );
	}
}
