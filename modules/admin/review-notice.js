/**
 * Review / email tips notice (see ReviewNotice.php).
 *
 * Every request goes to this site's admin-ajax with the nonce printed on
 * the notice. Nothing is sent anywhere until the user clicks.
 */
( function () {
	var notices = document.querySelectorAll( '[data-review-notice]' );
	if ( ! notices.length || ! window.fetch || ! window.FormData ) {
		return;
	}

	Array.prototype.forEach.call( notices, function ( n ) {
		var d = n.dataset;

		function send( fields ) {
			var body = new FormData();
			body.append( 'action', d.action );
			body.append( 'nonce', d.nonce );
			Object.keys( fields ).forEach( function ( k ) {
				body.append( k, fields[ k ] );
			} );
			return fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) {
					return r.json();
				} );
		}

		n.addEventListener( 'click', function ( e ) {
			var choice = e.target.closest( '[data-review-choice]' );
			if ( choice ) {
				e.preventDefault();
				send( { choice: choice.getAttribute( 'data-review-choice' ) } );
				if ( n.parentNode ) {
					n.parentNode.removeChild( n );
				}
			} else if ( e.target.closest( '.notice-dismiss' ) ) {
				// WordPress removes the notice itself; the X counts as
				// "Maybe later" the first time and as "never" the second.
				send( { choice: d.second === '1' ? 'never' : 'later' } );
			}
		} );

		var form = n.querySelector( 'form' );
		if ( ! form ) {
			return;
		}
		var msg = form.querySelector( '[role="status"]' );
		var btn = form.querySelector( 'button[type="submit"]' );

		function fail( text ) {
			msg.textContent = text || d.failed;
			btn.disabled = false;
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			btn.disabled = true;
			msg.textContent = d.sending;
			send( { choice: 'subscribe', email: form.elements.email.value } )
				.then( function ( r ) {
					if ( r && r.success ) {
						var done = document.createElement( 'p' );
						done.textContent = r.data.message;
						form.parentNode.replaceChild( done, form );
						return;
					}
					fail( r && r.data && r.data.message );
				} )
				.catch( function () {
					fail();
				} );
		} );
	} );
} )();
