( function () {
	'use strict';

	var cfg = window.forwpSeoInventoryGsc;
	if ( ! cfg ) {
		return;
	}

	function escHtml( text ) {
		var div = document.createElement( 'div' );
		div.textContent = text == null ? '' : String( text );
		return div.innerHTML;
	}

	function escAttr( text ) {
		return escHtml( text ).replace( /"/g, '&quot;' );
	}

	function formatDateTime( value, isUnix ) {
		var date;
		if ( isUnix ) {
			var ts = parseInt( value, 10 );
			if ( ! ts ) {
				return '—';
			}
			date = new Date( ts * 1000 );
		} else {
			if ( ! value ) {
				return '—';
			}
			date = new Date( value );
		}
		if ( Number.isNaN( date.getTime() ) ) {
			return String( value || '—' );
		}
		// Same format as the server cells (PHP wp_date 'd.m.Y H:i').
		function pad( n ) {
			return n < 10 ? '0' + n : String( n );
		}
		return pad( date.getDate() ) + '.' + pad( date.getMonth() + 1 ) + '.' + date.getFullYear() +
			' ' + pad( date.getHours() ) + ':' + pad( date.getMinutes() );
	}

	function coverageTone( coverage, verdict ) {
		var text = ( coverage || '' ) + ' ' + ( verdict || '' );
		if ( /indexed/i.test( text ) && ! /not indexed|excluded/i.test( text ) ) {
			return 'good';
		}
		if ( /not indexed|excluded|error|fail/i.test( text ) ) {
			return 'bad';
		}
		return 'ok';
	}

	function renderIndexStatus( inspect ) {
		var coverage = inspect.coverage || '';
		var verdict = inspect.verdict || '';
		var error = inspect.error || '';
		var link = inspect.inspectLink || '';

		function iconHtml( tone, title, dashicon ) {
			var html = '<span class="forwp-seo-index-icon forwp-seo-index-icon--' + escAttr( tone ) +
				'" title="' + escAttr( title ) + '" aria-label="' + escAttr( title ) + '">' +
				'<span class="dashicons ' + escAttr( dashicon ) + '" aria-hidden="true"></span>' +
				'</span>';
			if ( link ) {
				html = '<a href="' + escAttr( link ) + '" target="_blank" rel="noopener noreferrer" class="forwp-seo-index-icon-link">' +
					html + '</a>';
			}
			return html;
		}

		if ( error && ! coverage && ! verdict ) {
			return iconHtml( 'bad', error || cfg.i18n.inspectError, 'dashicons-dismiss' );
		}

		var label = coverage || verdict;
		if ( ! label ) {
			return '<span class="forwp-seo-index-icon forwp-seo-index-icon--na" title="' +
				escAttr( cfg.i18n.notInspected || 'Not inspected yet' ) + '">' +
				'<span class="dashicons dashicons-minus" aria-hidden="true"></span></span>';
		}

		var tone = coverageTone( coverage, verdict );
		var dashicon = 'good' === tone ? 'dashicons-yes-alt' : ( 'bad' === tone ? 'dashicons-dismiss' : 'dashicons-warning' );
		return iconHtml( tone, label, dashicon );
	}

	function updateRowFromResponse( row, response ) {
		var inspect = response.inspect || {};
		var statusCell = row.querySelector( '.column-gsc_index_status .forwp-seo-index-slot--google' ) || row.querySelector( '.column-gsc_index_status' );
		var requestedCell = row.querySelector( '.column-gsc_index_requested .forwp-seo-index-slot--google' );
		var crawlCell = row.querySelector( '.column-gsc_last_crawl .forwp-seo-index-slot--google' );

		if ( statusCell ) {
			statusCell.innerHTML = renderIndexStatus( inspect );
		}
		if ( requestedCell ) {
			requestedCell.textContent = formatDateTime( response.requestedAt, true );
		}
		if ( crawlCell ) {
			crawlCell.textContent = formatDateTime( inspect.lastCrawl, false );
		}
	}

	function setRowBusy( row, busy ) {
		if ( ! row ) {
			return;
		}
		row.classList.toggle( 'is-gsc-busy', !! busy );
		row.querySelectorAll( '.forwp-seo-gsc-actions .button' ).forEach( function ( button ) {
			if ( busy ) {
				button.disabled = true;
				return;
			}
			button.disabled = button.getAttribute( 'aria-disabled' ) === 'true';
		} );
	}

	function setButtonLabel( button, label ) {
		if ( button ) {
			button.textContent = label;
		}
	}

	// Each button keeps its own label in data-label.
	function restoreButtonLabels( row ) {
		if ( ! row ) {
			return;
		}
		row.querySelectorAll( '.forwp-seo-gsc-actions .button[data-label]' ).forEach( function ( button ) {
			setButtonLabel( button, button.getAttribute( 'data-label' ) );
		} );
	}

	function apiRequest( path, method, body ) {
		var options = {
			method: method || 'GET',
			headers: {
				'X-WP-Nonce': cfg.nonce,
			},
			credentials: 'same-origin',
		};
		if ( body ) {
			options.headers['Content-Type'] = 'application/json';
			options.body = JSON.stringify( body );
		}
		return fetch( cfg.restRoot + path, options ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok ) {
					var err = new Error( data && data.message ? data.message : cfg.i18n.error );
					err.response = data;
					throw err;
				}
				return data;
			} );
		} );
	}

	function objectQuery( button ) {
		var termId = button.getAttribute( 'data-term-id' );
		if ( termId ) {
			return 'term_id=' + encodeURIComponent( termId );
		}
		return 'post_id=' + encodeURIComponent( button.getAttribute( 'data-post-id' ) || '' );
	}

	function objectBody( button ) {
		var termId = button.getAttribute( 'data-term-id' );
		if ( termId ) {
			return { term_id: parseInt( termId, 10 ) };
		}
		return { post_id: parseInt( button.getAttribute( 'data-post-id' ), 10 ) };
	}

	function handleRefresh( row, button ) {
		if ( ! button.getAttribute( 'data-post-id' ) && ! button.getAttribute( 'data-term-id' ) ) {
			return;
		}

		setRowBusy( row, true );
		setButtonLabel( button, cfg.i18n.refreshing );

		apiRequest( 'gsc/post-index?' + objectQuery( button ) + '&inspect=1' )
			.then( function ( response ) {
				if ( ! response.ready && response.message ) {
					window.alert( response.message );
					return;
				}
				updateRowFromResponse( row, response );
			} )
			.catch( function ( err ) {
				window.alert( err.message || cfg.i18n.error );
			} )
			.finally( function () {
				setRowBusy( row, false );
				restoreButtonLabels( row );
			} );
	}

	// Bing / IndexNow slots of the row (Index, Index requested, Last crawl) from the server answer.
	var slotColumns = { index: 'gsc_index_status', requested: 'gsc_index_requested', crawl: 'gsc_last_crawl' };

	function updateEngineSlots( row, slots ) {
		Object.keys( slots || {} ).forEach( function ( engine ) {
			Object.keys( slots[ engine ] || {} ).forEach( function ( part ) {
				var slot = slotColumns[ part ] && row.querySelector( '.column-' + slotColumns[ part ] + ' .forwp-seo-index-slot--' + engine );
				if ( slot ) {
					slot.innerHTML = slots[ engine ][ part ];
					slot.classList.remove( 'is-flash' );
					void slot.offsetWidth;
					slot.classList.add( 'is-flash' );
				}
			} );
		} );
	}

	// Bing → Status: crawl data from Bing Webmaster (GetUrlInfo); errors go to the icon tooltip.
	function handleBingStatus( row, button ) {
		setRowBusy( row, true );
		setButtonLabel( button, cfg.i18n.refreshing );

		apiRequest( 'index-submit/bing-status', 'POST', { post_id: parseInt( button.getAttribute( 'data-post-id' ), 10 ) } )
			.then( function ( response ) {
				updateEngineSlots( row, response.slots );
				if ( ! response.ok && response.message ) {
					showSlotError( row, 'gsc_index_status', 'bing', response.message );
				}
			} )
			.catch( function ( err ) {
				showSlotError( row, 'gsc_index_status', 'bing', err.message || cfg.i18n.error );
			} )
			.finally( function () {
				setRowBusy( row, false );
				restoreButtonLabels( row );
			} );
	}

	function handleRequestIndex( row, button ) {
		if ( ! button.getAttribute( 'data-post-id' ) && ! button.getAttribute( 'data-term-id' ) ) {
			return;
		}

		setRowBusy( row, true );
		setButtonLabel( button, cfg.i18n.requesting );

		apiRequest( 'gsc/request-index', 'POST', objectBody( button ) )
			.then( function ( response ) {
				if ( ! response.ready && response.message ) {
					window.alert( response.message );
					return;
				}
				updateRowFromResponse( row, response );
				var inspectUrl = response.gscInspectUrl || ( response.inspect && response.inspect.inspectLink ) || '';
				if ( inspectUrl ) {
					window.open( inspectUrl, '_blank', 'noopener,noreferrer' );
				}
			} )
			.catch( function ( err ) {
				window.alert( err.message || cfg.i18n.error );
			} )
			.finally( function () {
				setRowBusy( row, false );
				restoreButtonLabels( row );
			} );
	}

	function handleSubmitApi( row, button ) {
		setRowBusy( row, true );
		setButtonLabel( button, cfg.i18n.submitting );

		var provider = button.getAttribute( 'data-provider' ) || '';
		var body = { post_id: parseInt( button.getAttribute( 'data-post-id' ), 10 ) };
		if ( provider ) {
			body.provider = provider;
		}

		apiRequest( 'index-submit', 'POST', body )
			.then( function ( response ) {
				var titles = response.titles || {};
				var sent = response.sent || {};
				row.querySelectorAll( '.forwp-seo-index-submit[data-provider]' ).forEach( function ( btn ) {
					var key = btn.getAttribute( 'data-provider' );
					if ( btn.hasAttribute( 'aria-disabled' ) ) {
						return;
					}
					if ( titles[ key ] ) {
						btn.title = titles[ key ];
					}
					btn.classList.toggle( 'is-sent', !! sent[ key ] );
				} );
				if ( provider && provider !== 'google' ) {
					updateEngineSlots( row, response.slots );
				}
				// Google API has no slot of its own: its result shows on the button.
				var note = response.message || cfg.i18n.error;
				if ( ! provider || provider === 'google' || ! response.ok ) {
					showSlotError( row, 'gsc_index_requested', provider || 'google', note, response.ok );
				}
			} )
			.catch( function ( err ) {
				showSlotError( row, 'gsc_index_requested', provider || 'google', err.message || cfg.i18n.error );
			} )
			.finally( function () {
				setRowBusy( row, false );
				restoreButtonLabels( row );
			} );
	}

	// Short inline note in a slot instead of an alert; the full text stays in the tooltip.
	function showSlotError( row, column, engine, message, ok ) {
		var slot = row.querySelector( '.column-' + column + ' .forwp-seo-index-slot--' + engine );
		if ( ! slot ) {
			return;
		}
		var old = slot.querySelector( '.forwp-seo-index-note' );
		if ( old ) {
			old.remove();
		}
		var note = document.createElement( 'span' );
		note.className = 'forwp-seo-index-note' + ( ok ? ' is-ok' : ' is-bad' );
		note.textContent = ok ? '✓' : '✗';
		note.title = message;
		note.setAttribute( 'aria-label', message );
		slot.appendChild( note );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		while ( target && target.nodeType !== 1 ) {
			target = target.parentElement;
		}
		if ( ! target ) {
			return;
		}

		var refreshBtn = target.closest( '.forwp-seo-gsc-refresh' );
		var requestBtn = target.closest( '.forwp-seo-gsc-request-index' );
		var submitBtn = target.closest( '.forwp-seo-index-submit' );
		var bingBtn = target.closest( '.forwp-seo-bing-status' );
		if ( ! refreshBtn && ! requestBtn && ! submitBtn && ! bingBtn ) {
			return;
		}

		var button = refreshBtn || requestBtn || submitBtn || bingBtn;
		if ( button.disabled || button.getAttribute( 'aria-disabled' ) === 'true' ) {
			return;
		}

		event.preventDefault();

		var row = button.closest( 'tr.forwp-seo-inventory-row' );
		if ( ! row ) {
			return;
		}

		if ( submitBtn ) {
			handleSubmitApi( row, submitBtn );
			return;
		}

		if ( bingBtn ) {
			handleBingStatus( row, bingBtn );
			return;
		}

		if ( refreshBtn ) {
			handleRefresh( row, refreshBtn );
		} else {
			handleRequestIndex( row, requestBtn );
		}
	} );
}() );
