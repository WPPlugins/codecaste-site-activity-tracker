/**
 * Event detail screen: confirm before restoring a previous option value.
 */
( function () {
	'use strict';

	document.querySelectorAll( 'form.cm-rollback' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( form.getAttribute( 'data-confirm' ) || '' ) ) {
				event.preventDefault();
			}
		} );
	} );
}() );
