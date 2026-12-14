<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Aufräumen beim Löschen des Plugins im Admin (`uninstall.php` ruft nur diese Methode). Bestellungen gehören WooCommerce und bleiben.
 *
 * **Offene Kündigungserklärungen bleiben stehen** (als § 312k-Nachweis, Art. 17 Abs. 3 Buchst. e DSGVO), auch hier; zugestellte und geparkte Zeilen gehen
 * ohne Klartext (`Kuendigungsablage::bei_deinstallation`).
 *
 * CNP-231 g: Mit „Daten behalten“ (`keep_data`) bleiben Einstellungen, Seite und die Tabellen „Abschluss“ und „Kündigung“ für eine spätere Neuinstallation.
 * Immer weg: die Drossel (HMAC von IP und Kunde, nur eine Stunde gebraucht), Zwischenspeicher und geplante Aufgaben (ohne Plugin liefen sie ins Leere).
 */
final class Deinstallation {
	public static function ausfuehren(): void {
		global $wpdb;
		$behalten = '1' === (string) get_option( Kennung::option( 'keep_data' ), '' );

		if ( $behalten ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Besucherdrossel::tabelle() ) ); // raw-sql-ok: Name aus Präfix + fester Bezeichner, kein Wert
			self::fluechtiges_entfernen();
			return;
		}

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Abschluss::tabelle() ) ); // raw-sql-ok: Name aus Präfix + fester Bezeichner, kein Wert
		Kuendigungsablage::bei_deinstallation();

		$seite = (int) get_option( Kennung::option( 'page_id' ), 0 );
		if ( $seite > 0 ) {
			wp_delete_post( $seite, true );
		}
		foreach ( Kennung::alle_optionen() as $option ) {
			delete_option( $option );
		}
		self::fluechtiges_entfernen();
	}

	/** Zwischenspeicher und geplante Aufgaben: gehen in beiden Fällen. */
	private static function fluechtiges_entfernen(): void {
		foreach ( Kennung::alle_zwischenspeicher() as $name ) {
			delete_transient( $name );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) || function_exists( __NAMESPACE__ . '\\as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Kennung::aufgabengruppe() );
		}
	}
}
