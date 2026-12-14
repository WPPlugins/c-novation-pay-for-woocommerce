<?php
namespace CNovationPay\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Protokoll der Kündigungsstrecke (WooCommerce → Status → Protokolle, Quelle = Slug). **Nur Kennung, Ausgang, Bestell-ID und Status, nie E-Mail,
 * Name, Bestellnummer, Grund oder IP.** Wer hier etwas hineinschreibt, hält sich daran; ein Test prüft alle Wege mit unterscheidbaren Werten.
 */
final class Protokoll {
	/** @param array<string, mixed> $kontext nur Kennungen und Status */
	public static function hinweis( string $text, array $kontext = array() ): void {
		self::schreiben( 'notice', $text, $kontext );
	}

	/** @param array<string, mixed> $kontext nur Kennungen und Status */
	public static function fehler( string $text, array $kontext = array() ): void {
		self::schreiben( 'error', $text, $kontext );
	}

	/** @param array<string, mixed> $kontext */
	private static function schreiben( string $stufe, string $text, array $kontext ): void {
		if ( ! function_exists( 'wc_get_logger' ) && ! function_exists( __NAMESPACE__ . '\\wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->$stufe( $text, array_merge( $kontext, array( 'source' => Kennung::SLUG ) ) );
	}
}
