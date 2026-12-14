<?php
namespace CNovationPay\WooCommerce;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Empfang der Portal-Ereignisse: `POST /wp-json/<Namensraum>/webhook` (Namensraum: `Kennung::REST_NAMENSRAUM`) (Adresse aus `Shop::getWebhookUrlAttribute`).
 *
 * Ohne WordPress-Anmeldung (`permission_callback` offen, wie jede Webhook-Route): Das Portal weist sich allein über die Signatur aus.
 * Prüfung wie im JTL- und im Shopware-Plugin: HMAC-SHA256 über den rohen Körper mit dem Webhook-Geheimnis des Shops (`X-CNP-Signature`),
 * Zeitstempel höchstens 600 s alt. Fehlt das Geheimnis: 500, nichts verarbeitet (FK-2). Nur `order.created` wird verarbeitet, alles andere
 * mit 200 quittiert (das Portal wiederholt sonst).
 */
final class Webhook {
	private const FENSTER_SEKUNDEN = 600;

	public static function hooks(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'route' ) );
	}

	public static function route(): void {
		register_rest_route(
			Kennung::REST_NAMENSRAUM,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'empfangen' ),
				// Offen mit Absicht: Das Portal hat kein WordPress-Konto. Die Echtheit prüft `empfangen()` über die Signatur.
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function empfangen( WP_REST_Request $anfrage ): WP_REST_Response {
		$geheimnis = (string) get_option( Kennung::option( 'webhook_secret' ), '' );
		if ( '' === $geheimnis ) {
			return self::antwort( 500, false, 'Webhook secret not configured' );
		}
		$roh      = (string) $anfrage->get_body();
		$signatur = (string) $anfrage->get_header( 'X-CNP-Signature' );
		if ( '' === $signatur || ! hash_equals( hash_hmac( 'sha256', $roh, $geheimnis ), $signatur ) ) {
			return self::antwort( 401, false, 'Invalid signature' );
		}
		$daten = json_decode( $roh, true );
		if ( ! is_array( $daten ) ) {
			return self::antwort( 400, false, 'Invalid payload' );
		}
		$zeit = is_string( $daten['timestamp'] ?? null ) ? strtotime( $daten['timestamp'] ) : false;
		if ( false === $zeit || abs( time() - $zeit ) > self::FENSTER_SEKUNDEN ) {
			return self::antwort( 401, false, 'Stale or missing timestamp' );
		}
		// Echt und frisch: Das ist ein guter Zeitpunkt, wartende Kündigungen erneut zu melden (nur eingereiht, die Antwort wartet nicht darauf).
		Hintergrund::nachstellung_anstossen();
		if ( 'payment.initial_paid' === ( $daten['event'] ?? null ) ) {
			return self::erstzahlung( is_array( $daten['data'] ?? null ) ? $daten['data'] : array() );
		}
		if ( 'order.created' !== ( $daten['event'] ?? null ) ) {
			return self::antwort( 200, true, 'Ignored' );
		}

		$data      = is_array( $daten['data'] ?? null ) ? $daten['data'] : array();
		$schluessel = is_array( $data['order'] ?? null ) ? ( $data['order']['idempotency_key'] ?? null ) : null;
		// Ohne Schlüssel ist keine Doppelprüfung möglich: nichts anlegen, und bewusst ohne Kennwort (das Portal wiederholt und meldet selbst).
		if ( ! is_string( $schluessel ) || '' === trim( $schluessel ) ) {
			return self::antwort( 400, false, 'idempotency_key missing' );
		}
		if ( strlen( $schluessel ) > Folgebestellung::SCHLUESSEL_MAX ) {
			return self::antwort( 400, false, 'idempotency_key too long' );
		}

		try {
			$ergebnis = Folgebestellung::anlegen( $data );
		} catch ( \Throwable $e ) {
			// Unerwartet (Datenbank, WooCommerce): Serverfehler, damit das Portal wiederholt. Kein Kennwort, keine Kundendaten in der Antwort.
			wc_get_logger()->error( 'Follow-up order ended with a server error: ' . get_class( $e ), array( 'source' => Kennung::SLUG ) );
			return self::antwort( 500, false, 'Order could not be created, retry later' );
		}
		if ( null !== $ergebnis['fehler'] ) {
			return new WP_REST_Response( array( 'success' => false, 'data' => array( 'error_code' => $ergebnis['fehler'] ) ), 422 );
		}
		return new WP_REST_Response( array( 'success' => true, 'data' => array( 'shop_order_id' => $ergebnis['bestellnummer'] ) ), 200 );
	}

	/**
	 * AC-231a-4: Anstoß nach der bezahlten Erstzahlung — kein Beleg, das Plugin fragt das Portal selbst (`Bestellstand`). Antwortvertrag wie JTL und
	 * Shopware: `data.erstzahlung` (+ `grund`, `erwartet_cent`, `erhalten_cent` bei Abweichung). Unerwartet: 500, damit das Portal wiederholt.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function erstzahlung( array $data ): WP_REST_Response {
		try {
			$ergebnis = Bestellstand::fuer_bestellung( $data['initial_order_id'] ?? null );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( 'Initial payment ended with a server error: ' . get_class( $e ), array( 'source' => Kennung::SLUG ) );
			return self::antwort( 500, false, 'Initial payment could not be processed, retry later' );
		}
		return new WP_REST_Response( array( 'success' => true, 'message' => 'Initial payment processed', 'data' => $ergebnis ), 200 );
	}

	private static function antwort( int $status, bool $erfolg, string $text ): WP_REST_Response {
		return new WP_REST_Response( array( 'success' => $erfolg, 'message' => $text ), $status );
	}
}
