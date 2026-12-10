/* 4WP SEO toolbar: index actions per engine (Google / Bing / IndexNow) for the current page. */
( function () {
	'use strict';

	var cfg = window.forwpSeoAdminBar;
	if ( ! cfg || ! cfg.postId ) {
		return;
	}

	var root = ( cfg.restRoot || '/wp-json/forwp-seo/v1/' ).replace( /\/?$/, '/' );
	var postId = parseInt( cfg.postId, 10 );

	function api( path, method, body ) {
		var options = {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce || '' },
		};
		if ( body ) {
			options.headers['Content-Type'] = 'application/json';
			options.body = JSON.stringify( body );
		}
		return fetch( root + path, options ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error( ( data && data.message ) || cfg.i18n.error );
				}
				return data;
			} );
		} );
	}

	// Each action: request + short result text (ok flag) for the note line.
	var actions = {
		'google-status': function () {
			return api( 'gsc/post-index?post_id=' + postId + '&inspect=1' ).then( function ( r ) {
				var err = r.inspect && r.inspect.error;
				if ( ! r.ready ) {
					return { ok: false, message: r.message || cfg.i18n.error };
				}
				return { ok: ! err, message: err || cfg.i18n.updated };
			} );
		},
		'google-console': function ( win ) {
			return api( 'gsc/request-index', 'POST', { post_id: postId } ).then( function ( r ) {
				var url = r.gscInspectUrl || ( r.inspect && r.inspect.inspectLink ) || '';
				if ( url && win ) {
					win.location.href = url;
				} else if ( win ) {
					win.close();
				}
				return { ok: !! r.ready, message: r.message || cfg.i18n.error };
			} );
		},
		'google-api': submit( 'google' ),
		'bing-status': function () {
			return api( 'index-submit/bing-status', 'POST', { post_id: postId } ).then( function ( r ) {
				return { ok: !! r.ok, message: r.message || ( r.ok ? cfg.i18n.updated : cfg.i18n.error ) };
			} );
		},
		'bing-submit': submit( 'bing' ),
		indexnow: submit( 'indexnow' ),
	};

	function submit( provider ) {
		return function () {
			return api( 'index-submit', 'POST', { post_id: postId, provider: provider } ).then( function ( r ) {
				return { ok: !! r.ok, message: r.message || cfg.i18n.error };
			} );
		};
	}

	function block() {
		return document.querySelector( '#wp-admin-bar-forwp-seo-admin-bar-index .forwp-seo-ab-engines' );
	}

	function showNote( result ) {
		var note = block() && block().querySelector( '.forwp-seo-ab-note' );
		if ( ! note ) {
			return;
		}
		note.hidden = false;
		note.className = 'forwp-seo-ab-note ' + ( result.ok ? 'is-ok' : 'is-bad' );
		note.textContent = result.message;
		note.title = result.message;
	}

	// Redraw the engine rows from the server so badges, dates and half-active buttons stay in step.
	function refresh() {
		return api( 'admin-bar/engines?post_id=' + postId ).then( function ( r ) {
			var current = block();
			if ( current && r.html ) {
				var holder = document.createElement( 'div' );
				holder.innerHTML = r.html;
				if ( holder.firstElementChild ) {
					current.replaceWith( holder.firstElementChild );
				}
			}
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '.forwp-seo-ab-engines .forwp-seo-ab-btn[data-action]' ) : null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();

		var engines = block();
		var run = actions[ button.getAttribute( 'data-action' ) ];
		if ( ! run || button.disabled || ( engines && engines.classList.contains( 'is-busy' ) ) ) {
			return;
		}

		// Open the Search Console tab right away (inside the click), so the browser does not block it.
		var win = null;
		if ( 'google-console' === button.getAttribute( 'data-action' ) ) {
			win = window.open( 'about:blank', '_blank' );
			if ( win ) {
				win.opener = null;
			}
		}

		engines.classList.add( 'is-busy' );
		button.classList.add( 'is-running' );

		var result;
		run( win )
			.then( function ( r ) {
				result = r;
			} )
			.catch( function ( err ) {
				result = { ok: false, message: err.message || cfg.i18n.error };
				if ( win ) {
					win.close();
				}
			} )
			.then( refresh )
			.catch( function () {} )
			.then( function () {
				var current = block();
				if ( current ) {
					current.classList.remove( 'is-busy' );
					current.querySelectorAll( '.is-running' ).forEach( function ( el ) {
						el.classList.remove( 'is-running' );
					} );
				}
				showNote( result );
			} );
	} );
}() );
