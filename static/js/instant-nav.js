/**
 * Instant admin navigation.
 *
 * wp-admin is a multi-page app: every menu click rebuilds the whole page on
 * the server, and a logged-in request never gets a page cache. This makes the
 * screens a person actually uses open instantly by building them in the
 * background BEFORE the click, with the Speculation Rules API.
 *
 *   - It learns which screens THIS user opens most, in this browser only
 *     (localStorage; nothing is written to the server).
 *   - Once the current page is idle, it prerenders the top few of those.
 *   - Every other menu item is prerendered when the pointer rests on it.
 *
 * It never prerenders a link that DOES something. Prerendering runs the target
 * page, so a trash / activate / delete link would fire from a mere hover, and
 * opening a post in the editor sets its edit lock. Only plain viewing screens
 * reach the rules (see isSafe()).
 *
 * Browsers without Speculation Rules (Firefox, older Safari) simply get the
 * normal wp-admin. Nothing here is required for any screen to work.
 */
( function () {
	'use strict';

	var cfg = window.fwInstantNav || {};

	if (
		! window.HTMLScriptElement ||
		typeof HTMLScriptElement.supports !== 'function' ||
		! HTMLScriptElement.supports( 'speculationrules' )
	) {
		return;
	}

	// Respect a data-saver connection: speculation spends bandwidth.
	var conn = navigator.connection;
	if ( conn && conn.saveData ) {
		return;
	}

	var TOP = Math.max( 0, Math.min( 5, parseInt( cfg.top, 10 ) || 0 ) );
	var KEY = 'fwAdminNavUsage:' + ( cfg.site || 0 ) + ':' + ( cfg.user || 0 );
	var MAX_ENTRIES = 60;
	// Each visit fades older habits a little, so the ranking follows what the
	// person does NOW rather than what they did once in a busy week.
	var DECAY = 0.97;
	var SAFE_CLASS = 'fw-inav-ok';

	// Screens that must never be built ahead of a click.
	//  post.php / post-new.php - the editor sets an edit lock; post-new also
	//    creates an auto-draft.
	//  customize.php / site-editor.php - full-screen apps, heavy, own routing.
	//  update-core.php / plugin-install.php / theme-install.php - call out to
	//    wordpress.org on load.
	//  admin-ajax.php / admin-post.php / wp-login.php - not screens.
	var BLOCK_PATH = /(^|\/)(post\.php|post-new\.php|revision\.php|customize\.php|site-editor\.php|update-core\.php|update\.php|plugin-install\.php|theme-install\.php|admin-ajax\.php|admin-post\.php|wp-login\.php)$/i;

	// Query arguments that turn a screen into an action.
	var BLOCK_ARG = /^(action|action2|_wpnonce|_ajax_nonce|nonce|activate|deactivate|delete|trash|untrash|trashed|untrashed|deleted|doaction|upgrade|install)$/i;

	function adminPath( url ) {
		// Path inside wp-admin, so the stored key survives a domain change
		// (staging -> live) and ignores the scheme.
		var m = url.pathname.match( /\/wp-admin\/(.*)$/ );
		return m ? ( m[ 1 ] || 'index.php' ) : null;
	}

	function keyOf( href ) {
		var url;
		try {
			url = new URL( href, location.href );
		} catch ( e ) {
			return null;
		}
		if ( url.origin !== location.origin ) {
			return null;
		}
		var path = adminPath( url );
		if ( path === null ) {
			return null;
		}
		// Sorted query so "?a=1&b=2" and "?b=2&a=1" are one screen.
		var params = [];
		url.searchParams.forEach( function ( v, k ) {
			params.push( k + '=' + v );
		} );
		params.sort();
		return path + ( params.length ? '?' + params.join( '&' ) : '' );
	}

	function isSafe( href ) {
		var url;
		try {
			url = new URL( href, location.href );
		} catch ( e ) {
			return false;
		}
		if ( url.origin !== location.origin ) {
			return false;
		}
		var path = adminPath( url );
		if ( path === null || BLOCK_PATH.test( path.split( '?' )[ 0 ] ) ) {
			return false;
		}
		var bad = false;
		url.searchParams.forEach( function ( v, k ) {
			if ( BLOCK_ARG.test( k ) ) {
				bad = true;
			}
		} );
		return ! bad;
	}

	function load() {
		try {
			var raw = window.localStorage.getItem( KEY );
			var data = raw ? JSON.parse( raw ) : {};
			return data && typeof data === 'object' ? data : {};
		} catch ( e ) {
			return {}; // private window, blocked storage: start fresh each time
		}
	}

	function save( data ) {
		try {
			window.localStorage.setItem( KEY, JSON.stringify( data ) );
		} catch ( e ) {}
	}

	/**
	 * Count this screen as visited. Called only once the page is REALLY in
	 * front of the person - a prerendered page runs this script too, and
	 * counting that would let a prerender vote for itself.
	 */
	function recordVisit() {
		var here = keyOf( location.href );
		if ( ! here ) {
			return;
		}
		var data = load();
		var keys = Object.keys( data );
		for ( var i = 0; i < keys.length; i++ ) {
			data[ keys[ i ] ] = data[ keys[ i ] ] * DECAY;
		}
		data[ here ] = ( data[ here ] || 0 ) + 1;

		keys = Object.keys( data );
		if ( keys.length > MAX_ENTRIES ) {
			keys.sort( function ( a, b ) {
				return data[ b ] - data[ a ];
			} );
			for ( var j = MAX_ENTRIES; j < keys.length; j++ ) {
				delete data[ keys[ j ] ];
			}
		}
		save( data );
	}

	function menuLinks() {
		var menu = document.getElementById( 'adminmenu' );
		if ( ! menu ) {
			return [];
		}
		return Array.prototype.slice.call( menu.querySelectorAll( 'a[href]' ) );
	}

	function addRules( rules ) {
		var s = document.createElement( 'script' );
		s.type = 'speculationrules';
		s.textContent = JSON.stringify( rules );
		document.head.appendChild( s );
	}

	function speculate() {
		var here = keyOf( location.href );
		var usage = load();
		var byKey = {};

		menuLinks().forEach( function ( a ) {
			var href = a.href;
			if ( ! isSafe( href ) ) {
				return;
			}
			var k = keyOf( href );
			if ( ! k || k === here ) {
				return;
			}
			a.classList.add( SAFE_CLASS );
			if ( ! byKey[ k ] ) {
				byKey[ k ] = href;
			}
		} );

		// The screens this person opens most, that are in the menu right now.
		var ranked = Object.keys( byKey )
			.filter( function ( k ) {
				return usage[ k ] > 0;
			} )
			.sort( function ( a, b ) {
				return usage[ b ] - usage[ a ];
			} )
			.slice( 0, TOP )
			.map( function ( k ) {
				return byKey[ k ];
			} );

		var prerender = [
			// Everything else: built when the pointer rests on it (about
			// 200 ms of hover, or the start of a touch).
			{
				source: 'document',
				where: { selector_matches: 'a.' + SAFE_CLASS },
				eagerness: 'moderate',
			},
		];
		if ( ranked.length ) {
			prerender.unshift( { source: 'list', urls: ranked, eagerness: 'immediate' } );
		}

		addRules( { prerender: prerender } );
		document.documentElement.setAttribute( 'data-fw-instant-nav', String( ranked.length ) );
	}

	function whenIdle( fn ) {
		var go = function () {
			if ( 'requestIdleCallback' in window ) {
				window.requestIdleCallback( fn, { timeout: 2000 } );
			} else {
				setTimeout( fn, 300 );
			}
		};
		if ( document.readyState === 'complete' ) {
			go();
		} else {
			window.addEventListener( 'load', go, { once: true } );
		}
	}

	function whenVisible( fn ) {
		if ( document.visibilityState === 'visible' ) {
			fn();
			return;
		}
		var on = function () {
			if ( document.visibilityState === 'visible' ) {
				document.removeEventListener( 'visibilitychange', on );
				fn();
			}
		};
		document.addEventListener( 'visibilitychange', on );
	}

	function start() {
		recordVisit();
		// Background tabs do not get to spend the server's time.
		whenVisible( function () {
			whenIdle( speculate );
		} );
	}

	if ( document.prerendering ) {
		// Built ahead of time: wait until the person actually opens it.
		document.addEventListener( 'prerenderingchange', start, { once: true } );
	} else {
		start();
	}
} )();
