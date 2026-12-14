<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Selbstauskunft: Das Plugin meldet dem Portal seine Fassung über `GET /api/v1/verify` (Kopf `X-Plugin-Version`). Das Portal lernt sie nur so; ohne
 * Meldung bliebe eine Sperre für „zu alte Fassung“ nach einem Update bestehen. Gemeldet wird nach dem Verbinden und nach jedem Plugin-Update, im
 * Hintergrund (`Hintergrund`), nie im Seitenaufbau.
 *
 * Teil a: Nach grünem `verify` meldet `PUT /api/v1/settings` die Webhook-Adresse, so wie WordPress sie bildet (`rest_url`; bei einfachen Permalinks
 * die Form `?rest_route=`). Das Portal nimmt sie nur mit dem Host der Shop-Adresse an. Teil b: dazu die Adresse der Kündigungsseite (`cancellation_url`, `null` ohne Seite). Teil c: dazu die Adresse von „Mein Konto“ (`account_url`, `null`, wenn WooCommerce keine liefert), damit Links in Mails des Portals auf einem deutschen Shop nicht auf `/my-account` (404) zeigen.
 */
final class Selbstauskunft {
	public static function hooks(): void {
		// Ändert sich eine Adresse (Permalinks, Website-Adresse, Name oder Zustand der Kündigungsseite), gilt die gemeldete nicht mehr: neu melden.
		foreach ( array( 'update_option_permalink_structure', 'update_option_home', 'update_option_siteurl', 'update_option_woocommerce_myaccount_page_id' ) as $haken ) {
			add_action( $haken, array( __CLASS__, 'neu_melden' ) );
		}
		add_action( 'post_updated', array( __CLASS__, 'seite_geaendert' ), 10, 1 );
		add_action( 'trashed_post', array( __CLASS__, 'seite_geaendert' ), 10, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'seite_geaendert' ), 10, 1 );
	}

	/** Der Meldestand gilt nicht mehr; die nächste Seite plant die Meldung im Hintergrund ein. */
	public static function neu_melden(): void {
		delete_option( Kennung::option( 'reported_version' ) );
	}

	public static function seite_geaendert( mixed $beitrag = 0 ): void {
		// Die Seite der Kündigung und die „Mein Konto“-Seite: Ändert sich ihre Adresse (Titel, Kurzname), gilt die gemeldete nicht mehr.
		if ( (int) $beitrag > 0 && ( (int) $beitrag === Kuendigungsseite::seite_id() || (int) $beitrag === (int) get_option( 'woocommerce_myaccount_page_id', 0 ) ) ) {
			self::neu_melden();
		}
	}

	/** Ist die zuletzt gemeldete Fassung eine andere als die des Plugins? */
	public static function faellig(): bool {
		return Portal::konfiguriert() && get_option( Kennung::option( 'reported_version' ) ) !== Kennung::VERSION;
	}

	/**
	 * Fassung melden und das Ergebnis merken (Anzeige im Admin). Nur eine Antwort 200 gilt als gemeldet; bei 401 oder einem Ausfall bleibt die Meldung offen.
	 *
	 * @return array{status:int, body:?array, fehler:?string}
	 */
	public static function melden(): array {
		$antwort = Portal::verify();
		if ( 0 === $antwort['status'] && ! Portal::konfiguriert() ) {
			return $antwort; // nichts gesendet, nichts zu merken
		}
		update_option(
			Kennung::option( 'last_check' ),
			array(
				'status' => $antwort['status'],
				'zeit'   => time(),
				'shop'   => is_string( $antwort['body']['data']['shop']['name'] ?? null ) ? $antwort['body']['data']['shop']['name'] : '',
			),
			false
		);
		if ( 200 === $antwort['status'] ) {
			// Erst mit gemeldeter Adresse gilt die Fassung als gemeldet: Scheitert das PUT, versucht die nächste Meldung es erneut.
			// Die Kündigungsadresse ist leer (`null`), solange es die Seite nicht gibt: nie erfunden, und eine alte Meldung wird zurückgenommen.
			$einstellungen = Portal::einstellungen(
				array(
					'webhook_url'      => self::webhook_adresse(),
					'cancellation_url' => Kuendigungsseite::adresse(),
					'account_url'      => Kundenkonto::kontoadresse(),
				)
			);
			if ( 200 === $einstellungen['status'] ) {
				update_option( Kennung::option( 'reported_version' ), Kennung::VERSION, false );
				delete_transient( Kennung::transient( 'report_pending' ) );
			}
		}
		return $antwort;
	}

	/** Adresse des Webhook-Endpunkts dieser Installation (Unterordner und Permalink-Einstellung inbegriffen). */
	public static function webhook_adresse(): string {
		return rest_url( Kennung::REST_NAMENSRAUM . '/webhook' );
	}
}
