( function () {
	'use strict';

	var cfg = window.forwpSiteAudit || {};

	document.addEventListener( 'click', function ( event ) {
		var toggle = event.target.closest( '[data-audit-toggle]' );
		if ( toggle ) {
			var list = document.getElementById( toggle.getAttribute( 'data-audit-toggle' ) );
			if ( list ) {
				list.hidden = ! list.hidden;
				toggle.setAttribute( 'aria-expanded', list.hidden ? 'false' : 'true' );
				toggle.classList.toggle( 'is-open', ! list.hidden );
			}
			return;
		}

		var btn = event.target.closest( '[data-audit-op]' );
		if ( ! btn || btn.disabled ) {
			return;
		}
		event.preventDefault();

		var row   = btn.closest( '[data-audit-row]' );
		var label = btn.textContent;
		var cell  = row && row.querySelector( '[data-audit-cell="' + btn.getAttribute( 'data-audit-op' ) + '"]' );
		var body  = new FormData();

		body.append( 'action', 'forwp_audit_link' );
		body.append( 'nonce', cfg.nonce || '' );
		body.append( 'op', btn.getAttribute( 'data-audit-op' ) );
		body.append( 'id', btn.getAttribute( 'data-id' ) );

		btn.disabled    = true;
		btn.textContent = cfg.i18n.working;
		if ( cell ) {
			cell.classList.add( 'is-loading' );
		}

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && res.data && res.data.message ) || cfg.i18n.error );
				}
				if ( typeof res.data.done === 'string' ) {
					row.querySelector( '[data-audit-cell="done"]' ).innerHTML = res.data.done;
					var group = row.closest( 'tbody' );
					if ( group ) {
						group.classList.toggle( 'is-done', !! res.data.isDone );
					}
					Object.keys( res.data.counts || {} ).forEach( function ( key ) {
						document.querySelectorAll( '[data-audit-count="' + key + '"]' ).forEach( function ( el ) {
							el.textContent = res.data.counts[ key ];
						} );
					} );
				} else {
					row.querySelector( '[data-audit-cell="live"]' ).innerHTML = res.data.live;
					row.querySelector( '[data-audit-cell="gsc"]' ).innerHTML  = res.data.gsc;
					row.classList.toggle( 'is-fixed', !! res.data.fixed );
				}
				row.classList.add( 'is-updated' );
			} )
			.catch( function ( err ) {
				if ( cell ) {
					cell.innerHTML = '<span class="forwp-audit__pill is-error"></span>';
					cell.firstChild.textContent = err.message;
				}
			} )
			.finally( function () {
				btn.disabled    = false;
				btn.textContent = label;
				if ( cell ) {
					cell.classList.remove( 'is-loading' );
				}
			} );
	} );
} )();
