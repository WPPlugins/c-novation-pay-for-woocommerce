<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Seite „Verträge hier kündigen“ (§ 312k BGB): `/vertraege-kuendigen`, ohne Anmeldung (Gäste und Kunden gleich), nicht im Suchindex, ohne Aufruf des
 * Portals beim Anzeigen, vom Seitencache ausgenommen.
 *
 * **Die Seite ist eine echte WordPress-Seite** (Option `page_id`) mit dem Kurzcode `[cnpay_cancellation]`. So steckt sie im Theme (klassisches Theme und
 * Block-Theme gleichermaßen) und ist auch bei einfachen Permalinks erreichbar (`?page_id=…`). Die Adresse kommt von WordPress (`get_permalink`) und wird dem
 * Portal gemeldet (`Selbstauskunft`), das sie in Mails verwendet. Fehlt die Seite, wird keine Adresse erfunden (FK-21).
 *
 * Das Formular trägt ein vom Server signiertes Zeichen (`Formularzeichen`) und zusätzlich ein WordPress-Nonce. Die Ergebnisseite ist für Treffer, Nichttreffer und
 * „Portal nicht erreichbar“ dieselbe (keine Auskunft, ob es den Vertrag gibt). Datum und Uhrzeit des Eingangs kommen aus der Zeile im Shop (Server).
 */
final class Kuendigungsseite {
	public const KURZCODE   = 'cnpay_cancellation';
	public const SEITENNAME = 'vertraege-kuendigen';
	/** Nonce zusätzlich zum signierten Formularzeichen (Feldname und Aktion) */
	public const NONCE_FELD   = 'cnpay_nonce';
	public const NONCE_AKTION = 'cnpay_cancellation_form';

	/** @var array<string, mixed>|null Zustand dieser Anfrage (Formular oder Ergebnis); Anfrage und Kurzcode teilen ihn */
	private static ?array $zustand = null;

	public static function hooks(): void {
		add_shortcode( self::KURZCODE, array( __CLASS__, 'kurzcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'anfrage' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'skripte' ) );
		add_action( 'wp_footer', array( __CLASS__, 'fusslink_ausgeben' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'document_title_parts', array( __CLASS__, 'titel' ) );
		add_filter( 'the_title', array( __CLASS__, 'seitentitel' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'aus_sitemap' ), 10, 2 );
	}

	// ------------------------------------------------------------------ Die Seite

	public static function seite_id(): int {
		return (int) get_option( Kennung::option( 'page_id' ), 0 );
	}

	/** Gibt es die Seite und ist sie veröffentlicht? Sonst gibt es weder Fußlink noch Adresse. */
	public static function seite_vorhanden(): bool {
		$id = self::seite_id();
		if ( $id <= 0 ) {
			return false;
		}
		$seite = get_post( $id );
		return is_object( $seite ) && 'page' === ( $seite->post_type ?? '' ) && 'publish' === ( $seite->post_status ?? '' );
	}

	/** Adresse der Seite, so wie WordPress sie bildet (schöne oder einfache Permalinks), sonst `null`. */
	public static function adresse(): ?string {
		if ( ! self::seite_vorhanden() ) {
			return null;
		}
		$adresse = get_permalink( self::seite_id() );
		return is_string( $adresse ) && '' !== $adresse ? $adresse : null;
	}

	/** Englische Quelle des Seitentitels; steht sie noch in der Seite, wurde sie vor der Übersetzung angelegt. */
	private const TITEL_QUELLE = 'Cancel contracts here';

	/**
	 * Legt die Seite an, wenn es sie noch nicht gibt (Aktivierung, Update). Eine vom Händler verschobene oder entwürfte Seite bleibt, wie sie ist.
	 * Gespeichert wird der übersetzte Titel: Menüs und Seitenlisten lesen den gespeicherten Titel, nicht den Filter (BUG-231-4). Trägt eine
	 * bestehende Seite noch die englische Quelle, wird sie einmal auf die Übersetzung gezogen; einen vom Händler gewählten Titel ändert das nicht.
	 */
	public static function seite_sicherstellen(): void {
		$titel = __( 'Cancel contracts here', 'c-novation-pay-for-woocommerce' );
		$id    = self::seite_id();
		$seite = $id > 0 ? get_post( $id ) : null;
		if ( is_object( $seite ) ) {
			if ( self::TITEL_QUELLE === ( $seite->post_title ?? '' ) && self::TITEL_QUELLE !== $titel ) {
				wp_update_post( array( 'ID' => $id, 'post_title' => $titel ) );
			}
			return;
		}
		$neu = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => $titel,
				'post_name'      => self::SEITENNAME,
				'post_content'   => '[' . self::KURZCODE . ']',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		if ( is_int( $neu ) && $neu > 0 ) {
			update_option( Kennung::option( 'page_id' ), $neu, false );
		}
	}

	/** Sind wir auf der Seite (Hauptabfrage)? Nur dann wird gearbeitet. */
	public static function auf_der_seite(): bool {
		$id = self::seite_id();
		return $id > 0 && function_exists( 'is_page' ) && is_page( $id );
	}

	// ------------------------------------------------------------------ Anfrage

	/** `template_redirect`: Seitencache aus, noch vor jeder Ausgabe das Absenden verarbeiten. */
	public static function anfrage(): void {
		if ( ! self::auf_der_seite() ) {
			return;
		}
		self::ohne_zwischenspeicher();
		Kuendigungszustellung::taeglich_aufraeumen();
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}
		// Zusätzlich zum signierten Formularzeichen ein Nonce. Ein ungültiges Nonce nimmt denselben Weg wie ein ungültiges Zeichen: das Formular
		// mit allen Eingaben und einem neuen Zeichen erneut zeigen (kein eigener Zustand). Die Seite ist nie im Seitencache (`ohne_zwischenspeicher`).
		$nonce_gueltig = isset( $_POST[ self::NONCE_FELD ] ) && is_string( $_POST[ self::NONCE_FELD ] )
			&& false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FELD ] ) ), self::NONCE_AKTION );
		if ( isset( $_POST['cnpay_key'] ) ) {
			$post = array(
				'cnpay_key'     => isset( $_POST['cnpay_key'] ) && is_string( $_POST['cnpay_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cnpay_key'] ) ) : '',
				'cnpay_token'   => isset( $_POST['cnpay_token'] ) && is_string( $_POST['cnpay_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cnpay_token'] ) ) : '',
				'art'           => isset( $_POST['art'] ) && is_string( $_POST['art'] ) ? sanitize_text_field( wp_unslash( $_POST['art'] ) ) : '',
				'grund'         => isset( $_POST['grund'] ) && is_string( $_POST['grund'] ) ? sanitize_textarea_field( wp_unslash( $_POST['grund'] ) ) : '',
				'email'         => isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? Kuendigungseingaben::emailBereinigen( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : '',
				'bestellnummer' => isset( $_POST['bestellnummer'] ) && is_string( $_POST['bestellnummer'] ) ? sanitize_text_field( wp_unslash( $_POST['bestellnummer'] ) ) : '',
				'zeitpunkt'     => isset( $_POST['zeitpunkt'] ) && is_string( $_POST['zeitpunkt'] ) ? sanitize_text_field( wp_unslash( $_POST['zeitpunkt'] ) ) : '',
				'datum'         => isset( $_POST['datum'] ) && is_string( $_POST['datum'] ) ? sanitize_text_field( wp_unslash( $_POST['datum'] ) ) : '',
			);
			if ( ! $nonce_gueltig ) {
				$post['cnpay_token'] = '';
			}
			self::$zustand = self::verarbeiten( $post, self::besucher_ip() );
			if ( 200 !== self::$zustand['status'] ) {
				status_header( (int) self::$zustand['status'] );
			}
		}
	}

	/** Die Seite darf in keinem Seitencache landen: Sie trägt Formularzeichen, Kennung und Eingaben. */
	public static function ohne_zwischenspeicher(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // Konstante der Cache-Plugins (WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache u. a.)
		}
		nocache_headers();
	}

	/** Die IP des Besuchers aus der Verbindung. Kopfzeilen von Proxys werden bewusst nicht gelesen: Sie ließen sich fälschen und die Zähler umgehen. */
	private static function besucher_ip(): ?string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
	}

	// ------------------------------------------------------------------ Zustand

	/**
	 * Ein neues, leeres Formular.
	 *
	 * @return array<string, mixed>
	 */
	public static function neu( ?\DateTimeImmutable $jetzt = null ): array {
		return self::zustand( Kuendigungseingaben::neueKennung(), array(), array(), null, null, 200, $jetzt );
	}

	/**
	 * Das Absenden verarbeiten und den Zustand der Seite liefern (Formular mit Fehlern, Fehlerseite oder Bestätigung).
	 *
	 * @param array<mixed> $post entschlüsselte (unslashed) Formularfelder
	 * @return array<string, mixed>
	 */
	public static function verarbeiten( array $post, ?string $besucher_ip, ?\DateTimeImmutable $jetzt = null ): array {
		$jetzt   ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$eingaben = Kuendigungseingaben::eingaben( $post );
		$kennung  = $post['cnpay_key'] ?? '';
		$kennung  = Kuendigungseingaben::istKennung( $kennung ) ? (string) $kennung : Kuendigungseingaben::neueKennung();

		if ( ! Formularzeichen::gueltig( $post['cnpay_token'] ?? null, $jetzt ) ) {
			// Nie stumm verwerfen: das Formular mit allen Eingaben und einem neuen Zeichen erneut zeigen.
			return self::zustand( $kennung, $eingaben, array(), 'token', null, 200, $jetzt );
		}

		$gedrosselt = ! Besucherdrossel::erlaubt( (string) $besucher_ip, $jetzt );

		$fehler = Kuendigungseingaben::pruefen( $eingaben, $jetzt );
		if ( array() !== $fehler ) {
			return self::zustand( $kennung, $eingaben, $fehler, null, null, 200, $jetzt );
		}

		$antwort = Kuendigungszustellung::annehmen( $kennung, $eingaben, $besucher_ip, $jetzt, $gedrosselt );

		$allgemein = null;
		switch ( $antwort['ergebnis'] ) {
			case Kuendigungszustellung::ABGELEHNT:
				$allgemein = 'invalid';
				break;
			case Kuendigungszustellung::KEIN_VERTRAG:
				$allgemein = 'no_contracts';
				break;
			case Kuendigungszustellung::FEHLGESCHLAGEN:
				$allgemein = 'storage';
				break;
			case Kuendigungszustellung::GEDROSSELT:
				$allgemein = 'throttled';
				break;
		}
		if ( null !== $allgemein ) {
			// Keine Bestätigung ohne gespeicherte Zeile oder Portal-Annahme. Neue Kennung: die alte Erklärung ist verworfen bzw. nie entstanden.
			return self::zustand( Kuendigungseingaben::neueKennung(), $eingaben, array(), $allgemein, null, Kuendigungszustellung::FEHLGESCHLAGEN === $antwort['ergebnis'] ? 503 : 200, $jetzt );
		}

		$ergebnis = array(
			'zugang'        => $antwort['zugang']->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'art'           => $eingaben['art'],
			'grund'         => Kuendigungseingaben::ART_AUSSERORDENTLICH === $eingaben['art'] ? $eingaben['grund'] : '',
			'email'         => $eingaben['email'],
			'bestellnummer' => $eingaben['bestellnummer'],
			'zeitpunkt'     => $eingaben['zeitpunkt'],
			'datum'         => Kuendigungseingaben::ZEIT_DATUM === $eingaben['zeitpunkt'] ? $eingaben['datum'] : '',
		);
		return self::zustand( $kennung, $eingaben, array(), null, $ergebnis, 200, $jetzt );
	}

	/**
	 * @param array<string, string> $eingaben
	 * @param array<string, string> $fehler
	 * @param array<string, string>|null $ergebnis
	 * @return array<string, mixed>
	 */
	private static function zustand( string $kennung, array $eingaben, array $fehler, ?string $allgemeiner_fehler, ?array $ergebnis, int $status, ?\DateTimeImmutable $jetzt ): array {
		return array(
			'kennung'            => $kennung,
			'zeichen'            => Formularzeichen::ausstellen( $jetzt ),
			'eingaben'           => $eingaben + array(
				'art'           => Kuendigungseingaben::ART_ORDENTLICH,
				'grund'         => '',
				'email'         => '',
				'bestellnummer' => '',
				'zeitpunkt'     => Kuendigungseingaben::ZEIT_FRUEH,
				'datum'         => '',
			),
			'fehler'             => $fehler,
			'allgemeiner_fehler' => $allgemeiner_fehler,
			'min_datum'          => Kuendigungseingaben::heute( $jetzt ),
			'max_datum'          => Kuendigungseingaben::spaetestesDatum( $jetzt ),
			'ergebnis'           => $ergebnis,
			'status'             => $status,
		);
	}

	/** @return array<string, mixed> */
	private static function aktueller_zustand(): array {
		if ( null === self::$zustand ) {
			self::$zustand = self::neu();
		}
		return self::$zustand;
	}

	/** Der Kurzcode `[cnpay_cancellation]`: das Formular oder die Bestätigung. */
	public static function kurzcode(): string {
		self::ohne_zwischenspeicher();
		return wp_kses( Kuendigungsansicht::html( self::aktueller_zustand() ), Kuendigungsansicht::erlaubtes_html() );
	}

	// ------------------------------------------------------------------ Kopf, Titel, Suchindex

	/** @param array<string, mixed> $robots */
	public static function robots( array $robots ): array {
		if ( ! self::auf_der_seite() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		return $robots;
	}

	/** Titel je Zustand (Fehler, Bestätigung), damit Screenreader den Wechsel hören (WCAG 2.4.2). */
	public static function titel( array $teile ): array {
		if ( ! self::auf_der_seite() ) {
			return $teile;
		}
		$zustand = self::aktueller_zustand();
		if ( null !== $zustand['ergebnis'] ) {
			$teile['title'] = esc_html__( 'Your cancellation has been received', 'c-novation-pay-for-woocommerce' );
		} elseif ( array() !== $zustand['fehler'] || null !== $zustand['allgemeiner_fehler'] ) {
			$teile['title'] = esc_html__( 'Error: Cancel contracts here', 'c-novation-pay-for-woocommerce' );
		} else {
			$teile['title'] = esc_html__( 'Cancel contracts here', 'c-novation-pay-for-woocommerce' );
		}
		return $teile;
	}

	/**
	 * Der Titel der Seite folgt der Sprache der Website, nicht der beim Anlegen. Titel anderer Seiten gehen gefiltert zurück: `wp_kses_post`, weil
	 * WordPress in Titeln einfaches Markup erlaubt und `esc_html` es sichtbar machen würde (wordpress.org-Prüfung Runde 2).
	 */
	public static function seitentitel( string $titel, mixed $id = 0 ): string {
		if ( (int) $id > 0 && (int) $id === self::seite_id() ) {
			return esc_html__( 'Cancel contracts here', 'c-novation-pay-for-woocommerce' );
		}
		return wp_kses_post( $titel );
	}

	/** @param array<string, mixed> $args */
	public static function aus_sitemap( array $args, string $post_type ): array {
		if ( 'page' === $post_type && self::seite_id() > 0 ) {
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), array( self::seite_id() ) );
		}
		return $args;
	}

	public static function skripte(): void {
		if ( ! self::auf_der_seite() ) {
			return;
		}
		$basis = plugins_url( 'assets/', Kennung::datei() );
		wp_enqueue_style( Kennung::PRAEFIX . '-cancellation', $basis . 'css/cancellation.css', array(), Kennung::VERSION );
		wp_enqueue_script( Kennung::PRAEFIX . '-cancellation', $basis . 'js/cancellation.js', array(), Kennung::VERSION, true );
	}

	// ------------------------------------------------------------------ Fußlink

	/**
	 * Der Link „Verträge hier kündigen“ für jede Seite des Shops, ohne Anmeldung, unabhängig von der Navigation des Händlers. Leer, solange es die
	 * Seite nicht gibt (kein Link ins Leere).
	 */
	public static function fusslink_ausgeben(): void {
		$adresse = self::adresse();
		if ( null === $adresse ) {
			return;
		}
		printf(
			'<p class="cnpay-cancel-footer" style="text-align:center;margin:1em 0;"><a class="cnpay-cancel-link" href="%s">%s</a></p>',
			esc_url( $adresse ),
			esc_html__( 'Cancel contracts here', 'c-novation-pay-for-woocommerce' )
		);
	}
}
