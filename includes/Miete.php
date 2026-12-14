<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Miete (CNP-231 e, wie CNP-228 in Shopware und `shipping_mode = 'once'` im JTL-Plugin): einmal geliefert, danach nur noch Zahlungen bis zur Kündigung.
 *
 * Die Entscheidung, ob ein Plan eine Miete ist, fällt an genau einer Stelle (FK-8). Erkennung allein am Plan aus dem Portal (`shipping_mode`); ein
 * Plan, den das Plugin nicht versteht, wird nie zum Abo (FK-2): keine Box, nicht bestellbar.
 *
 * Reine Entscheidungen ohne WordPress-Aufrufe, damit sie ohne WooCommerce prüfbar bleiben.
 */
final class Miete {
	public const ART_ABO   = 'subscription';
	public const ART_MIETE = 'rental';

	/**
	 * Art des Plans. `shipping_mode` fehlt (Portal vor CNP-2) oder `recurring` → Abo. `once` → Miete, aber nur mit einem Versandintervall als nicht
	 * leerem Text. Jeder andere Wert → `null`: unbekannt, nicht bestellbar.
	 *
	 * @param array<string, mixed> $plan
	 */
	public static function art( array $plan ): ?string {
		$modus = $plan['shipping_mode'] ?? null;
		if ( null === $modus || 'recurring' === $modus ) {
			return self::ART_ABO;
		}
		if ( 'once' === $modus ) {
			return null !== self::versandintervall( $plan ) ? self::ART_MIETE : null;
		}
		return null;
	}

	/** @param array<string, mixed> $plan */
	public static function ist_miete( array $plan ): bool {
		return 'once' === ( $plan['shipping_mode'] ?? null );
	}

	/**
	 * Versandintervall der Miete: der Standard des Plans, nie das Zahlintervall (das Portal prüft es gegen die Versandintervalle des Plans und
	 * lehnt sonst mit 422 ab). Nur ein nicht leerer Text gilt.
	 *
	 * @param array<string, mixed> $plan
	 */
	public static function versandintervall( array $plan ): ?string {
		$wert = $plan['default_shipping_interval'] ?? null;
		return is_string( $wert ) && '' !== $wert ? $wert : null;
	}

	/**
	 * Ist der Artikel mit diesem Plan ein Mietartikel? Der gespeicherte Katalog sagt es. Kennt er den Plan nicht (Portal seit über einem Tag
	 * weg, Katalog abgelaufen), gilt die Marke, die das Plugin beim Zuordnen am Artikel gesetzt hat: Ein Mietartikel wird durch einen langen
	 * Portal-Ausfall nicht zum Einzelkauf (FK-2: Abwesenheit des Katalogs ist keine Freigabe).
	 *
	 * @param array<string, array<string, mixed>> $katalog
	 */
	public static function mietartikel( string $schluessel, bool $gemerkt, array $katalog ): bool {
		if ( '' === $schluessel ) {
			return false;
		}
		if ( isset( $katalog[ $schluessel ] ) && is_array( $katalog[ $schluessel ] ) ) {
			return self::ist_miete( $katalog[ $schluessel ] );
		}
		return $gemerkt;
	}

	/**
	 * Liegt ein Mietartikel ohne Vertrag im Warenkorb? Ein Mietartikel ist nicht einzeln kaufbar. Hineinkommen soll er nur als Miete (`Cart`), aber
	 * was vor dem Update oder an den Haken vorbei hineinkam, darf die Kasse nicht passieren.
	 *
	 * Ob ein Artikel ein Mietartikel ist, regelt `mietartikel()`: der Katalog, sonst die Marke am Artikel. Ohne beides bleibt es ein normaler Einkauf,
	 * wie bei einem Abo-Artikel ohne Plan.
	 *
	 * @param array<int|string, array<string, mixed>>   $positionen        Positionen des Warenkorbs (`WC_Cart::get_cart()`)
	 * @param array<string, array<string, mixed>>       $katalog           Pläne aus dem Portal, nach Schlüssel
	 * @param callable(int): string                     $plan_des_artikels Plan-Schlüssel am Artikel (leer = keiner)
	 * @param callable(int): bool                       $gemerkt           Marke „Mietartikel“ am Artikel
	 */
	public static function einzelkauf_im_warenkorb( array $positionen, array $katalog, callable $plan_des_artikels, callable $gemerkt ): bool {
		foreach ( $positionen as $position ) {
			if ( ! is_array( $position ) || is_string( $position[ Cart::ITEM_PLAN ] ?? null ) ) {
				continue;
			}
			$artikel = (int) ( $position['product_id'] ?? 0 );
			if ( self::mietartikel( $plan_des_artikels( $artikel ), (bool) $gemerkt( $artikel ), $katalog ) ) {
				return true;
			}
		}
		return false;
	}
}
