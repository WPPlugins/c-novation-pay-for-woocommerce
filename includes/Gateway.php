<?php
namespace CNovationPay\WooCommerce;

use WC_Order;
use WC_Order_Item_Product;
use WC_Payment_Gateway;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Zahlart „c-novation pay" (Spike CNP-222 AC-3) — klassische Kasse und Block-Kasse.
 *
 * `process_payment()` legt beim Portal die Bezahlseite an (`POST /api/v1/payments/checkout-session`) und leitet dorthin. Beide Kassen rufen
 * dieselbe Methode: die klassische über `WC_Checkout::process_order_payment()`, die Block-Kasse über `Legacy::process_legacy_payment()`
 * (Store API). Nur die Anzeige der Zahlart ist verschieden — die Block-Zahlart bringt `Blocks` mit.
 *
 * Abgeschlossen wird nur mit `paid` vom Portal, und nur für die Sitzung dieser Bestellung (Bindung über `order_id`, Betrag wird gegengeprüft).
 * Das Plugin rechnet nicht: Betrag und Positionen kommen aus der Bestellung, Plan und Intervall aus der Position (AC-2). Abo-Anlage,
 * Gebühr und Zahlung entscheidet das Portal.
 */
final class Gateway extends WC_Payment_Gateway {
	public const ID = Kennung::ZAHLART;

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'c-novation pay', 'c-novation-pay-for-woocommerce' );
		$this->method_description = __( 'Subscriptions and payments through c-novation pay. Settings under WooCommerce → c-novation pay.', 'c-novation-pay-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->title              = __( 'c-novation pay', 'c-novation-pay-for-woocommerce' );
		$this->description        = __( 'You pay securely on the c-novation pay payment page.', 'c-novation-pay-for-woocommerce' );
		$this->enabled            = 'yes';
	}

	public static function hooks(): void {
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = self::class;
				return $gateways;
			}
		);
		add_action( 'template_redirect', array( __CLASS__, 'rueckkehr' ), 5 );
		Mollie::hooks();
		// BUG-222-1: `hooks()` läuft bei `plugins_loaded` (Priorität 20); WooCommerce feuert `woocommerce_blocks_loaded` schon vorher. Ein spät
		// angehängter Haken lief nie — die Block-Kasse kannte die Zahlart nicht. Ist das Ereignis vorbei, sofort anmelden.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::block_zahlart();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'block_zahlart' ) );
		}
	}

	/** Nur anbieten, wenn das Plugin verbunden ist und der Shop in Euro arbeitet — sonst bleibt die Kasse unverändert (FK-2). */
	public function is_available(): bool {
		return parent::is_available() && Portal::konfiguriert() && 'EUR' === get_woocommerce_currency();
	}

	public static function block_zahlart(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
				add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Blocks() );
			}
		);
	}

	// ------------------------------------------------------------------ Bezahlen

	public function process_payment( $order_id ) {
		$bestellung = wc_get_order( $order_id );
		if ( ! $bestellung instanceof WC_Order ) {
			return $this->fehlschlag( self::text_nicht_verfuegbar() );
		}

		$return = $this->get_return_url( $bestellung );
		$anfrage = self::anfrage_daten( $bestellung, $return );

		// Eine Bestellung mit mehr als einem Abo (Warenkorb vorbei an der Regel, z. B. von einem anderen Plugin) geht nie durch (FK-2).
		if ( count( $anfrage['subscription_data']['items'] ?? array() ) > 1 && count( array_unique( array_column( $anfrage['subscription_data']['items'], 'product_external_id' ) ) ) > 1 ) {
			return $this->fehlschlag( __( 'Only one subscription is possible per order. Please order the subscriptions one after the other.', 'c-novation-pay-for-woocommerce' ) );
		}

		$antwort = Portal::checkout_session( $anfrage );
		$start   = Mollie::start_auswerten( $antwort );

		if ( null !== $start ) {
			// Mollie: keine Sitzung, die Rückkehr fragt den Bestellstand (AC-231d-1). Kennzeichen an der Bestellung, nicht an der Adresse; bei
			// einem erneuten Versuch mit anderem Anbieter wird es wieder entfernt.
			$bestellung->update_meta_data( Mollie::META, $start['mollie'] ? '1' : '' );
			if ( is_string( $start['sitzung'] ) ) {
				// Alle Sitzungen dieser Bestellung merken (Doppelklick, erneuter Versuch): jede darf sie abschließen, keine fremde.
				$sitzungen   = (array) $bestellung->get_meta( '_cnpay_sessions' );
				$sitzungen[] = $start['sitzung'];
				$bestellung->update_meta_data( '_cnpay_sessions', array_values( array_unique( array_filter( $sitzungen ) ) ) );
			}
			$bestellung->save();

			return array( 'result' => 'success', 'redirect' => $start['ziel'] );
		}

		// Was das Portal im Einzelnen sagte, gehört dem Händler (Protokoll), nicht dem Kunden (QA231-8). Nur Kennungen und Status, keine Kundendaten.
		Protokoll::hinweis(
			'The portal did not start the payment page.',
			array(
				'order_id' => (int) $bestellung->get_id(),
				'status'   => (int) ( $antwort['status'] ?? 0 ),
				'code'     => is_string( $antwort['body']['code'] ?? null ) ? mb_substr( $antwort['body']['code'], 0, 60 ) : '',
				'detail'   => mb_substr( (string) ( $antwort['body']['message'] ?? $antwort['fehler'] ?? '' ), 0, 300 ),
			)
		);
		return $this->fehlschlag( self::kundentext( $antwort ) );
	}

	private function fehlschlag( string $text ): array {
		// Der Text kann vom Portal stammen (externe Quelle): maskiert, bevor WooCommerce ihn ausgibt.
		wc_add_notice( esc_html( $text ), 'error' );
		return array( 'result' => 'failure' );
	}

	public static function text_nicht_verfuegbar(): string {
		return __( 'This payment method is currently not available in the shop. Please choose another payment method.', 'c-novation-pay-for-woocommerce' );
	}

	/**
	 * Meldungen des Portals, die sich an den Händler oder die Technik richten und dem Endkunden nichts sagen („Bitte verbinden Sie zuerst Ihr
	 * Stripe-Konto“, Betrags- und Zusatzangaben-Fehler). Der Kunde sieht dafür den festen Text; der Händler liest den Grund im Protokoll.
	 */
	private const CODES_FUER_DEN_HAENDLER = array( 'STRIPE_NOT_CONNECTED', 'METADATA_LIMIT_EXCEEDED', 'AMOUNT_MISMATCH', 'OPEN_INSTALLMENTS_REQUIRED' );

	/**
	 * Text für den Kunden. Die Meldung des Portals gilt nur, wenn es eine Ablehnung (4xx) mit Kennwort ist, die für Endkunden geschrieben ist (z. B.
	 * KUNDENNUMMER_FEHLT, PLAN_NOT_FOUND). Ohne Kennwort (technische Prüffehler), mit Händler-Kennwort oder bei einem Serverfehler: fester Text (QA231-8).
	 */
	public static function kundentext( array $antwort ): string {
		$text = $antwort['body']['message'] ?? null;
		$code = $antwort['body']['code'] ?? null;
		return is_string( $text ) && '' !== $text && is_string( $code ) && '' !== $code && ! in_array( $code, self::CODES_FUER_DEN_HAENDLER, true )
			&& $antwort['status'] >= 400 && $antwort['status'] < 500
			? mb_substr( $text, 0, 300 )
			: self::text_nicht_verfuegbar();
	}

	/**
	 * Die Anfrage an das Portal — ohne Seiteneffekte, damit sie prüfbar bleibt (Fixture `checkout-session-*.json`).
	 *
	 * @return array<string, mixed>
	 */
	public static function anfrage_daten( WC_Order $bestellung, string $rueckkehr ): array {
		$trenner = false !== strpos( $rueckkehr, '?' ) ? '&' : '?';
		$summe   = round( (float) $bestellung->get_total(), 2 );

		$positionen   = array();
		$abo          = array();
		$plan         = null;
		$intervall    = null;
		$rabatt       = null;
		$miete        = false;
		$versand_iv   = '';
		$negativ      = false;
		foreach ( $bestellung->get_items() as $position ) {
			/** @var WC_Order_Item_Product $position */
			$menge  = max( 1, (int) $position->get_quantity() );
			$brutto = round( ( (float) $position->get_total() + (float) $position->get_total_tax() ) / $menge, 2 );
			if ( $brutto < 0 ) {
				$negativ = true;
			}
			$positionen[] = array( 'name' => mb_substr( $position->get_name(), 0, 255 ), 'price' => $brutto, 'quantity' => $menge );

			$planHier = (string) $position->get_meta( Cart::META_PLAN );
			if ( '' === $planHier ) {
				continue;
			}
			$plan     = $plan ?? $planHier;
			$intervall = $intervall ?? (string) $position->get_meta( '_cnpay_interval' );
			$rabatt   = $rabatt ?? (float) $position->get_meta( Rabatt::META ); // gezeigter Satz; das Portal prüft ihn (AC-231a-9)
			if ( '1' === (string) $position->get_meta( Cart::META_MIETE ) ) {
				// Miete (AC-231e-1): einmal geliefert, das Versandintervall ist das des Plans, nie das Zahlintervall.
				$miete      = true;
				$versand_iv = '' !== $versand_iv ? $versand_iv : (string) $position->get_meta( Cart::META_VERSAND );
			}
			$produkt  = $position->get_product();
			$netto    = round( (float) $position->get_total() / $menge, 2 );
			$abo[]    = array(
				'product_external_id' => (string) ( $position->get_variation_id() ?: $position->get_product_id() ),
				'product_sku'         => $produkt ? (string) $produkt->get_sku() : '',
				'product_name'        => mb_substr( $position->get_name(), 0, 255 ),
				'quantity'            => $menge,
				'price_gross'         => $brutto,
				'price_net'           => $netto,
				'tax_rate'            => self::steuersatz( $position ),
			);
		}
		foreach ( $bestellung->get_fees() as $gebuehr ) {
			$brutto = round( (float) $gebuehr->get_total() + (float) $gebuehr->get_total_tax(), 2 );
			if ( $brutto < 0 ) {
				$negativ = true;
			}
			$positionen[] = array( 'name' => mb_substr( $gebuehr->get_name(), 0, 255 ), 'price' => $brutto, 'quantity' => 1 );
		}
		$versand = round( (float) $bestellung->get_shipping_total() + (float) $bestellung->get_shipping_tax(), 2 );
		if ( $versand > 0 ) {
			$positionen[] = array( 'name' => __( 'Shipping', 'c-novation-pay-for-woocommerce' ), 'price' => $versand, 'quantity' => 1 );
		}

		// Wie JTL und Shopware: Stripe belastet die Summe der Positionen. Passt sie nicht auf den Cent (oder ist eine negativ), geht eine
		// Sammelposition über die Bestellsumme.
		$positionsSumme = 0.0;
		foreach ( $positionen as $p ) {
			$positionsSumme += $p['price'] * $p['quantity'];
		}
		if ( $negativ || abs( round( $positionsSumme, 2 ) - $summe ) > 0.001 ) {
			$positionen = array( array( 'name' => sprintf( /* translators: %s: order number */ __( 'Order %s', 'c-novation-pay-for-woocommerce' ), $bestellung->get_order_number() ), 'price' => $summe, 'quantity' => 1 ) );
		}

		$hat_abo = array() !== $abo;
		// Kennung des Kunden im Portal: die WordPress-Benutzer-ID (`customer_id`, ganze Zahl > 0). E-Mail und Name sind keine Schlüssel.
		// Ein Gast hat keine dauerhafte Kennung — ohne sie legt das Portal kein Abo an und lehnt vor der Zahlung ab (FK-2).
		$kunden_id = (int) $bestellung->get_customer_id() > 0 ? (string) $bestellung->get_customer_id() : '';
		$name      = trim( $bestellung->get_billing_first_name() . ' ' . $bestellung->get_billing_last_name() );

		return array(
			'order_id'          => (string) $bestellung->get_id(),
			'order_number'      => (string) $bestellung->get_order_number(),
			'amount'            => $summe,
			'full_order_amount' => $summe,
			'currency'          => strtolower( (string) $bestellung->get_currency() ),
			'customer_email'    => (string) $bestellung->get_billing_email(),
			'customer_name'     => $name,
			'line_items'        => $positionen,
			'shipping_amount'   => $versand,
			'success_url'       => $rueckkehr . $trenner . 'cnpay_session=%7BCHECKOUT_SESSION_ID%7D',
			'cancel_url'        => add_query_arg( array( 'cnpay_abbruch' => '1', 'cnpay_bestellung' => $bestellung->get_id(), 'key' => $bestellung->get_order_key() ), wc_get_checkout_url() ),
			'has_subscription'  => $hat_abo,
			'subscription_data' => $hat_abo ? array(
				'plan_attribute_key'   => $plan,
				'customer_external_id' => $kunden_id,
				'customer_name'        => $name,
				'payment_interval'     => '' !== (string) $intervall ? $intervall : 'monthly',
				// Abo (n = 1): das Zahlintervall. Miete: das Versandintervall des Plans; fehlt es, geht es leer ans Portal (422, kein Geld) — nie das Zahlintervall.
				'shipping_interval'    => $miete ? $versand_iv : ( '' !== (string) $intervall ? $intervall : 'monthly' ),
				'items'                => $abo,
				'open_installments'    => 0,
				'discount_percentage_shown' => (float) ( $rabatt ?? 0 ),
			) : null,
			'shipping_address'  => self::adresse( $bestellung, 'shipping' ),
			'billing_address'   => self::adresse( $bestellung, 'billing' ),
			'metadata'          => array( 'platform' => 'woocommerce', 'order_number' => (string) $bestellung->get_order_number() ),
		);
	}

	/** Satz der Position aus der Steuertabelle (nicht aus Beträgen zurückgerechnet — das ergäbe 18,99 statt 19). Ohne Steuer: 0. */
	private static function steuersatz( WC_Order_Item_Product $position ): float {
		$steuern = $position->get_taxes();
		foreach ( array_keys( (array) ( $steuern['total'] ?? array() ) ) as $rate_id ) {
			return round( (float) WC_Tax::get_rate_percent_value( (string) $rate_id ), 3 );
		}
		return 0.0;
	}

	/** Nur die Felder, die auch das JTL-Plugin sendet; keine Telefonnummer. */
	private static function adresse( WC_Order $bestellung, string $art ): ?array {
		$daten = 'shipping' === $art ? $bestellung->get_address( 'shipping' ) : $bestellung->get_address( 'billing' );
		if ( 'shipping' === $art && '' === (string) ( $daten['address_1'] ?? '' ) ) {
			$daten = $bestellung->get_address( 'billing' ); // Lieferung = Rechnungsadresse, wenn keine eigene gewählt wurde
		}
		if ( '' === (string) ( $daten['address_1'] ?? '' ) ) {
			return null;
		}
		return array(
			'first_name' => (string) $daten['first_name'],
			'last_name'  => (string) $daten['last_name'],
			'company'    => (string) $daten['company'],
			'street'     => trim( $daten['address_1'] . ' ' . ( $daten['address_2'] ?? '' ) ),
			'zip'        => (string) $daten['postcode'],
			'city'       => (string) $daten['city'],
			'country'    => (string) $daten['country'],
		);
	}

	// ------------------------------------------------------------------ Rückkehr

	/**
	 * Rückkehr von der Bezahlseite: `…/order-received/<id>/?key=…&cnpay_session=…` bzw. Abbruch `…/checkout/?cnpay_abbruch=1…`.
	 * Gezählt wird nur, was das Portal als bezahlt meldet — nie die Adresse allein. Mehrfaches Laden der Seite bucht nichts doppelt
	 * (`needs_payment()` ist nach dem ersten Abschluss falsch).
	 */
	public static function rueckkehr(): void {
		// Rückleitung vom Zahlungsanbieter: Der Browser des Kunden kommt über einen Link von außen zurück, ein Nonce ist hier technisch nicht möglich.
		// Geschützt ist der Weg durch den Order-Key (hash_equals gegen die Bestellung), die gemerkte Sitzung der Bestellung und die Bestätigung des Portals;
		// die Adresse allein zählt nie. Gelesen wird nur, es wird nichts verändert, bevor das Portal die Zahlung bestätigt hat.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Rückleitung vom Zahlungsanbieter, Nonce technisch nicht möglich (siehe oben).
		$schluessel = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( isset( $_GET['cnpay_abbruch'] ) ) {
			$bestellung = wc_get_order( absint( $_GET['cnpay_bestellung'] ?? 0 ) );
			if ( $bestellung instanceof WC_Order && hash_equals( $bestellung->get_order_key(), (string) $schluessel ) && self::ID === $bestellung->get_payment_method() ) {
				wc_add_notice( __( 'The payment was cancelled on the payment page. Your order has not been paid yet; you can try again or choose another payment method.', 'c-novation-pay-for-woocommerce' ), 'error' );
			}
			return;
		}

		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		$sitzung_roh = isset( $_GET['cnpay_session'] ) ? sanitize_text_field( wp_unslash( $_GET['cnpay_session'] ) ) : '';
		$sitzung     = '' !== $sitzung_roh ? $sitzung_roh : null;
		$bestellung = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		// phpcs:enable
		if ( ! $bestellung instanceof WC_Order || ! hash_equals( $bestellung->get_order_key(), (string) $schluessel ) || self::ID !== $bestellung->get_payment_method() ) {
			return;
		}
		// Mollie (AC-231d-1): keine Sitzung in der Adresse, entschieden wird über den Bestellstand. Ohne Kennzeichen bleibt es beim Weg unten.
		if ( Mollie::ist( $bestellung ) ) {
			$weiter = Mollie::rueckkehr( $bestellung );
			if ( 'pay_page' === $weiter['aktion'] && isset( $weiter['url'] ) ) {
				wp_safe_redirect( $weiter['url'] );
				exit;
			}
			return;
		}
		if ( null === $sitzung ) {
			return;
		}
		if ( ! $bestellung->needs_payment() ) {
			return; // schon abgeschlossen
		}
		if ( ! in_array( $sitzung, (array) $bestellung->get_meta( '_cnpay_sessions' ), true ) ) {
			return; // keine Sitzung dieser Bestellung
		}

		$gedrosselt = ! Besucherdrossel::erlaubt_rueckkehr( (int) $bestellung->get_id() ); // SEC-2: höchstens wenige Portal-Abfragen je Bestellung und Minute
		$stand  = $gedrosselt ? array( 'status' => 0, 'body' => null, 'fehler' => null ) : Portal::checkout_session_stand( $sitzung, (string) $bestellung->get_id() );
		$daten  = $stand['body']['data'] ?? array();
		$bezahlt = 200 === $stand['status'] && 'paid' === ( $daten['payment_status'] ?? null )
			&& (string) ( $daten['order_id'] ?? '' ) === (string) $bestellung->get_id();
		if ( ! $bezahlt ) {
			wc_add_notice( __( 'We have not received confirmation of your payment yet. As soon as it arrives, the order is updated automatically.', 'c-novation-pay-for-woocommerce' ), 'notice' );
			return;
		}
		// Betrag, Währung und Testzahlung gegenprüfen — derselbe Abgleich wie beim Anstoß des Portals (QA231-7). Eine bezahlte Sitzung über etwas
		// anderes schließt diese Bestellung nicht ab (FK-2). Die Notiz kommt höchstens einmal, auch bei jedem Neuladen der Seite (QA231-6). Die
		// Sitzung meldet nur den Modus des Händlers (`test_mode`), nicht den der einzelnen Zahlung: Beides ist hier derselbe Wert.
		$modus = true === ( $daten['test_mode'] ?? false );
		if ( null !== Bestellstand::abgleichen( $bestellung, (int) ( $daten['amount_total_cent'] ?? -1 ), (string) ( $daten['currency'] ?? '' ), $modus, $modus ) ) {
			wc_add_notice( __( 'Your payment is still being checked. We will get in touch if something is missing.', 'c-novation-pay-for-woocommerce' ), 'notice' );
			return;
		}
		// AC-231a-4: dieselbe Stelle wie der Anstoß des Portals — genau einmal bezahlt, auch wenn beide gleichzeitig kommen (BUG-222-2-Klasse).
		if ( Bestellstand::BEZAHLT === Bestellstand::bezahlt_setzen( $bestellung, $sitzung ) ) {
			$bestellung->add_order_note( sprintf( /* translators: %s: payment session ID */ __( 'c-novation pay: Payment confirmed (session %s).', 'c-novation-pay-for-woocommerce' ), $sitzung ) );
		}
	}
}
