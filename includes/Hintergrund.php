<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Hintergrundarbeit über den Action Scheduler, der mit WooCommerce kommt (ADR 0040, Punkt 1). Gruppe = Präfix.
 *
 * In Teil a0: Plan-Abgleich (`sync_plans`), Selbstauskunft (`report`) und Aufräumen (`cleanup`). Die Nachstellung von Kündigungen kommt mit Teil b.
 *
 * **Eingeplant wird erst nach dem Speichern von Portal-Adresse und Schlüssel** (AC-231a-6): `pruefen()` kehrt sonst sofort zurück, und die Aufgaben
 * selbst prüfen es noch einmal. Wer nur seitenweise einplant (Artikelseite), lässt es mit Zwischenspeichern entdoppeln (`sync_pending`, `report_pending`).
 */
final class Hintergrund {
	private const SYNC_ENTDOPPELN_SEKUNDEN   = 30;
	private const REPORT_ENTDOPPELN_SEKUNDEN = 300;
	private const AUFRAEUMEN_INTERVALL       = 86400;
	private const NACHSTELLUNG_INTERVALL     = 300;

	/** Stand der eingeplanten Aufgaben; steigt, wenn eine Aufgabe dazukommt (Teil b: Nachstellung der Kündigungen). */
	private const AUFGABEN_STAND = '2';

	public static function hooks(): void {
		add_action( Kennung::haken( 'sync_plans' ), array( __CLASS__, 'abgleichen' ) );
		add_action( Kennung::haken( 'report' ), array( __CLASS__, 'melden' ) );
		add_action( Kennung::haken( 'cleanup' ), array( __CLASS__, 'aufraeumen' ) );
		add_action( Kennung::haken( 'redeliver' ), array( __CLASS__, 'nachstellen' ) );
		add_action( Kennung::haken( 'redeliver_once' ), array( __CLASS__, 'nachstellen' ) );
		// Der Action Scheduler ist ab `init` (Priorität 1) bereit.
		add_action( 'init', array( __CLASS__, 'pruefen' ), 20 );
		// Neue Adresse oder neuer Schlüssel: der Stand des alten Portals gilt nicht weiter.
		foreach ( array( 'portal_url', 'shop_token' ) as $name ) {
			add_action( 'update_option_' . Kennung::option( $name ), array( __CLASS__, 'verbindung_geaendert' ) );
			add_action( 'add_option_' . Kennung::option( $name ), array( __CLASS__, 'verbindung_geaendert' ) );
		}
	}

	/** Läuft bei jedem Seitenaufbau (`init`) und kostet ohne Anlass nur zwei Optionen. Plant nichts, solange nicht verbunden ist. */
	public static function pruefen(): void {
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		if ( get_option( Kennung::option( 'tasks_ready' ) ) !== Kennung::VERSION . '/' . self::AUFGABEN_STAND ) {
			if ( ! as_has_scheduled_action( Kennung::haken( 'cleanup' ), array(), Kennung::aufgabengruppe() ) ) {
				as_schedule_recurring_action( time() + 300, self::AUFRAEUMEN_INTERVALL, Kennung::haken( 'cleanup' ), array(), Kennung::aufgabengruppe(), true );
			}
			if ( ! as_has_scheduled_action( Kennung::haken( 'redeliver' ), array(), Kennung::aufgabengruppe() ) ) {
				as_schedule_recurring_action( time() + self::NACHSTELLUNG_INTERVALL, self::NACHSTELLUNG_INTERVALL, Kennung::haken( 'redeliver' ), array(), Kennung::aufgabengruppe(), true );
			}
			update_option( Kennung::option( 'tasks_ready' ), Kennung::VERSION . '/' . self::AUFGABEN_STAND, false );
		}
		if ( Selbstauskunft::faellig() && false === get_transient( Kennung::transient( 'report_pending' ) ) ) {
			// Die Wartezeit gilt auch nach einem Fehlschlag: ein abgelehnter Schlüssel löst keinen Sturm aus.
			set_transient( Kennung::transient( 'report_pending' ), 1, self::REPORT_ENTDOPPELN_SEKUNDEN );
			as_enqueue_async_action( Kennung::haken( 'report' ), array(), Kennung::aufgabengruppe(), true );
		}
	}

	/** Einen Plan-Abgleich einplanen (Artikelseite). Nie ein Portalaufruf. Entdoppelt, und nicht während ein Fehler gemerkt ist. */
	public static function abgleich_anfordern(): bool {
		if ( ! Portal::konfiguriert() || Plankatalog::fehler_gemerkt() ) {
			return false;
		}
		if ( false !== get_transient( Kennung::transient( 'sync_pending' ) ) ) {
			return false;
		}
		set_transient( Kennung::transient( 'sync_pending' ), 1, self::SYNC_ENTDOPPELN_SEKUNDEN );
		as_enqueue_async_action( Kennung::haken( 'sync_plans' ), array(), Kennung::aufgabengruppe(), true );
		return true;
	}

	/** Aufgabe: Plankatalog abgleichen. */
	public static function abgleichen(): void {
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		Plankatalog::abgleichen();
		delete_transient( Kennung::transient( 'sync_pending' ) );
	}

	/** Aufgabe: Fassung melden. */
	public static function melden(): void {
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		Selbstauskunft::melden();
	}

	/** Aufgabe: Tabelle „Abschluss“ nach 90 Tagen, Kündigungen nach 30 Tagen aufräumen (Klartext der Kündigungen auch ohne Verbindung). */
	public static function aufraeumen(): void {
		Kuendigungszustellung::aufraeumen();
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		Abschluss::aufraeumen();
	}

	/** Aufgabe (alle fünf Minuten und nach Anstoß): wartende Kündigungen erneut melden, höchstens fünf je Lauf. */
	public static function nachstellen(): void {
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		Kuendigungszustellung::nachstellen_alle();
	}

	/** Nach dem Speichern einer Kündigung, die das Portal nicht angenommen hat: eine Nachstellung in 60 s einplanen (vor dem Verbinden nie). */
	public static function nachstellung_planen(): void {
		if ( ! Portal::konfiguriert() ) {
			return;
		}
		as_schedule_single_action( time() + Kuendigungszustellung::ABSTAND_SEKUNDEN, Kennung::haken( 'redeliver_once' ), array(), Kennung::aufgabengruppe(), true );
	}

	/**
	 * Anstoß von außen (Webhook des Portals, Aufruf der Einstellungen): eine Nachstellung sofort einreihen, aber nur mit wartenden Zeilen und nur, wenn
	 * nicht schon eine eingereiht ist. Die Auslöser sind nicht der Seitenaufbau der Besucher: Ein Shop mit Seitencache bekommt kaum PHP-Aufrufe.
	 */
	public static function nachstellung_anstossen(): bool {
		if ( ! Portal::konfiguriert() || ! Kuendigungsablage::hat_offene() ) {
			return false;
		}
		if ( as_has_scheduled_action( Kennung::haken( 'redeliver_once' ), array(), Kennung::aufgabengruppe() ) ) {
			return false;
		}
		return 0 !== as_enqueue_async_action( Kennung::haken( 'redeliver_once' ), array(), Kennung::aufgabengruppe(), true );
	}

	/** Adresse oder Schlüssel wurde gespeichert: Meldestand und Plankatalog gelten nicht weiter, die nächste Seite plant neu ein. */
	public static function verbindung_geaendert(): void {
		delete_option( Kennung::option( 'reported_version' ) );
		delete_option( Kennung::option( 'plans' ) );
		delete_option( Kennung::option( 'last_check' ) );
		foreach ( Kennung::alle_zwischenspeicher() as $name ) {
			delete_transient( $name );
		}
	}

	/** Alle Aufgaben des Plugins zurücknehmen (Deaktivieren, Deinstallation). */
	public static function abbrechen(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) || function_exists( __NAMESPACE__ . '\\as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Kennung::aufgabengruppe() );
		}
		delete_option( Kennung::option( 'tasks_ready' ) );
		delete_transient( Kennung::transient( 'report_pending' ) );
		delete_transient( Kennung::transient( 'sync_pending' ) );
	}
}
