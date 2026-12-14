/* c-novation pay: Zahlart in der Block-Kasse. Kein Build-Schritt; nur Werte, die der Server liefert (kein Kundeninhalt). */
( function () {
	var registrierung = window.wc && window.wc.wcBlocksRegistry;
	var einstellungen = window.wc && window.wc.wcSettings;
	if ( ! registrierung || ! einstellungen ) {
		return;
	}
	var daten = einstellungen.getSetting( 'cnpay_payment_data', {} );
	var titel = window.wp.htmlEntities.decodeEntities( daten.title || 'c-novation pay' );
	var el = window.wp.element.createElement;
	var inhalt = function () {
		return el( 'div', null, window.wp.htmlEntities.decodeEntities( daten.description || '' ) );
	};
	registrierung.registerPaymentMethod( {
		name: 'cnpay',
		label: el( 'span', null, titel ),
		content: el( inhalt ),
		edit: el( inhalt ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: titel,
		supports: { features: daten.supports || [ 'products' ] },
	} );
} )();
