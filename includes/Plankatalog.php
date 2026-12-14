<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Der gespeicherte Katalog der Pläne aus dem Portal — die eine Stelle, an der das Plugin Pläne liest.
 *
 * - **Artikelseite, Warenkorb-Anzeige und Admin lesen nur den Speicher** (`box_daten()`, `lesen()`); sie rufen das Portal nie (FK-AP-90). Ist der Stand
 *   älter als 60 s oder fehlt er, plant die Seite einen Abgleich im Hintergrund ein (`Hintergrund::abgleich_anfordern()`, entdoppelt).
 * - Ein alter Stand bleibt nutzbar (veraltet, aber da), bis er einen Tag alt ist; danach gibt es keine Abo-Box.
 * - **Fehler werden zehn Sekunden gemerkt:** In dieser Zeit plant niemand einen neuen Abruf ein, ein Ausfall des Portals macht keinen Sturm (FK-AP-90).
 * - **Hinzufügen zum Warenkorb** braucht einen höchstens zehn Sekunden alten Stand, sonst genau einen Abruf mit 3 s Zeitlimit. Das Portal weg bedeutet:
 *   nicht bestellbar, ein normaler Einkauf läuft weiter (FK-2).
 */
final class Plankatalog {
	public const ZEITLIMIT_SEKUNDEN = 3;

	private const FRISCH_SEKUNDEN      = 60;
	private const HINZUFUEGEN_SEKUNDEN = 10;
	private const RUECKGRIFF_SEKUNDEN  = 60; // AC-231a-8 (E2): Portal gestört → Stand bis 60 s
	private const FEHLER_SEKUNDEN      = 10;
	private const NUTZBAR_SEKUNDEN     = 86400;

	/** Gemerkter Fehler: vorübergehend (Rückgriff erlaubt) oder Ablehnung des Portals (kein Rückgriff). */
	private const FEHLER_STOERUNG  = 'stoerung';
	private const FEHLER_ABLEHNUNG = 'ablehnung';

	/**
	 * Für die Artikelseite: gespeicherter Stand, nie ein Portalaufruf. Ein fehlender oder alter Stand löst einen Abgleich im Hintergrund aus.
	 *
	 * @return array<string, array<string, mixed>>|null `null` = keine Pläne bekannt (keine Abo-Box)
	 */
	public static function box_daten(): ?array {
		if ( ! Portal::konfiguriert() ) {
			return null;
		}
		$stand = self::stand();
		if ( null === $stand || time() - $stand['zeit'] > self::FRISCH_SEKUNDEN ) {
			Hintergrund::abgleich_anfordern();
		}
		return self::lesen();
	}

	/**
	 * Gespeicherte Pläne ohne Portalaufruf und ohne Abgleich (Admin, Warenkorb-Anzeige).
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	public static function lesen(): ?array {
		if ( ! Portal::konfiguriert() ) {
			return null;
		}
		$stand = self::stand();
		if ( null === $stand || time() - $stand['zeit'] > self::NUTZBAR_SEKUNDEN ) {
			return null;
		}
		return $stand['plaene'];
	}

	/**
	 * Hinzufügen zum Warenkorb: ein Stand, der höchstens zehn Sekunden alt ist, sonst ein Abruf. `null` = Portal weg oder abgelehnt.
	 *
	 * AC-231a-8 (E2): Ist das Portal **gestört** (keine Antwort binnen 3 s, Verbindungsfehler, 5xx, 429), gilt ein Stand, der höchstens 60 s alt ist.
	 * Eine **Ablehnung** (4xx außer 429) ist keine Störung: kein Rückgriff. Die Portal-Kasse prüft Plan und Intervall vor dem Geldfluss ohnehin.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	public static function fuer_hinzufuegen(): ?array {
		if ( ! Portal::konfiguriert() ) {
			return null;
		}
		$stand = self::stand();
		if ( null !== $stand && time() - $stand['zeit'] <= self::HINZUFUEGEN_SEKUNDEN ) {
			return $stand['plaene'];
		}
		$frisch = self::fehler_gemerkt() ? null : self::abgleichen( false );
		if ( null !== $frisch ) {
			return $frisch;
		}
		if ( self::FEHLER_STOERUNG === get_transient( Kennung::transient( 'plans_error' ) )
			&& null !== $stand && time() - $stand['zeit'] <= self::RUECKGRIFF_SEKUNDEN ) {
			return $stand['plaene'];
		}
		return null;
	}

	/**
	 * Den Katalog vom Portal holen und speichern. Läuft im Hintergrund (`Hintergrund::abgleichen()`) und beim Hinzufügen. Bei einem Fehler bleibt der alte Stand
	 * stehen und der Fehler wird zehn Sekunden gemerkt.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	public static function abgleichen( bool $wiederholen = true ): ?array {
		if ( ! Portal::konfiguriert() ) {
			return null;
		}
		$antwort = Portal::plans( self::ZEITLIMIT_SEKUNDEN, $wiederholen );
		$daten   = $antwort['body']['data'] ?? null;
		if ( 200 !== $antwort['status'] || ! is_array( $daten ) ) {
			$status   = (int) $antwort['status'];
			$stoerung = 0 === $status || 429 === $status || $status >= 500 || 200 === $status; // 200 ohne Daten: Portal liefert Unbrauchbares
			set_transient( Kennung::transient( 'plans_error' ), $stoerung ? self::FEHLER_STOERUNG : self::FEHLER_ABLEHNUNG, self::FEHLER_SEKUNDEN );
			return null;
		}
		$plaene = array();
		foreach ( $daten as $plan ) {
			if ( is_array( $plan ) && is_string( $plan['attribute_key'] ?? null ) && '' !== $plan['attribute_key'] ) {
				$plaene[ $plan['attribute_key'] ] = $plan;
			}
		}
		delete_transient( Kennung::transient( 'plans_error' ) );
		update_option( Kennung::option( 'plans' ), array( 'zeit' => time(), 'plaene' => $plaene ), false );
		self::mietmarken_nachziehen( $plaene );
		return $plaene;
	}

	/**
	 * Marke „Mietartikel“ (`Cart::META_PLAN_MIETE`) nach dem neuen Katalog richten (SEC4-231e-1). Die Marke gilt, wenn der Katalog den Plan nicht kennt
	 * (`Miete::mietartikel`). Bisher setzte sie nur das Speichern im Admin; ein später im Portal auf Miete umgestellter oder per REST/CSV zugeordneter Plan
	 * blieb ohne Marke und wurde mit abgelaufenem Katalog zum Einzelkauf.
	 *
	 * - Plan ist im neuen Katalog eine Miete → Marke `'1'`.
	 * - Plan steht im neuen Katalog **ausdrücklich** als Nicht-Miete → Marke weg.
	 * - Plan fehlt im neuen Katalog (deaktiviert, Katalog leer) → nichts ändern: Abwesenheit ist keine Aussage (FK-2).
	 *
	 * Der Plan liegt am Hauptartikel (`Cart::plan_des_artikels` liest bei einer Variante den Elternartikel), deshalb nur `product`. Abgefragt werden nur
	 * Artikel, an denen sich etwas ändert; gespeichert wird nur dort.
	 *
	 * @param array<string, array<string, mixed>> $plaene
	 */
	private static function mietmarken_nachziehen( array $plaene ): void {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$miete  = array();
		$andere = array();
		foreach ( $plaene as $schluessel => $plan ) {
			if ( Miete::ist_miete( $plan ) ) {
				$miete[] = (string) $schluessel;
			} else {
				$andere[] = (string) $schluessel;
			}
		}
		$ohne_marke = array(
			'relation' => 'OR',
			array( 'key' => Cart::META_PLAN_MIETE, 'compare' => 'NOT EXISTS' ),
			array( 'key' => Cart::META_PLAN_MIETE, 'value' => '1', 'compare' => '!=' ),
		);
		foreach ( array() === $miete ? array() : self::artikel_mit_plan( $miete, $ohne_marke ) as $id ) {
			$produkt = wc_get_product( $id );
			if ( $produkt instanceof \WC_Product ) {
				$produkt->update_meta_data( Cart::META_PLAN_MIETE, '1' );
				$produkt->save();
			}
		}
		$mit_marke = array( 'key' => Cart::META_PLAN_MIETE, 'compare' => 'EXISTS' );
		foreach ( array() === $andere ? array() : self::artikel_mit_plan( $andere, $mit_marke ) as $id ) {
			$produkt = wc_get_product( $id );
			if ( $produkt instanceof \WC_Product ) {
				$produkt->delete_meta_data( Cart::META_PLAN_MIETE );
				$produkt->save();
			}
		}
	}

	/**
	 * IDs der Artikel, deren Plan einer der Schlüssel ist und deren Marke zur Bedingung passt. Über `get_posts` und `meta_query`: WordPress bindet die Werte.
	 *
	 * @param list<string>         $schluessel
	 * @param array<int|string, mixed> $marke   Bedingung an die Marke (eine `meta_query`-Klausel)
	 * @return list<int>
	 */
	private static function artikel_mit_plan( array $schluessel, array $marke ): array {
		$ids = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => -1,
				'no_found_rows'    => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- nur bei einem Abgleich, liefert nur Artikel, an denen sich etwas ändert
				'meta_query'       => array(
					'relation' => 'AND',
					array( 'key' => Cart::META_PLAN, 'value' => $schluessel, 'compare' => 'IN' ),
					$marke,
				),
			)
		);
		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	public static function fehler_gemerkt(): bool {
		return false !== get_transient( Kennung::transient( 'plans_error' ) );
	}

	/** @return array{zeit:int, plaene:array<string, array<string, mixed>>}|null */
	private static function stand(): ?array {
		$stand = get_option( Kennung::option( 'plans' ) );
		if ( ! is_array( $stand ) || ! is_int( $stand['zeit'] ?? null ) || ! is_array( $stand['plaene'] ?? null ) ) {
			return null;
		}
		return array( 'zeit' => $stand['zeit'], 'plaene' => $stand['plaene'] );
	}
}
