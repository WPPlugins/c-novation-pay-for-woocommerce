<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Eingaben und Prüfung der Kündigungsseite (§ 312k BGB): reine Funktionen ohne WordPress-Zustand, Port von `Kuendigungsseite` im Shopware-Plugin.
 *
 * Grenzen = Portal-Konstanten (`KuendigungserklaerungController`): Grund 1000, E-Mail 254, Bestellnummer 50, Wunschtermin höchstens 24 Monate voraus
 * (Zeit Europe/Berlin), nicht in der Vergangenheit. Der Vertrag zum Portal ist derselbe wie bei JTL und Shopware.
 *
 * Fehler sind kurze Kennungen (`email_invalid`); den Text liefert `fehlertext()` über die Übersetzung.
 */
final class Kuendigungseingaben {
	public const ART_ORDENTLICH        = 'ordinary';
	public const ART_AUSSERORDENTLICH  = 'extraordinary';
	public const ZEIT_FRUEH            = 'earliest';
	public const ZEIT_DATUM            = 'date';
	public const MAX_GRUND             = 1000;
	public const MAX_EMAIL             = 254;
	public const MAX_BESTELLNUMMER     = 50;
	public const MAX_BESTELLNUMMER_ROH = 200;
	public const WUNSCHTERMIN_MONATE   = 24;
	public const ZEITZONE              = 'Europe/Berlin';

	/** Leerraum und unsichtbare Zeichen (wortgleich mit dem JTL- und dem Shopware-Plugin und dem Portal, `Str::trim`). */
	public const UNSICHTBAR = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}\x{2001}\x{2002}\x{2003}\x{2004}\x{2005}\x{2006}\x{2007}\x{2008}\x{2009}\x{200A}\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{202F}\x{205F}\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}\x{2065}\x{206A}\x{206B}\x{206C}\x{206D}\x{206E}\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}\x{1D174}\x{1D175}\x{1D176}\x{1D177}\x{1D178}\x{1D179}\x{1D17A}\x{E0020}';

	public static function bereinigen( string $wert ): string {
		$zeichen = '\s' . self::UNSICHTBAR . " \n\r\t\v\0";
		$ergebnis = preg_replace( '~^[' . $zeichen . ']+|[' . $zeichen . ']+$~u', '', $wert );
		return null === $ergebnis ? trim( $wert ) : $ergebnis;
	}

	/**
	 * Eingaben aus dem Formular: nur bekannte Felder, nur Zeichenketten. Die Länge wird NICHT gekürzt (zu lang = Fehler am Feld, nichts wird still
	 * abgeschnitten); nur gegen Missbrauch begrenzt gelesen.
	 *
	 * @param array<mixed> $post Entschlüsselte (unslashed) Formularfelder
	 * @return array{art: string, grund: string, email: string, bestellnummer: string, zeitpunkt: string, datum: string}
	 */
	public static function eingaben( array $post ): array {
		// Jedes Feld wird mit der passenden WordPress-Funktion bereinigt (Tags raus), erst danach begrenzt und geprüft.
		$text = static function ( string $schluessel, int $max, string $bereinigung = 'text' ) use ( $post ): string {
			$wert = $post[ $schluessel ] ?? '';
			if ( ! is_string( $wert ) ) {
				return '';
			}
			$wert = str_replace( "\0", '', $wert );
			if ( 'grund' === $bereinigung ) {
				$wert = sanitize_textarea_field( $wert );
			} elseif ( 'email' === $bereinigung ) {
				$wert = self::emailBereinigen( $wert );
			} else {
				$wert = sanitize_text_field( $wert );
			}
			return mb_substr( self::bereinigen( $wert ), 0, $max, 'UTF-8' );
		};

		return array(
			'art'           => $text( 'art', 20 ),
			'grund'         => $text( 'grund', self::MAX_GRUND + 1, 'grund' ),
			'email'         => $text( 'email', self::MAX_EMAIL + 1, 'email' ),
			// Großzügig lesen, die Grenze gilt NACH der Normalisierung (Leerraum fällt weg), siehe `pruefen()`.
			'bestellnummer' => $text( 'bestellnummer', self::MAX_BESTELLNUMMER_ROH + 1 ),
			'zeitpunkt'     => $text( 'zeitpunkt', 20 ),
			'datum'         => $text( 'datum', 10 ),
		);
	}

	/**
	 * E-Mail-Feld bereinigen: Tags raus (`sanitize_text_field`), dann `sanitize_email` als Gegenprobe. `sanitize_email` entfernt Unicode und Leerzeichen
	 * STILL und machte aus einer anderen Eingabe eine gültige Adresse (`kunde@bücher.de` wird `kunde@bcher.de`): Weicht sein Ergebnis ab, bleibt der
	 * bereinigte Text stehen und `pruefen()` weist ihn ab, statt eine fremde Adresse zu verwenden. Unicode-Adressen gelten wie im Portal (`emailGueltig()`).
	 */
	public static function emailBereinigen( string $wert ): string {
		$text = sanitize_text_field( $wert );
		if ( 1 === preg_match( '/[^\x20-\x7e]/', $text ) ) {
			return $text; // Unicode: sanitize_email würde sie zerstören; Gültigkeit prüft emailGueltig()
		}
		$sauber = sanitize_email( $text );
		return '' !== $sauber && $sauber === $text ? $sauber : $text; // abweichend: unverändert lassen, `pruefen()` weist die Adresse ab
	}

	/**
	 * @param array{art: string, grund: string, email: string, bestellnummer: string, zeitpunkt: string, datum: string} $e
	 * @return array<string, string> Feld => Fehlerkennung
	 */
	public static function pruefen( array $e, ?\DateTimeImmutable $jetzt = null ): array {
		$fehler = array();
		if ( ! in_array( $e['art'], array( self::ART_ORDENTLICH, self::ART_AUSSERORDENTLICH ), true ) ) {
			$fehler['art'] = 'type';
		}
		if ( self::ART_AUSSERORDENTLICH === $e['art'] ) {
			if ( '' === $e['grund'] ) {
				$fehler['grund'] = 'reason';
			} elseif ( mb_strlen( $e['grund'], 'UTF-8' ) > self::MAX_GRUND ) {
				$fehler['grund'] = 'reason_too_long';
			}
		}
		if ( '' === $e['email'] ) {
			$fehler['email'] = 'email';
		} elseif ( mb_strlen( self::emailNormalisieren( $e['email'] ), 'UTF-8' ) > self::MAX_EMAIL || ! self::emailGueltig( $e['email'] ) ) {
			$fehler['email'] = 'email_invalid';
		}
		if ( '' === $e['bestellnummer'] ) {
			$fehler['bestellnummer'] = 'order_number';
		} elseif ( mb_strlen( $e['bestellnummer'], 'UTF-8' ) > self::MAX_BESTELLNUMMER_ROH || mb_strlen( self::bestellnummerNormalisieren( $e['bestellnummer'] ), 'UTF-8' ) > self::MAX_BESTELLNUMMER ) {
			$fehler['bestellnummer'] = 'order_number_too_long';
		}
		if ( ! in_array( $e['zeitpunkt'], array( self::ZEIT_FRUEH, self::ZEIT_DATUM ), true ) ) {
			$fehler['zeitpunkt'] = 'time';
		} elseif ( self::ZEIT_FRUEH === $e['zeitpunkt'] && '' !== $e['datum'] ) {
			// Ein eingetragenes Datum wird nie still verworfen: Der Zeitpunkt der Kündigung ist rechtlich erheblich.
			$fehler['zeitpunkt'] = 'date_without_choice';
		} elseif ( self::ZEIT_DATUM === $e['zeitpunkt'] ) {
			if ( '' === $e['datum'] || ! self::istDatum( $e['datum'] ) ) {
				$fehler['datum'] = 'date_missing';
			} elseif ( $e['datum'] < self::heute( $jetzt ) ) {
				$fehler['datum'] = 'date_past';
			} elseif ( $e['datum'] > self::spaetestesDatum( $jetzt ) ) {
				$fehler['datum'] = 'date_too_far';
			}
		}
		return $fehler;
	}

	/** Text zu einer Fehlerkennung (Feldfehler und allgemeine Fehler der Seite), übersetzt. */
	public static function fehlertext( string $kennung ): string {
		switch ( $kennung ) {
			case 'type':
				return __( 'Please choose the type of cancellation.', 'c-novation-pay-for-woocommerce' );
			case 'reason':
				return __( 'Please state the reason for the extraordinary cancellation.', 'c-novation-pay-for-woocommerce' );
			case 'reason_too_long':
				return __( 'The reason may be at most 1000 characters long.', 'c-novation-pay-for-woocommerce' );
			case 'email':
				return __( 'Please enter the email address of your order.', 'c-novation-pay-for-woocommerce' );
			case 'email_invalid':
				return __( 'Please enter a valid email address.', 'c-novation-pay-for-woocommerce' );
			case 'order_number':
				return __( 'Please enter the order number.', 'c-novation-pay-for-woocommerce' );
			case 'order_number_too_long':
				return __( 'The order number may be at most 50 characters long.', 'c-novation-pay-for-woocommerce' );
			case 'time':
				return __( 'Please choose when the cancellation should take effect.', 'c-novation-pay-for-woocommerce' );
			case 'date_missing':
				return __( 'Please enter the date.', 'c-novation-pay-for-woocommerce' );
			case 'date_past':
				return __( 'The date must not be in the past.', 'c-novation-pay-for-woocommerce' );
			case 'date_too_far':
				return __( 'The date may be at most 24 months in the future.', 'c-novation-pay-for-woocommerce' );
			case 'date_without_choice':
				return __( 'You entered a date. Please choose “on this date” or delete the date.', 'c-novation-pay-for-woocommerce' );
			case 'invalid':
				return __( 'Your details could not be processed. Please check them and submit again.', 'c-novation-pay-for-woocommerce' );
			case 'no_contracts':
				return __( 'There are no contracts in this shop that can be cancelled.', 'c-novation-pay-for-woocommerce' );
			case 'storage':
				return __( 'Your cancellation could not be accepted right now. Please try again in a few minutes.', 'c-novation-pay-for-woocommerce' );
			case 'token':
				return __( 'Please submit the form again.', 'c-novation-pay-for-woocommerce' );
			case 'throttled':
				return __( 'Too many attempts. Please wait a minute.', 'c-novation-pay-for-woocommerce' );
		}
		return '';
	}

	/** Heute in der Zeit des Shops, `Y-m-d`. */
	public static function heute( ?\DateTimeImmutable $jetzt = null ): string {
		return ( $jetzt ?? new \DateTimeImmutable( 'now' ) )->setTimezone( new \DateTimeZone( self::ZEITZONE ) )->format( 'Y-m-d' );
	}

	/** Heute + 24 Monate (ohne Überlauf, wie `addMonthsNoOverflow` im Portal), `Y-m-d`. */
	public static function spaetestesDatum( ?\DateTimeImmutable $jetzt = null ): string {
		$heute       = ( $jetzt ?? new \DateTimeImmutable( 'now' ) )->setTimezone( new \DateTimeZone( self::ZEITZONE ) );
		$ziel        = $heute->modify( 'first day of this month' )->modify( '+' . self::WUNSCHTERMIN_MONATE . ' months' );
		$letzter_tag = (int) $ziel->format( 't' );
		return $ziel->setDate( (int) $ziel->format( 'Y' ), (int) $ziel->format( 'n' ), min( (int) $heute->format( 'j' ), $letzter_tag ) )->format( 'Y-m-d' );
	}

	public static function istDatum( string $wert ): bool {
		$datum = \DateTimeImmutable::createFromFormat( '!Y-m-d', $wert );
		return false !== $datum && $datum->format( 'Y-m-d' ) === $wert;
	}

	/**
	 * Wie das Portal (Laravel `email`): Unicode im lokalen Teil und IDN-Domains werden angenommen (`kunde@bücher.de`), Anführungszeichen nicht.
	 * Die Domain wird nur zum Prüfen in Punycode gewandelt, gespeichert und gemeldet wird die Adresse unverändert.
	 */
	public static function emailGueltig( string $email ): bool {
		if ( str_contains( $email, '"' ) ) {
			return false;
		}
		$at = strrpos( $email, '@' );
		if ( false === $at || $at < 1 ) {
			return false;
		}
		$lokal  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		if ( '' === $domain ) {
			return false;
		}
		if ( 1 === preg_match( '/[^\x20-\x7e]/', $domain ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return false;
			}
			$ascii = idn_to_ascii( $domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
			if ( false === $ascii ) {
				return false;
			}
			$domain = $ascii;
		}
		return false !== filter_var( $lokal . '@' . $domain, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE );
	}

	public static function emailNormalisieren( string $email ): string {
		return self::klein( self::bereinigen( $email ) );
	}

	/** Leerraum und unsichtbare Zeichen überall entfernen, dann Großschreibung: wortgleich mit dem Portal und den anderen Plugins. */
	public static function bestellnummerNormalisieren( string $nummer ): string {
		$ohne = preg_replace( '~[\s' . self::UNSICHTBAR . ']+~u', '', $nummer );
		return self::gross( null === $ohne ? (string) preg_replace( '/\s+/', '', $nummer ) : $ohne );
	}

	/** Kennung je Formularaufruf: 32 Hex-Zeichen (`declaration_key`). */
	public static function neueKennung(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function istKennung( mixed $wert ): bool {
		return is_string( $wert ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $wert );
	}

	private static function klein( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	private static function gross( string $text ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}
}
