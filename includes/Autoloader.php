<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lädt jede Klasse des Plugins aus `includes/<Klassenname>.php`. Es gibt keine Liste von Dateien: Eine neue Klasse braucht nur ihre Datei.
 */
final class Autoloader {
	private const PRAEFIX = __NAMESPACE__ . '\\';

	public static function registrieren( string $ordner ): void {
		spl_autoload_register(
			static function ( string $klasse ) use ( $ordner ): void {
				if ( 0 !== strpos( $klasse, self::PRAEFIX ) ) {
					return;
				}
				$name = substr( $klasse, strlen( self::PRAEFIX ) );
				// Nur einfache Namen ohne weitere Namensräume und ohne Pfadzeichen.
				if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9]*$/', $name ) ) {
					return;
				}
				$datei = $ordner . $name . '.php';
				if ( is_readable( $datei ) ) {
					require_once $datei;
				}
			}
		);
	}
}
