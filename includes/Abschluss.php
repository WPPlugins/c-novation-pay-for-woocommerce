<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Tabelle „Abschluss“: eine Zeile je Schlüssel und Art (Folgebestellung, Erstzahlung). Sie ist der Doppelschutz für gleichzeitige und
 * wiederholte Meldungen des Portals.
 *
 * - **Reservieren** (`INSERT`, Primärschlüssel Art + Hash): Wer die Zeile einträgt, legt an; wer am Schlüssel scheitert, wartet auf das Ergebnis
 *   des anderen.
 * - **Beanspruchen genau einmal** (`beanspruchen`): bedingtes Update auf `abgeschlossen_at IS NULL` und „nicht beansprucht oder Beanspruchung verwaist“.
 *   Nur wer genau eine Zeile ändert, schließt ab. Das entscheidet die Datenbank, keine Sperre im Programm und kein Status, den ein Objekt-Cache
 *   veraltet zeigen könnte (BUG-222-2).
 * - **Abschließen** (`abschliessen`) erst, wenn die Arbeit getan ist. Beanspruchung und Abschluss sind getrennt (QA231-1): Bricht der Prozess dazwischen
 *   hart ab (Zeitlimit, Speicher, Neustart), bleibt die Zeile „beansprucht, nicht abgeschlossen“ und ist nach fünf Minuten wieder übernehmbar —
 *   sonst bliebe die Bestellung für immer unbezahlt.
 * - **Zurücksetzen** bei einem Fehler, damit die Wiederholung des Portals sofort abschließen kann (FK-AP-32).
 * - **Aufräumen** nach 90 Tagen (täglich im Hintergrund).
 */
final class Abschluss {
	public const ART_FOLGEBESTELLUNG = 'folgebestellung';
	public const ART_ERSTZAHLUNG     = 'erstzahlung';

	private const AUFBEWAHRUNG_TAGE = 90;
	private const VERWAIST_SEKUNDEN = 300;

	public static function tabelle(): string {
		global $wpdb;
		return Kennung::tabelle( 'abschluss', $wpdb->prefix );
	}

	/** Anweisung für `dbDelta` (Aktivierung und Update). Jede Spalte in einer eigenen Zeile, zwei Leerzeichen nach `PRIMARY KEY`. */
	public static function schema(): string {
		global $wpdb;
		$zeichen = $wpdb->get_charset_collate();
		return 'CREATE TABLE ' . self::tabelle() . " (
				art VARCHAR(20) NOT NULL,
				schluessel_hash CHAR(64) NOT NULL,
				order_id BIGINT UNSIGNED NULL,
				angelegt_at DATETIME NOT NULL,
				beansprucht_at DATETIME NULL,
				abgeschlossen_at DATETIME NULL,
				KEY angelegt_at (angelegt_at),
				PRIMARY KEY  (art,schluessel_hash)
			) " . $zeichen . ';'; // raw-sql-ok: Tabellenname aus $wpdb->prefix + fester Name (Bezeichner, nicht bindbar); dbDelta nimmt keine Platzhalter
	}

	/** Zeile eintragen. `false`, wenn es sie schon gibt (eindeutiger Schlüssel). */
	public static function reservieren( string $art, string $hash ): bool {
		global $wpdb;
		$alt = $wpdb->suppress_errors( true );
		$ok  = $wpdb->insert(
			self::tabelle(),
			array(
				'art'             => $art,
				'schluessel_hash' => $hash,
				'angelegt_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $alt );
		return false !== $ok && 1 === (int) $ok;
	}

	/** @return object{order_id: ?string, abgeschlossen_at: ?string}|null */
	public static function zeile( string $art, string $hash ): ?object {
		global $wpdb;
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT order_id, abgeschlossen_at FROM %i WHERE art = %s AND schluessel_hash = %s', self::tabelle(), $art, $hash ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
		return is_object( $zeile ) ? $zeile : null;
	}

	public static function bestell_id_setzen( string $art, string $hash, int $bestell_id ): void {
		global $wpdb;
		$wpdb->update( self::tabelle(), array( 'order_id' => $bestell_id ), array( 'art' => $art, 'schluessel_hash' => $hash ), array( '%d' ), array( '%s', '%s' ) );
	}

	/** Reservierung ohne Bestellung zurücknehmen (nichts angelegt): Die Wiederholung darf anlegen. */
	public static function freigeben( string $art, string $hash ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE art = %s AND schluessel_hash = %s AND order_id IS NULL', self::tabelle(), $art, $hash ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/** Reservierung ohne Bestellung, älter als fünf Minuten (Prozess abgestürzt): übernehmen. */
	public static function verwaiste_freigeben( string $art, string $hash ): void {
		global $wpdb;
		$grenze = gmdate( 'Y-m-d H:i:s', time() - self::VERWAIST_SEKUNDEN );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE art = %s AND schluessel_hash = %s AND order_id IS NULL AND angelegt_at < %s', self::tabelle(), $art, $hash, $grenze ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/**
	 * Abschluss für sich beanspruchen. Wahr nur für den, der die Beanspruchung als Erster setzt; wer falsch bekommt, schließt nicht ab.
	 * Übernehmbar ist auch eine Beanspruchung, die seit mehr als fünf Minuten ohne Abschluss steht (der Prozess ist abgebrochen). Eine frische gehört
	 * einem parallelen Aufruf, der gerade arbeitet.
	 * Gibt es noch keine Zeile (Reservierung nach fünf Minuten übernommen, Bestellung trägt den Schlüssel aber noch), legt dieser Aufruf sie an: Auch dann
	 * entscheidet die Datenbank.
	 */
	public static function beanspruchen( string $art, string $hash ): bool {
		global $wpdb;
		$tabelle = self::tabelle();
		if ( null === self::zeile( $art, $hash ) ) {
			self::reservieren( $art, $hash ); // scheitert es an einem gleichzeitigen Anlegen, gilt dessen Zeile
		}
		$jetzt     = gmdate( 'Y-m-d H:i:s' );
		$grenze    = gmdate( 'Y-m-d H:i:s', time() - self::VERWAIST_SEKUNDEN );
		$geaendert = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET beansprucht_at = %s WHERE art = %s AND schluessel_hash = %s AND abgeschlossen_at IS NULL AND ( beansprucht_at IS NULL OR beansprucht_at < %s )', $tabelle, $jetzt, $art, $hash, $grenze ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
		return 1 === $geaendert;
	}

	/** Die Arbeit ist getan (z. B. `payment_complete` lief): ab jetzt übernimmt niemand mehr, auch nach Jahren nicht. */
	public static function abschliessen( string $art, string $hash ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET abgeschlossen_at = %s WHERE art = %s AND schluessel_hash = %s AND abgeschlossen_at IS NULL', self::tabelle(), gmdate( 'Y-m-d H:i:s' ), $art, $hash ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/** Beanspruchung zurücknehmen, weil der Abschluss gescheitert ist (FK-AP-32): Die Wiederholung darf sofort, ohne Frist. */
	public static function zuruecksetzen( string $art, string $hash ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET beansprucht_at = NULL, abgeschlossen_at = NULL WHERE art = %s AND schluessel_hash = %s', self::tabelle(), $art, $hash ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/** Zeilen löschen, die älter als 90 Tage sind. @return int Anzahl gelöschter Zeilen */
	public static function aufraeumen(): int {
		global $wpdb;
		$grenze = gmdate( 'Y-m-d H:i:s', time() - self::AUFBEWAHRUNG_TAGE * 86400 );
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE angelegt_at < %s', self::tabelle(), $grenze ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
	}
}
