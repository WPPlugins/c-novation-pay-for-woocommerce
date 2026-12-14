<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Anbindung der Kündigungsablage an die Datenschutz-Werkzeuge von WordPress (Werkzeuge → Personenbezogene Daten exportieren bzw. löschen): Auskunft und
 * Löschung über die E-Mail-Adresse der Erklärung (Art. 15, 17 DSGVO). Klartext liegt nur bei Erklärungen, die noch nicht zugestellt wurden; zugestellte
 * und geparkte Zeilen tragen keine Adresse mehr.
 *
 * Eine noch nicht zugestellte Erklärung bleibt bei einer Löschanfrage stehen, bis sie zugestellt ist: Sie ist der Nachweis der Kündigung nach
 * § 312k BGB (Art. 17 Abs. 3 Buchst. e DSGVO), wie bei der Deinstallation. Nach der Zustellung trägt sie keinen Klartext mehr (Entscheidung
 * Dirigent 25.11.2026). WordPress zeigt dem Händler „behalten“ mit Begründung.
 */
final class Datenschutz {
	private const SEITENGROESSE = 100;

	public static function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter_anmelden' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser_anmelden' ) );
		add_action( 'admin_init', array( __CLASS__, 'textvorschlag' ) );
	}

	/** Textvorschlag für die Datenschutzerklärung des Händlers (Einstellungen → Datenschutz). */
	public static function textvorschlag(): void {
		// `admin_init`: Dort ist die Funktion geladen (wp-admin/includes/plugin.php).
		wp_add_privacy_policy_content(
			'c-novation pay',
			'<p>' . esc_html( self::text_aufbewahrung() ) . '</p><p>' . esc_html( self::text_ip_adresse() ) . '</p>'
		);
	}

	/** SEC-231g-1: Die Kündigungsseite sendet die IP-Adresse mit (`Kuendigungszustellung::nutzlast()`, `client_ip`); das Portal speichert nur einen Hash. */
	public static function text_ip_adresse(): string {
		return __( 'When a customer uses the cancellation page, the shop sends the IP address of the visitor to c-novation pay together with the declaration; the portal stores it only as a hash to limit abuse.', 'c-novation-pay-for-woocommerce' );
	}

	/** Ein Satz für Löschantwort, Textvorschlag und readme: warum eine offene Erklärung bleibt. */
	public static function text_aufbewahrung(): string {
		return __( 'A cancellation declaration made via the cancellation page is kept in the shop until it has reached c-novation pay, at most 30 days, as proof of the cancellation under § 312k BGB (Art. 17(3)(e) GDPR); a deletion request does not remove it before then. After delivery the shop no longer stores the e-mail address, order number or reason.', 'c-novation-pay-for-woocommerce' );
	}

	/**
	 * @param array<string, mixed> $exporter
	 * @return array<string, mixed>
	 */
	public static function exporter_anmelden( array $exporter ): array {
		$exporter[ Kennung::PRAEFIX . '-cancellations' ] = array(
			'exporter_friendly_name' => __( 'Cancellation declarations', 'c-novation-pay-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'exportieren' ),
		);
		return $exporter;
	}

	/**
	 * @param array<string, mixed> $eraser
	 * @return array<string, mixed>
	 */
	public static function eraser_anmelden( array $eraser ): array {
		$eraser[ Kennung::PRAEFIX . '-cancellations' ] = array(
			'eraser_friendly_name' => __( 'Cancellation declarations', 'c-novation-pay-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'loeschen' ),
		);
		return $eraser;
	}

	/** @return array{data: list<array<string, mixed>>, done: bool} */
	public static function exportieren( string $email, int $seite = 1 ): array {
		$daten = array();
		foreach ( Kuendigungsablage::zu_email( Kuendigungseingaben::emailNormalisieren( $email ) ) as $z ) {
			$felder = array(
				array( 'name' => __( 'Type of cancellation', 'c-novation-pay-for-woocommerce' ), 'value' => $z['art'] ),
				array( 'name' => __( 'Email address', 'c-novation-pay-for-woocommerce' ), 'value' => $z['email'] ),
				array( 'name' => __( 'Order number', 'c-novation-pay-for-woocommerce' ), 'value' => $z['bestellnummer'] ),
				array( 'name' => __( 'Received at', 'c-novation-pay-for-woocommerce' ), 'value' => $z['zugang']->format( 'Y-m-d H:i:s' ) . ' UTC' ),
			);
			if ( '' !== $z['grund'] ) {
				$felder[] = array( 'name' => __( 'Reason', 'c-novation-pay-for-woocommerce' ), 'value' => $z['grund'] );
			}
			if ( null !== $z['wunschtermin'] ) {
				$felder[] = array( 'name' => __( 'Requested date', 'c-novation-pay-for-woocommerce' ), 'value' => $z['wunschtermin'] );
			}
			$daten[] = array(
				'group_id'    => Kennung::PRAEFIX . '-cancellations',
				'group_label' => __( 'Cancellation declarations', 'c-novation-pay-for-woocommerce' ),
				'item_id'     => Kennung::PRAEFIX . '-cancellation-' . $z['kennung'],
				'data'        => $felder,
			);
		}
		return array(
			'data' => $daten,
			'done' => true,
		);
	}

	/** @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool} */
	public static function loeschen( string $email, int $seite = 1 ): array {
		$email    = Kuendigungseingaben::emailNormalisieren( $email );
		$offen    = 0;
		foreach ( Kuendigungsablage::zu_email( $email ) as $z ) {
			if ( Kuendigungsablage::OFFEN === $z['status'] ) {
				++$offen;
			}
		}
		$entfernt = Kuendigungsablage::loeschen_zu_email_ausser_offen( $email );
		return array(
			'items_removed'  => $entfernt > 0,
			'items_retained' => $offen > 0,
			'messages'       => $offen > 0 ? array( self::text_aufbewahrung() ) : array(),
			'done'           => true,
		);
	}
}
