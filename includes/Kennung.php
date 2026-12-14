<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Die eine Stelle für Slug, Präfix, REST-Namensraum und Fassung. Alle Namen, die das Plugin in WordPress anlegt (Optionen, Tabellen, Haken,
 * Zwischenspeicher, Aufgabengruppe, REST-Route), kommen von hier.
 *
 * Der Slug ist fest (Entscheidung des Betreibers #717, 25.11.2026) und nicht mehr änderbar. Die Text Domain steht bei jedem
 * Aufruf der Übersetzungsfunktionen als Literal (WordPress liest sie statisch); ein Test prüft, dass jedes Literal gleich `SLUG` ist.
 */
final class Kennung {
	public const SLUG = 'c-novation-pay-for-woocommerce';

	/** Kurz, eindeutig, mindestens fünf Zeichen (wordpress.org). Unabhängig vom Slug. */
	public const PRAEFIX = 'cnpay';

	/** Mindestens fünf Zeichen im ersten Teil, unabhängig vom Slug. */
	public const REST_NAMENSRAUM = 'cnpay/v1';

	/** Kennung der Zahlart (Gateway-ID) an Bestellungen, mit dem Präfix (bis CNP-231 a0-Rest: `cnp_payment` aus dem Spike; nie ausgeliefert). */
	public const ZAHLART = 'cnpay';

	/** Dieselbe Fassung steht in der Kopfzeile der Hauptdatei und als „Stable tag“ in der readme; Tests halten alle drei zusammen. */
	public const VERSION = '2.1.4';

	/** Portal und Rechtstexte (Einstellungsseite und readme „External services“, wordpress.org Guideline 7). */
	public const PORTAL_URL = 'https://app.c-novation-pay.de';

	public const REGISTRIEREN_URL = 'https://app.c-novation-pay.de/registrieren';

	public const PREISE_URL = 'https://c-novation-pay.de/#pricing';

	public const AGB_URL = 'https://c-novation-pay.de/terms.html';

	public const DATENSCHUTZ_URL = 'https://c-novation-pay.de/privacy.html';

	/** Alle Optionen des Plugins (ohne Präfix), für die Deinstallation. */
	private const OPTIONEN = array(
		'portal_url',
		'shop_token',
		'webhook_secret',
		'db_version',
		'last_check',
		'plans',
		'reported_version',
		'tasks_ready',
		'page_id',
		'rewrite_pending',
		'keep_data',
	);

	/** Alle Zwischenspeicher des Plugins (ohne Präfix), für die Deinstallation. */
	private const ZWISCHENSPEICHER = array( 'plans_error', 'sync_pending', 'report_pending', 'cleanup_done' );

	public static function option( string $name ): string {
		return self::PRAEFIX . '_' . $name;
	}

	public static function transient( string $name ): string {
		return self::PRAEFIX . '_' . $name;
	}

	/** Name eines eigenen Hakens oder einer Aufgabe (`Hintergrund`). */
	public static function haken( string $name ): string {
		return self::PRAEFIX . '_' . $name;
	}

	public static function tabelle( string $name, string $wp_praefix ): string {
		return $wp_praefix . self::PRAEFIX . '_' . $name;
	}

	/** Gruppe der Aufgaben im Action Scheduler. */
	public static function aufgabengruppe(): string {
		return self::PRAEFIX;
	}

	/** @return list<string> */
	public static function alle_optionen(): array {
		return array_map( array( __CLASS__, 'option' ), self::OPTIONEN );
	}

	/** @return list<string> */
	public static function alle_zwischenspeicher(): array {
		return array_map( array( __CLASS__, 'transient' ), self::ZWISCHENSPEICHER );
	}

	/** Pfad der Hauptdatei (von ihr definiert), für `plugins_url()` und `plugin_basename()`. */
	public static function datei(): string {
		return defined( 'CNPAY_FILE' ) ? (string) constant( 'CNPAY_FILE' ) : '';
	}
}
