<?php
namespace CNovationPay\WooCommerce;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Artikelseite und Warenkorb (Spike CNP-222 AC-2).
 *
 * - Abo-Box auf der Artikelseite: Haken `woocommerce_before_add_to_cart_button` (feuert im klassischen Template `single-product/add-to-cart/*.php`
 *   und in der Kompatibilitätsschicht des Block-Add-to-Cart-Formulars).
 * - Die Plan-Kennung wandert als Warenkorb-Positionsdaten (`cnpay_plan_key`, `cnpay_interval`) in den Warenkorb: `woocommerce_add_cart_item_data`.
 *   Das ändert die Positions-Kennung — Abo und Einzelkauf desselben Artikels sind in WooCommerce zwei Positionen. Die Regel (wie CNP-24 im
 *   JTL-Shop und CNP-224 in Shopware) weist die Kombination trotzdem ab.
 * - Zwei Wege hinein, eine Prüfung: klassisch (`$_REQUEST['cnpay-plan']`, Formular) und Store API (`cnpay_plan` im Anfragekörper,
 *   Filter `woocommerce_store_api_add_to_cart_data`).
 * - Die Kennung kommt nie ungeprüft aus dem Formular: Sie muss dem Plan am Artikel entsprechen und im Portal aktiv sein. Portal weg = kein Abo.
 * - **Miete (CNP-231 e):** Ein Artikel, dessen Plan laut gespeichertem Katalog eine Miete ist, ist nicht einzeln kaufbar. Kommt er ohne Wunsch in den
 *   Warenkorb (Artikelliste, Schnellkauf, Store API ohne `cnpay_plan`), wird er zur Miete mit dem Plan des Artikels, Zahlintervall = Standard des Plans
 *   (wie JTL `wirksameKaufart` und Shopware CNP-228). Das Versandintervall der Miete kommt aus dem Plan und wandert mit der Position zur Kasse.
 */
final class Cart {
	public const META_PLAN   = '_cnpay_plan_key';
	public const ITEM_PLAN   = 'cnpay_plan_key';
	public const ITEM_INT    = 'cnpay_interval';
	/** Miete (CNP-231 e): Kennzeichen und Versandintervall an der Warenkorb-Position bzw. (mit Unterstrich) an der Bestellposition. */
	public const ITEM_MIETE   = 'cnpay_rental';
	public const ITEM_VERSAND = 'cnpay_shipping';
	public const META_MIETE   = '_cnpay_rental';
	public const META_VERSAND = '_cnpay_shipping_interval';
	/** Marke am Artikel (nicht an der Bestellposition): Der zugeordnete Plan ist eine Miete. Gilt nur, wenn der Katalog den Plan nicht kennt. */
	public const META_PLAN_MIETE = '_cnpay_plan_rental';
	private const KEY_FORMAT = '/^[A-Za-z0-9_\-]{1,100}$/';

	/** @var array{plan:string,intervall:string}|null Wunsch aus der Store-API-Anfrage dieses Aufrufs. */
	private static ?array $rest = null;

	public static function hooks(): void {
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'box' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validieren' ), 10, 3 );
		add_filter( 'woocommerce_store_api_add_to_cart_data', array( __CLASS__, 'store_api' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'positionsdaten' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'anzeigen' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'bestellposition' ), 10, 3 );
		// Plan am Artikel (Admin)
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'admin_feld' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'admin_speichern' ) );
	}

	// ------------------------------------------------------------------ Artikelseite

	public static function box(): void {
		global $product;
		if ( ! $product instanceof WC_Product || 'EUR' !== get_woocommerce_currency() || ! Portal::konfiguriert() || self::fremder_abotyp( $product->get_type() ) ) {
			return;
		}
		$key = (string) $product->get_meta( self::META_PLAN );
		if ( '' === $key ) {
			return;
		}
		// Nur der gespeicherte Katalog, nie ein Portalaufruf beim Seitenaufbau (FK-AP-90); ein alter Stand löst einen Abgleich im Hintergrund aus.
		$plaene = Plankatalog::box_daten();
		$plan   = $plaene[ $key ] ?? null; // Portal weg oder Plan nicht aktiv: keine Abo-Box, die Seite lädt normal.
		if ( null === $plan ) {
			return;
		}
		$art = Miete::art( $plan );
		if ( null === $art ) {
			return; // unbekannter Versandmodus oder Miete ohne Versandintervall: nie ein halber Vertrag (FK-2)
		}
		$intervalle = self::intervalle( $plan );
		if ( array() === $intervalle ) {
			return;
		}
		$standard = is_string( $plan['default_payment_interval'] ?? null ) ? $plan['default_payment_interval'] : (string) array_key_first( $intervalle );
		if ( Miete::ART_MIETE === $art ) {
			self::miet_box( $key, $plan, $intervalle, $standard );
			return;
		}
		?>
		<fieldset class="cnpay-box" style="margin:0 0 1em;border:1px solid #ccc;padding:.75em 1em;">
			<legend><?php esc_html_e( 'Purchase type', 'c-novation-pay-for-woocommerce' ); ?></legend>
			<p><label><input type="radio" name="cnpay-plan" value="" checked> <?php esc_html_e( 'One-time purchase', 'c-novation-pay-for-woocommerce' ); ?></label></p>
			<p><label><input type="radio" name="cnpay-plan" value="<?php echo esc_attr( $key ); ?>"> <?php echo esc_html( sprintf( /* translators: %s: Planname */ __( 'Subscription: %s', 'c-novation-pay-for-woocommerce' ), (string) ( $plan['name'] ?? $key ) ) ); ?>
				<?php if ( Rabatt::satz( $plan ) > 0.0 ) : ?>
					<strong><?php echo esc_html( sprintf( /* translators: %s: discount, e.g. "10 %" */ __( '(%s subscription discount)', 'c-novation-pay-for-woocommerce' ), Rabatt::anzeige( Rabatt::satz( $plan ) ) ) ); ?></strong>
				<?php endif; ?></label></p>
			<p><label><?php esc_html_e( 'Payment interval', 'c-novation-pay-for-woocommerce' ); ?>
				<select name="cnpay-interval">
					<?php foreach ( $intervalle as $wert => $beschriftung ) : ?>
						<option value="<?php echo esc_attr( (string) $wert ); ?>" <?php selected( $standard, (string) $wert ); ?>><?php echo esc_html( $beschriftung ); ?></option>
					<?php endforeach; ?>
				</select></label></p>
		</fieldset>
		<?php
	}

	/**
	 * Miet-Box (AC-231e-1): keine Wahl zwischen Einmalkauf und Miete, der Plan geht unsichtbar mit. Kein Rabatt (Miete hat keinen).
	 *
	 * @param array<string, mixed>  $plan
	 * @param array<string, string> $intervalle
	 */
	private static function miet_box( string $key, array $plan, array $intervalle, string $standard ): void {
		?>
		<fieldset class="cnpay-box cnpay-box-rental" style="margin:0 0 1em;border:1px solid #ccc;padding:.75em 1em;">
			<legend><?php esc_html_e( 'Rental', 'c-novation-pay-for-woocommerce' ); ?></legend>
			<input type="hidden" name="cnpay-plan" value="<?php echo esc_attr( $key ); ?>">
			<p><strong><?php echo esc_html( sprintf( /* translators: %s: Planname */ __( 'Rental: %s', 'c-novation-pay-for-woocommerce' ), (string) ( $plan['name'] ?? $key ) ) ); ?></strong></p>
			<p><?php esc_html_e( 'This item is rented, not sold. It is delivered once, then you pay for each period until you end the rental.', 'c-novation-pay-for-woocommerce' ); ?></p>
			<p><label><?php esc_html_e( 'Payment interval', 'c-novation-pay-for-woocommerce' ); ?>
				<select name="cnpay-interval">
					<?php foreach ( $intervalle as $wert => $beschriftung ) : ?>
						<option value="<?php echo esc_attr( (string) $wert ); ?>" <?php selected( $standard, (string) $wert ); ?>><?php echo esc_html( $beschriftung ); ?></option>
					<?php endforeach; ?>
				</select></label></p>
		</fieldset>
		<?php
	}

	/** Plan-Schlüssel am Hauptartikel (bei einer Variante am Elternartikel); leer = keiner oder Artikel eines fremden Abo-Plugins. */
	public static function plan_des_artikels( int $produkt_id ): string {
		if ( $produkt_id < 1 ) {
			return '';
		}
		$produkt = wc_get_product( self::eltern_id( $produkt_id ) );
		if ( ! $produkt instanceof WC_Product || self::fremder_abotyp( $produkt->get_type() ) ) {
			return '';
		}
		$key = (string) $produkt->get_meta( self::META_PLAN );
		return 1 === preg_match( self::KEY_FORMAT, $key ) ? $key : '';
	}

	/** Zahlintervall, mit dem dieser Artikel schon im Warenkorb liegt (derselbe Plan); sonst leer. */
	private static function intervall_im_warenkorb( int $produkt_id, string $plan ): string {
		$warenkorb = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $warenkorb ) {
			return '';
		}
		$eltern_id = self::eltern_id( $produkt_id );
		foreach ( $warenkorb->get_cart() as $position ) {
			if ( (int) ( $position['product_id'] ?? 0 ) === $eltern_id && ( $position[ self::ITEM_PLAN ] ?? null ) === $plan && is_string( $position[ self::ITEM_INT ] ?? null ) ) {
				return $position[ self::ITEM_INT ];
			}
		}
		return '';
	}

	/** Marke „Mietartikel“ am Hauptartikel (siehe `Miete::mietartikel`). */
	public static function mietmarke_des_artikels( int $produkt_id ): bool {
		$produkt = $produkt_id > 0 ? wc_get_product( self::eltern_id( $produkt_id ) ) : false;
		return $produkt instanceof WC_Product && '1' === (string) $produkt->get_meta( self::META_PLAN_MIETE );
	}

	/** ID des Hauptartikels: bei einer Variante deren Eltern, sonst die ID selbst. */
	private static function eltern_id( int $produkt_id ): int {
		$produkt = wc_get_product( $produkt_id );
		return $produkt instanceof WC_Product && $produkt->is_type( 'variation' ) ? (int) $produkt->get_parent_id() : $produkt_id;
	}

	/** AC-231a-5 (b): Artikeltypen von WooCommerce Subscriptions — die rechnet jenes Plugin ab, nicht c-novation pay. */
	public static function fremder_abotyp( string $typ ): bool {
		return in_array( $typ, array( 'subscription', 'variable-subscription', 'subscription_variation' ), true );
	}

	/** @return array<string,string> Wert => Beschriftung */
	public static function intervalle( array $plan ): array {
		$aus = array();
		foreach ( is_array( $plan['payment_intervals'] ?? null ) ? $plan['payment_intervals'] : array() as $schluessel => $eintrag ) {
			if ( is_array( $eintrag ) && is_string( $eintrag['value'] ?? null ) ) {
				$aus[ $eintrag['value'] ] = (string) ( $eintrag['label'] ?? $eintrag['value'] );
			} elseif ( is_string( $eintrag ) && is_string( $schluessel ) ) {
				$aus[ $schluessel ] = $eintrag;
			} elseif ( is_string( $eintrag ) ) {
				$aus[ $eintrag ] = $eintrag;
			}
		}
		return $aus;
	}

	// ------------------------------------------------------------------ Hinzufügen und Regel

	/** Store API: Wunsch aus dem Anfragekörper; ein ungültiger Wunsch bricht das Hinzufügen mit der Meldung ab. */
	public static function store_api( $daten, $anfrage ) {
		$plan = $anfrage->get_param( 'cnpay_plan' );
		$plan = is_string( $plan ) ? sanitize_text_field( $plan ) : '';
		if ( '' !== $plan ) {
			$intervall  = $anfrage->get_param( 'cnpay_interval' );
			self::$rest = array( 'plan' => $plan, 'intervall' => is_string( $intervall ) ? sanitize_text_field( $intervall ) : '' );
		}
		$meldung = self::pruefen( (int) ( $daten['id'] ?? 0 ) );
		if ( is_string( $meldung ) ) {
			throw new RouteException( 'cnpay_abo_abgelehnt', esc_html( $meldung ), 400 );
		}
		return $daten;
	}

	public static function validieren( $erlaubt, $produkt_id = 0, $menge = 1 ) {
		if ( ! $erlaubt ) {
			return $erlaubt;
		}
		$meldung = self::pruefen( (int) $produkt_id );
		if ( is_string( $meldung ) ) {
			wc_add_notice( $meldung, 'error' );
			return false;
		}
		return $erlaubt;
	}

	public static function positionsdaten( $daten, $produkt_id = 0, $variation_id = 0 ) {
		$wunsch = self::wunsch( (int) $produkt_id );
		if ( null === $wunsch ) {
			return $daten;
		}
		$aufgeloest = self::aufloesen( (int) $produkt_id, $wunsch );
		if ( is_array( $aufgeloest ) ) {
			$daten[ self::ITEM_PLAN ]   = $aufgeloest['plan'];
			$daten[ self::ITEM_INT ]    = $aufgeloest['intervall'];
			$daten[ Rabatt::ITEM ]      = $aufgeloest['rabatt']; // der Satz, den der Kunde gesehen hat (AC-231a-9)
			if ( $aufgeloest['miete'] ) {
				$daten[ self::ITEM_MIETE ]   = '1';
				$daten[ self::ITEM_VERSAND ] = $aufgeloest['versand']; // einmal geliefert: Versandintervall des Plans (AC-231e-1)
			}
		}
		return $daten;
	}

	/**
	 * Der Wunsch beim Hinzufügen: ausdrücklich (Formular, Store API) oder — nur bei einem Mietartikel — stillschweigend: Ein Mietartikel ist nie ein
	 * Einzelkauf (AC-231e-1). Erkannt am Katalog, sonst an der Marke, die die Zuordnung im Admin setzt (`Miete::mietartikel`); ohne beides bleibt es ein normaler Einkauf.
	 *
	 * @return array{plan:string,intervall:string}|null
	 */
	private static function wunsch( int $produkt_id = 0 ): ?array {
		if ( null !== self::$rest ) {
			return self::$rest;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce prüft beim Hinzufügen keinen Nonce; der Wert wird unten gegen das Portal geprüft.
		$plan = isset( $_REQUEST['cnpay-plan'] ) && is_string( $_REQUEST['cnpay-plan'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['cnpay-plan'] ) ) : '';
		if ( '' === $plan ) {
			$key = self::plan_des_artikels( $produkt_id );
			if ( '' === $key ) {
				return null;
			}
			if ( ! Miete::mietartikel( $key, self::mietmarke_des_artikels( $produkt_id ), Plankatalog::lesen() ?? array() ) ) {
				return null;
			}
			// Liegt dieselbe Miete schon im Warenkorb, gilt ihr Zahlintervall: Ein zweites Hinzufügen ohne Wahl (Artikelliste, Schnellkauf) ändert das
			// Intervall nicht und erhöht nur die Menge — sonst wäre die vierteljährliche Miete gegen den Standard (monatlich) „ein zweites Abo“.
			return array( 'plan' => $key, 'intervall' => self::intervall_im_warenkorb( $produkt_id, $key ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$intervall = isset( $_REQUEST['cnpay-interval'] ) && is_string( $_REQUEST['cnpay-interval'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['cnpay-interval'] ) ) : '';
		return array( 'plan' => $plan, 'intervall' => $intervall );
	}

	/**
	 * Wunsch gegen Artikel und Portal prüfen. Fehler = Text für den Kunden (gesiezt).
	 *
	 * @return array{plan:string,intervall:string,rabatt:float,miete:bool,versand:string}|string
	 */
	private static function aufloesen( int $produkt_id, array $wunsch ) {
		// Ein Aufruf = ein Wunsch: Prüfung, Hinzufügen und Positionsdaten fragen das Portal nur einmal.
		static $gemerkt = array();
		$merk = $produkt_id . '|' . $wunsch['plan'] . '|' . $wunsch['intervall'];
		if ( ! array_key_exists( $merk, $gemerkt ) ) {
			$gemerkt[ $merk ] = self::aufloesen_frisch( $produkt_id, $wunsch );
		}
		return $gemerkt[ $merk ];
	}

	/** @return array{plan:string,intervall:string,rabatt:float,miete:bool,versand:string}|string */
	private static function aufloesen_frisch( int $produkt_id, array $wunsch ) {
		if ( 1 !== preg_match( self::KEY_FORMAT, $wunsch['plan'] ) ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id );
		}
		$produkt = wc_get_product( $produkt_id );
		// AC-231a-5 (c): Der Plan hängt am variablen Artikel; die Store API meldet aber die Variante. Plan und Typ vom Hauptartikel, Preis von der Variante.
		$plan_produkt = $produkt instanceof WC_Product && $produkt->is_type( 'variation' ) ? wc_get_product( $produkt->get_parent_id() ) : $produkt;
		if ( ! $produkt instanceof WC_Product || ! $plan_produkt instanceof WC_Product || (string) $plan_produkt->get_meta( self::META_PLAN ) !== $wunsch['plan'] ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id );
		}
		if ( self::fremder_abotyp( $plan_produkt->get_type() ) || self::fremder_abotyp( $produkt->get_type() ) ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id ); // AC-231a-5 (b): Artikel von WooCommerce Subscriptions sind nie unsere Abo-Artikel
		}
		if ( 'EUR' !== get_woocommerce_currency() || (float) $produkt->get_price() <= 0.0 ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id ); // Preis 0 oder fehlend ist kein Abo-Preis (FK-2)
		}
		$plaene = Plankatalog::fuer_hinzufuegen(); // höchstens zehn Sekunden alt, sonst ein Abruf: Die Seite könnte aus einem Seitencache stammen.
		if ( null === $plaene || ! isset( $plaene[ $wunsch['plan'] ] ) ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id );
		}
		$intervalle = self::intervalle( $plaene[ $wunsch['plan'] ] );
		$intervall  = isset( $intervalle[ $wunsch['intervall'] ] ) ? $wunsch['intervall'] : '';
		if ( '' === $intervall ) {
			$standard  = $plaene[ $wunsch['plan'] ]['default_payment_interval'] ?? null;
			$intervall = is_string( $standard ) && isset( $intervalle[ $standard ] ) ? $standard : (string) array_key_first( $intervalle );
		}
		if ( '' === $intervall ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id );
		}
		$art = Miete::art( $plaene[ $wunsch['plan'] ] );
		if ( null === $art ) {
			return self::nicht_verfuegbar( $wunsch, $produkt_id ); // unbekannter Versandmodus oder Miete ohne Versandintervall: nie ein halber Vertrag (FK-2)
		}
		$miete = Miete::ART_MIETE === $art;
		return array(
			'plan'      => $wunsch['plan'],
			'intervall' => $intervall,
			'rabatt'    => Rabatt::satz( $plaene[ $wunsch['plan'] ] ), // bei Miete 0
			'miete'     => $miete,
			'versand'   => $miete ? (string) Miete::versandintervall( $plaene[ $wunsch['plan'] ] ) : '',
		);
	}

	/**
	 * Text für den Kunden, wenn der Wunsch nicht bestellbar ist: bei einer Miete ohne den Hinweis auf den Einzelkauf (den es nicht gibt).
	 *
	 * @param array{plan:string,intervall:string} $wunsch
	 */
	private static function nicht_verfuegbar( array $wunsch, int $produkt_id ): string {
		return Miete::mietartikel( $wunsch['plan'], self::mietmarke_des_artikels( $produkt_id ), Plankatalog::lesen() ?? array() )
			? self::text( 'miete_nicht_verfuegbar' )
			: self::text( 'nicht_verfuegbar' );
	}

	/**
	 * Eine Prüfung für beide Wege. Regel wie CNP-24/CNP-224: höchstens ein Abo oder eine Miete je Bestellung (Abo neben Miete immer abgewiesen, wie JTL `Plansperre`); dasselbe Produkt nicht zugleich als Abo und als Einzelkauf.
	 *
	 * @return true|string
	 */
	private static function pruefen( int $produkt_id ) {
		$wunsch = self::wunsch( $produkt_id );
		$neu    = null;
		if ( null !== $wunsch ) {
			$neu = self::aufloesen( $produkt_id, $wunsch );
			if ( is_string( $neu ) ) {
				return $neu;
			}
		}
		$warenkorb = WC()->cart;
		if ( ! $warenkorb ) {
			return true;
		}
		// Positionen führen in `product_id` immer den Hauptartikel; die Store API meldet bei Varianten die Variante (AC-231a-5 c).
		$eltern_id = self::eltern_id( $produkt_id );
		foreach ( $warenkorb->get_cart() as $position ) {
			$altPlan = $position[ self::ITEM_PLAN ] ?? null;
			$gleich  = (int) $position['product_id'] === $eltern_id;
			if ( null === $neu ) {
				if ( $gleich && is_string( $altPlan ) ) {
					return self::text( 'abo_einzelkauf' ); // Einzelkauf neben dem Abo desselben Artikels
				}
				continue;
			}
			if ( is_string( $altPlan ) ) {
				if ( ! $gleich || ( $position[ self::ITEM_INT ] ?? '' ) !== $neu['intervall'] ) {
					return self::text( 'ein_abo' ); // zweites Abo
				}
			} elseif ( $gleich ) {
				return self::text( 'einzelkauf_abo' ); // Abo neben dem Einzelkauf desselben Artikels
			}
		}
		return true;
	}

	private static function text( string $art ): string {
		switch ( $art ) {
			case 'abo_einzelkauf':
				return __( 'This item is already in your cart as a subscription. Please complete this order first and buy the item on its own afterwards. If you would rather buy it on its own, first remove the subscription from your cart.', 'c-novation-pay-for-woocommerce' );
			case 'einzelkauf_abo':
				return __( 'This item is already in your cart as a one-time purchase. Please complete this order first and order the item as a subscription afterwards. If you would rather have it as a subscription, first remove the one-time purchase from your cart.', 'c-novation-pay-for-woocommerce' );
			case 'ein_abo':
				return __( 'Only one subscription or rental is possible per order. Please complete the order with the subscription or rental in your cart first and order the other one afterwards.', 'c-novation-pay-for-woocommerce' );
			case 'miete_nicht_verfuegbar':
				return __( 'The rental is not available right now. Please try again later.', 'c-novation-pay-for-woocommerce' );
			default:
				return __( 'The subscription is not available right now. Please try again later or buy the item on its own.', 'c-novation-pay-for-woocommerce' );
		}
	}

	// ------------------------------------------------------------------ Anzeige und Bestellung

	public static function anzeigen( $daten, $position ) {
		if ( is_string( $position[ self::ITEM_PLAN ] ?? null ) ) {
			$plaene    = Plankatalog::lesen() ?? array();
			$plan      = $plaene[ $position[ self::ITEM_PLAN ] ] ?? array();
			$intervall = self::intervalle( $plan )[ $position[ self::ITEM_INT ] ?? '' ] ?? (string) ( $position[ self::ITEM_INT ] ?? '' );
			$daten[]   = array(
				'key'   => '1' === (string) ( $position[ self::ITEM_MIETE ] ?? '' ) ? esc_html__( 'Rental', 'c-novation-pay-for-woocommerce' ) : esc_html__( 'Subscription', 'c-novation-pay-for-woocommerce' ),
				// WooCommerce gibt den Wert durch `wp_kses_post` aus, das Verweise durchlässt: Planname und Intervall kommen vom Portal, hier nur als Text (SEC2-231ef-1).
				'value' => esc_html( trim( wp_strip_all_tags( (string) ( $plan['name'] ?? '' ) . ' (' . $intervall . ')' ) ) ),
			);
			$satz = (float) ( $position[ Rabatt::ITEM ] ?? 0 );
			if ( $satz > 0.0 ) {
				$daten[] = array(
					'key'   => esc_html__( 'Subscription discount', 'c-novation-pay-for-woocommerce' ),
					'value' => esc_html( Rabatt::anzeige( $satz ) ),
				);
			}
		}
		return $daten;
	}

	/** Plan-Kennung an die Bestellposition: unsichtbar (Unterstrich) für den Händler-Code, sichtbar als „Abo“ für den Kunden. */
	public static function bestellposition( $position, $schluessel, $werte ) {
		if ( is_string( $werte[ self::ITEM_PLAN ] ?? null ) ) {
			$position->add_meta_data( self::META_PLAN, $werte[ self::ITEM_PLAN ], true );
			$position->add_meta_data( '_cnpay_interval', (string) ( $werte[ self::ITEM_INT ] ?? '' ), true );
			$position->add_meta_data( Rabatt::META, (string) (float) ( $werte[ Rabatt::ITEM ] ?? 0 ), true );
			if ( '1' === (string) ( $werte[ self::ITEM_MIETE ] ?? '' ) ) {
				$position->add_meta_data( self::META_MIETE, '1', true );
				$position->add_meta_data( self::META_VERSAND, (string) ( $werte[ self::ITEM_VERSAND ] ?? '' ), true );
			}
		}
	}

	// ------------------------------------------------------------------ Admin: Plan am Artikel

	public static function admin_feld(): void {
		$plaene = Plankatalog::lesen() ?? array();
		$optionen = array( '' => __( 'no subscription', 'c-novation-pay-for-woocommerce' ) );
		foreach ( $plaene as $key => $plan ) {
			$name             = (string) ( $plan['name'] ?? $key );
			$optionen[ $key ] = is_array( $plan ) && Miete::ist_miete( $plan ) ? sprintf( /* translators: %s: Planname */ __( '%s (rental)', 'c-novation-pay-for-woocommerce' ), $name ) : $name;
		}
		global $post, $product_object;
		$aktuell = $product_object instanceof WC_Product ? (string) $product_object->get_meta( self::META_PLAN ) : '';
		if ( '' !== $aktuell && ! isset( $optionen[ $aktuell ] ) ) {
			$optionen[ $aktuell ] = $aktuell . ' ' . __( '(not active in the portal)', 'c-novation-pay-for-woocommerce' );
		}
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => self::META_PLAN,
				'label'       => __( 'Subscription plan (c-novation pay)', 'c-novation-pay-for-woocommerce' ),
				'options'     => $optionen,
				'value'       => $aktuell,
				'desc_tip'    => true,
				'description' => __( 'Plan from the portal that is offered for this item.', 'c-novation-pay-for-woocommerce' ),
			)
		);
		echo '</div>';
	}

	public static function admin_speichern( $produkt ): void {
		// WooCommerce hat Nonce und Berechtigung des Produktformulars bereits geprüft, bevor dieser Haken feuert.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$wert = isset( $_POST[ self::META_PLAN ] ) && is_string( $_POST[ self::META_PLAN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META_PLAN ] ) ) : '';
		if ( '' === $wert ) {
			$produkt->delete_meta_data( self::META_PLAN );
			$produkt->delete_meta_data( self::META_PLAN_MIETE );
		} elseif ( 1 === preg_match( self::KEY_FORMAT, $wert ) ) {
			$produkt->update_meta_data( self::META_PLAN, $wert );
			// Die Marke hält fest, dass der Plan eine Miete ist, solange der Katalog es sagen kann (AC-231e-1: auch bei langem Portal-Ausfall nicht einzeln kaufbar).
			$plan = ( Plankatalog::lesen() ?? array() )[ $wert ] ?? null;
			if ( is_array( $plan ) ) {
				if ( Miete::ist_miete( $plan ) ) {
					$produkt->update_meta_data( self::META_PLAN_MIETE, '1' );
				} else {
					$produkt->delete_meta_data( self::META_PLAN_MIETE );
				}
			}
		}
	}
}
