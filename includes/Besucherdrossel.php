<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Drosselung der Absendungen je Besucher-IP: höchstens `HOECHSTENS` je `FENSTER` Sekunden (wie im JTL- und im Shopware-Plugin).
 *
 * Festes Fenster in der Tabelle „Drossel“ (der Objekt-Cache ist je Shop nicht verlässlich). Gespeichert wird ein HMAC der IP, nie die IP selbst;
 * Zeilen verfallen eine Stunde nach Ablauf ihres Fensters. Ein Ausfall der Zählung sperrt nie (die Pflicht-Schaltfläche darf nie abgeschaltet werden).
 *
 * **Ein Treffer verwirft NIE eine Erklärung:** Der Aufrufer hält sie fest und stellt das Portal später nach. Schlüssel: bei IPv6 das /64-Präfix
 * (ein Anschluss hat Milliarden Adressen), bei IPv4 die Adresse.
 */
final class Besucherdrossel {
	public const HOECHSTENS = 10;
	public const FENSTER    = 60;

	/** Kundenkonto (CNP-231 c): Lesezugriffe je Minute und Benutzer, je Minute und IP, geänderte Abos je Minute und Benutzer (wie im Shopware-Plugin). */
	public const LESEN_BENUTZER_HOECHSTENS = 30;
	public const LESEN_IP_HOECHSTENS       = 60;
	public const AKTION_BENUTZER_HOECHSTENS = 10;

	/** Rückkehr auf die Abschlussseite (SEC-2): Portal-Abfragen je Bestellung und Fenster. Legitim sind Rückkehr und ein, zwei Neuladungen. */
	public const RUECKKEHR_HOECHSTENS = 5;

	/** Wie lange eine Zeile nach Ablauf ihres Fensters noch bleibt (Sekunden). */
	private const AUFBEWAHRUNG = 3600;

	public static function tabelle(): string {
		global $wpdb;
		return Kennung::tabelle( 'drossel', $wpdb->prefix );
	}

	/** Anweisung für `dbDelta`. */
	public static function schema(): string {
		global $wpdb;
		$zeichen = $wpdb->get_charset_collate();
		return 'CREATE TABLE ' . self::tabelle() . " (
				ip_hash CHAR(64) NOT NULL,
				fenster_start DATETIME NOT NULL,
				anzahl INT UNSIGNED NOT NULL DEFAULT 1,
				KEY fenster_start (fenster_start),
				PRIMARY KEY  (ip_hash)
			) " . $zeichen . ';'; // raw-sql-ok: Tabellenname aus $wpdb->prefix + fester Name (Bezeichner, nicht bindbar); dbDelta nimmt keine Platzhalter
	}

	/** Schlüssel der Zählung: IPv4 unverändert, IPv6 als /64-Präfix, IPv4-in-IPv6 als IPv4. */
	public static function schluessel( string $ip ): string {
		$roh = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- ungültige Adresse ist ein erwarteter Fall, der Rückgabewert wird geprüft
		if ( false === $roh || 16 !== strlen( $roh ) ) {
			return $ip;
		}
		if ( 0 === strpos( $roh, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$v4 = inet_ntop( substr( $roh, 12 ) );
			return false === $v4 ? $ip : $v4;
		}
		return bin2hex( substr( $roh, 0, 8 ) ) . '/64';
	}

	/** Zählt diese Absendung und meldet, ob sie noch innerhalb der Grenze liegt (Auskunft, nie zum Verwerfen). */
	public static function erlaubt( string $ip, ?\DateTimeImmutable $jetzt = null ): bool {
		return self::zaehlen( hash_hmac( 'sha256', self::schluessel( $ip ), Kuendigungsgeheimnis::wert() ), self::HOECHSTENS, 'Cancellation throttle: visitor limit reached, declarations are kept and delivered later', $jetzt );
	}

	/**
	 * Zählt einen Zugriff des Kundenkontos je Zweck (`read_user`, `read_ip`, `action_user`) und Schlüssel (Benutzer-ID bzw. IP) und meldet, ob er
	 * noch innerhalb der Grenze liegt. Eigene Zähler je Zweck: Ein Zähler der Kündigungsseite zählt hier nicht mit.
	 */
	public static function erlaubt_konto( string $zweck, string $wert, int $hoechstens, ?\DateTimeImmutable $jetzt = null ): bool {
		$hash = hash_hmac( 'sha256', 'konto|' . $zweck . '|' . ( 'read_ip' === $zweck ? self::schluessel( $wert ) : $wert ), Kuendigungsgeheimnis::wert() );
		return self::zaehlen( $hash, $hoechstens, 'Account throttle: limit reached (' . $zweck . ')', $jetzt );
	}

	/**
	 * Darf die Abschlussseite dieser Bestellung jetzt das Portal fragen? Jeder Neuladen-Klick wäre sonst ein Aufruf aus dem Topf des Shops (240 je Minute):
	 * Ein Besucher mit dem Schlüssel seiner eigenen Bestellung leerte ihn, und andere Kunden bekämen an der Kasse 429 (SEC-2). Nur für den Rückkehrweg —
	 * der Anstoß des Portals fragt ungedrosselt.
	 */
	public static function erlaubt_rueckkehr( int $bestell_id, ?\DateTimeImmutable $jetzt = null ): bool {
		$hash = hash_hmac( 'sha256', 'rueckkehr|' . $bestell_id, Kuendigungsgeheimnis::wert() );
		return self::zaehlen( $hash, self::RUECKKEHR_HOECHSTENS, 'Return page throttle: portal lookups limited for an order', $jetzt );
	}

	private static function zaehlen( string $hash, int $hoechstens, string $meldung, ?\DateTimeImmutable $jetzt ): bool {
		global $wpdb;
		$jetzt  ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$tabelle  = self::tabelle();
		$jetzt_t  = Kuendigungsablage::zeit( $jetzt );
		$grenze_t = Kuendigungsablage::zeit( $jetzt->modify( '-' . self::FENSTER . ' seconds' ) );

		// Erst hochzählen (neues Fenster, wenn das alte abgelaufen ist). Gibt es die Zeile noch nicht, anlegen; scheitert das an einem gleichzeitigen
		// Anlegen, zählt der zweite Versuch hoch. Zwei einfache Anweisungen, die jede Datenbank gleich versteht.
		$geaendert = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET anzahl = CASE WHEN fenster_start <= %s THEN 1 ELSE anzahl + 1 END, fenster_start = CASE WHEN fenster_start <= %s THEN %s ELSE fenster_start END WHERE ip_hash = %s', $tabelle, $grenze_t, $grenze_t, $jetzt_t, $hash ) ); // raw-sql-ok: feste Tabelle, Werte gebunden
		if ( ! $geaendert ) {
			$alt = $wpdb->suppress_errors( true );
			$neu = $wpdb->insert(
				$tabelle,
				array(
					'ip_hash'       => $hash,
					'fenster_start' => $jetzt_t,
					'anzahl'        => 1,
				),
				array( '%s', '%s', '%d' )
			);
			$wpdb->suppress_errors( $alt );
			if ( ! $neu ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET anzahl = anzahl + 1 WHERE ip_hash = %s', $tabelle, $hash ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE fenster_start < %s', $tabelle, Kuendigungsablage::zeit( $jetzt->modify( '-' . ( self::FENSTER + self::AUFBEWAHRUNG ) . ' seconds' ) ) ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		$anzahl = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT anzahl FROM %i WHERE ip_hash = %s', $tabelle, $hash ) ); // raw-sql-ok: feste Tabelle, Wert gebunden

		if ( $hoechstens + 1 === $anzahl ) {
			// Einmal je Fenster, ohne IP und ohne Benutzer (Datenschutz): für den Betreiber sichtbar.
			Protokoll::hinweis( $meldung );
		}
		return 0 === $anzahl || $anzahl <= $hoechstens; // Zählung ausgefallen (Tabelle fehlt): nie sperren
	}
}
