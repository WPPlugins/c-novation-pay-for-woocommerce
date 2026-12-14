<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Die Erklärung aus „jetzt kündigen“ (§ 312k BGB) festhalten und dem Portal melden. Port der `Kuendigungszustellung` des Shopware-Plugins, Vertrag zum
 * Portal gleich (`POST cancellation-declarations`).
 *
 * 1. **Zeile speichern, dann senden:** Mit der Zeile ist die Erklärung im Shop zugegangen (Kennung, Zugang).
 * 2. Bestellnummer → Bestell-ID (eine Ganzzahl; WooCommerce kennt keine UUIDs).
 * 3. Portal (5 s, kein Wiederholen): 200 → „zugestellt“, Klartext leeren (Kennung, Zugang, Art bleiben); 422/403 → „geparkt“, Klartext leeren, der Besucher
 *    sieht einen Fehler; sonst (nicht erreichbar, 5xx, 401, 429) → Zeile bleibt „offen“, die Nachstellung holt es nach.
 * 4. **Keine Bestätigung ohne gespeicherte Zeile oder Annahme des Portals** → `FEHLGESCHLAGEN`.
 * 5. Die Grenze `MAX_OFFEN` (500 offene Zeilen der letzten Stunde) begrenzt nur das ABLEGEN, nie das Absenden: Erst wenn das Portal nicht annimmt UND die
 *    Ablage voll ist, wird verworfen.
 * 6. Bei bekannter Kennung entscheidet der Fingerabdruck (HMAC der normalisierten Eingaben): gleiche Erklärung → gleicher Zugang, zugestellt = keine
 *    zweite Meldung, offen = die GESPEICHERTEN Daten senden; ANDERE Eingaben = neue Erklärung mit neuer Kennung und neuem Zugang.
 * 7. **Die Drossel verzögert, sie verwirft nie:** Gedrosselt wird die Erklärung festgehalten (Zugang = Zeitpunkt DIESER Anfrage) und das Portal erst von der
 *    Nachstellung gerufen, mit genau diesem Zugang.
 *
 * Protokoll nur mit Kennung und Ausgang, nie E-Mail, Bestellnummer, Grund oder IP. Die Besucher-IP geht nur an das Portal (Zähler dort), nie in die Tabelle.
 */
final class Kuendigungszustellung {
	public const ANGENOMMEN     = 'angenommen';
	public const VORGEMERKT     = 'vorgemerkt';
	public const GEDROSSELT     = 'gedrosselt';
	public const FEHLGESCHLAGEN = 'fehlgeschlagen';
	public const ABGELEHNT      = 'abgelehnt';
	public const KEIN_VERTRAG   = 'kein_vertrag';

	public const MAX_OFFEN         = 500;
	public const FENSTER_SEKUNDEN  = 3600;
	public const KLARTEXT_TAGE     = 30;
	/** Gleich `KuendigungserklaerungController::NACHSTELLUNG_AB_SEKUNDEN` im Portal. */
	public const ABSTAND_SEKUNDEN  = 60;
	public const MAX_BESTELLUNGEN  = 10;

	/**
	 * @param array{art: string, grund: string, email: string, bestellnummer: string, zeitpunkt: string, datum: string} $eingaben geprüfte Eingaben
	 * @param bool $gedrosselt true = Besucher-Drossel hat angeschlagen: festhalten, aber das Portal nicht in dieser Anfrage rufen
	 * @return array{ergebnis: string, zugang: \DateTimeImmutable, kennung: string}
	 */
	public static function annehmen( string $kennung, array $eingaben, ?string $besucher_ip, ?\DateTimeImmutable $jetzt = null, bool $gedrosselt = false ): array {
		$jetzt  ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$zugang = $jetzt;
		$daten  = array(
			'art'           => $eingaben['art'],
			'grund'         => Kuendigungseingaben::ART_AUSSERORDENTLICH === $eingaben['art'] ? $eingaben['grund'] : '',
			'email'         => Kuendigungseingaben::emailNormalisieren( $eingaben['email'] ),
			'bestellnummer' => Kuendigungseingaben::bestellnummerNormalisieren( $eingaben['bestellnummer'] ),
			'wunschtermin'  => Kuendigungseingaben::ZEIT_DATUM === $eingaben['zeitpunkt'] && '' !== $eingaben['datum'] ? $eingaben['datum'] : null,
		);
		$fingerabdruck = self::fingerabdruck( $daten );

		// Bekannte Kennung: dieselbe Erklärung → die gespeicherte gilt; andere Eingaben oder eine abgelehnte → neue Erklärung, neue Kennung.
		$bekannt = self::sicher( static fn(): ?array => Kuendigungsablage::holen( $kennung ), null );
		if ( null !== $bekannt ) {
			$andere = null !== $bekannt['fingerabdruck'] && ! hash_equals( $bekannt['fingerabdruck'], $fingerabdruck );
			if ( $andere || Kuendigungsablage::GEPARKT === $bekannt['status'] ) {
				Protokoll::hinweis( 'Cancellation: known key with other details or a rejected declaration, treated as a new declaration', array( 'kennung' => $kennung ) );
				$kennung = Kuendigungseingaben::neueKennung();
				$bekannt = null;
			}
		}

		if ( null !== $bekannt && Kuendigungsablage::ZUGESTELLT === $bekannt['status'] ) {
			// Das Portal hat genau diese Erklärung schon angenommen: nicht noch einmal melden, derselbe Zugang wie beim ersten Mal.
			return array( 'ergebnis' => self::ANGENOMMEN, 'zugang' => $bekannt['zugang'], 'kennung' => $kennung );
		}

		$neu_angelegt = false;
		if ( null !== $bekannt ) {
			// Offen, gleiche Erklärung: die GESPEICHERTEN Daten und der erste Zugang gelten, nie die neuen mit altem Zugang.
			$zugang    = $bekannt['zugang'];
			$daten     = array(
				'art'           => $bekannt['art'],
				'grund'         => $bekannt['grund'],
				'email'         => $bekannt['email'],
				'bestellnummer' => $bekannt['bestellnummer'],
				'wunschtermin'  => $bekannt['wunschtermin'],
			);
			$gespeichert = true;
		} else {
			$bereits_zugestellt = false;
			$gespeichert        = self::sicher(
				static function () use ( $kennung, &$zugang, &$bereits_zugestellt, &$neu_angelegt, $daten, $jetzt, $fingerabdruck ): bool {
					Kuendigungsablage::anlegen( $kennung, $zugang, $daten, $jetzt, $fingerabdruck );
					$zeile = Kuendigungsablage::holen( $kennung );
					if ( null === $zeile ) {
						return false;
					}
					// Wettlauf (gleiche Kennung gleichzeitig): der erste Zugang gilt. Die Kennung war eben noch unbekannt, die Zeile ist unsere.
					$neu_angelegt       = true;
					$zugang             = $zeile['zugang'];
					$bereits_zugestellt = Kuendigungsablage::ZUGESTELLT === $zeile['status'];
					return true;
				},
				false
			);
			if ( $bereits_zugestellt ) {
				return array( 'ergebnis' => self::ANGENOMMEN, 'zugang' => $zugang, 'kennung' => $kennung );
			}
		}

		if ( $gedrosselt ) {
			return self::gedrosselt_festhalten( $kennung, $zugang, $gespeichert, $neu_angelegt, $jetzt );
		}

		$antwort = Portal::kuendigung_melden( self::nutzlast( $kennung, $zugang, $daten, self::bestellkennungen( $daten['bestellnummer'] ), $besucher_ip, false ) );
		$status  = $antwort['status'];

		if ( 200 === $status ) {
			self::sicher( static fn() => Kuendigungsablage::zustellen( $kennung ), null );
			Protokoll::hinweis( 'Cancellation: accepted by the portal', array( 'kennung' => $kennung ) );
			return array( 'ergebnis' => self::ANGENOMMEN, 'zugang' => $zugang, 'kennung' => $kennung );
		}

		if ( 422 === $status || 403 === $status ) {
			// Abgelehnt: nie wieder senden, Klartext weg; die Zeile bleibt als Nachweis, der Besucher sieht einen Fehler.
			self::sicher( static fn() => Kuendigungsablage::parken( $kennung ), null );
			Protokoll::hinweis( 'Cancellation: rejected by the portal', array( 'kennung' => $kennung, 'status' => $status ) );
			return array( 'ergebnis' => 403 === $status ? self::KEIN_VERTRAG : self::ABGELEHNT, 'zugang' => $zugang, 'kennung' => $kennung );
		}

		if ( ! $gespeichert ) {
			Protokoll::hinweis( 'Cancellation: neither stored nor accepted', array( 'kennung' => $kennung, 'status' => $status ) );
			return array( 'ergebnis' => self::FEHLGESCHLAGEN, 'zugang' => $zugang, 'kennung' => $kennung );
		}

		if ( self::sicher( static fn(): int => Kuendigungsablage::offene_seit( self::FENSTER_SEKUNDEN, $jetzt ), 0 ) > self::MAX_OFFEN ) {
			self::sicher( static fn() => Kuendigungsablage::entfernen( $kennung ), null );
			Protokoll::hinweis( 'Cancellation: storage full, throttled', array( 'kennung' => $kennung ) );
			return array( 'ergebnis' => self::GEDROSSELT, 'zugang' => $zugang, 'kennung' => $kennung );
		}

		self::sicher( static fn() => Kuendigungsablage::versuch_vermerken( $kennung, $jetzt ), null );
		Hintergrund::nachstellung_planen();
		Protokoll::hinweis( 'Cancellation: portal not reached or busy, will be sent again', array( 'kennung' => $kennung, 'status' => $status ) );
		return array( 'ergebnis' => self::VORGEMERKT, 'zugang' => $zugang, 'kennung' => $kennung );
	}

	/**
	 * Drossel angeschlagen: Die Erklärung ist im Shop zugegangen (Zeile mit Zugang = jetzt), das Portal wird erst von der Nachstellung gerufen,
	 * frühestens in `ABSTAND_SEKUNDEN`. Gedrosselt wird die Last, nie der Zugang.
	 *
	 * @return array{ergebnis: string, zugang: \DateTimeImmutable, kennung: string}
	 */
	private static function gedrosselt_festhalten( string $kennung, \DateTimeImmutable $zugang, bool $gespeichert, bool $neu_angelegt, \DateTimeImmutable $jetzt ): array {
		if ( ! $gespeichert ) {
			Protokoll::hinweis( 'Cancellation: throttled and not stored', array( 'kennung' => $kennung ) );
			return array( 'ergebnis' => self::FEHLGESCHLAGEN, 'zugang' => $zugang, 'kennung' => $kennung );
		}
		if ( self::sicher( static fn(): int => Kuendigungsablage::offene_seit( self::FENSTER_SEKUNDEN, $jetzt ), 0 ) > self::MAX_OFFEN ) {
			// Ablage voll UND gedrosselt: keine Bestätigung ohne Zeile, die frisch angelegte Zeile wieder entfernen.
			if ( $neu_angelegt ) {
				self::sicher( static fn() => Kuendigungsablage::entfernen( $kennung ), null );
			}
			Protokoll::fehler( 'Cancellation: storage full and throttled, declaration not accepted', array( 'kennung' => $kennung ) );
			return array( 'ergebnis' => self::FEHLGESCHLAGEN, 'zugang' => $zugang, 'kennung' => $kennung );
		}
		if ( $neu_angelegt ) {
			self::sicher( static fn() => Kuendigungsablage::zurueckstellen( $kennung, $jetzt ), null );
		}
		Hintergrund::nachstellung_planen();
		Protokoll::hinweis( 'Cancellation: throttled, stored and will be sent later', array( 'kennung' => $kennung ) );
		return array( 'ergebnis' => self::VORGEMERKT, 'zugang' => $zugang, 'kennung' => $kennung );
	}

	/** HMAC über die normalisierten Eingaben einer Erklärung; der Schlüssel ist derselbe wie bei der Drossel. */
	private static function fingerabdruck( array $daten ): string {
		$nachricht = wp_json_encode( array( $daten['art'], $daten['email'], $daten['bestellnummer'], $daten['wunschtermin'] ?? '', $daten['grund'] ) );
		return hash_hmac( 'sha256', 'cnpay-fingerabdruck|' . ( is_string( $nachricht ) ? $nachricht : '' ), Kuendigungsgeheimnis::wert() );
	}

	/**
	 * Höchstens EINE wartende Erklärung erneut melden (frühestens `ABSTAND_SEKUNDEN` nach dem letzten Versuch). Der ursprüngliche Zugang reist mit,
	 * `redelivery` = keine Drossel im Portal. Bei überschrittener Löschfrist wird aufgeräumt statt gesendet.
	 *
	 * @return string `zugestellt`, `geparkt`, `gescheitert` oder `nichts` (es war nichts fällig)
	 */
	public static function nachstellen( ?\DateTimeImmutable $jetzt = null ): string {
		$jetzt ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$zeile   = self::sicher( static fn(): ?array => Kuendigungsablage::naechste( self::ABSTAND_SEKUNDEN, self::KLARTEXT_TAGE, $jetzt ), null );
		if ( null === $zeile ) {
			return 'nichts';
		}
		if ( $zeile['created_at'] < $jetzt->modify( '-' . self::KLARTEXT_TAGE . ' days' ) ) {
			self::aufraeumen( $jetzt );
			$zeile = self::sicher( static fn(): ?array => Kuendigungsablage::naechste( self::ABSTAND_SEKUNDEN, self::KLARTEXT_TAGE, $jetzt ), null );
			if ( null === $zeile ) {
				return 'nichts';
			}
		}

		$daten   = array(
			'art'           => $zeile['art'],
			'grund'         => $zeile['grund'],
			'email'         => $zeile['email'],
			'bestellnummer' => $zeile['bestellnummer'],
			'wunschtermin'  => $zeile['wunschtermin'],
		);
		$antwort = Portal::kuendigung_melden( self::nutzlast( $zeile['kennung'], $zeile['zugang'], $daten, self::bestellkennungen( $daten['bestellnummer'] ), null, true ) );
		$status  = $antwort['status'];
		$kennung = $zeile['kennung'];

		if ( 200 === $status ) {
			self::sicher( static fn() => Kuendigungsablage::zustellen( $kennung ), null );
			Protokoll::hinweis( 'Cancellation: sent again and accepted', array( 'kennung' => $kennung ) );
			return 'zugestellt';
		}
		if ( 422 === $status || 403 === $status ) {
			self::sicher( static fn() => Kuendigungsablage::parken( $kennung ), null );
			Protokoll::hinweis( 'Cancellation: rejected by the portal when sent again, parked', array( 'kennung' => $kennung, 'status' => $status ) );
			return 'geparkt';
		}
		self::sicher( static fn() => Kuendigungsablage::versuch_vermerken( $kennung, $jetzt ), null );
		Protokoll::hinweis( 'Cancellation: sending again failed', array( 'kennung' => $kennung, 'status' => $status ) );
		return 'gescheitert';
	}

	/**
	 * Mehrere wartende Erklärungen nacheinander, höchstens `$hoechstens`. Nach dem ersten Ausfall des Portals ruht der Lauf bis zum nächsten Mal
	 * (sonst wartet jede Erklärung auf ein totes Portal).
	 *
	 * @return int Zahl der zugestellten Erklärungen
	 */
	public static function nachstellen_alle( ?\DateTimeImmutable $jetzt = null, int $hoechstens = 5 ): int {
		$zugestellt = 0;
		for ( $i = 0; $i < $hoechstens; $i++ ) {
			$ergebnis = self::nachstellen( $jetzt );
			if ( 'zugestellt' === $ergebnis ) {
				++$zugestellt;
			} elseif ( 'geparkt' !== $ergebnis ) {
				break;
			}
		}
		return $zugestellt;
	}

	/**
	 * Alles löschen, was älter als 30 Tage ist (offen, geparkt und zugestellt). Was nie zugestellt wurde, verschwindet nicht still: je Zeile ein Fehler im
	 * Protokoll, mit Kennung und Status (keine Personendaten).
	 *
	 * @return int Zahl der gelöschten Zeilen
	 */
	public static function aufraeumen( ?\DateTimeImmutable $jetzt = null ): int {
		$jetzt ??= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$verloren = self::sicher( static fn(): array => Kuendigungsablage::verfallene( self::KLARTEXT_TAGE, $jetzt ), array() );
		foreach ( $verloren as $v ) {
			Protokoll::fehler( 'Cancellation: undelivered declaration expired and deleted', array( 'kennung' => $v['kennung'], 'status' => $v['status'] ) );
		}
		$geloescht = (int) self::sicher( static fn(): int => Kuendigungsablage::verfallen_lassen( self::KLARTEXT_TAGE, $jetzt ), 0 );
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE fenster_start < %s', Besucherdrossel::tabelle(), Kuendigungsablage::zeit( $jetzt->modify( '-' . ( Besucherdrossel::FENSTER + 3600 ) . ' seconds' ) ) ) ); // raw-sql-ok: feste Tabelle, Wert gebunden
		}
		if ( $geloescht > 0 ) {
			Protokoll::hinweis( 'Cancellation: declarations deleted after the retention period', array( 'status' => 'expired', 'anzahl' => $geloescht, 'nichtZugestellt' => count( $verloren ) ) );
		}
		return $geloescht;
	}

	/** Höchstens einmal am Tag aufräumen, auch wenn keine Hintergrundaufgabe läuft (vor dem Verbinden gibt es keine). */
	public static function taeglich_aufraeumen(): void {
		if ( false !== get_transient( Kennung::transient( 'cleanup_done' ) ) ) {
			return;
		}
		set_transient( Kennung::transient( 'cleanup_done' ), 1, 86400 );
		self::aufraeumen();
	}

	/**
	 * Nutzlast für das Portal: Vertrag mit `KuendigungserklaerungController` (Felder und Grenzen aus den Portal-Konstanten).
	 *
	 * @param array{art: string, grund: string, email: string, bestellnummer: string, wunschtermin: ?string} $daten
	 * @param list<int> $bestellungen Bestell-IDs (Ganzzahlen)
	 * @return array<string, mixed>
	 */
	public static function nutzlast( string $kennung, \DateTimeImmutable $zugang, array $daten, array $bestellungen, ?string $besucher_ip, bool $nachstellung ): array {
		$ausserordentlich = Kuendigungseingaben::ART_AUSSERORDENTLICH === $daten['art'];
		return array(
			'declaration_key'   => $kennung,
			'received_at'       => $zugang->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'channel'           => 'button',
			'kind'              => $ausserordentlich ? 'extraordinary' : 'ordinary',
			'reason'            => $ausserordentlich && '' !== $daten['grund'] ? $daten['grund'] : null,
			'requested_end'     => $daten['wunschtermin'],
			'email'             => $daten['email'],
			'order_number'      => $daten['bestellnummer'],
			'initial_order_ids' => array_values( array_map( 'intval', $bestellungen ) ),
			'client_ip'         => null !== $besucher_ip && '' !== $besucher_ip ? $besucher_ip : null,
			'redelivery'        => $nachstellung,
		);
	}

	/**
	 * Normalisierte Bestellnummer → Bestell-IDs. WooCommerce-Nummern sind Ganzzahlen (die ID, solange kein Nummern-Plugin sie ändert); ein führendes `#`
	 * wird ignoriert. Eine Nummer mit Buchstaben oder ohne Bestellung ergibt eine leere Liste: Das Portal ordnet sie dann als Nichttreffer ein, die
	 * Erklärung geht trotzdem. Es wird nie geraten.
	 *
	 * @return list<int>
	 */
	public static function bestellkennungen( string $nummer ): array {
		$nummer = ltrim( $nummer, '#' );
		if ( 1 !== preg_match( '/^[0-9]{1,18}$/', $nummer ) ) {
			return array();
		}
		return self::sicher(
			static function () use ( $nummer ): array {
				$bestellung = wc_get_order( (int) $nummer );
				return $bestellung instanceof \WC_Order ? array( (int) $bestellung->get_id() ) : array();
			},
			array()
		);
	}

	/**
	 * Ein Fehler in Datenbank oder WooCommerce darf die Annahme nicht kippen: Ergebnis oder Ersatzwert, Fehler nur mit Klasse ins Protokoll.
	 *
	 * @template T
	 * @param callable(): T $schritt
	 * @param T $ersatz
	 * @return T
	 */
	private static function sicher( callable $schritt, mixed $ersatz ): mixed {
		try {
			return $schritt();
		} catch ( \Throwable $e ) {
			Protokoll::fehler( 'Cancellation: storage not available', array( 'fehler' => get_class( $e ) ) );
			return $ersatz;
		}
	}
}
