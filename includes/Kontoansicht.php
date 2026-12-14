<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Das HTML des Kontobereichs „Abonnements und Mieten“: Liste oder Rückfrage vor dem Kündigen. Kennt kein Portal und schreibt nichts. **Jeder Wert wird
 * beim Ausgeben maskiert** (Plan-Namen, Texte des Portals und Datumswerte stammen von außen).
 *
 * Betrag und Datum kommen als Zahl und ISO 8601 vom Portal und werden erst hier nach der Sprache der Website formatiert (`number_format_i18n`,
 * `wp_date`). Die Seite selbst (Überschrift, Menü, Hülle) liefert WooCommerce.
 *
 * Teil f (Miete, Port von CNP-228b): Kennzeichen, „bezahlt bis“, Rückgabe als Aufgabe (Frist, Anschrift) und „Miete beenden“ mit eigener Rückfrage.
 * Die Rücksendeanschrift ist eine Händlerangabe: nur zeilenweise maskiert, ohne Anschrift der ehrliche Satz „vom Shop“ (FK-2).
 */
final class Kontoansicht {
	/**
	 * Tags und Attribute, die `html()` in allen Zuständen baut (Liste, Rückfrage Abo und Miete, Fehler). Liste für `wp_kses` am Ausgabeort
	 * (`Kundenkonto::ausgeben()`); ein Wächtertest zerlegt jeden Zustand und stellt sicher, dass nichts fehlt (Formular, Nonce, Knöpfe).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function erlaubtes_html(): array {
		return array(
			'div'     => array( 'class' => true, 'role' => true ),
			'p'       => array( 'class' => true ),
			'h2'      => array( 'id' => true ),
			'article' => array( 'class' => true, 'aria-labelledby' => true ),
			'span'    => array( 'class' => true ),
			'dl'      => array( 'class' => true ),
			'dt'      => array(),
			'dd'      => array(),
			'strong'  => array(),
			'br'      => array(),
			'address' => array( 'class' => true ),
			'a'       => array( 'class' => true, 'href' => true ),
			'form'    => array( 'class' => true, 'method' => true, 'action' => true ),
			'input'   => array( 'type' => true, 'name' => true, 'value' => true, 'id' => true ),
			'button'  => array( 'type' => true, 'class' => true ),
		);
	}

	/**
	 * @param array<string, mixed> $z Zustand: `abos`, `mehr`, `fehler` (Schlüssel), `meldung` (Text des Portals), `zeichen`, `url`, `target` (Rückfrage)
	 */
	public static function html( array $z ): string {
		$aus = '<div class="cnpay-account">';
		if ( is_string( $z['fehler'] ?? null ) ) {
			$aus .= '<div class="cnpay-account-error woocommerce-error" role="alert">' . esc_html( is_string( $z['meldung'] ?? null ) && '' !== $z['meldung'] ? $z['meldung'] : self::fehlertext( $z['fehler'] ) ) . '</div>';
		}
		if ( is_array( $z['target'] ?? null ) ) {
			$aus .= self::rueckfrage( $z );
		} elseif ( ! in_array( $z['fehler'] ?? null, array( 'throttled', 'unavailable' ), true ) ) {
			$aus .= self::liste( $z );
		}
		return $aus . '</div>';
	}

	public static function fehlertext( string $schluessel ): string {
		switch ( $schluessel ) {
			case 'throttled':
				return __( 'Too many requests in a short time. Please wait a moment and try again.', 'c-novation-pay-for-woocommerce' );
			case 'unavailable':
				return __( 'Your subscriptions could not be loaded right now. Please try again later.', 'c-novation-pay-for-woocommerce' );
			case 'not_found':
				return __( 'This subscription was not found in your account.', 'c-novation-pay-for-woocommerce' );
			case 'not_possible':
				return __( 'This is not possible for this subscription right now.', 'c-novation-pay-for-woocommerce' );
			case 'not_possible_rental':
				return __( 'This is not possible for this rental right now.', 'c-novation-pay-for-woocommerce' );
			case 'form_expired':
				return __( 'Your request could not be verified because the form had expired. Please try again.', 'c-novation-pay-for-woocommerce' );
			case 'unreachable':
				return __( 'We could not reach the subscription service right now. Nothing was changed. Please try again later.', 'c-novation-pay-for-woocommerce' );
			case 'unconfirmed':
				return __( 'We could not confirm the result right now. Please check the status of your subscription below before you try again.', 'c-novation-pay-for-woocommerce' );
			default:
				return __( 'Something went wrong. Please try again later.', 'c-novation-pay-for-woocommerce' );
		}
	}

	/** @param array<string, mixed> $z */
	private static function liste( array $z ): string {
		/** @var list<array<string, mixed>> $abos */
		$abos = is_array( $z['abos'] ?? null ) ? $z['abos'] : array();
		if ( array() === $abos ) {
			return '<p>' . esc_html__( 'You do not have any subscriptions or rentals yet.', 'c-novation-pay-for-woocommerce' ) . '</p>' . self::kuendigungsseite_link();
		}
		// Den Miet-Satz gibt es nur, wenn mindestens eine Miete in der Liste steht.
		$mit_miete = array() !== array_filter( $abos, static fn ( array $abo ): bool => true === $abo['ist_miete'] );
		$aus       = '<p>' . esc_html( $mit_miete ? __( 'Here you can see your subscriptions and rentals. You can pause, resume or cancel a subscription. You can end a rental and send the item back.', 'c-novation-pay-for-woocommerce' ) : __( 'Here you can see your subscriptions and rentals. You can pause, resume or cancel a subscription.', 'c-novation-pay-for-woocommerce' ) ) . '</p>';
		foreach ( $abos as $abo ) {
			$aus .= self::abo( $abo, $z );
		}
		if ( true === ( $z['mehr'] ?? false ) ) {
			$aus .= '<p>' . esc_html__( 'Only the 50 most recent are shown here.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		}
		return $aus . self::kuendigungsseite_link();
	}

	private static function kuendigungsseite_link(): string {
		$adresse = Kuendigungsseite::adresse();
		if ( null === $adresse ) {
			return '';
		}
		return '<p class="cnpay-account-note">' . esc_html__( 'You can also cancel without logging in:', 'c-novation-pay-for-woocommerce' ) . ' <a href="' . esc_url( $adresse ) . '">' . esc_html__( 'Cancel contracts here', 'c-novation-pay-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * @param array<string, mixed> $abo
	 * @param array<string, mixed> $z
	 */
	private static function abo( array $abo, array $z ): string {
		$id    = (int) $abo['id'];
		$titel = 'cnpay-sub-' . $id . '-title';
		$name  = '' !== (string) $abo['plan'] ? (string) $abo['plan'] : sprintf( /* translators: %d: subscription number */ __( 'Subscription no. %d', 'c-novation-pay-for-woocommerce' ), $id );

		$aus  = '<article class="cnpay-account-sub" aria-labelledby="' . esc_attr( $titel ) . '">';
		$aus .= '<h2 id="' . esc_attr( $titel ) . '">' . esc_html( $name );
		if ( true === $abo['ist_miete'] ) {
			$aus .= ' <span class="cnpay-account-badge">' . esc_html__( 'Rental', 'c-novation-pay-for-woocommerce' ) . '</span>';
		}
		$aus .= '</h2><dl class="cnpay-account-data">';
		$aus .= '<dt>' . esc_html__( 'Amount per payment', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>' . esc_html( self::betrag( $abo['betrag'] ) );
		if ( '' !== (string) $abo['intervall_label'] ) {
			$aus .= ' <span class="cnpay-account-interval">(' . esc_html( (string) $abo['intervall_label'] ) . ')</span>';
		}
		$aus .= '</dd><dt>' . esc_html__( 'Status', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>' . esc_html( self::status( $abo ) ) . '</dd>';
		if ( true === $abo['ist_miete'] && null !== $abo['bezahlt_bis'] ) {
			$aus .= '<dt>' . esc_html__( 'Paid until', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>' . esc_html( self::datum( (string) $abo['bezahlt_bis'] ) ) . '</dd>';
		}
		if ( null !== $abo['naechste_zahlung'] && null === $abo['kuendigung_zum'] ) {
			$aus .= '<dt>' . esc_html__( 'Next payment', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>' . esc_html( self::datum( (string) $abo['naechste_zahlung'] ) ) . '</dd>';
		}
		if ( null !== $abo['naechste_lieferung'] && null === $abo['kuendigung_zum'] ) {
			$aus .= '<dt>' . esc_html__( 'Next delivery', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>' . esc_html( self::datum( (string) $abo['naechste_lieferung'] ) ) . '</dd>';
		}
		$aus .= self::rueckgabe( $abo ) . '</dl>';

		if ( 'active' === $abo['status'] && null === $abo['kuendigung_zum'] && true === $abo['darf_pausieren'] ) {
			$aus .= '<p class="cnpay-account-note">' . esc_html( self::pausenhinweis( $abo ) ) . '</p>';
		}
		if ( 'past_due' === $abo['status'] ) {
			$aus .= '<p>' . esc_html__( 'A payment is still open. Please check your payment method with the shop.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		}

		$aus .= '<div class="cnpay-account-actions">';
		if ( true === $abo['darf_pausieren'] ) {
			$aus .= self::aktion( 'pause', $id, (string) $z['zeichen'], (string) $z['url'], __( 'Pause', 'c-novation-pay-for-woocommerce' ), $name );
		}
		if ( true === $abo['darf_fortsetzen'] ) {
			$aus .= self::aktion( 'resume', $id, (string) $z['zeichen'], (string) $z['url'], __( 'Resume', 'c-novation-pay-for-woocommerce' ), $name );
		}
		if ( true === $abo['darf_kuendigen'] ) {
			$knopf = true === $abo['ist_miete'] ? __( 'End rental and return the item', 'c-novation-pay-for-woocommerce' ) : __( 'Cancel', 'c-novation-pay-for-woocommerce' );
			$aus  .= '<a class="button cnpay-account-cancel" href="' . esc_url( add_query_arg( array( 'cnpay_cancel' => $id ), (string) $z['url'] ) ) . '">' . esc_html( $knopf ) . '<span class="screen-reader-text"> – ' . esc_html( $name ) . '</span></a>';
		}
		return $aus . '</div></article>';
	}

	/**
	 * Rückgabe einer Miete als Aufgabe: ausstehend mit Datum und Anschrift (ohne Anschrift: Datum und der Satz „vom Shop“), erhalten, sonst nichts. `return_due_date` ist ein
	 * reiner Kalendertag und wird ohne Umrechnung gezeigt.
	 *
	 * @param array<string, mixed> $abo
	 */
	private static function rueckgabe( array $abo ): string {
		if ( true !== $abo['ist_miete'] || ! in_array( $abo['rueckgabe_status'], array( 'pending', 'received' ), true ) ) {
			return '';
		}
		$aus = '<dt>' . esc_html__( 'Return', 'c-novation-pay-for-woocommerce' ) . '</dt><dd>';
		if ( 'received' === $abo['rueckgabe_status'] ) {
			return $aus . esc_html__( 'The item has arrived at the shop.', 'c-novation-pay-for-woocommerce' ) . '</dd>';
		}
		if ( ! is_array( $abo['rueckgabe_anschrift'] ) ) {
			// Ohne Anschrift bleibt die Frist sichtbar (AC-231f-3, Codex-Q1), ohne „an:“.
			$frist = null !== $abo['rueckgabe_bis']
				? '<p>' . esc_html( sprintf( /* translators: %s: date */ __( 'Please send the item back by %s.', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['rueckgabe_bis'] ) ) ) . '</p>'
				: '';
			return $aus . $frist . '<p>' . esc_html__( 'You will receive the return address from the shop.', 'c-novation-pay-for-woocommerce' ) . '</p></dd>';
		}
		$satz = null !== $abo['rueckgabe_bis']
			? sprintf( /* translators: %s: date */ __( 'Please send the item back by %s to:', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['rueckgabe_bis'] ) )
			: __( 'Please send the item back to:', 'c-novation-pay-for-woocommerce' );
		return $aus . '<p>' . esc_html( $satz ) . '</p>' . self::anschrift( $abo['rueckgabe_anschrift'] ) . '</dd>';
	}

	/** @param list<string> $zeilen */
	private static function anschrift( array $zeilen ): string {
		$aus = '<address class="cnpay-account-address">';
		foreach ( $zeilen as $zeile ) {
			$aus .= '<span>' . esc_html( $zeile ) . '</span><br>';
		}
		return $aus . '</address>';
	}

	/** WordPress-Nonce für jede schreibende Aktion (Kundenkonto::aktion prüft ihn). Ohne Referer-Feld: das Formular geht an die eigene Seite. */
	private static function nonce_feld(): string {
		return wp_nonce_field( Kundenkonto::NONCE_AKTION, Kundenkonto::NONCE_FELD, false, false );
	}

	private static function aktion( string $art, int $id, string $zeichen, string $url, string $text, string $name ): string {
		return '<form class="cnpay-account-form" method="post" action="' . esc_url( $url ) . '">'
			. '<input type="hidden" name="cnpay_aktion" value="' . esc_attr( $art ) . '">'
			. '<input type="hidden" name="cnpay_abo" value="' . esc_attr( (string) $id ) . '">'
			. '<input type="hidden" name="cnpay_token" value="' . esc_attr( $zeichen ) . '">'
			. self::nonce_feld()
			. '<button type="submit" class="button cnpay-account-submit">' . esc_html( $text ) . '<span class="screen-reader-text"> – ' . esc_html( $name ) . '</span></button></form>';
	}

	/** @param array<string, mixed> $z */
	private static function rueckfrage( array $z ): string {
		/** @var array<string, mixed> $abo */
		$abo  = $z['target'];
		$id   = (int) $abo['id'];
		$name = '' !== (string) $abo['plan'] ? (string) $abo['plan'] : sprintf( /* translators: %d: subscription number */ __( 'Subscription no. %d', 'c-novation-pay-for-woocommerce' ), $id );

		if ( true === $abo['ist_miete'] ) {
			return self::rueckfrage_miete( $z, $abo, $id, $name );
		}

		$aus  = '<h2>' . esc_html( $name ) . '</h2>';
		$aus .= '<p><strong>' . esc_html__( 'Do you really want to cancel this subscription?', 'c-novation-pay-for-woocommerce' ) . '</strong></p>';
		$aus .= '<p>' . esc_html( 'paused' === $abo['status'] ? __( 'The cancellation takes effect at the end of the current term. The subscription stays paused until then.', 'c-novation-pay-for-woocommerce' ) : __( 'The cancellation takes effect at the end of the current term. You can still use the subscription until then. You cannot undo this.', 'c-novation-pay-for-woocommerce' ) ) . '</p>';
		$aus .= '<form class="cnpay-account-form" method="post" action="' . esc_url( (string) $z['url'] ) . '">'
			. '<input type="hidden" name="cnpay_aktion" value="cancel">'
			. '<input type="hidden" name="cnpay_abo" value="' . esc_attr( (string) $id ) . '">'
			. '<input type="hidden" name="cnpay_token" value="' . esc_attr( (string) $z['zeichen'] ) . '">'
			. self::nonce_feld()
			. '<button type="submit" class="button cnpay-account-submit">' . esc_html__( 'Cancel now', 'c-novation-pay-for-woocommerce' ) . '</button> '
			. '<a class="button cnpay-account-keep" href="' . esc_url( (string) $z['url'] ) . '">' . esc_html__( 'Keep subscription', 'c-novation-pay-for-woocommerce' ) . '</a></form>';
		return $aus;
	}

	/**
	 * Rückfrage vor dem Beenden einer Miete. Wortlaut wie JTL (`Kuendigungsanzeige::frageMiete`) und Shopware (CNP-228b); der Knopf in der Liste heißt
	 * ebenso „… zurücksenden“. Frist nur als Ganzzahl 1..90 (`Kontodienst`), sonst keine Fristzeile.
	 *
	 * @param array<string, mixed> $z
	 * @param array<string, mixed> $abo
	 */
	private static function rueckfrage_miete( array $z, array $abo, int $id, string $name ): string {
		$aus  = '<h2>' . esc_html( $name ) . '</h2>';
		$aus .= '<p><strong>' . esc_html__( 'Do you want to end this rental and send the item back?', 'c-novation-pay-for-woocommerce' ) . '</strong></p>';
		$aus .= '<p>' . esc_html(
			null !== $abo['bezahlt_bis']
				? sprintf( /* translators: %s: date */ __( 'The rental is paid until %s and ends afterwards, without any further payment.', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['bezahlt_bis'] ) )
				: __( 'The rental ends at the end of the current billing period, without any further payment.', 'c-novation-pay-for-woocommerce' )
		) . '</p>';
		$frist = $abo['rueckgabe_frist'];
		if ( 1 === $frist ) {
			$aus .= '<p>' . esc_html__( 'Please send the item back within 1 day after the end of the contract.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		} elseif ( is_int( $frist ) ) {
			$aus .= '<p>' . esc_html( sprintf( /* translators: %d: number of days */ __( 'Please send the item back within %d days after the end of the contract.', 'c-novation-pay-for-woocommerce' ), $frist ) ) . '</p>';
		}
		if ( is_array( $abo['rueckgabe_anschrift'] ) ) {
			$aus .= '<p>' . esc_html__( 'Return address:', 'c-novation-pay-for-woocommerce' ) . '</p>' . self::anschrift( $abo['rueckgabe_anschrift'] );
		} else {
			$aus .= '<p>' . esc_html__( 'You will receive the return address from the shop.', 'c-novation-pay-for-woocommerce' ) . '</p>';
		}
		$aus .= '<p><strong>' . esc_html__( 'Ending the rental cannot be undone.', 'c-novation-pay-for-woocommerce' ) . '</strong></p>';
		$aus .= '<form class="cnpay-account-form" method="post" action="' . esc_url( (string) $z['url'] ) . '">'
			. '<input type="hidden" name="cnpay_aktion" value="cancel">'
			. '<input type="hidden" name="cnpay_abo" value="' . esc_attr( (string) $id ) . '">'
			. '<input type="hidden" name="cnpay_token" value="' . esc_attr( (string) $z['zeichen'] ) . '">'
			. self::nonce_feld()
			. '<button type="submit" class="button cnpay-account-submit">' . esc_html__( 'End rental now', 'c-novation-pay-for-woocommerce' ) . '</button> '
			. '<a class="button cnpay-account-keep" href="' . esc_url( (string) $z['url'] ) . '">' . esc_html__( 'Go back', 'c-novation-pay-for-woocommerce' ) . '</a></form>';
		return $aus;
	}

	private static function betrag( mixed $betrag ): string {
		// Abwesenheit ist kein Betrag (FK-2): ohne Zahl ein Strich, nie „0,00 €“.
		if ( ! is_float( $betrag ) || $betrag <= 0 ) {
			return '–';
		}
		return number_format_i18n( $betrag, 2 ) . ' €';
	}

	/** @param array<string, mixed> $abo */
	private static function status( array $abo ): string {
		$status = (string) $abo['status'];
		$miete  = true === $abo['ist_miete'];
		// Eine Miete „endet“, nur ein Abo wird „gekündigt“ (UX-228b-2).
		if ( $miete && in_array( $status, array( 'cancelled', 'completed', 'expired' ), true ) ) {
			return __( 'Ended', 'c-novation-pay-for-woocommerce' );
		}
		if ( $miete && null !== $abo['kuendigung_zum'] ) {
			return sprintf( /* translators: %s: date */ __( 'Ends on %s', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['kuendigung_zum'] ) );
		}
		if ( in_array( $status, array( 'cancelled', 'completed', 'expired' ), true ) ) {
			$texte = array(
				'cancelled' => __( 'Cancelled', 'c-novation-pay-for-woocommerce' ),
				'completed' => __( 'Completed', 'c-novation-pay-for-woocommerce' ),
				'expired'   => __( 'Expired', 'c-novation-pay-for-woocommerce' ),
			);
			return $texte[ $status ];
		}
		if ( null !== $abo['kuendigung_zum'] ) {
			return sprintf( /* translators: %s: date */ __( 'Cancelled as of %s', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['kuendigung_zum'] ) );
		}
		if ( 'paused' === $status && null !== $abo['pausiert_bis'] ) {
			return sprintf( /* translators: %s: date */ __( 'Paused until %s', 'c-novation-pay-for-woocommerce' ), self::datum( (string) $abo['pausiert_bis'] ) );
		}
		switch ( $status ) {
			case 'active':
				return __( 'Active', 'c-novation-pay-for-woocommerce' );
			case 'paused':
				return __( 'Paused', 'c-novation-pay-for-woocommerce' );
			case 'pending':
				return __( 'Waiting for the first payment', 'c-novation-pay-for-woocommerce' );
			case 'past_due':
				return __( 'Payment open', 'c-novation-pay-for-woocommerce' );
			default:
				return __( 'Status unknown', 'c-novation-pay-for-woocommerce' );
		}
	}

	/** @param array<string, mixed> $abo */
	private static function pausenhinweis( array $abo ): string {
		$uebrig = $abo['pausen_uebrig'];
		$satz   = '';
		if ( 2 === $uebrig ) {
			$satz = __( 'You can still pause this subscription twice in 12 months.', 'c-novation-pay-for-woocommerce' ) . ' ';
		} elseif ( 1 === $uebrig ) {
			$satz = __( 'You can still pause this subscription once in 12 months.', 'c-novation-pay-for-woocommerce' ) . ' ';
		}
		return $satz . __( 'A pause lasts one month (28 days if you pay every two weeks or more often). During this time we do not deliver and do not charge. Afterwards your subscription continues automatically.', 'c-novation-pay-for-woocommerce' );
	}

	/** Datum nach der Sprache der Website. Die Zone des Wertes bleibt (ein reiner Kalendertag springt nie auf den Vortag). */
	private static function datum( string $text ): string {
		try {
			$d = new \DateTimeImmutable( $text );
		} catch ( \Exception ) {
			return '–';
		}
		return wp_date( (string) ( get_option( 'date_format' ) ? get_option( 'date_format' ) : 'd.m.Y' ), $d->getTimestamp(), $d->getTimezone() );
	}
}
