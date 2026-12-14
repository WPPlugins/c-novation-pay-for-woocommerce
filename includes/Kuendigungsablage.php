<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Tabelle „Kündigung“: Die Erklärung gilt ab der Zeile im Shop als zugegangen (§ 312k Abs. 4 Satz 2 BGB). Port der Ablage im Shopware-Plugin.
 *
 * - Alle Werte gebunden. Zeitpunkte als UTC-Text (`Y-m-d H:i:s`), nie `NOW()`: Das Verhalten hängt so nicht an der Zeitzone der Datenbank.
 * - **Keine IP in der Tabelle.** Der Klartext (E-Mail, Bestellnummer, Grund, Wunschtermin) wird nach der Zustellung oder Ablehnung geleert; die Zeile
 *   (Kennung, Zugang, Art) verfällt nach 30 Tagen.
 * - Status: `offen` (noch nicht zugestellt), `geparkt` (vom Portal abgelehnt, nie wieder senden), `zugestellt` (vom Portal angenommen).
 */
final class Kuendigungsablage {
	public const OFFEN      = 'offen';
	public const GEPARKT    = 'geparkt';
	public const ZUGESTELLT = 'zugestellt';

	private const FORMAT = 'Y-m-d H:i:s';

	public static function tabelle(): string {
		global $wpdb;
		return Kennung::tabelle( 'kuendigung', $wpdb->prefix );
	}

	/** Anweisung für `dbDelta`. Jede Spalte in einer eigenen Zeile, zwei Leerzeichen nach `PRIMARY KEY`, der Schlüssel zuletzt. */
	public static function schema(): string {
		global $wpdb;
		$zeichen = $wpdb->get_charset_collate();
		return 'CREATE TABLE ' . self::tabelle() . " (
				kennung CHAR(32) NOT NULL,
				zugang DATETIME NOT NULL,
				art VARCHAR(20) NOT NULL,
				grund TEXT NULL,
				email VARCHAR(254) NOT NULL,
				bestellnummer VARCHAR(50) NOT NULL,
				wunschtermin DATE NULL,
				status VARCHAR(12) NOT NULL,
				versuche INT UNSIGNED NOT NULL DEFAULT 0,
				letzter_versuch DATETIME NULL,
				created_at DATETIME NOT NULL,
				fingerabdruck CHAR(64) NULL,
				KEY status_created (status,created_at),
				KEY email (email),
				PRIMARY KEY  (kennung)
			) " . $zeichen . ';'; // raw-sql-ok: Tabellenname aus $wpdb->prefix + fester Name (Bezeichner, nicht bindbar); dbDelta nimmt keine Platzhalter
	}

	public static function zeit( \DateTimeImmutable $t ): string {
		return $t->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FORMAT );
	}

	/**
	 * Legt die Zeile an. Gibt es die Kennung schon (Wettlauf zweier gleicher Absendungen), bleibt die erste Zeile unverändert. Ein zu langer Wert wird
	 * von `$wpdb` nicht still abgeschnitten, sondern lässt das Anlegen scheitern (die Eingaben sind vorher auf die Spaltenlängen begrenzt).
	 *
	 * @param array{art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string} $daten
	 */
	public static function anlegen( string $kennung, \DateTimeImmutable $zugang, array $daten, \DateTimeImmutable $jetzt, string $fingerabdruck ): void {
		global $wpdb;
		$alt = $wpdb->suppress_errors( true );
		$wpdb->insert(
			self::tabelle(),
			array(
				'kennung'       => $kennung,
				'zugang'        => self::zeit( $zugang ),
				'art'           => $daten['art'],
				'grund'         => '' === $daten['grund'] ? null : $daten['grund'],
				'email'         => $daten['email'],
				'bestellnummer' => $daten['bestellnummer'],
				'wunschtermin'  => $daten['wunschtermin'],
				'status'        => self::OFFEN,
				'versuche'      => 0,
				'created_at'    => self::zeit( $jetzt ),
				'fingerabdruck' => $fingerabdruck,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		$wpdb->suppress_errors( $alt );
	}

	/**
	 * @return array{kennung: string, zugang: \DateTimeImmutable, art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string, status: string, fingerabdruck: ?string, created_at: \DateTimeImmutable}|null
	 */
	public static function holen( string $kennung ): ?array {
		global $wpdb;
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE kennung = %s', self::tabelle(), $kennung ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		return is_object( $zeile ) ? self::zeile( (array) $zeile ) : null;
	}

	/** Frühestens in `ABSTAND` Sekunden nachstellen, ohne einen Versuch zu zählen (gedrosselte Absendung). */
	public static function zurueckstellen( string $kennung, \DateTimeImmutable $jetzt ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET letzter_versuch = %s WHERE kennung = %s', self::tabelle(), self::zeit( $jetzt ), $kennung ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	public static function entfernen( string $kennung ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE kennung = %s', self::tabelle(), $kennung ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
	}

	/**
	 * Vom Portal angenommen: Klartext leeren, Kennung, Zugang und Art behalten. So liefert ein erneutes Absenden derselben Kennung (Neuladen,
	 * Doppelklick) denselben Zugang und löst keine zweite Meldung aus. Die Zeile verfällt nach der Löschfrist.
	 */
	public static function zustellen( string $kennung ): void {
		self::abschliessen( $kennung, self::ZUGESTELLT );
	}

	/** Endgültig abgelehnt (422/403): nie wieder senden, bleibt bis zur Löschfrist als Nachweis. Der Klartext wird wie bei `zustellen` geleert. */
	public static function parken( string $kennung ): void {
		self::abschliessen( $kennung, self::GEPARKT );
	}

	private static function abschliessen( string $kennung, string $status ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, email = '', bestellnummer = '', grund = NULL, wunschtermin = NULL WHERE kennung = %s", self::tabelle(), $status, $kennung ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	public static function versuch_vermerken( string $kennung, \DateTimeImmutable $jetzt ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET versuche = versuche + 1, letzter_versuch = %s WHERE kennung = %s', self::tabelle(), self::zeit( $jetzt ), $kennung ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/** Offene Zeilen, die in den letzten `$sekunden` angelegt wurden (Grenze nur fürs Ablegen). */
	public static function offene_seit( int $sekunden, \DateTimeImmutable $jetzt ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND created_at >= %s', self::tabelle(), self::OFFEN, self::zeit( $jetzt->modify( '-' . $sekunden . ' seconds' ) ) ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/** Zahl der Erklärungen, die noch nicht beim Portal angekommen sind (Anzeige im Admin). */
	public static function anzahl_offen(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::tabelle(), self::OFFEN ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
	}

	public static function hat_offene(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE status = %s LIMIT 1', self::tabelle(), self::OFFEN ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
	}

	/**
	 * Die nächste Zeile zum Nachstellen, ODER eine, die die Löschfrist überschritten hat (egal welcher Status: dann räumt der Aufrufer auf). Zwei einfache
	 * Abfragen statt einer mit OR (je ein Index): zuerst Verfallenes, dann Offenes, das seit mindestens `$abstand_sekunden` nicht versucht wurde.
	 *
	 * @return array{kennung: string, zugang: \DateTimeImmutable, art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string, status: string, fingerabdruck: ?string, created_at: \DateTimeImmutable}|null
	 */
	public static function naechste( int $abstand_sekunden, int $tage, \DateTimeImmutable $jetzt ): ?array {
		global $wpdb;
		$verfallen = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE created_at < %s ORDER BY created_at ASC LIMIT 1', self::tabelle(), self::zeit( $jetzt->modify( '-' . $tage . ' days' ) ) ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		if ( is_object( $verfallen ) ) {
			return self::zeile( (array) $verfallen );
		}
		$faellig = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND (letzter_versuch IS NULL OR letzter_versuch <= %s) ORDER BY created_at ASC LIMIT 1', self::tabelle(), self::OFFEN, self::zeit( $jetzt->modify( '-' . $abstand_sekunden . ' seconds' ) ) ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
		return is_object( $faellig ) ? self::zeile( (array) $faellig ) : null;
	}

	/**
	 * Nicht zugestellte (offene und geparkte) Zeilen, die die Löschfrist überschritten haben: zum Protokollieren VOR dem Löschen.
	 *
	 * @return list<array{kennung: string, status: string}>
	 */
	public static function verfallene( int $tage, \DateTimeImmutable $jetzt ): array {
		global $wpdb;
		$zeilen = $wpdb->get_results( $wpdb->prepare( 'SELECT kennung, status FROM %i WHERE created_at < %s AND status <> %s LIMIT 1000', self::tabelle(), self::zeit( $jetzt->modify( '-' . $tage . ' days' ) ), self::ZUGESTELLT ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
		$aus    = array();
		foreach ( (array) $zeilen as $z ) {
			$aus[] = array(
				'kennung' => (string) $z->kennung,
				'status'  => (string) $z->status,
			);
		}
		return $aus;
	}

	/** Löscht alles, was älter als `$tage` ist (offen wie geparkt wie zugestellt). Rückgabe: Zahl der gelöschten Zeilen. */
	public static function verfallen_lassen( int $tage, \DateTimeImmutable $jetzt ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::tabelle(), self::zeit( $jetzt->modify( '-' . $tage . ' days' ) ) ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
	}

	/**
	 * Zeilen einer E-Mail-Adresse mit Klartext (Datenschutz-Export). Nach der Zustellung gibt es keinen Klartext mehr, die Zeile trägt dann keine Adresse.
	 *
	 * @return list<array{kennung: string, zugang: \DateTimeImmutable, art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string, status: string, fingerabdruck: ?string, created_at: \DateTimeImmutable}>
	 */
	public static function zu_email( string $email ): array {
		global $wpdb;
		if ( '' === $email ) {
			return array();
		}
		$zeilen = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY created_at ASC LIMIT 100', self::tabelle(), $email ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		$aus    = array();
		foreach ( (array) $zeilen as $z ) {
			$aus[] = self::zeile( (array) $z );
		}
		return $aus;
	}

	/**
	 * Datenschutz-Löschung: löscht die Zeilen einer E-Mail-Adresse außer den offenen. Offene bleiben bis zur Zustellung als § 312k-Nachweis
	 * (Art. 17 Abs. 3 Buchst. e DSGVO), wie bei der Deinstallation. Rückgabe: Zahl der gelöschten Zeilen.
	 */
	public static function loeschen_zu_email_ausser_offen( string $email ): int {
		global $wpdb;
		if ( '' === $email ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s AND status <> %s', self::tabelle(), $email, self::OFFEN ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
	}

	/**
	 * Deinstallation: Offene Erklärungen bleiben als § 312k-Nachweis stehen (Art. 17 Abs. 3 Buchst. e DSGVO), alles Zugestellte und Geparkte geht
	 * (es trägt ohnehin keinen Klartext mehr). Sind keine offenen übrig, verschwindet die Tabelle. Die Drossel-Tabelle geht immer.
	 */
	public static function bei_deinstallation(): void {
		global $wpdb;
		$tabelle = self::tabelle();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status <> %s', $tabelle, self::OFFEN ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		if ( ! self::hat_offene() ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tabelle ) ); // raw-sql-ok: Name aus Präfix + fester Bezeichner, kein Wert
		}
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Besucherdrossel::tabelle() ) ); // raw-sql-ok: Name aus Präfix + fester Bezeichner, kein Wert
	}

	/**
	 * @param array<string, mixed> $z
	 * @return array{kennung: string, zugang: \DateTimeImmutable, art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string, status: string, fingerabdruck: ?string, created_at: \DateTimeImmutable}
	 */
	private static function zeile( array $z ): array {
		$utc = new \DateTimeZone( 'UTC' );
		return array(
			'kennung'       => (string) $z['kennung'],
			'zugang'        => new \DateTimeImmutable( (string) $z['zugang'], $utc ),
			'art'           => (string) $z['art'],
			'grund'         => (string) ( $z['grund'] ?? '' ),
			'email'         => (string) $z['email'],
			'bestellnummer' => (string) $z['bestellnummer'],
			'wunschtermin'  => null === ( $z['wunschtermin'] ?? null ) ? null : (string) $z['wunschtermin'],
			'status'        => (string) $z['status'],
			'fingerabdruck' => isset( $z['fingerabdruck'] ) ? (string) $z['fingerabdruck'] : null,
			'created_at'    => new \DateTimeImmutable( (string) $z['created_at'], $utc ),
		);
	}
}
