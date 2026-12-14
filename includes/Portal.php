<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Die eine Stelle für Anfragen an das Portal (`/api/v1`, Kopf `X-Shop-Token`) — wie der PortalClient des Shopware-Plugins, und die **einzige** Stelle des
 * Plugins, die etwas nach außen schickt.
 *
 * **Ohne Portal-Adresse und Schlüssel geht keine Anfrage hinaus** (wordpress.org, Guideline 7; AC-231a-6): `anfrage()` prüft das als Erstes, vor
 * jedem Netzwerkaufruf. Keine Weiterleitungen (der Kopf trägt den Schlüssel), kurze Zeitgrenzen. Wiederholt wird nur lesend und nur bei
 * Verbindungsfehler, 5xx oder 429; ein POST nie (eine zweite Bezahlseite nach einer Zeitüberschreitung wäre eine doppelte Sitzung).
 *
 * Der Seitenaufbau ruft diese Klasse nicht für den Plankatalog auf: Den liest die Artikelseite aus dem Speicher (`Plankatalog`), abgeglichen wird
 * im Hintergrund (FK-AP-90).
 */
final class Portal {
	private const ZEITLIMIT            = 10;
	private const ZEITLIMIT_KUENDIGUNG = 5;
	private const ZEITLIMIT_KONTO      = 5;

	public static function adresse(): string {
		return rtrim( (string) get_option( Kennung::option( 'portal_url' ), '' ), '/' );
	}

	public static function schluessel(): string {
		return (string) get_option( Kennung::option( 'shop_token' ), '' );
	}

	public static function konfiguriert(): bool {
		return self::adresse() !== '' && self::schluessel() !== '';
	}

	/** @return array{status:int, body:?array, fehler:?string} */
	public static function verify(): array {
		return self::anfrage( 'GET', 'verify', null, true );
	}

	/**
	 * @param int  $zeitlimit    Sekunden; der Plan-Abgleich nimmt 3 s, damit ein hängendes Portal nichts blockiert
	 * @param bool $wiederholen  lesend und bei Verbindungsfehler, 5xx oder 429 einmal wiederholen
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function plans( int $zeitlimit = self::ZEITLIMIT, bool $wiederholen = true ): array {
		return self::anfrage( 'GET', 'plans', null, $wiederholen, $zeitlimit );
	}

	/**
	 * Fassung und Adressen melden (`PUT /api/v1/settings`). Schreibend, also ohne Wiederholung.
	 *
	 * @param array<string, string> $einstellungen
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function einstellungen( array $einstellungen ): array {
		return self::anfrage( 'PUT', 'settings', array( 'plugin_version' => Kennung::VERSION, 'settings' => $einstellungen ), false );
	}

	/**
	 * Stand der Erstzahlung einer Bestellung (`GET payments/order/{id}`) — eine Quelle für Rückkehr und Anstoß (`Bestellstand`). Lesend, also mit
	 * einer Wiederholung bei Verbindungsfehler, 5xx oder 429.
	 *
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function bestellstand( string $bestellung, bool $wiederholen = true ): array {
		if ( 1 !== preg_match( '/^[0-9]{1,20}$/', $bestellung ) ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Invalid order identifier.' );
		}
		return self::anfrage( 'GET', 'payments/order/' . $bestellung, null, $wiederholen );
	}

	/**
	 * Kündigungserklärung (§ 312k BGB) melden (`POST cancellation-declarations`): Zeitlimit 5 s, kein Wiederholen. Eine Zeitüberschreitung lässt die
	 * Erklärung im Shop liegen, die Nachstellung holt sie nach. Kennung und Zugang der Nutzlast machen eine doppelte Meldung unschädlich.
	 *
	 * @param array<string, mixed> $nutzlast
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function kuendigung_melden( array $nutzlast ): array {
		return self::anfrage( 'POST', 'cancellation-declarations', $nutzlast, false, self::ZEITLIMIT_KUENDIGUNG );
	}

	/**
	 * Die Abos eines Kunden (`GET subscriptions/customer`), Kennung = WordPress-Benutzer-ID. Das Portal prüft hier nur den Shop, nicht den Kunden:
	 * Eigentum prüft `Kontodienst`. Ohne Wiederholung (Seitenaufruf des Kunden, ein Lesezugriff je Aufruf), kurzes Zeitlimit.
	 *
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function abos_des_kunden( string $kennung ): array {
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/', $kennung ) ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Invalid customer identifier.' );
		}
		return self::anfrage( 'GET', 'subscriptions/customer?customer_external_id=' . $kennung, null, false, self::ZEITLIMIT_KONTO );
	}

	/**
	 * Aktion des Kunden an einem Abo (`pause`, `resume`, `cancel`): schreibend, also ohne Wiederholung. Gekündigt wird nie sofort, sondern zum Ende der
	 * Laufzeit (kein `immediately`).
	 *
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function abo_aktion( int $abo, string $aktion ): array {
		if ( $abo < 1 || ! in_array( $aktion, array( 'pause', 'resume', 'cancel' ), true ) ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Invalid subscription action.' );
		}
		return self::anfrage( 'POST', 'subscriptions/' . $abo . '/' . $aktion, null, false, self::ZEITLIMIT_KONTO );
	}

	/** @return array{status:int, body:?array, fehler:?string} */
	public static function checkout_session( array $daten ): array {
		return self::anfrage( 'POST', 'payments/checkout-session', $daten, false );
	}

	/** Stand einer Bezahlseite nach der Rückkehr — an die Bestellung gebunden (`order_id`), sonst bezahlte eine fremde Sitzung diese Bestellung. Ohne Wiederholung: Der Besucher löst den Aufruf aus (SEC-2). */
	public static function checkout_session_stand( string $sitzung, string $bestellung ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,255}$/', $sitzung ) || '' === $bestellung ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Invalid session identifier.' );
		}
		return self::anfrage( 'GET', 'payments/checkout-session/' . $sitzung . '?order_id=' . rawurlencode( $bestellung ), null, false );
	}

	/** @return array{status:int, body:?array, fehler:?string} */
	private static function anfrage( string $methode, string $pfad, ?array $json, bool $wiederholen, int $zeitlimit = self::ZEITLIMIT ): array {
		if ( ! self::konfiguriert() ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Portal address or shop key is missing.' );
		}
		$adresse = self::adresse();
		// Der Schlüssel geht nur über eine gesicherte Verbindung; im lokalen Test erlaubt WordPress http (WP_ENVIRONMENT_TYPE).
		if ( 0 !== strpos( $adresse, 'https://' ) && 'local' !== wp_get_environment_type() ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'The portal address must start with https://.' );
		}
		$args = array(
			'method'      => $methode,
			'timeout'     => $zeitlimit,
			'redirection' => 0,
			'headers'     => array(
				'Accept'             => 'application/json',
				'X-Shop-Token'       => self::schluessel(),
				'X-Plugin-Version'   => Kennung::VERSION,
				'X-Platform'         => 'woocommerce',
				'X-Platform-Version' => defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : '',
				'User-Agent'         => 'CNP-WooCommerce-Plugin/' . Kennung::VERSION,
			),
		);
		if ( null !== $json ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $json );
		}

		$versuche = $wiederholen ? 2 : 1;
		$antwort  = null;
		for ( $i = 0; $i < $versuche; $i++ ) {
			$antwort = wp_remote_request( $adresse . '/api/v1/' . $pfad, $args );
			if ( is_wp_error( $antwort ) ) {
				continue; // Verbindungsfehler: noch einmal (nur lesend).
			}
			$status = (int) wp_remote_retrieve_response_code( $antwort );
			if ( 429 === $status || $status >= 500 ) {
				continue;
			}
			break;
		}
		if ( is_wp_error( $antwort ) ) {
			return array( 'status' => 0, 'body' => null, 'fehler' => 'Portal not reachable.' );
		}
		$daten = json_decode( (string) wp_remote_retrieve_body( $antwort ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $antwort ),
			'body'   => is_array( $daten ) ? $daten : null,
			'fehler' => null,
		);
	}
}
