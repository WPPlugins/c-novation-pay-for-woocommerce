<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Abos im Kundenkonto: die eine Stelle für Laden, Aufbereiten, Eigentumsprüfung und Aktionen (Port von `KontoDienst` des Shopware-Plugins, CNP-226).
 *
 * Das Portal prüft bei `subscriptions/customer` und `subscriptions/{id}/pause|resume|cancel` nur den Shop, nicht den Kunden. Deshalb gilt hier (FK-8,
 * eine Stelle): Vor jeder Aktion wird die Liste des angemeldeten Benutzers frisch geladen, die Abo-ID muss darin vorkommen, sonst ruft das Plugin die
 * Aktion nicht auf (AC-231c-1). Kein Zwischenspeicher über Anfragen hinweg: Pausenregeln und Zustand ändern sich.
 *
 * Aufbereitet werden nur die angezeigten Felder, nie `customer_*`. Mieten (Teil f, Port von CNP-228b) werden mit „bezahlt bis“ und Rückgabe angezeigt
 * und lassen sich beenden (= Kündigung zum Periodenende, Portal `cancel`). Pausieren, Fortsetzen und die Lieferzeile gibt es bei einer Miete nie,
 * unabhängig davon, was das Portal meldet (doppelte Sicherung zu `Subscription::PAUSE_MIETE`).
 */
final class Kontodienst {
	public const ANZEIGE_MAX = 50;

	public const ART_PAUSIEREN  = 'pause';
	public const ART_FORTSETZEN = 'resume';
	public const ART_KUENDIGEN  = 'cancel';

	public const OK            = 'ok';
	public const PORTAL_WEG    = 'portal_weg';
	public const NICHT_GEFUNDEN = 'nicht_gefunden';
	public const NICHT_MOEGLICH = 'nicht_moeglich';
	public const GEDROSSELT    = 'gedrosselt';
	public const PORTAL_AKTION = 'portal_aktion';

	/** Ausgang einer Kündigung, wie ihn das Portal in `cancellation_outcome` meldet. Alles andere gilt als „nicht belegt“. */
	public const AUSGANG_PERIODENENDE = 'periodenende';
	public const AUSGANG_SOFORT       = 'sofort';

	/** Obergrenze für den Portal-Text, der angezeigt wird (er kommt fertig gesiezt aus dem Portal, wird aber nie ungeprüft unbegrenzt ausgegeben). */
	private const MELDUNG_MAX = 300;

	/** Rücksendeanschrift: höchstens so viele Zeilen und Zeichen je Zeile (Händlerangabe, nie ungeprüft unbegrenzt ausgeben). */
	private const ANSCHRIFT_ZEILEN_MAX  = 6;
	private const ANSCHRIFT_ZEICHEN_MAX = 200;

	/** Kennung des Kunden im Portal: die WordPress-Benutzer-ID als Zahl; Gäste (0) haben keine. */
	public static function kunden_kennung( int $benutzer ): ?string {
		return $benutzer > 0 ? (string) $benutzer : null;
	}

	/**
	 * Die Abos des Benutzers, aufbereitet; `null` = nicht ladbar (Portal nicht erreichbar, Fehlerantwort, unlesbare Antwort).
	 *
	 * @return array{abos: list<array<string, mixed>>, mehr: bool}|null
	 */
	public static function laden( int $benutzer ): ?array {
		$kennung = self::kunden_kennung( $benutzer );
		if ( null === $kennung ) {
			return null;
		}
		$antwort = Portal::abos_des_kunden( $kennung );
		$daten   = $antwort['body']['data'] ?? null;
		if ( 200 !== $antwort['status'] || ! is_array( $daten ) || true !== ( $antwort['body']['success'] ?? null ) ) {
			return null;
		}
		$abos = array();
		foreach ( $daten as $roh ) {
			$abo = is_array( $roh ) ? self::aufbereiten( $roh ) : null;
			if ( null !== $abo ) {
				$abos[] = $abo;
			}
		}
		// Nach Beginn absteigend (mehrere Abos); ohne Beginn ans Ende.
		usort( $abos, static fn ( array $a, array $b ): int => strcmp( (string) $b['beginn'], (string) $a['beginn'] ) );
		$mehr = count( $abos ) > self::ANZEIGE_MAX;

		return array(
			'abos' => array_map(
				static function ( array $abo ): array {
					unset( $abo['beginn'] );
					return $abo;
				},
				array_slice( $abos, 0, self::ANZEIGE_MAX )
			),
			'mehr' => $mehr,
		);
	}

	/**
	 * Eigentumsprüfung: das Abo mit dieser ID unter den Abos des Benutzers, sonst `null`. Die einzige Stelle, die über „gehört dem Kunden“ entscheidet.
	 *
	 * @param list<array<string, mixed>> $abos
	 * @return array<string, mixed>|null
	 */
	public static function eigenes( array $abos, int $id ): ?array {
		foreach ( $abos as $abo ) {
			if ( $abo['id'] === $id ) {
				return $abo;
			}
		}
		return null;
	}

	/**
	 * Führt eine Aktion aus: Liste laden, Eigentum prüfen, Zustand prüfen, erst dann das Portal rufen.
	 *
	 * @return array{ergebnis: string, meldung: ?string, ausgang: ?string, abos: list<array<string, mixed>>, mehr: bool, miete: bool}
	 */
	public static function ausfuehren( int $benutzer, string $art, int $id ): array {
		$liste = self::laden( $benutzer );
		if ( null === $liste ) {
			return self::ergebnis( self::PORTAL_WEG, null, null, array(), false, $art, $id );
		}
		$abo = self::eigenes( $liste['abos'], $id );
		if ( null === $abo ) {
			// Kein Aufruf: fremde oder unbekannte Abo-ID.
			return self::ergebnis( self::NICHT_GEFUNDEN, null, null, $liste['abos'], $liste['mehr'], $art, $id );
		}
		$miete = true === $abo['ist_miete'];
		$darf  = match ( $art ) {
			self::ART_PAUSIEREN => $abo['darf_pausieren'],
			self::ART_FORTSETZEN => $abo['darf_fortsetzen'],
			self::ART_KUENDIGEN => $abo['darf_kuendigen'],
			default => false,
		};
		if ( true !== $darf ) {
			return self::ergebnis( self::NICHT_MOEGLICH, null, null, $liste['abos'], $liste['mehr'], $art, $id, $miete );
		}

		$antwort = Portal::abo_aktion( $id, $art );
		$status  = $antwort['status'];
		if ( 200 === $status && true === ( $antwort['body']['success'] ?? null ) ) {
			// Abwesenheit ist kein Wert (FK-2): Fehlt der Ausgang oder ist er unbekannt, bleibt `null`, die Rückmeldung sagt dann nur „eingegangen“.
			$ausgang = $antwort['body']['cancellation_outcome'] ?? null;
			$ausgang = in_array( $ausgang, array( self::AUSGANG_PERIODENENDE, self::AUSGANG_SOFORT, 'ohne_termin' ), true ) ? $ausgang : null;
			return self::ergebnis( self::OK, null, $ausgang, $liste['abos'], $liste['mehr'], $art, $id, $miete );
		}
		if ( 422 === $status || 409 === $status ) {
			$text    = $antwort['body']['message'] ?? null;
			$text    = is_string( $text ) ? trim( $text ) : '';
			$meldung = '' !== $text ? mb_substr( $text, 0, self::MELDUNG_MAX ) : null;
			return self::ergebnis( self::NICHT_MOEGLICH, $meldung, null, $liste['abos'], $liste['mehr'], $art, $id, $miete );
		}
		if ( 429 === $status ) {
			return self::ergebnis( self::GEDROSSELT, null, null, $liste['abos'], $liste['mehr'], $art, $id );
		}
		if ( 404 === $status ) {
			return self::ergebnis( self::NICHT_GEFUNDEN, null, null, $liste['abos'], $liste['mehr'], $art, $id );
		}
		// 5xx, Zeitüberschreitung, nicht erreichbar, alles Unerwartete: kein Zustand wird vorgetäuscht.
		return self::ergebnis( self::PORTAL_AKTION, null, null, $liste['abos'], $liste['mehr'], $art, $id );
	}

	/**
	 * @param list<array<string, mixed>> $abos
	 * @return array{ergebnis: string, meldung: ?string, ausgang: ?string, abos: list<array<string, mixed>>, mehr: bool, miete: bool}
	 */
	private static function ergebnis( string $ergebnis, ?string $meldung, ?string $ausgang, array $abos, bool $mehr, string $art, int $id, bool $miete = false ): array {
		// Nur Abo-ID, Art und Ausgang (Datenschutz: keine Namen, keine E-Mail, kein Benutzer).
		Protokoll::hinweis( sprintf( 'Account: %s subscription %d -> %s', $art, $id, $ergebnis ) );
		return array(
			'ergebnis' => $ergebnis,
			'meldung'  => $meldung,
			'ausgang'  => $ausgang,
			'abos'     => $abos,
			'mehr'     => $mehr,
			'miete'    => $miete,
		);
	}

	/**
	 * Ein Abo aus der Portal-Antwort auf die angezeigten Felder; `null` = unbrauchbar.
	 *
	 * @param array<string, mixed> $roh
	 * @return array<string, mixed>|null
	 */
	public static function aufbereiten( array $roh ): ?array {
		$id   = $roh['id'] ?? null;
		$plan = is_array( $roh['plan'] ?? null ) ? $roh['plan'] : array();
		if ( ! is_int( $id ) || $id < 1 ) {
			return null;
		}
		$kuendigung_zum = self::datum( $roh['cancel_at_period_end'] ?? null );
		// Eine vorgemerkte Kündigung blendet alle Knöpfe aus, obwohl `can_cancel` wahr bleibt (Portal: Händlerweg).
		$offen   = null === $kuendigung_zum;
		$miete   = true === ( $plan['is_rental'] ?? false );
		$einmal  = 'once' === ( $plan['shipping_mode'] ?? null );
		$betrag  = $roh['total_per_payment'] ?? null;
		$uebrig  = $roh['pauses_remaining'] ?? null;
		$status  = $roh['return_status'] ?? null;
		$frist   = $roh['return_deadline_days'] ?? null;
		// Bei einer Miete nie Pausieren oder Fortsetzen, egal was das Portal meldet; beenden (kündigen) wie ein Abo.
		$pause = $offen && ! $miete;

		return array(
			'id'                 => $id,
			'plan'               => self::text( $plan['name'] ?? null ) ?? '',
			// Abwesenheit ist kein Betrag (FK-2): ohne Zahl bleibt null, die Anzeige zeigt „–“.
			'betrag'             => ( is_int( $betrag ) || is_float( $betrag ) || ( is_string( $betrag ) && is_numeric( $betrag ) ) ) && is_finite( (float) $betrag ) ? (float) $betrag : null,
			'intervall_label'    => self::text( $roh['payment_interval_label'] ?? null ) ?? '',
			'status'             => self::text( $roh['status'] ?? null ) ?? '',
			'naechste_zahlung'   => self::datum( $roh['next_payment_date'] ?? null ),
			'naechste_lieferung' => $einmal || $miete ? null : self::datum( $roh['next_shipping_date'] ?? null ),
			'pausiert_bis'       => self::datum( $roh['pause_ends_at'] ?? null ),
			'pausen_uebrig'      => is_int( $uebrig ) ? max( 0, min( 2, $uebrig ) ) : null,
			'naechste_pause_ab'  => self::datum( $roh['next_pause_possible_at'] ?? null ),
			'kuendigung_zum'     => $kuendigung_zum,
			'darf_pausieren'     => $pause && true === ( $roh['can_pause'] ?? false ),
			'darf_fortsetzen'    => $pause && true === ( $roh['can_resume'] ?? false ),
			'darf_kuendigen'     => $offen && true === ( $roh['can_cancel'] ?? false ),
			'ist_miete'          => $miete,
			// Teil f (FK-2: jedes Feld hat den Zustand „leer“): nur bei Miete, aus den additiven Portalfeldern `paid_until`, `return_*` (CNP-14).
			'bezahlt_bis'        => $miete ? self::datum( $roh['paid_until'] ?? null ) : null,
			'rueckgabe_status'   => $miete && in_array( $status, array( 'none', 'pending', 'received' ), true ) ? $status : null,
			'rueckgabe_bis'      => $miete ? self::kalendertag( $roh['return_due_date'] ?? null ) : null,
			'rueckgabe_frist'    => $miete && is_int( $frist ) && $frist >= 1 && $frist <= 90 ? $frist : null,
			'rueckgabe_anschrift' => $miete ? self::anschrift( $roh['return_address'] ?? null ) : null,
			'beginn'             => self::text( $roh['started_at'] ?? null ) ?? '',
		);
	}

	/** Ein Datumsfeld des Portals ist `Y-m-d` oder ISO 8601, sonst `null` (die Zeile entfällt, statt dass die Anzeige die ganze Seite kippt). */
	private static function datum( mixed $wert ): ?string {
		$text = self::text( $wert );
		if ( null === $text || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $text, $t ) || ! checkdate( (int) $t[2], (int) $t[3], (int) $t[1] ) ) {
			return null;
		}
		try {
			new \DateTimeImmutable( $text );
		} catch ( \Exception ) {
			return null;
		}
		return $text;
	}

	/** `return_due_date` ist ein reiner Kalendertag (`Y-m-d`); alles andere (auch mit Uhrzeit und Zone) ist `null`, die Datumsangabe entfällt. */
	private static function kalendertag( mixed $wert ): ?string {
		$text = self::text( $wert );
		if ( null === $text || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $t ) || ! checkdate( (int) $t[2], (int) $t[3], (int) $t[1] ) ) {
			return null;
		}
		return $text;
	}

	/**
	 * Rücksendeanschrift des Händlers als Zeilen: je Zeile Steuer-, Format-, Bidi- und Nullbreitezeichen raus, trim, höchstens 200 Zeichen; Leeres und
	 * Nicht-Text entfällt, höchstens 6 Zeilen. Nichts übrig → `null` (die Seite sagt dann „vom Shop“, kein leerer Block). Ausgegeben wird sie maskiert.
	 *
	 * @return list<string>|null
	 */
	private static function anschrift( mixed $wert ): ?array {
		if ( ! is_array( $wert ) ) {
			return null;
		}
		$zeilen = array();
		foreach ( $wert as $zeile ) {
			if ( ! is_string( $zeile ) ) {
				continue;
			}
			$zeile = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', '', $zeile ) );
			if ( '' !== $zeile ) {
				$zeilen[] = mb_substr( $zeile, 0, self::ANSCHRIFT_ZEICHEN_MAX );
			}
			if ( count( $zeilen ) >= self::ANSCHRIFT_ZEILEN_MAX ) {
				break;
			}
		}
		return array() === $zeilen ? null : $zeilen;
	}

	private static function text( mixed $wert ): ?string {
		return is_string( $wert ) && '' !== trim( $wert ) ? trim( $wert ) : null;
	}
}
