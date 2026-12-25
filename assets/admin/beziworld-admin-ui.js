/**
 * Beziworld Admin UI: behaviour shared by screens rendered in PHP.
 *
 * Applies the theme remembered in this browser to every kit root that names a
 * storage key (data-bw-theme-key) and cycles the theme with the header toggle
 * (dark, light, auto). It also scrolls rows of tabs that do not fit, so that the
 * current tab is in view. The screen is fully usable without this script: it
 * then stays in the theme printed by the server.
 */
( function () {
	'use strict';

	// Several Beziworld plugins ship this file; only the first copy on a page binds.
	if ( window.bwAdminUiTheme ) {
		return;
	}
	window.bwAdminUiTheme = true;

	var ORDER = [ 'dark', 'light', 'auto' ];

	function read( key ) {
		try {
			return window.localStorage.getItem( key );
		} catch ( e ) {
			return null;
		}
	}

	function write( key, value ) {
		try {
			window.localStorage.setItem( key, value );
		} catch ( e ) {
			// Storage can be unavailable (private mode, blocked site data).
		}
	}

	function label( button, theme ) {
		var name = button.getAttribute( 'data-label-' + theme ) || theme;
		var template = button.getAttribute( 'data-label' ) || '%s';
		var text = template.replace( '%s', name );
		button.setAttribute( 'aria-label', text );
		button.setAttribute( 'title', text );
		var visible = button.querySelector( '.bw-btn__label' );
		if ( visible ) {
			visible.textContent = text;
		}
	}

	function apply( root, theme ) {
		if ( ORDER.indexOf( theme ) === -1 ) {
			theme = 'dark';
		}
		root.setAttribute( 'data-bw-theme', theme );
		var buttons = root.querySelectorAll( '.bw-theme-toggle' );
		for ( var i = 0; i < buttons.length; i++ ) {
			label( buttons[ i ], theme );
		}
	}

	function init() {
		var roots = document.querySelectorAll( '.bw-ui[data-bw-theme-key]' );
		for ( var i = 0; i < roots.length; i++ ) {
			var root = roots[ i ];
			var key = root.getAttribute( 'data-bw-theme-key' );
			var stored = read( key );
			apply( root, stored || root.getAttribute( 'data-bw-theme' ) || 'dark' );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.bw-theme-toggle' ) : null;
		if ( ! button ) {
			return;
		}
		var root = button.closest( '.bw-ui' );
		if ( ! root ) {
			return;
		}
		var current = root.getAttribute( 'data-bw-theme' ) || 'dark';
		var next = ORDER[ ( ORDER.indexOf( current ) + 1 ) % ORDER.length ];
		apply( root, next );
		var key = root.getAttribute( 'data-bw-theme-key' );
		if ( key ) {
			write( key, next );
		}
	} );

	/**
	 * Scrolls every tab row horizontally until its current tab is visible.
	 * Only the row moves; the page keeps its position.
	 */
	function revealTabs() {
		var current = document.querySelectorAll( '.bw-ui .bw-tabs > [aria-current="page"], .bw-ui .bw-tabs > .nav-tab-active, .bw-ui .bw-split__nav > [aria-current="page"], .bw-ui .bw-split__nav > [aria-selected="true"], .bw-ui .bw-split__nav > .is-active, .bw-ui .bw-split__nav > .nav-tab-active' );
		for ( var i = 0; i < current.length; i++ ) {
			var row = current[ i ].parentNode;
			if ( row.scrollWidth > row.clientWidth ) {
				var tab = current[ i ].getBoundingClientRect();
				var box = row.getBoundingClientRect();
				row.scrollLeft += tab.left - box.left - ( box.width - tab.width ) / 2;
			}
		}
	}

	init();
	revealTabs();
	window.addEventListener( 'load', revealTabs );
	window.addEventListener( 'resize', revealTabs );
}() );
