<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Vom Server signiertes Formularzeichen statt eines WordPress-Nonce: Die Kündigungsseite gilt für Besucher ohne Anmeldung, ein Nonce wäre für alle
 * Besucher gleich und liefe mit dem Seitencache ab. Aufbau `<Ausstellzeit>.<Zufall>.<HMAC>`.
 *
 * Es beweist: Das Formular wurde von DIESER Seite innerhalb der letzten zwei Stunden abgerufen. Es ist KEIN Wegwerf-Wert (Doppelklick und Neuladen
 * müssen funktionieren); gegen mehrfaches Absenden schützt die Kennung. Ungültig heißt nicht „verwerfen“: Die Seite zeigt das Formular mit allen
 * Eingaben und einem neuen Zeichen erneut.
 */
final class Formularzeichen {
	public const MAX_ALTER_SEKUNDEN = 7200;
	private const TOLERANZ_ZUKUNFT  = 60;

	/**
	 * @param string $zweck   leer = Kündigungsseite; sonst gilt das Zeichen nur für diesen Zweck (Kundenkonto: `kundenkonto`)
	 * @param string $bindung leer oder der Benutzer, für den das Zeichen gilt: Ein Zeichen aus einem fremden Konto wirkt nicht (FK-19)
	 */
	public static function ausstellen( ?\DateTimeImmutable $jetzt = null, string $zweck = '', string $bindung = '' ): string {
		$zeit   = (string) ( $jetzt ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$zufall = bin2hex( random_bytes( 8 ) );
		return $zeit . '.' . $zufall . '.' . self::mac( $zeit, $zufall, $zweck, $bindung );
	}

	public static function gueltig( mixed $zeichen, ?\DateTimeImmutable $jetzt = null, string $zweck = '', string $bindung = '' ): bool {
		if ( ! is_string( $zeichen ) ) {
			return false;
		}
		$teile = explode( '.', $zeichen );
		if ( 3 !== count( $teile ) || 1 !== preg_match( '/^[0-9]{1,12}$/D', $teile[0] ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $teile[1] ) ) {
			return false;
		}
		if ( ! hash_equals( self::mac( $teile[0], $teile[1], $zweck, $bindung ), $teile[2] ) ) {
			return false;
		}
		$alter = ( $jetzt ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->getTimestamp() - (int) $teile[0];
		return $alter >= -self::TOLERANZ_ZUKUNFT && $alter <= self::MAX_ALTER_SEKUNDEN;
	}

	private static function mac( string $zeit, string $zufall, string $zweck, string $bindung ): string {
		// Ohne Zweck bleibt die Nachricht wie bei der Kündigungsseite; mit Zweck und Bindung ist sie eine andere (kein Zeichen gilt für beides).
		$nachricht = 'cnpay-formular|' . $zeit . '|' . $zufall . ( '' === $zweck ? '' : '|' . $zweck . '|' . $bindung );
		return hash_hmac( 'sha256', $nachricht, Kuendigungsgeheimnis::wert() );
	}
}
