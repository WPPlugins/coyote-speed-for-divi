/* Coyote Speed for Divi: converts existing images to WebP a few at a time. */
( function () {
	'use strict';

	var settings = window.csfdAdmin || {};
	var button = document.getElementById( 'csfd-webp-start' );
	var output = document.getElementById( 'csfd-webp-progress' );
	if ( ! button || ! output ) {
		return;
	}

	function format( template, values ) {
		return template.replace( /%(\d)\$d/g, function ( match, n ) {
			return values[ n - 1 ];
		} );
	}

	button.addEventListener( 'click', function () {
		var created = 0;
		button.disabled = true;

		function step( offset ) {
			var body = new FormData();
			body.append( 'action', 'csfd_webp_batch' );
			body.append( 'offset', offset );
			body.append( '_ajax_nonce', settings.nonce );

			fetch( settings.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if ( ! result.success ) {
						output.textContent = settings.i18n.stopped + ' ' + ( result.data || '' );
						button.disabled = false;
						return;
					}
					created += result.data.created;
					output.textContent = format( settings.i18n.progress, [
						Math.min( result.data.next, result.data.total ),
						result.data.total,
						created,
					] );
					if ( result.data.done ) {
						output.textContent += ' ' + settings.i18n.finished;
						button.disabled = false;
					} else {
						step( result.data.next );
					}
				} )
				.catch( function () {
					output.textContent = settings.i18n.lost;
					button.disabled = false;
				} );
		}

		step( 0 );
	} );
} )();
