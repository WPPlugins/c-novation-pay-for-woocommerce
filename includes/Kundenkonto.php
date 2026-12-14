<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Kundenkonto „Abonnements und Mieten“ (CNP-231 c): ein Endpunkt unter „Mein Konto“, über den ein angemeldeter Kunde seine Abos sieht und pausiert,
 * fortsetzt oder zum Ende der Laufzeit kündigt. Port von `KundenkontoController` des Shopware-Plugins (CNP-226). Teil f (CNP-228b): Eine Miete wird
 * über denselben Weg beendet (Rückfrage, Zeichen, Drossel, Eigentum, `cancel` zum Periodenende); nur Rückfrage und Meldung sind eigene.
 *
 * - **Nur angemeldet.** Ohne Anmeldung zeigt WooCommerce die Anmeldung; hier geht in dem Fall nichts ans Portal.
 * - **Ein Lesezugriff je Aufruf, gedrosselt** (je Benutzer, je IP). Der Seitenaufbau (Menü, Haken) ruft das Portal nie (FK-AP-90).
 * - **Aktionen** nur mit Formularzeichen (Zweck `kundenkonto`, an den Benutzer gebunden), Drossel je Benutzer und nach der Eigentumsprüfung gegen die
 *   Liste des Benutzers (`Kontodienst`). Danach Post/Redirect/Get; die Meldung folgt dem Ergebnis des Portals (nie eine Erfolgsmeldung ohne Beleg).
 * - Das Abo wird nie mit der Bestell- oder Benutzerkennung eines anderen Kunden gezeigt: ein fremdes Abo ist ein 404.
 *
 * Der Endpunkt wird bei WooCommerce angemeldet (`woocommerce_get_query_vars`): WooCommerce legt die Regel bei `init` an und bei einfachen Permalinks
 * läuft er als Abfrage-Parameter. Die Regeln werden nur nach Aktivierung und Update geleert, nie bei einem gewöhnlichen Seitenaufruf.
 */
final class Kundenkonto {
	public const ENDPUNKT = 'cnpay-subscriptions';

	/** wordpress.org Runde 1 (2.1.2): WordPress-Nonce zusätzlich zum Formularzeichen bei jeder schreibenden Aktion (Pausieren, Fortsetzen, Kündigen). */
	public const NONCE_AKTION = 'cnpay_account_action';
	public const NONCE_FELD   = 'cnpay_account_nonce';

	/** @var array{status:int, html:string, umleiten:?string}|null Ergebnis dieser Anfrage; Anfrage und Ausgabe teilen es */
	private static ?array $zustand = null;

	public static function hooks(): void {
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'abfragevariablen' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menue' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPUNKT . '_title', array( __CLASS__, 'titel' ) );
		add_action( 'woocommerce_account_' . self::ENDPUNKT . '_endpoint', array( __CLASS__, 'ausgeben' ) );
		add_action( 'template_redirect', array( __CLASS__, 'anfrage' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'skripte' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'rewrite_nachholen' ) );
	}

	// ------------------------------------------------------------------ Endpunkt, Menü, Rewrite

	/**
	 * @param array<string, string> $vars
	 * @return array<string, string>
	 */
	public static function abfragevariablen( array $vars ): array {
		$vars[ self::ENDPUNKT ] = self::ENDPUNKT;
		return $vars;
	}

	/**
	 * Der Menüpunkt steht vor „Abmelden“. Ohne Verbindung zum Portal gibt es ihn nicht (nichts, was ins Leere führt, und kein Kontakt vor dem Schlüssel).
	 *
	 * @param array<string, string> $punkte
	 * @return array<string, string>
	 */
	public static function menue( array $punkte ): array {
		if ( ! Portal::konfiguriert() ) {
			return $punkte;
		}
		$neu = array();
		foreach ( $punkte as $schluessel => $text ) {
			if ( 'customer-logout' === $schluessel ) {
				$neu[ self::ENDPUNKT ] = esc_html__( 'Subscriptions and rentals', 'c-novation-pay-for-woocommerce' );
			}
			$neu[ $schluessel ] = $text;
		}
		if ( ! isset( $neu[ self::ENDPUNKT ] ) ) {
			$neu[ self::ENDPUNKT ] = esc_html__( 'Subscriptions and rentals', 'c-novation-pay-for-woocommerce' );
		}
		return $neu;
	}

	public static function titel( mixed $titel = '' ): string {
		return esc_html__( 'Subscriptions and rentals', 'c-novation-pay-for-woocommerce' );
	}

	/** Die Regeln müssen nach Aktivierung und Update neu aufgebaut werden; geleert wird erst, wenn WordPress den Endpunkt kennt (`wp_loaded`). */
	public static function rewrite_vormerken(): void {
		update_option( Kennung::option( 'rewrite_pending' ), '1', false );
	}

	public static function rewrite_nachholen(): void {
		if ( '1' !== (string) get_option( Kennung::option( 'rewrite_pending' ), '' ) ) {
			return;
		}
		delete_option( Kennung::option( 'rewrite_pending' ) );
		flush_rewrite_rules( false );
	}

	/** Adresse des Endpunkts im Konto (schöne Permalinks oder Abfrage-Parameter, so wie WooCommerce sie bildet). */
	public static function endpunkt_url(): string {
		return wc_get_account_endpoint_url( self::ENDPUNKT );
	}

	/** Adresse von „Mein Konto“, so wie WooCommerce sie bildet (deutscher Shop `/mein-konto/`, einfache Permalinks `?page_id=…`); leer, wenn es keine gibt. */
	public static function kontoadresse(): ?string {
		$adresse = wc_get_page_permalink( 'myaccount' );
		return is_string( $adresse ) && '' !== $adresse ? $adresse : null;
	}

	// ------------------------------------------------------------------ Anfrage

	private static function auf_dem_endpunkt(): bool {
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::ENDPUNKT );
	}

	/** `template_redirect`: auf dem Endpunkt Seitencache aus, noch vor jeder Ausgabe verarbeiten (Umleitung, Statuscode). */
	public static function anfrage(): void {
		if ( ! self::auf_dem_endpunkt() ) {
			return;
		}
		Kuendigungsseite::ohne_zwischenspeicher();
		$benutzer = (int) get_current_user_id();
		if ( $benutzer <= 0 ) {
			return; // WooCommerce zeigt die Anmeldung, hier geht nichts ans Portal
		}
		$methode = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip      = false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null; // Proxy-Kopfzeilen lassen sich fälschen: nur die Verbindung zählt

		// Die Felder sind nur Text; geprüft werden Nonce, Recht und Formularzeichen in `aktion` (vor jedem Aufruf ans Portal).
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Nonce wird in `aktion` mit wp_verify_nonce geprüft
		$get  = array();
		$post = array();
		if ( isset( $_GET['cnpay_cancel'] ) ) {
			$get['cnpay_cancel'] = sanitize_text_field( wp_unslash( $_GET['cnpay_cancel'] ) );
		}
		foreach ( array( 'cnpay_aktion', 'cnpay_abo', 'cnpay_token', self::NONCE_FELD ) as $feld ) {
			if ( isset( $_POST[ $feld ] ) && is_string( $_POST[ $feld ] ) ) {
				$post[ $feld ] = sanitize_text_field( wp_unslash( $_POST[ $feld ] ) );
			}
		}
		// phpcs:enable
		$ergebnis = self::verarbeiten( $benutzer, $methode, $get, $post, $ip );
		if ( null !== $ergebnis['umleiten'] ) {
			wp_safe_redirect( $ergebnis['umleiten'] );
			exit;
		}
		if ( 200 !== $ergebnis['status'] ) {
			status_header( $ergebnis['status'] );
		}
		self::$zustand = $ergebnis;
	}

	/** Der Inhalt des Endpunkts (Haken von WooCommerce). Ohne Anfrage-Ergebnis (nicht angemeldet) bleibt er leer. */
	public static function ausgeben(): void {
		if ( null === self::$zustand ) {
			return;
		}
		echo wp_kses( self::$zustand['html'], Kontoansicht::erlaubtes_html() );
	}

	/** @param array<string, mixed> $robots */
	public static function robots( array $robots ): array {
		if ( ! self::auf_dem_endpunkt() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		return $robots;
	}

	public static function skripte(): void {
		if ( ! self::auf_dem_endpunkt() ) {
			return;
		}
		$basis = plugins_url( 'assets/', Kennung::datei() );
		wp_enqueue_style( Kennung::PRAEFIX . '-account', $basis . 'css/account.css', array(), Kennung::VERSION );
		wp_enqueue_script( Kennung::PRAEFIX . '-account', $basis . 'js/account.js', array(), Kennung::VERSION, true );
	}

	// ------------------------------------------------------------------ Verarbeiten

	/**
	 * Eine Anfrage an den Endpunkt: Liste, Rückfrage vor dem Kündigen oder eine Aktion. Liefert Statuscode, HTML und gegebenenfalls das Ziel der
	 * Umleitung (nach einer Aktion; dann steht die Meldung als WooCommerce-Hinweis). Pur gegenüber WordPress: alles, was WooCommerce braucht, kommt als Parameter.
	 *
	 * @param array<string, string> $get  nur `cnpay_cancel`
	 * @param array<string, string> $post nur `cnpay_aktion`, `cnpay_abo`, `cnpay_token`
	 * @return array{status:int, html:string, umleiten:?string}
	 */
	public static function verarbeiten( int $benutzer, string $methode, array $get, array $post, ?string $ip, ?\DateTimeImmutable $jetzt = null ): array {
		$jetzt ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		if ( null === Kontodienst::kunden_kennung( $benutzer ) ) {
			return array( 'status' => 401, 'html' => '', 'umleiten' => null );
		}
		if ( 'POST' === $methode && isset( $post['cnpay_aktion'] ) ) {
			return self::aktion( $benutzer, $post, $jetzt );
		}

		// Lesen: ein Zugriff je Aufruf, vorher gezählt (beide Zähler laufen immer mit).
		$benutzer_frei = Besucherdrossel::erlaubt_konto( 'read_user', (string) $benutzer, Besucherdrossel::LESEN_BENUTZER_HOECHSTENS, $jetzt );
		$ip_frei       = Besucherdrossel::erlaubt_konto( 'read_ip', (string) $ip, Besucherdrossel::LESEN_IP_HOECHSTENS, $jetzt );
		if ( ! $benutzer_frei || ! $ip_frei ) {
			return self::seite( $benutzer, 429, array(), false, 'throttled', $jetzt );
		}
		$liste = Kontodienst::laden( $benutzer );
		if ( null === $liste ) {
			return self::seite( $benutzer, 503, array(), false, 'unavailable', $jetzt );
		}

		$abo_id = isset( $get['cnpay_cancel'] ) && 1 === preg_match( '/^[0-9]{1,18}$/D', $get['cnpay_cancel'] ) ? (int) $get['cnpay_cancel'] : null;
		if ( null === $abo_id ) {
			return self::seite( $benutzer, 200, $liste['abos'], $liste['mehr'], null, $jetzt );
		}
		// Rückfrage vor dem Kündigen: nur ein eigenes, kündbares Abo; das Portal wird hier nicht zum Kündigen gerufen.
		$abo = Kontodienst::eigenes( $liste['abos'], $abo_id );
		if ( null === $abo ) {
			return self::seite( $benutzer, 404, $liste['abos'], $liste['mehr'], 'not_found', $jetzt );
		}
		if ( true !== $abo['darf_kuendigen'] ) {
			return self::seite( $benutzer, 200, $liste['abos'], $liste['mehr'], true === $abo['ist_miete'] ? 'not_possible_rental' : 'not_possible', $jetzt );
		}
		return array( 'status' => 200, 'html' => Kontoansicht::html( self::zustand( $benutzer, $liste['abos'], $liste['mehr'], null, $jetzt ) + array( 'target' => $abo ) ), 'umleiten' => null );
	}

	/**
	 * @param array<string, string> $post
	 * @return array{status:int, html:string, umleiten:?string}
	 */
	private static function aktion( int $benutzer, array $post, \DateTimeImmutable $jetzt ): array {
		$art = $post['cnpay_aktion'];
		$id  = isset( $post['cnpay_abo'] ) && 1 === preg_match( '/^[0-9]{1,18}$/D', $post['cnpay_abo'] ) ? (int) $post['cnpay_abo'] : 0;
		if ( ! in_array( $art, array( Kontodienst::ART_PAUSIEREN, Kontodienst::ART_FORTSETZEN, Kontodienst::ART_KUENDIGEN ), true ) || $id < 1 ) {
			return array( 'status' => 400, 'html' => '', 'umleiten' => null );
		}
		$liste_url = self::endpunkt_url();

		// Recht: nur ein angemeldeter Kunde mit dem Grundrecht `read` (jede WooCommerce-Kundenrolle hat es). Welche Abos ihm gehören, prüft danach das Portal.
		if ( ! current_user_can( 'read' ) ) {
			return array( 'status' => 403, 'html' => '', 'umleiten' => null );
		}
		// Kein oder falscher Nonce, kein Zeichen, ein abgelaufenes oder eines für einen anderen Benutzer oder Zweck: keine Aktion, nie stumm verworfen.
		$nonce_gueltig = isset( $post[ self::NONCE_FELD ] ) && false !== wp_verify_nonce( $post[ self::NONCE_FELD ], self::NONCE_AKTION );
		if ( ! $nonce_gueltig || ! Formularzeichen::gueltig( $post['cnpay_token'] ?? null, $jetzt, 'kundenkonto', (string) $benutzer ) ) {
			wc_add_notice( Kontoansicht::fehlertext( 'form_expired' ), 'error' );
			return array( 'status' => 303, 'html' => '', 'umleiten' => Kontodienst::ART_KUENDIGEN === $art ? add_query_arg( array( 'cnpay_cancel' => $id ), $liste_url ) : $liste_url );
		}
		// Nur gültig gezeichnete Aktionen zählen; die Drossel verwirft nichts, der Benutzer sieht die Meldung und versucht es nach einer Minute erneut.
		if ( ! Besucherdrossel::erlaubt_konto( 'action_user', (string) $benutzer, Besucherdrossel::AKTION_BENUTZER_HOECHSTENS, $jetzt ) ) {
			wc_add_notice( Kontoansicht::fehlertext( 'throttled' ), 'error' );
			return array( 'status' => 303, 'html' => '', 'umleiten' => $liste_url );
		}

		$ergebnis = Kontodienst::ausfuehren( $benutzer, $art, $id );
		switch ( $ergebnis['ergebnis'] ) {
			case Kontodienst::OK:
				wc_add_notice( self::erfolgstext( $art, $ergebnis['ausgang'], $ergebnis['miete'] ), 'success' );
				break;
			case Kontodienst::NICHT_GEFUNDEN:
				// Fremde oder unbekannte Abo-ID: 404, keine Aktion im Portal. Gezeigt wird nur die eigene Liste.
				return self::seite( $benutzer, 404, $ergebnis['abos'], $ergebnis['mehr'], 'not_found', $jetzt );
			case Kontodienst::PORTAL_WEG:
				wc_add_notice( Kontoansicht::fehlertext( 'unreachable' ), 'error' );
				break;
			case Kontodienst::GEDROSSELT:
				wc_add_notice( Kontoansicht::fehlertext( 'throttled' ), 'error' );
				break;
			case Kontodienst::NICHT_MOEGLICH:
				wc_add_notice( is_string( $ergebnis['meldung'] ) ? esc_html( $ergebnis['meldung'] ) : Kontoansicht::fehlertext( $ergebnis['miete'] ? 'not_possible_rental' : 'not_possible' ), 'error' );
				break;
			default:
				wc_add_notice( Kontoansicht::fehlertext( 'unconfirmed' ), 'error' );
		}
		return array( 'status' => 303, 'html' => '', 'umleiten' => $liste_url );
	}

	/** Die Rückmeldung nach einer Aktion folgt dem Ausgang, den das Portal meldet; ohne Beleg steht nur „eingegangen“, nie eine Zusage (FK-2). */
	private static function erfolgstext( string $art, ?string $ausgang, bool $miete ): string {
		if ( $miete && Kontodienst::ART_KUENDIGEN === $art ) {
			// Wortlaut wie Shopware (CNP-228b, QA3-228b-1): Rücksendung nur bei Periodenende, nie bei sofortigem Ende (nie bezahlt).
			if ( Kontodienst::AUSGANG_PERIODENENDE === $ausgang ) {
				return __( 'Your rental ends at the end of the paid term. We will send you a confirmation by email. Please return the item on time afterwards.', 'c-novation-pay-for-woocommerce' );
			}
			if ( Kontodienst::AUSGANG_SOFORT === $ausgang ) {
				return __( 'The rental has ended.', 'c-novation-pay-for-woocommerce' );
			}
			return __( 'Your cancellation of the rental has been received.', 'c-novation-pay-for-woocommerce' );
		}
		if ( Kontodienst::ART_PAUSIEREN === $art ) {
			return __( 'Your subscription has been paused.', 'c-novation-pay-for-woocommerce' );
		}
		if ( Kontodienst::ART_FORTSETZEN === $art ) {
			return __( 'Your subscription has been resumed.', 'c-novation-pay-for-woocommerce' );
		}
		if ( Kontodienst::AUSGANG_PERIODENENDE === $ausgang ) {
			return __( 'Your cancellation has been received. Your subscription ends at the end of the current term. We confirm this by email.', 'c-novation-pay-for-woocommerce' );
		}
		if ( Kontodienst::AUSGANG_SOFORT === $ausgang ) {
			return __( 'Your subscription has been cancelled. We confirm this by email.', 'c-novation-pay-for-woocommerce' );
		}
		return __( 'Your cancellation has been received.', 'c-novation-pay-for-woocommerce' );
	}

	/**
	 * @param list<array<string, mixed>> $abos
	 * @return array{status:int, html:string, umleiten:?string}
	 */
	private static function seite( int $benutzer, int $status, array $abos, bool $mehr, ?string $fehler, \DateTimeImmutable $jetzt ): array {
		return array( 'status' => $status, 'html' => Kontoansicht::html( self::zustand( $benutzer, $abos, $mehr, $fehler, $jetzt ) ), 'umleiten' => null );
	}

	/**
	 * @param list<array<string, mixed>> $abos
	 * @return array<string, mixed>
	 */
	private static function zustand( int $benutzer, array $abos, bool $mehr, ?string $fehler, \DateTimeImmutable $jetzt ): array {
		return array(
			'abos'    => $abos,
			'mehr'    => $mehr,
			'fehler'  => $fehler,
			'meldung' => null,
			'zeichen' => Formularzeichen::ausstellen( $jetzt, 'kundenkonto', (string) $benutzer ),
			'url'     => self::endpunkt_url(),
		);
	}
}
