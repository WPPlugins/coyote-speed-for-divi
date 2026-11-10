/*
 * Coyote Speed for Divi: runs scripts held back by "Delay until the visitor
 * interacts" on the first scroll, tap, click, key press or mouse movement,
 * in their original page order.
 */
( function () {
	'use strict';

	var events = [ 'mousemove', 'mousedown', 'keydown', 'touchstart', 'wheel', 'scroll' ];
	var started = false;

	function run( list, i ) {
		if ( i >= list.length ) {
			return;
		}
		var held = list[ i ];
		var script = document.createElement( 'script' );
		for ( var a = 0; a < held.attributes.length; a++ ) {
			var attr = held.attributes[ a ];
			if ( 'type' !== attr.name && 'data-csfd-src' !== attr.name && 'data-csfd-type' !== attr.name ) {
				script.setAttribute( attr.name, attr.value );
			}
		}
		var type = held.getAttribute( 'data-csfd-type' );
		if ( type ) {
			script.type = type;
		}
		var src = held.getAttribute( 'data-csfd-src' );
		if ( src ) {
			// Wait for each file so scripts that depend on earlier ones still work.
			script.async = false;
			script.onload = script.onerror = function () {
				run( list, i + 1 );
			};
			script.src = src;
			held.parentNode.replaceChild( script, held );
		} else {
			script.text = held.text;
			held.parentNode.replaceChild( script, held );
			run( list, i + 1 );
		}
	}

	function start() {
		if ( started ) {
			return;
		}
		started = true;
		events.forEach( function ( name ) {
			window.removeEventListener( name, start, { passive: true } );
		} );
		run( Array.prototype.slice.call( document.querySelectorAll( 'script[type="text/csfd-delay"]' ) ), 0 );
	}

	events.forEach( function ( name ) {
		window.addEventListener( name, start, { passive: true } );
	} );
} )();
