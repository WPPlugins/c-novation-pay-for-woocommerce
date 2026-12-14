/* Cancellation page (§ 312k BGB): progressive enhancement only. Without JavaScript the form still works: the reason field stays visible. */
( function () {
	'use strict';

	// Summary of the field errors, or the general error (token, portal): whichever is on the page gets the focus.
	var errors = document.getElementById( 'cnpay-errors' ) || document.getElementById( 'cnpay-error-general' );
	if ( errors ) {
		errors.focus();
	}

	var form = document.querySelector( '.cnpay-cancel-form' );
	if ( form ) {
		var block = document.getElementById( 'cnpay-grund-block' );
		var radios = form.querySelectorAll( 'input[name="art"]' );
		var extraordinary = document.getElementById( 'cnpay-art-extraordinary' );
		var reason = document.getElementById( 'cnpay-grund' );
		var update = function () {
			if ( block && extraordinary ) {
				block.hidden = ! extraordinary.checked;
				if ( reason ) {
					reason.setAttribute( 'aria-required', extraordinary.checked ? 'true' : 'false' );
				}
			}
		};
		Array.prototype.forEach.call( radios, function ( radio ) {
			radio.addEventListener( 'change', update );
		} );
		update();

		// A date entered picks "on this date" (a date is never dropped silently).
		var date = document.getElementById( 'cnpay-datum' );
		var onDate = document.getElementById( 'cnpay-zeit-date' );
		if ( date && onDate ) {
			date.addEventListener( 'input', function () {
				if ( date.value !== '' ) {
					onDate.checked = true;
				}
			} );
		}

		// One click, one declaration: lock the button while sending, restore it when the page comes back from the history.
		var button = form.querySelector( 'button[type="submit"]' );
		var status = document.getElementById( 'cnpay-status' );
		if ( button ) {
			var label = button.textContent;
			form.addEventListener( 'submit', function () {
				button.disabled = true;
				button.textContent = form.getAttribute( 'data-sending' ) || label;
				if ( status ) {
					status.textContent = form.getAttribute( 'data-sending-note' ) || '';
				}
			} );
			window.addEventListener( 'pageshow', function () {
				button.disabled = false;
				button.textContent = label;
				if ( status ) {
					status.textContent = '';
				}
			} );
		}
	}

	var print = document.querySelector( '.cnpay-print' );
	if ( print ) {
		print.hidden = false;
		print.addEventListener( 'click', function () {
			window.print();
		} );
	}
} )();
