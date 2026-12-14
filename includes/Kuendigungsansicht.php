<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Das HTML der Kündigungsseite: Formular oder Bestätigung. Wird als Kurzcode in die Seite des Themes eingesetzt (die Überschrift der Seite liefert das
 * Theme), kennt kein Portal und schreibt nichts. **Jeder Wert wird beim Ausgeben maskiert** (E-Mail, Grund und Bestellnummer sind Besucher-Eingaben).
 *
 * Ohne JavaScript ist alles bedienbar (der Grund ist dann immer sichtbar, Drucken fehlt); `assets/js/cancellation.js` blendet den Grund je Art ein und
 * aus, sperrt den Knopf beim Absenden und setzt den Fokus auf die Fehlerzusammenfassung bzw. den allgemeinen Fehler.
 */
final class Kuendigungsansicht {
	/**
	 * Tags und Attribute, die `html()` in allen Zuständen baut (Formular, Feldfehler, allgemeiner Fehler, Bestätigung). Sie sind die Liste für
	 * `wp_kses` am Ausgabeort (`Kuendigungsseite::kurzcode()`); `wp_kses_post` genügte nicht, es entfernt Formular und Eingabefelder. Ein Wächtertest
	 * zerlegt jeden Zustand und stellt sicher, dass nichts fehlt (Nonce, Formularzeichen, Knöpfe).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function erlaubtes_html(): array {
		return array(
			'div'      => array( 'class' => true, 'id' => true, 'role' => true, 'tabindex' => true ),
			'section'  => array( 'class' => true, 'aria-labelledby' => true ),
			'h2'       => array( 'id' => true ),
			'dl'       => array( 'class' => true ),
			'dt'       => array(),
			'dd'       => array(),
			'p'        => array( 'class' => true, 'id' => true, 'role' => true ),
			'strong'   => array(),
			'br'       => array(),
			'ul'       => array(),
			'li'       => array(),
			'a'        => array( 'class' => true, 'href' => true ),
			'span'     => array( 'class' => true, 'id' => true, 'aria-hidden' => true ),
			'small'    => array( 'id' => true ),
			'button'   => array( 'type' => true, 'class' => true, 'hidden' => true ),
			'form'     => array( 'class' => true, 'method' => true, 'novalidate' => true, 'data-*' => true ),
			'fieldset' => array(),
			'legend'   => array(),
			'label'    => array( 'for' => true ),
			'input'    => array(
				'type'             => true,
				'id'               => true,
				'name'             => true,
				'value'            => true,
				'maxlength'        => true,
				'min'              => true,
				'max'              => true,
				'autocomplete'     => true,
				'required'         => true,
				'checked'          => true,
				'aria-required'    => true,
				'aria-describedby' => true,
				'aria-invalid'     => true,
			),
			'textarea' => array( 'id' => true, 'name' => true, 'rows' => true, 'cols' => true, 'maxlength' => true, 'aria-required' => true, 'aria-describedby' => true, 'aria-invalid' => true ),
		);
	}

	/** @param array<string, mixed> $z Zustand der Seite (`Kuendigungsseite::neu()` / `verarbeiten()`) */
	public static function html( array $z ): string {
		$aus = '<div class="cnpay-cancel">';
		$aus .= is_array( $z['ergebnis'] ?? null ) ? self::bestaetigung( $z['ergebnis'] ) : self::formular( $z );
		return $aus . '</div>';
	}

	/** @param array<string, string> $r */
	private static function bestaetigung( array $r ): string {
		$zeit  = (int) ( new \DateTimeImmutable( $r['zugang'] ) )->getTimestamp();
		$zone  = new \DateTimeZone( Kuendigungseingaben::ZEITZONE );
		$datum = wp_date( (string) ( get_option( 'date_format' ) ? get_option( 'date_format' ) : 'd.m.Y' ), $zeit, $zone );
		$uhr   = wp_date( (string) ( get_option( 'time_format' ) ? get_option( 'time_format' ) : 'H:i' ), $zeit, $zone );
		$kurz  = wp_date( 'T', $zeit, $zone );

		$aus  = '<section class="cnpay-cancel-result" aria-labelledby="cnpay-result-title">';
		$aus .= '<h2 id="cnpay-result-title">' . esc_html__( 'Your cancellation has been received', 'c-novation-pay-for-woocommerce' ) . '</h2>';
		$aus .= '<dl class="cnpay-cancel-data">';
		$aus .= self::zeile( __( 'Type of cancellation', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ART_AUSSERORDENTLICH === $r['art'] ? __( 'Extraordinary cancellation', 'c-novation-pay-for-woocommerce' ) : __( 'Ordinary cancellation', 'c-novation-pay-for-woocommerce' ) );
		if ( Kuendigungseingaben::ART_AUSSERORDENTLICH === $r['art'] && '' !== $r['grund'] ) {
			$aus .= self::zeile( __( 'Reason', 'c-novation-pay-for-woocommerce' ), $r['grund'] );
		}
		$aus .= self::zeile( __( 'Order number', 'c-novation-pay-for-woocommerce' ), $r['bestellnummer'] );
		$aus .= self::zeile( __( 'Email address', 'c-novation-pay-for-woocommerce' ), $r['email'] );
		$aus .= self::zeile( __( 'Requested date', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ZEIT_DATUM === $r['zeitpunkt'] && '' !== $r['datum'] ? self::datum_anzeigen( $r['datum'], $zone ) : __( 'at the earliest possible date', 'c-novation-pay-for-woocommerce' ) );
		$aus .= '</dl>';
		$aus .= '<p><strong>' . esc_html( sprintf( /* translators: 1: date, 2: time, 3: time zone */ __( 'Received on %1$s at %2$s (%3$s)', 'c-novation-pay-for-woocommerce' ), $datum, $uhr, $kurz ) ) . '</strong></p>';
		$aus .= '<p>' . esc_html__( 'You submitted this cancellation with the button “cancel now”.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= '<p>' . esc_html__( 'We tell you when your contract ends in the confirmation email, as soon as we have matched your cancellation to your contract.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= '<p>' . esc_html__( 'We will send a confirmation to the email address above shortly. Check your spam folder if necessary.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= '<p class="cnpay-no-print">' . esc_html__( 'Please save or print this page as proof.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= '<p class="cnpay-no-print"><button type="button" class="cnpay-print" hidden>' . esc_html__( 'Print / save as PDF', 'c-novation-pay-for-woocommerce' ) . '</button> ';
		$aus .= '<a class="cnpay-no-print" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Back to the home page', 'c-novation-pay-for-woocommerce' ) . '</a></p>';
		return $aus . '</section>';
	}

	private static function zeile( string $name, string $wert ): string {
		return '<dt>' . esc_html( $name ) . '</dt><dd>' . nl2br( esc_html( $wert ) ) . '</dd>';
	}

	private static function datum_anzeigen( string $datum, \DateTimeZone $zone ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $datum, $zone );
		return false === $d ? $datum : wp_date( (string) ( get_option( 'date_format' ) ? get_option( 'date_format' ) : 'd.m.Y' ), $d->getTimestamp(), $zone );
	}

	/** @param array<string, mixed> $z */
	private static function formular( array $z ): string {
		/** @var array<string, string> $e */
		$e = $z['eingaben'];
		/** @var array<string, string> $f */
		$f = $z['fehler'];

		$aus  = '<p>' . esc_html__( 'Here you can cancel your subscription without logging in. Your declaration reaches us immediately.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= '<p>' . esc_html__( 'Fields marked with * are required.', 'c-novation-pay-for-woocommerce' ) . '</p>';

		if ( array() !== $f ) {
			$ziele = array(
				'art'           => 'cnpay-art-ordinary',
				'grund'         => 'cnpay-grund',
				'email'         => 'cnpay-email',
				'bestellnummer' => 'cnpay-bestellnummer',
				'zeitpunkt'     => 'cnpay-zeit-earliest',
				'datum'         => 'cnpay-datum',
			);
			$aus .= '<div class="cnpay-cancel-errors" id="cnpay-errors" role="alert" tabindex="-1"><h2>' . esc_html__( 'Please check your details.', 'c-novation-pay-for-woocommerce' ) . '</h2><ul>';
			foreach ( $ziele as $feld => $ziel ) {
				if ( isset( $f[ $feld ] ) ) {
					$aus .= '<li><a href="#' . esc_attr( $ziel ) . '">' . esc_html( Kuendigungseingaben::fehlertext( $f[ $feld ] ) ) . '</a></li>';
				}
			}
			$aus .= '</ul></div>';
		}
		if ( is_string( $z['allgemeiner_fehler'] ?? null ) ) {
			$aus .= '<div class="cnpay-cancel-errors" id="cnpay-error-general" role="alert" tabindex="-1">' . esc_html( Kuendigungseingaben::fehlertext( $z['allgemeiner_fehler'] ) ) . '</div>';
		}

		$art       = Kuendigungseingaben::ART_AUSSERORDENTLICH === $e['art'] ? Kuendigungseingaben::ART_AUSSERORDENTLICH : Kuendigungseingaben::ART_ORDENTLICH;
		$zeitpunkt = Kuendigungseingaben::ZEIT_DATUM === $e['zeitpunkt'] ? Kuendigungseingaben::ZEIT_DATUM : Kuendigungseingaben::ZEIT_FRUEH;

		$aus .= '<form class="cnpay-cancel-form" method="post" novalidate data-sending="' . esc_attr__( 'Sending …', 'c-novation-pay-for-woocommerce' ) . '" data-sending-note="' . esc_attr__( 'Your cancellation is being sent. Please do not close this page and do not submit again.', 'c-novation-pay-for-woocommerce' ) . '">';
		$aus .= '<input type="hidden" name="cnpay_key" value="' . esc_attr( (string) $z['kennung'] ) . '">';
		$aus .= '<input type="hidden" name="cnpay_token" value="' . esc_attr( (string) $z['zeichen'] ) . '">';
		$aus .= wp_nonce_field( Kuendigungsseite::NONCE_AKTION, Kuendigungsseite::NONCE_FELD, false, false );

		$aus .= '<fieldset><legend>' . esc_html__( 'Type of cancellation', 'c-novation-pay-for-woocommerce' ) . '</legend>';
		$aus .= '<p id="cnpay-art-note">' . esc_html__( 'Ordinary: you end the contract at the next date your contract allows. Extraordinary: only for an important reason, which you then have to state.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		$aus .= self::auswahl( 'art', 'cnpay-art-ordinary', Kuendigungseingaben::ART_ORDENTLICH, __( 'Ordinary cancellation', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ART_ORDENTLICH === $art , 'art', $f );
		$aus .= self::auswahl( 'art', 'cnpay-art-extraordinary', Kuendigungseingaben::ART_AUSSERORDENTLICH, __( 'Extraordinary cancellation', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ART_AUSSERORDENTLICH === $art, 'art', $f );
		$aus .= self::feldfehler( $f, 'art' ) . '</fieldset>';

		$aus .= '<p id="cnpay-grund-block"><label for="cnpay-grund">' . esc_html__( 'Reason for the cancellation', 'c-novation-pay-for-woocommerce' ) . ' <span aria-hidden="true">*</span></label><br>';
		$aus .= '<textarea id="cnpay-grund" name="grund" rows="4" cols="50" maxlength="1000" aria-required="' . ( Kuendigungseingaben::ART_AUSSERORDENTLICH === $art ? 'true' : 'false' ) . '" aria-describedby="cnpay-grund-note' . ( isset( $f['grund'] ) ? ' cnpay-fehler-grund' : '' ) . '"' . ( isset( $f['grund'] ) ? ' aria-invalid="true"' : '' ) . '>' . esc_textarea( $e['grund'] ) . '</textarea><br>';
		$aus .= '<small id="cnpay-grund-note">' . esc_html__( 'Only required for an extraordinary cancellation.', 'c-novation-pay-for-woocommerce' ) . '</small>' . self::feldfehler( $f, 'grund' ) . '</p>';

		$aus .= '<p><label for="cnpay-email">' . esc_html__( 'Email address of the order', 'c-novation-pay-for-woocommerce' ) . ' <span aria-hidden="true">*</span></label><br>';
		$aus .= '<input type="email" id="cnpay-email" name="email" maxlength="254" autocomplete="email" required aria-required="true" value="' . esc_attr( $e['email'] ) . '" aria-describedby="cnpay-email-note' . ( isset( $f['email'] ) ? ' cnpay-fehler-email' : '' ) . '"' . ( isset( $f['email'] ) ? ' aria-invalid="true"' : '' ) . '><br>';
		$aus .= '<small id="cnpay-email-note">' . esc_html__( 'We send the confirmation to the email address you enter here.', 'c-novation-pay-for-woocommerce' ) . '</small>' . self::feldfehler( $f, 'email' ) . '</p>';

		$aus .= '<p><label for="cnpay-bestellnummer">' . esc_html__( 'Order number', 'c-novation-pay-for-woocommerce' ) . ' <span aria-hidden="true">*</span></label><br>';
		$aus .= '<input type="text" id="cnpay-bestellnummer" name="bestellnummer" maxlength="50" required aria-required="true" value="' . esc_attr( $e['bestellnummer'] ) . '" aria-describedby="cnpay-bestellnummer-note' . ( isset( $f['bestellnummer'] ) ? ' cnpay-fehler-bestellnummer' : '' ) . '"' . ( isset( $f['bestellnummer'] ) ? ' aria-invalid="true"' : '' ) . '><br>';
		$aus .= '<small id="cnpay-bestellnummer-note">' . esc_html__( 'The order number is in your order confirmation email or under “My account” in “Orders”. Please enter the number of your first order, the one in which you started the subscription. If you have several subscriptions, cancel each one separately.', 'c-novation-pay-for-woocommerce' ) . '</small>' . self::feldfehler( $f, 'bestellnummer' ) . '</p>';

		$aus .= '<fieldset><legend>' . esc_html__( 'When should the cancellation take effect?', 'c-novation-pay-for-woocommerce' ) . '</legend>';
		$aus .= self::auswahl( 'zeitpunkt', 'cnpay-zeit-earliest', Kuendigungseingaben::ZEIT_FRUEH, __( 'at the earliest possible date (next date according to your contract)', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ZEIT_FRUEH === $zeitpunkt, 'zeitpunkt', $f );
		$aus .= self::auswahl( 'zeitpunkt', 'cnpay-zeit-date', Kuendigungseingaben::ZEIT_DATUM, __( 'on this date', 'c-novation-pay-for-woocommerce' ), Kuendigungseingaben::ZEIT_DATUM === $zeitpunkt, 'zeitpunkt', $f );
		$aus .= '<p><label for="cnpay-datum">' . esc_html__( 'Desired date', 'c-novation-pay-for-woocommerce' ) . '</label><br>';
		$aus .= '<input type="date" id="cnpay-datum" name="datum" min="' . esc_attr( (string) $z['min_datum'] ) . '" max="' . esc_attr( (string) $z['max_datum'] ) . '" value="' . esc_attr( $e['datum'] ) . '"' . ( isset( $f['datum'] ) ? ' aria-invalid="true" aria-describedby="cnpay-fehler-datum"' : '' ) . '></p>';
		$aus .= self::feldfehler( $f, 'zeitpunkt' ) . self::feldfehler( $f, 'datum' ) . '</fieldset>';

		$aus .= '<p><button type="submit" class="cnpay-cancel-submit wp-element-button">' . esc_html__( 'Cancel now', 'c-novation-pay-for-woocommerce' ) . '</button></p>';
		$aus .= '<p id="cnpay-status" role="status"></p>';
		return $aus . '</form>';
	}

	/** @param array<string, string> $fehler Fehler je Feld: Bei einem Fehler des Feldes `$feld` zeigt jede Option darauf (`aria-invalid`, `aria-describedby`). */
	private static function auswahl( string $name, string $id, string $wert, string $text, bool $gewaehlt, string $feld = '', array $fehler = array() ): string {
		$fehlerhaft = '' !== $feld && isset( $fehler[ $feld ] );
		return '<p><input type="radio" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $wert ) . '"' . ( $gewaehlt ? ' checked' : '' ) . ( $fehlerhaft ? ' aria-invalid="true" aria-describedby="cnpay-fehler-' . esc_attr( $feld ) . '"' : '' ) . '> <label for="' . esc_attr( $id ) . '">' . esc_html( $text ) . '</label></p>';
	}

	/** @param array<string, string> $fehler */
	private static function feldfehler( array $fehler, string $feld ): string {
		if ( ! isset( $fehler[ $feld ] ) ) {
			return '';
		}
		return '<span class="cnpay-field-error" id="cnpay-fehler-' . esc_attr( 'zeitpunkt' === $feld ? 'zeitpunkt' : $feld ) . '">' . esc_html( Kuendigungseingaben::fehlertext( $fehler[ $feld ] ) ) . '</span>';
	}
}
