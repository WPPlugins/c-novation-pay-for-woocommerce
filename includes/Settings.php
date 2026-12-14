<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Einstellungen im WordPress-Admin (WooCommerce → c-novation pay): Portal-Adresse, Shop-Schlüssel, Webhook-Geheimnis, „Verbindung prüfen“.
 * Hinweise im Admin bei fehlendem Schlüssel, falscher Währung und bei einer abgelehnten Prüfung (401). Kein Hinweis zu den Permalinks: Der Webhook
 * ist auch unter „Einfach“ erreichbar (`?rest_route=`, `rest_url()` meldet die passende Form, `Selbstauskunft`; QA23-1).
 *
 * Die Seite ruft das Portal nur auf den Knopf „Verbindung prüfen“ (eigene Anfrage des Admins), nie beim Aufbau. Texte für den Admin sind neutral ohne Anrede.
 *
 * CNP-231 g (wordpress.org Guidelines 6, 7, 11): Die Seite nennt Portal-Konto, Gebühr und die Links zu AGB und Datenschutz. Jeder Hinweis ist
 * wegklickbar; das Ergebnis der Prüfung und der Hinweis auf WooCommerce Subscriptions erscheinen nur auf dieser Seite, die übrigen vergehen,
 * sobald der Grund behoben ist. „Daten behalten“ steuert die Deinstallation (`Deinstallation`).
 *
 * Nur für Administratoren (`manage_options`, SEC-4): Das Speichern über `options.php` verlangt es ohnehin, und Portal-Schlüssel gehören nicht in die Hand eines Shop-Managers.
 */
final class Settings {
	public static function hooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menue' ) );
		add_action( 'admin_init', array( __CLASS__, 'registrieren' ) );
		add_action( 'admin_post_' . Kennung::haken( 'verify' ), array( __CLASS__, 'pruefen' ) );
		add_action( 'admin_post_' . Kennung::haken( 'redeliver_now' ), array( __CLASS__, 'kuendigungen_senden' ) );
		add_action( 'admin_notices', array( __CLASS__, 'hinweise' ) );
	}

	public static function menue(): void {
		add_submenu_page( 'woocommerce', __( 'c-novation pay', 'c-novation-pay-for-woocommerce' ), __( 'c-novation pay', 'c-novation-pay-for-woocommerce' ), 'manage_options', Kennung::PRAEFIX, array( __CLASS__, 'seite' ) );
	}

	public static function registrieren(): void {
		// Ein Aufruf der Einstellungen stößt wartende Kündigungen an (nur eingereiht, die Seite wartet nicht darauf); der Besucher-Seitenaufbau tut das nie.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur gelesen, um die Seite zu erkennen; es wird nichts verändert
		if ( isset( $_GET['page'] ) && Kennung::PRAEFIX === sanitize_key( wp_unslash( $_GET['page'] ) ) && current_user_can( 'manage_options' ) ) {
			Hintergrund::nachstellung_anstossen();
			Kuendigungszustellung::taeglich_aufraeumen();
		}
		register_setting( Kennung::PRAEFIX, Kennung::option( 'portal_url' ), array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'adresse_bereinigen' ) ) );
		register_setting( Kennung::PRAEFIX, Kennung::option( 'shop_token' ), array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'geheimnis_bereinigen_token' ) ) );
		register_setting( Kennung::PRAEFIX, Kennung::option( 'webhook_secret' ), array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'geheimnis_bereinigen_webhook' ) ) );
		register_setting( Kennung::PRAEFIX, Kennung::option( 'keep_data' ), array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'ja_nein_bereinigen' ) ) );
	}

	/** Kästchen: nur `'1'` gilt als an, alles andere als aus (Standard aus: Deinstallation räumt auf). */
	public static function ja_nein_bereinigen( $wert ): string {
		return '1' === (string) $wert ? '1' : '';
	}

	/** Ist die eigene Einstellungsseite geöffnet? Nur gelesen, um Hinweise auf diese Seite zu beschränken. */
	private static function eigene_seite(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur gelesen, es wird nichts verändert
		return isset( $_GET['page'] ) && Kennung::PRAEFIX === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Was das Plugin voraussetzt und kostet (Guideline 6/7): Konto im Portal, Gebühr nach Paket, AGB und Datenschutz. Ein Block, auch für Tests.
	 */
	public static function dienst_hinweis(): string {
		$link = static function ( string $url, string $text ): string {
			// QA23-4: Ein Link in einem neuen Tab sagt das dem Screenreader an.
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text )
				. ' <span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'c-novation-pay-for-woocommerce' ) . '</span></a>';
		};
		$absaetze = array(
			sprintf(
				/* translators: %s: link "create an account" */
				esc_html__( 'This plugin connects the shop to the c-novation pay portal (app.c-novation-pay.de). A portal account is required (%s); plans, payments with Stripe or Mollie and contracts are managed there.', 'c-novation-pay-for-woocommerce' ),
				$link( Kennung::REGISTRIEREN_URL, __( 'create an account', 'c-novation-pay-for-woocommerce' ) )
			),
			sprintf(
				/* translators: %s: link "price list" */
				esc_html__( 'The plugin is free. c-novation pay charges a transaction fee per successful payment and, depending on the package, a monthly fee; see the %s.', 'c-novation-pay-for-woocommerce' ),
				$link( Kennung::PREISE_URL, __( 'price list', 'c-novation-pay-for-woocommerce' ) )
			),
			sprintf(
				/* translators: 1: link "terms", 2: link "privacy policy" */
				esc_html__( 'Nothing is sent to the portal before a shop key is entered. Legal: %1$s, %2$s.', 'c-novation-pay-for-woocommerce' ),
				$link( Kennung::AGB_URL, __( 'Terms', 'c-novation-pay-for-woocommerce' ) ),
				$link( Kennung::DATENSCHUTZ_URL, __( 'Privacy policy', 'c-novation-pay-for-woocommerce' ) )
			),
		);
		return '<div class="card"><p>' . implode( '</p><p>', $absaetze ) . '</p></div>';
	}

	public static function adresse_bereinigen( $wert ): string {
		$wert = esc_url_raw( trim( (string) $wert ), array( 'https', 'http' ) );
		return rtrim( $wert, '/' );
	}

	/** Ein leeres Feld lässt das gespeicherte Geheimnis stehen (es wird nie wieder angezeigt). */
	public static function geheimnis_bereinigen_token( $wert ): string {
		$wert = trim( sanitize_text_field( (string) $wert ) );
		return '' === $wert ? (string) get_option( Kennung::option( 'shop_token' ), '' ) : $wert;
	}

	public static function geheimnis_bereinigen_webhook( $wert ): string {
		$wert = trim( sanitize_text_field( (string) $wert ) );
		return '' === $wert ? (string) get_option( Kennung::option( 'webhook_secret' ), '' ) : $wert;
	}

	public static function seite(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$webhook   = rest_url( Kennung::REST_NAMENSRAUM . '/webhook' );
		$gespeichert = __( '(saved, enter again to change)', 'c-novation-pay-for-woocommerce' );
		$feld_url    = Kennung::option( 'portal_url' );
		$feld_token  = Kennung::option( 'shop_token' );
		$feld_geheim = Kennung::option( 'webhook_secret' );
		$feld_behalten = Kennung::option( 'keep_data' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'c-novation pay', 'c-novation-pay-for-woocommerce' ); ?></h1>
			<?php echo wp_kses_post( self::dienst_hinweis() ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( Kennung::PRAEFIX ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $feld_url ); ?>"><?php esc_html_e( 'Portal address', 'c-novation-pay-for-woocommerce' ); ?></label></th>
						<td><input name="<?php echo esc_attr( $feld_url ); ?>" id="<?php echo esc_attr( $feld_url ); ?>" type="url" class="regular-text" value="<?php echo esc_attr( (string) get_option( $feld_url, '' ) ); ?>" placeholder="https://app.c-novation-pay.de"></td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $feld_token ); ?>"><?php esc_html_e( 'Shop key', 'c-novation-pay-for-woocommerce' ); ?></label></th>
						<td><input name="<?php echo esc_attr( $feld_token ); ?>" id="<?php echo esc_attr( $feld_token ); ?>" type="password" autocomplete="off" class="regular-text" value="" placeholder="<?php echo esc_attr( '' !== Portal::schluessel() ? $gespeichert : '' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $feld_geheim ); ?>"><?php esc_html_e( 'Webhook secret', 'c-novation-pay-for-woocommerce' ); ?></label></th>
						<td><input name="<?php echo esc_attr( $feld_geheim ); ?>" id="<?php echo esc_attr( $feld_geheim ); ?>" type="password" autocomplete="off" class="regular-text" value="" placeholder="<?php echo esc_attr( '' !== (string) get_option( $feld_geheim, '' ) ? $gespeichert : '' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Deleting the plugin', 'c-novation-pay-for-woocommerce' ); ?></th>
						<td>
							<label for="<?php echo esc_attr( $feld_behalten ); ?>">
								<input name="<?php echo esc_attr( $feld_behalten ); ?>" id="<?php echo esc_attr( $feld_behalten ); ?>" type="checkbox" value="1" <?php checked( '1', (string) get_option( $feld_behalten, '' ) ); ?>>
								<?php esc_html_e( 'Keep settings and data when the plugin is deleted', 'c-novation-pay-for-woocommerce' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off: deleting the plugin removes its settings, tables and the cancellation page. Cancellations not yet delivered to the portal are kept in both cases.', 'c-novation-pay-for-woocommerce' ); ?></p>
							<p class="description"><?php esc_html_e( 'On: the shop key and the webhook secret stay in the database. Revoke them in the portal if the shop will not be connected again.', 'c-novation-pay-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save', 'c-novation-pay-for-woocommerce' ) ); ?>
			</form>
			<p>
				<?php esc_html_e( 'Webhook address (reported to the portal when the connection is verified):', 'c-novation-pay-for-woocommerce' ); ?>
				<code><?php echo esc_html( $webhook ); ?></code>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Kennung::haken( 'verify' ) ); ?>">
				<?php wp_nonce_field( Kennung::haken( 'verify' ) ); ?>
				<?php submit_button( __( 'Verify connection', 'c-novation-pay-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php if ( Kuendigungsablage::anzahl_offen() > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Kennung::haken( 'redeliver_now' ) ); ?>">
					<?php wp_nonce_field( Kennung::haken( 'redeliver_now' ) ); ?>
					<?php submit_button( __( 'Send now', 'c-novation-pay-for-woocommerce' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/** „Verbindung prüfen“: `GET /api/v1/verify` (zugleich die Meldung der Fassung), Ergebnis wird gemerkt und im Admin gezeigt. */
	public static function pruefen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No permission.', 'c-novation-pay-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Kennung::haken( 'verify' ) );

		self::verbinden_und_abgleichen();
		wp_safe_redirect( admin_url( 'admin.php?page=' . Kennung::PRAEFIX ) );
		exit;
	}

	/**
	 * Prüfung melden und, wenn sie grün ist, den Plankatalog sofort abgleichen (AC-231a-7, E1): Läuft die Warteschlange im Shop nie (Loopback
	 * gesperrt), zeigt die erste Artikelseite sonst keine Abo-Box. Dies ist eine Admin-Anfrage; die Artikelseite fragt das Portal nie.
	 *
	 * @return array{status:int, body:mixed}
	 */
	public static function verbinden_und_abgleichen(): array {
		$antwort = Selbstauskunft::melden();
		if ( 200 === $antwort['status'] ) {
			Plankatalog::abgleichen();
		}
		return $antwort;
	}

	/** „Jetzt senden“: wartende Kündigungen sofort erneut melden (höchstens fünf je Klick), danach zurück zur Einstellungsseite. */
	public static function kuendigungen_senden(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No permission.', 'c-novation-pay-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Kennung::haken( 'redeliver_now' ) );

		Kuendigungszustellung::nachstellen_alle();
		wp_safe_redirect( admin_url( 'admin.php?page=' . Kennung::PRAEFIX ) );
		exit;
	}

	/**
	 * Hinweise zur Kündigungsschaltfläche (§ 312k BGB): wartende Erklärungen (Anzeige, damit die Nachstellung nie unbemerkt hängt) und eine fehlende Seite.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function kuendigungs_hinweise(): array {
		$meldungen = array();
		$offen     = Kuendigungsablage::anzahl_offen();
		if ( $offen > 0 ) {
			$meldungen[] = array( 'warning', sprintf( /* translators: %d: number of cancellations */ __( 'c-novation pay: Cancellations not yet delivered to the portal: %d. The declarations are stored in the shop and are sent again automatically.', 'c-novation-pay-for-woocommerce' ), $offen ) );
		}
		if ( ! Kuendigungsseite::seite_vorhanden() ) {
			$meldungen[] = array( 'error', __( 'c-novation pay: The page “Cancel contracts here” (§ 312k BGB) is missing or not published. Deactivate and reactivate the plugin to create it again.', 'c-novation-pay-for-woocommerce' ) );
		}
		return $meldungen;
	}

	/** AC-231a-5 (b): Läuft WooCommerce Subscriptions? Erkannt an seinen Hauptklassen (auch der eigenständige Kern). */
	public static function woo_subscriptions_aktiv(): bool {
		return class_exists( 'WC_Subscriptions', false ) || class_exists( 'WC_Subscriptions_Core_Plugin', false );
	}

	/** Läuft gerade `plugins.php`? Dort darf das Plugin hinweisen, auf anderen fremden Seiten nicht (Guideline 11). */
	private static function auf_plugin_liste(): bool {
		global $pagenow;
		return 'plugins.php' === ( $pagenow ?? '' );
	}

	/** „WooCommerce zu alt“: ein Fehler, der das Plugin stilllegt, deshalb auf jeder Seite, aber nur für Administratoren. */
	public static function zu_alt_hinweis( string $fassung ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			esc_html( sprintf( /* translators: 1: required WooCommerce version, 2: installed version */ __( 'c-novation pay needs WooCommerce %1$s or newer (installed: %2$s). Please update WooCommerce first.', 'c-novation-pay-for-woocommerce' ), Install::WOOCOMMERCE_MINDESTENS, $fassung ) )
		);
	}

	/** Hinweise nur auf der eigenen Einstellungsseite und auf `plugins.php` (Guideline 11: keine Dauerhinweise auf jeder Admin-Seite). */
	public static function hinweise(): void {
		if ( ! current_user_can( 'manage_options' ) || ! ( self::eigene_seite() || self::auf_plugin_liste() ) ) {
			return;
		}
		$meldungen = array();
		if ( ! Portal::konfiguriert() ) {
			$meldungen[] = array( 'warning', __( 'c-novation pay: Portal address or shop key is missing. There is no subscription option, the checkout stays unchanged.', 'c-novation-pay-for-woocommerce' ) );
		}
		if ( 'EUR' !== get_woocommerce_currency() ) {
			$meldungen[] = array( 'warning', __( 'c-novation pay only supports euro. While the shop uses another currency, there is no subscription option.', 'c-novation-pay-for-woocommerce' ) );
		}
		if ( self::woo_subscriptions_aktiv() && self::eigene_seite() ) {
			$meldungen[] = array( 'warning', __( 'c-novation pay: WooCommerce Subscriptions is active. Products of that plugin are not sold as c-novation pay subscriptions. Assign c-novation pay plans only to simple or variable products.', 'c-novation-pay-for-woocommerce' ) );
		}
		$meldungen = array_merge( $meldungen, self::kuendigungs_hinweise() );
		$letzte    = get_option( Kennung::option( 'last_check' ) );
		// Ergebnis der Prüfung nur auf der eigenen Seite (sonst ein Dauerhinweis auf jeder Admin-Seite, Guideline 11).
		if ( self::eigene_seite() && is_array( $letzte ) && isset( $letzte['status'] ) ) {
			if ( 200 === (int) $letzte['status'] ) {
				$meldungen[] = array( 'success', sprintf( /* translators: %s: shop name in the portal */ __( 'c-novation pay: Connection established (shop in the portal: %s).', 'c-novation-pay-for-woocommerce' ), (string) $letzte['shop'] ) );
			} elseif ( in_array( (int) $letzte['status'], array( 401, 403 ), true ) ) {
				$meldungen[] = array( 'error', __( 'c-novation pay: The portal rejects the shop key (401). Please enter the key from the portal again.', 'c-novation-pay-for-woocommerce' ) );
			} else {
				$meldungen[] = array( 'error', __( 'c-novation pay: The portal is not reachable or answers with an error. The subscription option stays off until the connection is established.', 'c-novation-pay-for-woocommerce' ) );
			}
		}
		foreach ( $meldungen as $m ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $m[0] ), esc_html( $m[1] ) );
		}
	}
}
