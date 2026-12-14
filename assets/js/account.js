/* Kundenkonto: Beim Absenden einer Aktion alle Knöpfe sperren, damit ein Doppelklick keine zweite Anfrage auslöst. */
( function () {
	'use strict';
	var knoepfe = document.querySelectorAll( '.cnpay-account-form button[type="submit"]' );
	if ( ! knoepfe.length ) {
		return;
	}
	document.querySelectorAll( '.cnpay-account-form' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function () {
			knoepfe.forEach( function ( k ) {
				k.disabled = true;
			} );
		} );
	} );
	// Zurück-Taste: Der Browser stellt die Seite mit gesperrten Knöpfen wieder her.
	window.addEventListener( 'pageshow', function () {
		knoepfe.forEach( function ( k ) {
			k.disabled = false;
		} );
	} );
}() );
