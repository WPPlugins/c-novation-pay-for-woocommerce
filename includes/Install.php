<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Installation und Update: Tabelle „Abschluss“ (`Abschluss::schema()`) über dbDelta, DB-Fassung als Option. Bei der Aktivierung und nach einem
 * Plugin-Update ohne erneutes Aktivieren.
 */
final class Install {
	/** 1: Tabelle „Abschluss“ (CNP-231 a0). 2: Formular-Optionen ohne Autoload. 3: Kündigung und Drossel, Seite (Teil b). 4: Kundenkonto-Endpunkt (Teil c, Regeln neu aufbauen). 5: Spalte `beansprucht_at` in „Abschluss“ (QA231-1, Beanspruchung getrennt von Abschluss; bestehende Zeilen bleiben gültig). Bei Änderungen am Schema erhöhen; dbDelta ergänzt Spalten. */
	public const DB_VERSION = '5';

	/** Erste WooCommerce-Fassung, mit der das Plugin läuft (Kopfzeile „WC requires at least“). */
	public const WOOCOMMERCE_MINDESTENS = '10.0';

	/** Einstellungen aus dem Formular (Settings-API): WordPress legt sie sonst mit Autoload an. */
	private const FORMULAR_OPTIONEN = array( 'portal_url', 'shop_token', 'webhook_secret', 'keep_data' );

	public static function aktivieren(): void {
		if ( defined( 'WC_VERSION' ) && self::woocommerce_zu_alt( (string) constant( 'WC_VERSION' ) ) ) {
			deactivate_plugins( plugin_basename( Kennung::datei() ) );
			wp_die(
				esc_html( sprintf( /* translators: 1: required WooCommerce version, 2: installed version */ __( 'c-novation pay needs WooCommerce %1$s or newer (installed: %2$s). Please update WooCommerce first.', 'c-novation-pay-for-woocommerce' ), self::WOOCOMMERCE_MINDESTENS, (string) constant( 'WC_VERSION' ) ) ),
				'',
				array( 'back_link' => true )
			);
		}
		self::tabellen_anlegen();
		// Bei der Aktivierung ist WordPress vollständig geladen (Beitragsarten und Permalink-Regeln stehen): die Seite darf jetzt angelegt werden.
		Kuendigungsseite::seite_sicherstellen();
		Kundenkonto::rewrite_vormerken();
	}

	/**
	 * Nach einem Plugin-Update die Tabellen und die Optionen nachziehen. Läuft bei `plugins_loaded`: Dort gibt es noch keine Beitragsarten und keine
	 * Permalink-Regeln, eine Seite anzulegen wäre ein Fehler (gemessen: „Call to a member function get_page_permastruct() on null“, Matrix 25.11.2026).
	 * Die Seite wird deshalb bei `init` nachgezogen.
	 */
	public static function aktualisieren(): void {
		if ( get_option( Kennung::option( 'db_version' ) ) !== self::DB_VERSION ) {
			self::tabellen_anlegen();
			add_action( 'init', array( Kuendigungsseite::class, 'seite_sicherstellen' ), 30 );
			Kundenkonto::rewrite_vormerken(); // Geleert wird bei `wp_loaded`, wenn der Endpunkt angemeldet ist (nie bei jedem Seitenaufruf).
		}
	}

	/** Ist die gemeldete WooCommerce-Fassung älter als die Mindestfassung? Leer oder unlesbar: nein (das Fehlen von WooCommerce regelt „Requires Plugins“). */
	public static function woocommerce_zu_alt( string $fassung ): bool {
		return 1 === preg_match( '/^\d+(\.\d+){0,2}$/', $fassung ) && version_compare( $fassung, self::WOOCOMMERCE_MINDESTENS, '<' );
	}

	/** Formular-Optionen ohne Autoload: vorhandene umstellen, fehlende leer ohne Autoload anlegen (das Formular behält die Einstellung beim Speichern). */
	private static function ohne_autoload(): void {
		$namen = array();
		foreach ( self::FORMULAR_OPTIONEN as $name ) {
			$namen[] = Kennung::option( $name );
			add_option( Kennung::option( $name ), '', '', false ); // nur, wenn es sie noch nicht gibt
		}
		wp_set_options_autoload( $namen, false );
	}

	/** Beim Deaktivieren: geplante Aufgaben zurücknehmen. Tabelle und Einstellungen bleiben (sie gehen erst bei der Deinstallation). */
	public static function deaktivieren(): void {
		Hintergrund::abbrechen();
	}

	private static function tabellen_anlegen(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Abschluss::schema() );
		dbDelta( Kuendigungsablage::schema() );
		dbDelta( Besucherdrossel::schema() );
		self::ohne_autoload();
		update_option( Kennung::option( 'db_version' ), self::DB_VERSION, false );
	}
}
