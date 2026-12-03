/**
 * Settings screen behaviour (channel visibility, report weekday, secret removal).
 * Every block is null-safe so this file can load on any Site Activity Tracker screen.
 */
( function () {
	'use strict';

	( function () {
		var tabNav = document.querySelector( '.cm-settings-tabs' );
		var tabLinks = document.querySelectorAll( '.cm-settings-tabs .cm-tab' );
		var tabPanels = document.querySelectorAll( '.cm-tab-panel' );
		if ( ! tabNav || ! tabLinks.length || ! tabPanels.length ) {
			return;
		}

		function activateTab( targetKey, updateUrl ) {
			var found = false;
			tabLinks.forEach( function ( link ) {
				var key = link.getAttribute( 'data-tab' );
				var isActive = key === targetKey;
				link.classList.toggle( 'is-active', isActive );
				if ( isActive ) {
					link.setAttribute( 'aria-current', 'page' );
					found = true;
					if ( updateUrl && window.history && window.history.pushState ) {
						try {
							window.history.pushState( { tab: key }, '', link.href );
						} catch ( err ) {}
					}
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );

			if ( ! found && tabLinks.length ) {
				var firstKey = tabLinks[0].getAttribute( 'data-tab' );
				return activateTab( firstKey, updateUrl );
			}

			tabPanels.forEach( function ( panel ) {
				var isTarget = panel.getAttribute( 'data-tab-panel' ) === targetKey;
				panel.classList.toggle( 'is-active', isTarget );
				panel.hidden = ! isTarget;
			} );
		}

		tabLinks.forEach( function ( link ) {
			link.addEventListener( 'click', function ( e ) {
				var key = link.getAttribute( 'data-tab' );
				if ( ! key ) {
					return;
				}
				e.preventDefault();
				activateTab( key, true );
			} );
		} );

		window.addEventListener( 'popstate', function () {
			var params = new URLSearchParams( window.location.search );
			var current = params.get( 'tab' ) || 'monitoring';
			activateTab( current, false );
		} );
	} )();

	( function () {
		var freq = document.getElementById( 'cm-scheduled-report' );
		var dayField = document.getElementById( 'cm-report-weekday-field' );
		if ( freq && dayField ) {
			var toggleDay = function () { dayField.hidden = 'weekly' !== freq.value; };
			freq.addEventListener( 'change', toggleDay );
			toggleDay();
		}
	} )();

	( function () {
		document.querySelectorAll( '.cm-field[data-cm-secret]' ).forEach( function ( field ) {
			var btn = field.querySelector( '.cm-secret-remove' );
			var flag = field.querySelector( '.cm-secret-clear' );
			var input = field.querySelector( '.cm-secret-row input' );
			if ( ! btn || ! flag || ! input ) { return; }
			var note = field.querySelector( '.cm-secret-note' );
			var pending = field.querySelector( '.cm-secret-pending' );
			var label = btn.textContent;
			function set( on ) {
				flag.value = on ? '1' : '0';
				field.classList.toggle( 'is-removing', on );
				btn.textContent = on ? btn.getAttribute( 'data-undo' ) : label;
				if ( note ) { note.hidden = on; }
				if ( pending ) { pending.hidden = ! on; }
				if ( on ) { input.value = ''; }
			}
			btn.addEventListener( 'click', function () { set( '1' !== flag.value ); } );
			input.addEventListener( 'input', function () { if ( '' !== input.value && '1' === flag.value ) { set( false ); } } );
		} );
	} )();
} )();
