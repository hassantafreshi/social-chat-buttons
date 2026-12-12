/**
 * Social Chat Buttons — Live chat admin apps.
 *
 * Three vanilla-DOM apps mounted according to WPSCB_CHAT_ADMIN.page:
 *   - inbox  → #wpscb-inbox-app   (conversations + reply)
 *   - agents → #wpscb-agents-app  (agents, weekly schedules, presence, coverage heatmap)
 *   - addons → #wpscb-addons-app  (modules, live chat settings, Telegram wizard, email)
 *
 * REST contract: docs/live-chat-architecture.md (namespace wpscb/v1).
 * Dependencies: wp-api-fetch, wp-i18n (wp.media optional, for agent photos).
 * All data is rendered through DOM APIs (textContent / setAttribute); nothing from the
 * server is ever injected as HTML.
 */
( function () {
	'use strict';

	if ( ! window.wp || ! window.wp.apiFetch || ! window.wp.i18n ) {
		return;
	}

	var CFG = window.WPSCB_CHAT_ADMIN || {};
	var __ = window.wp.i18n.__;
	var _n = window.wp.i18n._n;
	var sprintf = window.wp.i18n.sprintf;
	var apiFetch = window.wp.apiFetch;

	var REST = String( CFG.restPath || '/wpscb/v1/' );
	if ( REST.slice( -1 ) !== '/' ) {
		REST += '/';
	}
	var SITE_TZ = CFG.siteTimezone || 'UTC';
	var TIMEZONES = Array.isArray( CFG.timezones ) && CFG.timezones.length ? CFG.timezones : [ SITE_TZ ];
	var LOCALE = String( document.documentElement.lang || 'en' ).replace( '_', '-' );
	var ADMIN_URL = CFG.adminUrl || '';
	var ADDONS_URL = CFG.addonsUrl || ( ADMIN_URL + 'admin.php?page=wpscb_addons' );

	var DAYS = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ];

	function dayLabel( d ) {
		switch ( d ) {
			case 'mon': return __( 'Monday', 'social-chat-buttons' );
			case 'tue': return __( 'Tuesday', 'social-chat-buttons' );
			case 'wed': return __( 'Wednesday', 'social-chat-buttons' );
			case 'thu': return __( 'Thursday', 'social-chat-buttons' );
			case 'fri': return __( 'Friday', 'social-chat-buttons' );
			case 'sat': return __( 'Saturday', 'social-chat-buttons' );
			case 'sun': return __( 'Sunday', 'social-chat-buttons' );
		}
		return d;
	}

	function dayShort( d ) {
		switch ( d ) {
			case 'mon': return __( 'Mon', 'social-chat-buttons' );
			case 'tue': return __( 'Tue', 'social-chat-buttons' );
			case 'wed': return __( 'Wed', 'social-chat-buttons' );
			case 'thu': return __( 'Thu', 'social-chat-buttons' );
			case 'fri': return __( 'Fri', 'social-chat-buttons' );
			case 'sat': return __( 'Sat', 'social-chat-buttons' );
			case 'sun': return __( 'Sun', 'social-chat-buttons' );
		}
		return d;
	}

	/* ------------------------------------------------------------------ *
	 * Generic helpers
	 * ------------------------------------------------------------------ */

	/** Escape a value for safe use inside HTML text or attribute context. */
	function esc( value ) {
		if ( value === null || value === undefined ) {
			return '';
		}
		return String( value ).replace( /[&<>"'`=\/]/g, function ( c ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;',
				'`': '&#96;',
				'=': '&#61;',
				'/': '&#47;',
			}[ c ];
		} );
	}

	var BOOL_PROPS = { checked: 1, disabled: 1, selected: 1, hidden: 1, required: 1, open: 1, readOnly: 1, multiple: 1 };

	/**
	 * Tiny DOM builder: h( 'div', { class: 'x', text: 'y', on: { click: fn } }, child, [children] ).
	 * Strings passed as children become text nodes (never parsed as HTML).
	 */
	function h( tag, props ) {
		var el = document.createElement( tag );
		props = props || {};
		Object.keys( props ).forEach( function ( k ) {
			var v = props[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'class' ) {
				el.className = Array.isArray( v ) ? v.filter( Boolean ).join( ' ' ) : v;
			} else if ( k === 'text' ) {
				el.textContent = String( v );
			} else if ( k === 'on' ) {
				Object.keys( v ).forEach( function ( ev ) {
					el.addEventListener( ev, v[ ev ] );
				} );
			} else if ( k === 'value' ) {
				el.value = String( v );
			} else if ( BOOL_PROPS[ k ] ) {
				el[ k ] = !! v;
			} else if ( k === 'dataset' ) {
				Object.keys( v ).forEach( function ( dk ) {
					el.dataset[ dk ] = String( v[ dk ] );
				} );
			} else {
				el.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			append( el, arguments[ i ] );
		}
		return el;
	}

	function append( el, child ) {
		if ( arguments.length > 2 ) {
			for ( var i = 1; i < arguments.length; i++ ) {
				append( el, arguments[ i ] );
			}
			return el;
		}
		if ( child === null || child === undefined || child === false || child === '' ) {
			return el;
		}
		if ( Array.isArray( child ) ) {
			child.forEach( function ( c ) {
				append( el, c );
			} );
		} else if ( child instanceof Node ) {
			el.appendChild( child );
		} else {
			el.appendChild( document.createTextNode( String( child ) ) );
		}
		return el;
	}

	function clear( el ) {
		while ( el && el.firstChild ) {
			el.removeChild( el.firstChild );
		}
		return el;
	}

	function replaceContent( el ) {
		clear( el );
		for ( var i = 1; i < arguments.length; i++ ) {
			append( el, arguments[ i ] );
		}
		return el;
	}

	/**
	 * Interleave DOM nodes into a translated string with %s / %1$s placeholders.
	 * Keeps translators in control of word order without parsing any HTML.
	 */
	function fmt( template ) {
		var nodes = Array.prototype.slice.call( arguments, 1 );
		var out = [];
		var seq = 0;
		var re = /%(?:(\d+)\$)?s/g;
		var last = 0;
		var used = {};
		var m;
		while ( ( m = re.exec( template ) ) ) {
			out.push( template.slice( last, m.index ) );
			var idx = m[ 1 ] ? parseInt( m[ 1 ], 10 ) - 1 : seq++;
			var node = nodes[ idx ];
			if ( node instanceof Node ) {
				// Use the live node (keeps listeners); clone only if a translation repeats a placeholder.
				out.push( used[ idx ] ? node.cloneNode( true ) : node );
				used[ idx ] = true;
			} else {
				out.push( String( node === undefined ? '' : node ) );
			}
			last = re.lastIndex;
		}
		out.push( template.slice( last ) );
		return out;
	}

	var uidCounter = 0;
	function uid( prefix ) {
		uidCounter++;
		return ( prefix || 'wpscb-c' ) + '-' + uidCounter;
	}

	function safeUrl( url ) {
		if ( ! url ) {
			return '';
		}
		var s = String( url ).trim();
		if ( /^https?:\/\//i.test( s ) || /^\/(?!\/)/.test( s ) ) {
			return s;
		}
		return '';
	}

	function debounce( fn, wait ) {
		var t = null;
		return function () {
			var args = arguments;
			var ctx = this;
			clearTimeout( t );
			t = setTimeout( function () {
				fn.apply( ctx, args );
			}, wait );
		};
	}

	function clone( obj ) {
		return JSON.parse( JSON.stringify( obj === undefined ? null : obj ) );
	}

	function errMsg( err ) {
		if ( err && typeof err.message === 'string' && err.message ) {
			return err.message;
		}
		return __( 'Something went wrong. Please try again.', 'social-chat-buttons' );
	}

	function initials( name ) {
		var parts = String( name || '' ).trim().split( /\s+/ ).filter( Boolean );
		if ( ! parts.length ) {
			return '?';
		}
		var a = parts[ 0 ].charAt( 0 );
		var b = parts.length > 1 ? parts[ parts.length - 1 ].charAt( 0 ) : '';
		return ( a + b ).toUpperCase();
	}

	function truncate( text, max ) {
		var s = String( text || '' ).replace( /\s+/g, ' ' ).trim();
		return s.length > max ? s.slice( 0, max - 1 ) + '…' : s;
	}

	/* ---------- REST ---------- */

	function qs( params ) {
		var parts = [];
		Object.keys( params || {} ).forEach( function ( k ) {
			var v = params[ k ];
			if ( v === undefined || v === null || v === '' ) {
				return;
			}
			parts.push( encodeURIComponent( k ) + '=' + encodeURIComponent( v ) );
		} );
		return parts.length ? '?' + parts.join( '&' ) : '';
	}

	function api( route, method, data ) {
		var opts = { path: REST + route, method: method || 'GET' };
		if ( data !== undefined ) {
			opts.data = data;
		}
		return apiFetch( opts );
	}

	/* ---------- Dates ---------- */

	function parseDate( iso ) {
		if ( ! iso ) {
			return null;
		}
		var s = String( iso );
		if ( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test( s ) ) {
			s = s.replace( ' ', 'T' ) + 'Z';
		}
		var d = new Date( s );
		return isNaN( d.getTime() ) ? null : d;
	}

	function tzFormat( iso, opts ) {
		var d = parseDate( iso );
		if ( ! d ) {
			return '';
		}
		try {
			return new Intl.DateTimeFormat( LOCALE, Object.assign( { timeZone: SITE_TZ }, opts ) ).format( d );
		} catch ( e ) {
			try {
				return new Intl.DateTimeFormat( undefined, opts ).format( d );
			} catch ( e2 ) {
				return d.toLocaleString();
			}
		}
	}

	function fmtDateTime( iso ) {
		return tzFormat( iso, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' } );
	}

	function fmtTime( iso ) {
		return tzFormat( iso, { hour: '2-digit', minute: '2-digit' } );
	}

	function fmtWeekdayTime( iso ) {
		var d = parseDate( iso );
		if ( ! d ) {
			return '';
		}
		// Same calendar day (site timezone) → just the time.
		var sameDay = tzFormat( iso, { year: 'numeric', month: '2-digit', day: '2-digit' } ) ===
			tzFormat( new Date().toISOString(), { year: 'numeric', month: '2-digit', day: '2-digit' } );
		return sameDay ? fmtTime( iso ) : tzFormat( iso, { weekday: 'short', hour: '2-digit', minute: '2-digit' } );
	}

	function dayKey( iso ) {
		return tzFormat( iso, { year: 'numeric', month: '2-digit', day: '2-digit' } );
	}

	function relTime( iso ) {
		var d = parseDate( iso );
		if ( ! d ) {
			return '';
		}
		var diff = ( d.getTime() - Date.now() ) / 1000;
		var abs = Math.abs( diff );
		if ( abs < 45 ) {
			return __( 'just now', 'social-chat-buttons' );
		}
		var rtf;
		try {
			rtf = new Intl.RelativeTimeFormat( LOCALE, { numeric: 'auto' } );
		} catch ( e ) {
			return fmtDateTime( iso );
		}
		if ( abs < 3600 ) {
			return rtf.format( Math.round( diff / 60 ), 'minute' );
		}
		if ( abs < 86400 ) {
			return rtf.format( Math.round( diff / 3600 ), 'hour' );
		}
		if ( abs < 7 * 86400 ) {
			return rtf.format( Math.round( diff / 86400 ), 'day' );
		}
		return tzFormat( iso, { year: 'numeric', month: 'short', day: 'numeric' } );
	}

	function timeEl( iso, text ) {
		return h( 'time', { datetime: iso || '', title: fmtDateTime( iso ), text: text } );
	}

	/* ---------- Polling (pauses while the tab is hidden) ---------- */

	function createPoller( fn, interval ) {
		var timer = null;
		var stopped = true;
		var busy = false;

		function schedule() {
			clearTimeout( timer );
			if ( ! stopped ) {
				timer = setTimeout( tick, interval );
			}
		}

		function tick() {
			timer = null;
			if ( stopped || document.hidden ) {
				return; // Resumed by the visibilitychange listener.
			}
			if ( busy ) {
				schedule();
				return;
			}
			busy = true;
			Promise.resolve()
				.then( fn )
				.catch( function () {} )
				.then( function () {
					busy = false;
					schedule();
				} );
		}

		function onVisibility() {
			if ( stopped ) {
				return;
			}
			clearTimeout( timer );
			if ( ! document.hidden ) {
				tick();
			}
		}

		return {
			start: function ( immediate ) {
				if ( ! stopped ) {
					return;
				}
				stopped = false;
				document.addEventListener( 'visibilitychange', onVisibility );
				if ( immediate ) {
					tick();
				} else {
					schedule();
				}
			},
			stop: function () {
				stopped = true;
				clearTimeout( timer );
				document.removeEventListener( 'visibilitychange', onVisibility );
			},
			now: function () {
				if ( ! stopped ) {
					clearTimeout( timer );
					tick();
				}
			},
			isRunning: function () {
				return ! stopped;
			},
		};
	}

	/* ---------- UI primitives ---------- */

	function button( label, opts ) {
		opts = opts || {};
		var cls = [ 'wpscb-btn' ];
		if ( opts.variant === 'outline' ) {
			cls.push( 'outline' );
		}
		if ( opts.variant === 'danger' ) {
			cls.push( 'danger' );
		}
		if ( opts.variant === 'ghost' ) {
			cls.push( 'wpscb-btn-ghost' );
		}
		if ( opts.small ) {
			cls.push( 'wpscb-btn-sm' );
		}
		if ( opts.className ) {
			cls.push( opts.className );
		}
		return h(
			'button',
			{
				type: opts.type || 'button',
				class: cls,
				disabled: opts.disabled,
				'aria-label': opts.ariaLabel,
				title: opts.title,
				on: opts.onClick ? { click: opts.onClick } : null,
			},
			label
		);
	}

	function setBusy( btn, busy, busyLabel ) {
		if ( ! btn ) {
			return;
		}
		if ( busy ) {
			btn.dataset.label = btn.textContent;
			btn.disabled = true;
			btn.setAttribute( 'aria-busy', 'true' );
			if ( busyLabel ) {
				btn.textContent = busyLabel;
			}
		} else {
			btn.disabled = false;
			btn.removeAttribute( 'aria-busy' );
			if ( btn.dataset.label ) {
				btn.textContent = btn.dataset.label;
			}
		}
	}

	/** Accessible on/off switch reusing the .wpscb-switch look from admin.css. */
	function switchControl( opts ) {
		var input = h( 'input', {
			type: 'checkbox',
			role: 'switch',
			id: opts.id || uid( 'wpscb-sw' ),
			checked: !! opts.checked,
			disabled: opts.disabled,
			'aria-describedby': opts.describedBy,
			on: opts.onChange
				? {
						change: function () {
							opts.onChange( input.checked, input );
						},
				  }
				: null,
		} );
		var label = h(
			'label',
			{ class: [ 'wpscb-switch', opts.disabled ? 'is-disabled' : '' ], for: input.id },
			input,
			h( 'span', { class: 'wpscb-switch-slider', 'aria-hidden': 'true' } ),
			opts.label ? h( 'span', { class: 'wpscb-switch-label', text: opts.label } ) : null
		);
		label.input = input;
		return label;
	}

	function radioGroup( name, options, value, onChange, legend ) {
		var group = h( 'div', { class: 'wpscb-radio-group', role: 'radiogroup', 'aria-label': legend || null } );
		options.forEach( function ( o ) {
			var input = h( 'input', {
				type: 'radio',
				name: name,
				value: o.value,
				checked: o.value === value,
				on: {
					change: function () {
						if ( input.checked && onChange ) {
							onChange( o.value );
						}
					},
				},
			} );
			group.appendChild( h( 'label', null, input, h( 'span', { text: o.label } ) ) );
		} );
		group.getValue = function () {
			var checked = group.querySelector( 'input:checked' );
			return checked ? checked.value : '';
		};
		return group;
	}

	function pill( text, variant ) {
		return h( 'span', { class: [ 'wpscb-pill', variant ? 'is-' + variant : '' ], text: text } );
	}

	function notice( text, variant ) {
		return h(
			'div',
			{ class: [ 'wpscb-chat-notice', 'is-' + ( variant || 'info' ) ], role: variant === 'error' ? 'alert' : null },
			text
		);
	}

	function spinner( label ) {
		return h(
			'span',
			{ class: 'wpscb-chat-loading', role: 'status' },
			h( 'span', { class: 'wpscb-spinner', 'aria-hidden': 'true' } ),
			label || __( 'Loading…', 'social-chat-buttons' )
		);
	}

	function emptyState( title, text, action ) {
		return h(
			'div',
			{ class: 'wpscb-chat-empty' },
			h( 'p', { class: 'wpscb-chat-empty-title', text: title } ),
			text ? h( 'p', { class: 'wpscb-chat-empty-text' }, text ) : null,
			action || null
		);
	}

	function avatar( name, url, size ) {
		var src = safeUrl( url );
		var cls = [ 'wpscb-chat-avatar', size ? 'is-' + size : '' ];
		if ( src ) {
			return h( 'img', { class: cls, src: src, alt: '', loading: 'lazy' } );
		}
		return h( 'span', { class: cls.concat( 'is-initials' ), 'aria-hidden': 'true', text: initials( name ) } );
	}

	/* ---------- Toasts ---------- */

	var toastRegion = null;
	function toast( message, variant ) {
		if ( ! toastRegion ) {
			toastRegion = h( 'div', { class: 'wpscb-chat-admin wpscb-chat-toasts', 'aria-live': 'polite', 'aria-atomic': 'false' } );
			document.body.appendChild( toastRegion );
		}
		var t = h(
			'div',
			{ class: [ 'wpscb-chat-toast', 'is-' + ( variant || 'success' ) ], role: variant === 'error' ? 'alert' : 'status' },
			h( 'span', { text: message } ),
			h( 'button', {
				type: 'button',
				class: 'wpscb-chat-toast-close',
				'aria-label': __( 'Dismiss', 'social-chat-buttons' ),
				text: '×',
				on: {
					click: function () {
						t.remove();
					},
				},
			} )
		);
		toastRegion.appendChild( t );
		setTimeout( function () {
			if ( t.parentNode ) {
				t.remove();
			}
		}, variant === 'error' ? 8000 : 4000 );
	}

	/* ---------- Modal + confirm ---------- */

	function openModal( opts ) {
		var titleId = uid( 'wpscb-modal-title' );
		var opener = document.activeElement;
		var body = h( 'div', { class: 'body' } );
		append( body, opts.body );
		var footer = h( 'footer' );
		append( footer, opts.footer );
		var dialog = h(
			'div',
			{ class: [ 'wpscb-modal', opts.wide ? 'is-wide' : '' ] },
			h( 'header', null, h( 'span', { id: titleId, class: 'wpscb-chat-modal-title', text: opts.title } ) ),
			body,
			footer
		);
		var backdrop = h(
			'div',
			{
				class: [ 'wpscb-modal-backdrop', 'wpscb-chat-admin', 'wpscb-chat-modal', opts.className || '' ],
				role: 'dialog',
				'aria-modal': 'true',
				'aria-labelledby': titleId,
			},
			dialog
		);

		function focusables() {
			return Array.prototype.filter.call(
				dialog.querySelectorAll( 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])' ),
				function ( el ) {
					return el.offsetParent !== null;
				}
			);
		}

		var api_ = {
			el: backdrop,
			body: body,
			footer: footer,
			close: function () {
				if ( ! backdrop.parentNode ) {
					return;
				}
				backdrop.remove();
				document.body.classList.remove( 'wpscb-chat-modal-open' );
				if ( opts.onClose ) {
					opts.onClose();
				}
				if ( opener && typeof opener.focus === 'function' && document.contains( opener ) ) {
					opener.focus();
				}
			},
		};

		backdrop.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				e.stopPropagation();
				api_.close();
			} else if ( e.key === 'Tab' ) {
				var f = focusables();
				if ( ! f.length ) {
					return;
				}
				var first = f[ 0 ];
				var last = f[ f.length - 1 ];
				if ( e.shiftKey && document.activeElement === first ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && document.activeElement === last ) {
					e.preventDefault();
					first.focus();
				}
			}
		} );
		if ( opts.dismissOnBackdrop ) {
			backdrop.addEventListener( 'mousedown', function ( e ) {
				if ( e.target === backdrop ) {
					api_.close();
				}
			} );
		}

		document.body.appendChild( backdrop );
		document.body.classList.add( 'wpscb-chat-modal-open' );
		setTimeout( function () {
			var target = opts.initialFocus || focusables()[ 0 ];
			if ( target ) {
				target.focus();
			}
		}, 0 );
		return api_;
	}

	function confirmDialog( opts ) {
		return new Promise( function ( resolve ) {
			var done = false;
			var modal;
			function finish( v ) {
				if ( done ) {
					return;
				}
				done = true;
				modal.close();
				resolve( v );
			}
			var ok = button( opts.confirmText || __( 'Confirm', 'social-chat-buttons' ), {
				variant: opts.danger ? 'danger' : null,
				onClick: function () {
					finish( true );
				},
			} );
			var cancel = button( __( 'Cancel', 'social-chat-buttons' ), {
				variant: 'outline',
				onClick: function () {
					finish( false );
				},
			} );
			modal = openModal( {
				title: opts.title,
				body: h( 'p', { class: 'wpscb-chat-confirm-text', text: opts.message } ),
				footer: [ cancel, ok ],
				dismissOnBackdrop: true,
				initialFocus: cancel,
				onClose: function () {
					if ( ! done ) {
						done = true;
						resolve( false );
					}
				},
			} );
		} );
	}

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve, reject ) {
			var ta = h( 'textarea', { class: 'wpscb-sr-only', 'aria-hidden': 'true' } );
			ta.value = text;
			document.body.appendChild( ta );
			ta.select();
			try {
				if ( document.execCommand( 'copy' ) ) {
					resolve();
				} else {
					reject();
				}
			} catch ( e ) {
				reject( e );
			}
			ta.remove();
		} );
	}

	/* ---------- Tabs (same look as the Settings page) ---------- */

	function buildTabs( defs, initial, onChange ) {
		var list = h( 'div', { class: 'wpscb-tabs', role: 'tablist' } );
		var panels = {};
		var tabs = {};
		var wrap = h( 'div', { class: 'wpscb-chat-tabs-wrap' }, list );
		defs.forEach( function ( d ) {
			var tabId = uid( 'wpscb-tab' );
			var panelId = uid( 'wpscb-panel' );
			var tab = h( 'button', {
				type: 'button',
				class: 'wpscb-tab',
				role: 'tab',
				id: tabId,
				'aria-controls': panelId,
				'aria-selected': 'false',
				tabindex: '-1',
				text: d.label,
				dataset: { tab: d.key },
				on: {
					click: function () {
						select( d.key, true );
					},
				},
			} );
			var panel = h( 'div', { class: 'wpscb-tab-panel', role: 'tabpanel', id: panelId, 'aria-labelledby': tabId, tabindex: '0' } );
			tabs[ d.key ] = tab;
			panels[ d.key ] = panel;
			list.appendChild( tab );
			wrap.appendChild( panel );
		} );

		list.addEventListener( 'keydown', function ( e ) {
			var keys = defs.map( function ( d ) {
				return d.key;
			} );
			var cur = keys.indexOf( current );
			var rtl = getComputedStyle( list ).direction === 'rtl';
			var next = null;
			if ( e.key === 'ArrowRight' ) {
				next = rtl ? cur - 1 : cur + 1;
			} else if ( e.key === 'ArrowLeft' ) {
				next = rtl ? cur + 1 : cur - 1;
			} else if ( e.key === 'Home' ) {
				next = 0;
			} else if ( e.key === 'End' ) {
				next = keys.length - 1;
			}
			if ( next === null ) {
				return;
			}
			e.preventDefault();
			next = ( next + keys.length ) % keys.length;
			select( keys[ next ], true );
			tabs[ keys[ next ] ].focus();
		} );

		var current = null;
		function select( key, user, silent ) {
			if ( ! tabs[ key ] ) {
				key = defs[ 0 ].key;
			}
			Object.keys( tabs ).forEach( function ( k ) {
				var on = k === key;
				tabs[ k ].classList.toggle( 'active', on );
				tabs[ k ].setAttribute( 'aria-selected', on ? 'true' : 'false' );
				tabs[ k ].setAttribute( 'tabindex', on ? '0' : '-1' );
				panels[ k ].classList.toggle( 'active', on );
			} );
			var prev = current;
			current = key;
			if ( onChange && ! silent ) {
				onChange( key, prev, !! user );
			}
		}

		select( initial, false, true );
		return { el: wrap, panels: panels, select: select, current: function () { return current; } };
	}

	/* ---------- Schedules ---------- */

	function emptySchedule() {
		var s = {};
		DAYS.forEach( function ( d ) {
			s[ d ] = [];
		} );
		return s;
	}

	function normalizeSchedule( schedule ) {
		var out = emptySchedule();
		if ( schedule && typeof schedule === 'object' ) {
			DAYS.forEach( function ( d ) {
				if ( Array.isArray( schedule[ d ] ) ) {
					out[ d ] = schedule[ d ]
						.filter( function ( r ) {
							return r && r.start && r.end;
						} )
						.map( function ( r ) {
							return { start: String( r.start ).slice( 0, 5 ), end: String( r.end ).slice( 0, 5 ) };
						} );
				}
			} );
		}
		return out;
	}

	function toMinutes( hhmm ) {
		var m = /^(\d{1,2}):(\d{2})/.exec( String( hhmm || '' ) );
		if ( ! m ) {
			return null;
		}
		return parseInt( m[ 1 ], 10 ) * 60 + parseInt( m[ 2 ], 10 );
	}

	/**
	 * Hourly coverage: counts[dayIndex][hour] = number of agents scheduled for any part of that hour.
	 * A range whose end <= start wraps past midnight into the next day; "23:59" counts as end of day.
	 */
	function computeCoverage( agents ) {
		var counts = DAYS.map( function () {
			var row = [];
			for ( var i = 0; i < 24; i++ ) {
				row.push( 0 );
			}
			return row;
		} );
		agents.forEach( function ( a ) {
			var sched = normalizeSchedule( a.schedule );
			var hours = DAYS.map( function () {
				return {};
			} );
			function mark( dayIdx, from, to ) {
				for ( var hr = 0; hr < 24; hr++ ) {
					var hs = hr * 60;
					var he = hs + 60;
					if ( from < he && to > hs ) {
						hours[ dayIdx ][ hr ] = true;
					}
				}
			}
			DAYS.forEach( function ( d, di ) {
				sched[ d ].forEach( function ( r ) {
					var s = toMinutes( r.start );
					var e = toMinutes( r.end );
					if ( s === null || e === null ) {
						return;
					}
					if ( e === 1439 ) {
						e = 1440;
					}
					if ( e > s ) {
						mark( di, s, e );
					} else if ( e < s ) {
						mark( di, s, 1440 );
						mark( ( di + 1 ) % 7, 0, e );
					}
				} );
			} );
			hours.forEach( function ( set, di ) {
				Object.keys( set ).forEach( function ( hr ) {
					counts[ di ][ hr ]++;
				} );
			} );
		} );
		return counts;
	}

	var PRESETS = {
		always: function () {
			var s = emptySchedule();
			DAYS.forEach( function ( d ) {
				s[ d ] = [ { start: '00:00', end: '23:59' } ];
			} );
			return s;
		},
		monfri: function () {
			var s = emptySchedule();
			[ 'mon', 'tue', 'wed', 'thu', 'fri' ].forEach( function ( d ) {
				s[ d ] = [ { start: '09:00', end: '17:00' } ];
			} );
			return s;
		},
		satwed: function () {
			var s = emptySchedule();
			[ 'sat', 'sun', 'mon', 'tue', 'wed' ].forEach( function ( d ) {
				s[ d ] = [ { start: '09:00', end: '17:00' } ];
			} );
			return s;
		},
	};

	/**
	 * Editable list of {start,end} ranges. Mutates `ranges` in place; calls rerender() after
	 * structural changes (add/remove). Input edits update the array without re-rendering so focus
	 * is never lost while typing.
	 */
	function rangesEditor( ranges, rerender, labelPrefix ) {
		var list = h( 'div', { class: 'wpscb-ranges' } );
		if ( ! ranges.length ) {
			list.appendChild( h( 'span', { class: 'wpscb-ranges-empty', text: __( 'Unavailable', 'social-chat-buttons' ) } ) );
		}
		ranges.forEach( function ( r, i ) {
			var startInput = h( 'input', {
				type: 'time',
				class: 'wpscb-time',
				value: r.start || '',
				required: true,
				'aria-label': sprintf(
					/* translators: 1: day or exception label, 2: range number. */
					__( '%1$s, range %2$d start', 'social-chat-buttons' ),
					labelPrefix,
					i + 1
				),
				on: {
					input: function () {
						r.start = startInput.value;
					},
				},
			} );
			var endInput = h( 'input', {
				type: 'time',
				class: 'wpscb-time',
				value: r.end || '',
				required: true,
				'aria-label': sprintf(
					/* translators: 1: day or exception label, 2: range number. */
					__( '%1$s, range %2$d end', 'social-chat-buttons' ),
					labelPrefix,
					i + 1
				),
				on: {
					input: function () {
						r.end = endInput.value;
					},
				},
			} );
			list.appendChild(
				h(
					'div',
					{ class: 'wpscb-range-row' },
					startInput,
					h( 'span', { class: 'wpscb-range-sep', 'aria-hidden': 'true', text: '–' } ),
					endInput,
					h( 'button', {
						type: 'button',
						class: 'wpscb-icon-btn',
						'aria-label': __( 'Remove range', 'social-chat-buttons' ),
						title: __( 'Remove range', 'social-chat-buttons' ),
						text: '×',
						on: {
							click: function () {
								ranges.splice( i, 1 );
								rerender();
							},
						},
					} )
				)
			);
		} );
		return list;
	}

	function validateRanges( ranges, label, errors ) {
		ranges.forEach( function ( r ) {
			var s = toMinutes( r.start );
			var e = toMinutes( r.end );
			if ( s === null || e === null ) {
				errors.push(
					sprintf(
						/* translators: %s: day name or exception label. */
						__( '%s: every range needs a start and an end time.', 'social-chat-buttons' ),
						label
					)
				);
			} else if ( s === e ) {
				errors.push(
					sprintf(
						/* translators: %s: day name or exception label. */
						__( '%s: start and end time cannot be the same.', 'social-chat-buttons' ),
						label
					)
				);
			}
		} );
	}

	/* ---------- Icons (static, inline SVG built via DOM) ---------- */

	var ICON_PATHS = {
		live_chat: 'M21 11.5a8.4 8.4 0 0 1-12.3 7.4L3 20.5l1.6-5.2A8.4 8.4 0 1 1 21 11.5z',
		telegram: 'M21.5 3.5 2.5 11l6.5 2.5 2.5 7 3.5-4.5 5 3.5 1.5-16zM9 13.5l9.5-7',
		email: 'M3 5.5h18v13H3zM3 6.5l9 6.5 9-6.5',
		whatsapp_handoff: 'M3 21l1.5-4.6A9 9 0 1 1 7.6 19.5L3 21zM9 8.5c0 3.5 3 6.5 6.5 6.5l1-1.5-2-1-1 1a5 5 0 0 1-3-3l1-1-1-2z',
		_default: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
	};

	function icon( key ) {
		var NS = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS( NS, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'width', '24' );
		svg.setAttribute( 'height', '24' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		var path = document.createElementNS( NS, 'path' );
		path.setAttribute( 'd', ICON_PATHS[ key ] || ICON_PATHS._default );
		path.setAttribute( 'fill', 'none' );
		path.setAttribute( 'stroke', 'currentColor' );
		path.setAttribute( 'stroke-width', '1.7' );
		path.setAttribute( 'stroke-linecap', 'round' );
		path.setAttribute( 'stroke-linejoin', 'round' );
		svg.appendChild( path );
		return svg;
	}

	/* ================================================================== *
	 * 1. INBOX
	 * ================================================================== */

	function InboxApp( root ) {
		root.classList.add( 'wpscb-chat-admin', 'wpscb-inbox' );

		var state = {
			status: 'open',
			search: '',
			page: 1,
			items: [],
			total: 0,
			pages: 1,
			listLoaded: false,
			listError: '',
			selectedId: null,
			conv: null,
			messages: [],
			msgIds: {},
			lastId: 0,
			threadError: '',
			agents: null,
			drafts: {},
		};
		var baseTitle = document.title;
		var narrowMq = window.matchMedia ? window.matchMedia( '(max-width: 959px)' ) : null;

		/* ----- Skeleton ----- */
		var chipsWrap = h( 'div', { class: 'wpscb-chips', role: 'group', 'aria-label': __( 'Filter by status', 'social-chat-buttons' ) } );
		var STATUSES = [
			{ key: 'open', label: __( 'Open', 'social-chat-buttons' ) },
			{ key: 'closed', label: __( 'Closed', 'social-chat-buttons' ) },
			{ key: 'spam', label: __( 'Spam', 'social-chat-buttons' ) },
			{ key: 'all', label: __( 'All', 'social-chat-buttons' ) },
		];
		STATUSES.forEach( function ( s ) {
			chipsWrap.appendChild(
				h( 'button', {
					type: 'button',
					class: 'wpscb-chip',
					'aria-pressed': s.key === state.status ? 'true' : 'false',
					dataset: { status: s.key },
					text: s.label,
					on: {
						click: function () {
							if ( state.status === s.key ) {
								return;
							}
							state.status = s.key;
							state.page = 1;
							Array.prototype.forEach.call( chipsWrap.children, function ( c ) {
								c.setAttribute( 'aria-pressed', c.dataset.status === s.key ? 'true' : 'false' );
							} );
							loadList( true );
						},
					},
				} )
			);
		} );

		var searchId = uid( 'wpscb-inbox-search' );
		var searchInput = h( 'input', {
			type: 'search',
			id: searchId,
			class: 'wpscb-input wpscb-inbox-search',
			placeholder: __( 'Search name, email or message…', 'social-chat-buttons' ),
			autocomplete: 'off',
		} );
		searchInput.addEventListener(
			'input',
			debounce( function () {
				var v = searchInput.value.trim();
				if ( v === state.search ) {
					return;
				}
				state.search = v;
				state.page = 1;
				loadList( true );
			}, 350 )
		);

		var listEl = h( 'div', { class: 'wpscb-conv-list', 'aria-live': 'off' } );
		var pagerEl = h( 'nav', { class: 'wpscb-pager', 'aria-label': __( 'Conversations pagination', 'social-chat-buttons' ) } );
		var listPane = h(
			'section',
			{ class: 'wpscb-inbox-pane wpscb-inbox-list', 'aria-label': __( 'Conversations', 'social-chat-buttons' ) },
			h(
				'div',
				{ class: 'wpscb-inbox-list-head' },
				chipsWrap,
				h( 'label', { class: 'wpscb-sr-only', for: searchId, text: __( 'Search conversations', 'social-chat-buttons' ) } ),
				searchInput
			),
			listEl,
			pagerEl
		);

		var threadPane = h( 'section', { class: 'wpscb-inbox-pane wpscb-inbox-thread', 'aria-label': __( 'Conversation', 'social-chat-buttons' ) } );
		replaceContent( root, h( 'div', { class: 'wpscb-inbox-layout' }, listPane, threadPane ) );

		/* ----- List ----- */
		var listReq = 0;
		function loadList( showSpinner ) {
			var req = ++listReq;
			if ( showSpinner ) {
				replaceContent( listEl, spinner() );
			}
			return api( 'admin/conversations' + qs( { status: state.status, search: state.search, page: state.page } ) )
				.then( function ( res ) {
					if ( req !== listReq ) {
						return;
					}
					state.items = ( res && res.items ) || [];
					state.total = ( res && res.total ) || 0;
					state.pages = Math.max( 1, ( res && res.pages ) || 1 );
					state.listLoaded = true;
					state.listError = '';
					if ( state.page > state.pages ) {
						state.page = state.pages;
					}
					syncSelectedFromList();
					renderList();
					// Links in notification emails point to #c<id>: open that conversation once.
					var m = /^#c(\d+)$/.exec( window.location.hash || '' );
					if ( m && ! state.hashOpened ) {
						state.hashOpened = true;
						selectConversation( parseInt( m[1], 10 ) );
					}
				} )
				.catch( function ( err ) {
					if ( req !== listReq ) {
						return;
					}
					state.listError = errMsg( err );
					renderList();
				} );
		}

		function convName( c ) {
			if ( c && c.visitor_name ) {
				return c.visitor_name;
			}
			return sprintf(
				/* translators: %d: conversation ID. */
				__( 'Visitor #%d', 'social-chat-buttons' ),
				c ? c.id : 0
			);
		}

		function statusLabel( s ) {
			if ( s === 'open' ) {
				return __( 'Open', 'social-chat-buttons' );
			}
			if ( s === 'closed' ) {
				return __( 'Closed', 'social-chat-buttons' );
			}
			if ( s === 'spam' ) {
				return __( 'Spam', 'social-chat-buttons' );
			}
			return s;
		}

		function snippet( c ) {
			var lm = c.last_message;
			if ( ! lm || ! lm.text ) {
				return __( 'No messages yet', 'social-chat-buttons' );
			}
			var text = truncate( lm.text, 90 );
			if ( lm.sender === 'agent' ) {
				return sprintf(
					/* translators: %s: last message text sent by the support team. */
					__( 'Team: %s', 'social-chat-buttons' ),
					text
				);
			}
			return text;
		}

		function renderList() {
			if ( state.listError && ! state.items.length ) {
				replaceContent(
					listEl,
					notice( state.listError, 'error' ),
					button( __( 'Retry', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						onClick: function () {
							loadList( true );
						},
					} )
				);
				renderPager();
				updateTitle();
				return;
			}
			if ( ! state.items.length ) {
				var link = h( 'a', { href: ADDONS_URL, text: __( 'Add-ons page', 'social-chat-buttons' ) } );
				if ( state.search ) {
					replaceContent( listEl, emptyState( __( 'No matches', 'social-chat-buttons' ), __( 'No conversations match your search.', 'social-chat-buttons' ) ) );
				} else if ( state.status === 'open' || state.status === 'all' ) {
					replaceContent(
						listEl,
						emptyState(
							__( 'No conversations yet', 'social-chat-buttons' ),
							fmt(
								/* translators: %s: link to the Add-ons admin page. */
								__( 'No conversations yet — connect Telegram on the %s or answer here.', 'social-chat-buttons' ),
								link
							)
						)
					);
				} else {
					replaceContent( listEl, emptyState( __( 'Nothing here', 'social-chat-buttons' ), __( 'No conversations with this status.', 'social-chat-buttons' ) ) );
				}
				renderPager();
				updateTitle();
				return;
			}

			var focusedId = null;
			if ( document.activeElement && listEl.contains( document.activeElement ) && document.activeElement.dataset ) {
				focusedId = document.activeElement.dataset.convId || null;
			}
			var ul = h( 'ul', { class: 'wpscb-conv-rows', role: 'list' } );
			state.items.forEach( function ( c ) {
				var unread = c.id === state.selectedId ? 0 : parseInt( c.unread, 10 ) || 0;
				var time = ( c.last_message && c.last_message.created_at ) || c.updated_at || c.created_at;
				var metaBits = [];
				if ( c.assigned_agent && c.assigned_agent.name ) {
					metaBits.push( h( 'span', { class: 'wpscb-conv-agent', title: __( 'Assigned agent', 'social-chat-buttons' ) }, '→ ', c.assigned_agent.name ) );
				} else {
					metaBits.push( h( 'span', { class: 'wpscb-conv-agent is-none', text: __( 'Unassigned', 'social-chat-buttons' ) } ) );
				}
				if ( state.status === 'all' || c.status !== state.status ) {
					metaBits.push( pill( statusLabel( c.status ), c.status ) );
				}
				var rowBtn = h(
					'button',
					{
						type: 'button',
						class: [ 'wpscb-conv-row', unread ? 'is-unread' : '', c.id === state.selectedId ? 'is-selected' : '' ],
						'aria-current': c.id === state.selectedId ? 'true' : null,
						dataset: { convId: c.id },
						on: {
							click: function () {
								selectConversation( c.id );
							},
						},
					},
					avatar( c.visitor_name || '#', null, 'sm' ),
					h(
						'span',
						{ class: 'wpscb-conv-main' },
						h(
							'span',
							{ class: 'wpscb-conv-top' },
							h( 'span', { class: 'wpscb-conv-name', text: convName( c ) } ),
							timeEl( time, relTime( time ) )
						),
						h(
							'span',
							{ class: 'wpscb-conv-snippet' },
							unread
								? h( 'span', {
										class: 'wpscb-unread-dot',
										title: sprintf(
											/* translators: %d: number of unread messages. */
											_n( '%d unread message', '%d unread messages', unread, 'social-chat-buttons' ),
											unread
										),
								  } )
								: null,
							unread
								? h( 'span', {
										class: 'wpscb-sr-only',
										text: sprintf(
											/* translators: %d: number of unread messages. */
											_n( '%d unread message', '%d unread messages', unread, 'social-chat-buttons' ),
											unread
										),
								  } )
								: null,
							h( 'span', { class: 'wpscb-conv-snippet-text', text: snippet( c ) } )
						),
						h( 'span', { class: 'wpscb-conv-meta' }, metaBits )
					)
				);
				ul.appendChild( h( 'li', null, rowBtn ) );
			} );
			replaceContent( listEl, ul );
			if ( focusedId !== null ) {
				var again = ul.querySelector( '[data-conv-id="' + String( focusedId ).replace( /[^0-9a-z_-]/gi, '' ) + '"]' );
				if ( again ) {
					again.focus( { preventScroll: true } );
				}
			}
			renderPager();
			updateTitle();
		}

		function renderPager() {
			clear( pagerEl );
			if ( ! state.listLoaded ) {
				return;
			}
			var count = h( 'span', {
				class: 'wpscb-pager-count',
				text: sprintf(
					/* translators: %d: number of conversations. */
					_n( '%d conversation', '%d conversations', state.total, 'social-chat-buttons' ),
					state.total
				),
			} );
			pagerEl.appendChild( count );
			if ( state.pages <= 1 ) {
				return;
			}
			pagerEl.appendChild(
				h(
					'span',
					{ class: 'wpscb-pager-controls' },
					button( __( 'Previous', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						disabled: state.page <= 1,
						onClick: function () {
							state.page--;
							loadList( true );
						},
					} ),
					h( 'span', {
						class: 'wpscb-pager-pos',
						text: sprintf(
							/* translators: 1: current page number, 2: total number of pages. */
							__( 'Page %1$d of %2$d', 'social-chat-buttons' ),
							state.page,
							state.pages
						),
					} ),
					button( __( 'Next', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						disabled: state.page >= state.pages,
						onClick: function () {
							state.page++;
							loadList( true );
						},
					} )
				)
			);
		}

		function updateTitle() {
			var unread = 0;
			state.items.forEach( function ( c ) {
				if ( c.id !== state.selectedId && c.status === 'open' ) {
					unread += parseInt( c.unread, 10 ) || 0;
				}
			} );
			document.title = unread ? '(' + unread + ') ' + baseTitle : baseTitle;
		}

		/** Keep the open thread header in sync with status/assignment changes made elsewhere (e.g. Telegram). */
		function syncSelectedFromList() {
			if ( ! state.conv ) {
				return;
			}
			var row = null;
			state.items.forEach( function ( c ) {
				if ( c.id === state.conv.id ) {
					row = c;
				}
			} );
			if ( ! row ) {
				return;
			}
			var before = state.conv.status + '|' + ( state.conv.assigned_agent ? state.conv.assigned_agent.id : 0 );
			var after = row.status + '|' + ( row.assigned_agent ? row.assigned_agent.id : 0 );
			if ( before !== after ) {
				state.conv.status = row.status;
				state.conv.assigned_agent = row.assigned_agent;
				renderThreadHeader();
			}
		}

		/* ----- Thread ----- */
		var threadHeader = null;
		var messagesEl = null;
		var composer = null;
		var threadReq = 0;

		function renderThreadEmpty() {
			replaceContent(
				threadPane,
				emptyState(
					__( 'No conversation selected', 'social-chat-buttons' ),
					__( 'Select a conversation on the list to read it and reply.', 'social-chat-buttons' )
				)
			);
		}

		function selectConversation( id ) {
			if ( state.conv && state.drafts ) {
				saveDraft();
			}
			state.selectedId = id;
			state.conv = null;
			state.messages = [];
			state.msgIds = {};
			state.lastId = 0;
			state.threadError = '';
			msgPoller.stop();
			renderList();
			replaceContent( threadPane, spinner( __( 'Loading conversation…', 'social-chat-buttons' ) ) );
			if ( narrowMq && narrowMq.matches ) {
				threadPane.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
			var req = ++threadReq;
			api( 'admin/conversations/' + encodeURIComponent( id ) )
				.then( function ( res ) {
					if ( req !== threadReq ) {
						return;
					}
					state.conv = res.conversation;
					// The GET marks the conversation read on the server.
					state.items.forEach( function ( c ) {
						if ( c.id === id ) {
							c.unread = 0;
						}
					} );
					renderThread();
					addMessages( res.messages || [] );
					scrollToBottom( true );
					msgPoller.start( false );
					renderList();
				} )
				.catch( function ( err ) {
					if ( req !== threadReq ) {
						return;
					}
					replaceContent(
						threadPane,
						notice( errMsg( err ), 'error' ),
						button( __( 'Retry', 'social-chat-buttons' ), {
							variant: 'outline',
							small: true,
							onClick: function () {
								selectConversation( id );
							},
						} )
					);
				} );
		}

		function renderThread() {
			threadHeader = h( 'header', { class: 'wpscb-thread-head' } );
			messagesEl = h( 'ol', {
				class: 'wpscb-messages',
				role: 'log',
				'aria-live': 'polite',
				'aria-label': __( 'Messages', 'social-chat-buttons' ),
				tabindex: '0',
			} );
			composer = buildComposer();
			replaceContent(
				threadPane,
				h(
					'button',
					{
						type: 'button',
						class: 'wpscb-btn outline wpscb-btn-sm wpscb-thread-back',
						text: __( 'Back to list', 'social-chat-buttons' ),
						on: {
							click: function () {
								listPane.scrollIntoView( { behavior: 'smooth', block: 'start' } );
							},
						},
					}
				),
				threadHeader,
				messagesEl,
				composer.el
			);
			renderThreadHeader();
		}

		function renderThreadHeader() {
			if ( ! threadHeader || ! state.conv ) {
				return;
			}
			var c = state.conv;
			var details = h( 'dl', { class: 'wpscb-thread-details' } );
			function detail( label, value ) {
				if ( value === null || value === undefined || value === '' ) {
					return;
				}
				details.appendChild( h( 'div', null, h( 'dt', { text: label } ), h( 'dd', null, value ) ) );
			}
			if ( c.visitor_email ) {
				detail( __( 'Email', 'social-chat-buttons' ), h( 'a', { href: 'mailto:' + c.visitor_email, text: c.visitor_email } ) );
			}
			var pageUrl = safeUrl( c.page_url );
			if ( pageUrl ) {
				detail(
					__( 'Page', 'social-chat-buttons' ),
					h( 'a', { href: pageUrl, target: '_blank', rel: 'noopener noreferrer', class: 'wpscb-thread-url', title: pageUrl, text: truncate( pageUrl.replace( /^https?:\/\//, '' ), 60 ) } )
				);
			}
			detail( __( 'Language', 'social-chat-buttons' ), c.locale || '' );
			detail(
				__( 'Consent', 'social-chat-buttons' ),
				c.consent_at ? timeEl( c.consent_at, fmtDateTime( c.consent_at ) ) : __( 'Not recorded', 'social-chat-buttons' )
			);
			detail( __( 'Started', 'social-chat-buttons' ), c.created_at ? timeEl( c.created_at, fmtDateTime( c.created_at ) ) : '' );

			var badges = h( 'span', { class: 'wpscb-thread-badges' }, pill( statusLabel( c.status ), c.status ) );
			if ( c.tg_linked ) {
				badges.appendChild( pill( __( 'Telegram linked', 'social-chat-buttons' ), 'telegram' ) );
			}

			var actions = h( 'div', { class: 'wpscb-thread-actions' } );
			// Assign
			if ( state.agents && state.agents.length ) {
				var selId = uid( 'wpscb-assign' );
				var sel = h( 'select', { id: selId, class: 'wpscb-select wpscb-assign-select' } );
				var currentAgent = c.assigned_agent ? c.assigned_agent.id : 0;
				sel.appendChild( h( 'option', { value: '0', text: __( 'Unassigned', 'social-chat-buttons' ) } ) );
				state.agents.forEach( function ( a ) {
					sel.appendChild( h( 'option', { value: String( a.id ), selected: a.id === currentAgent, text: a.name } ) );
				} );
				sel.addEventListener( 'change', function () {
					updateConversation( { assigned_agent_id: parseInt( sel.value, 10 ) || 0 }, sel );
				} );
				actions.appendChild( h( 'span', { class: 'wpscb-assign' }, h( 'label', { for: selId, text: __( 'Assign', 'social-chat-buttons' ) } ), sel ) );
			}
			if ( c.status === 'open' ) {
				actions.appendChild(
					button( __( 'Close', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						onClick: function ( e ) {
							updateConversation( { status: 'closed' }, e.currentTarget );
						},
					} )
				);
			} else {
				actions.appendChild(
					button( c.status === 'spam' ? __( 'Not spam', 'social-chat-buttons' ) : __( 'Reopen', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						onClick: function ( e ) {
							updateConversation( { status: 'open' }, e.currentTarget );
						},
					} )
				);
			}
			if ( c.status !== 'spam' ) {
				actions.appendChild(
					button( __( 'Mark spam', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						className: 'wpscb-btn-danger-outline',
						onClick: function ( e ) {
							var btn = e.currentTarget;
							confirmDialog( {
								title: __( 'Mark as spam?', 'social-chat-buttons' ),
								message: __( 'The conversation moves to the Spam filter and the visitor will not be notified.', 'social-chat-buttons' ),
								confirmText: __( 'Mark spam', 'social-chat-buttons' ),
								danger: true,
							} ).then( function ( ok ) {
								if ( ok ) {
									updateConversation( { status: 'spam' }, btn );
								}
							} );
						},
					} )
				);
			}

			replaceContent(
				threadHeader,
				h(
					'div',
					{ class: 'wpscb-thread-title' },
					avatar( c.visitor_name || '#', null ),
					h( 'div', null, h( 'h2', { text: convName( c ) } ), badges )
				),
				actions,
				details
			);
		}

		function updateConversation( data, control ) {
			if ( ! state.conv ) {
				return;
			}
			var id = state.conv.id;
			if ( control ) {
				control.disabled = true;
			}
			api( 'admin/conversations/' + encodeURIComponent( id ), 'POST', data )
				.then( function ( res ) {
					if ( res && res.conversation && state.conv && state.conv.id === id ) {
						Object.assign( state.conv, res.conversation );
						state.items.forEach( function ( c ) {
							if ( c.id === id ) {
								Object.assign( c, {
									status: res.conversation.status,
									assigned_agent: res.conversation.assigned_agent,
								} );
							}
						} );
						renderThreadHeader();
						renderList();
					}
					if ( data.status ) {
						toast(
							data.status === 'closed'
								? __( 'Conversation closed.', 'social-chat-buttons' )
								: data.status === 'spam'
								? __( 'Marked as spam.', 'social-chat-buttons' )
								: __( 'Conversation reopened.', 'social-chat-buttons' )
						);
					} else {
						toast( __( 'Assignment updated.', 'social-chat-buttons' ) );
					}
					listPoller.now();
				} )
				.catch( function ( err ) {
					toast( errMsg( err ), 'error' );
					renderThreadHeader();
				} )
				.then( function () {
					if ( control && document.contains( control ) ) {
						control.disabled = false;
					}
				} );
		}

		var lastDay = '';
		function addMessages( msgs ) {
			if ( ! messagesEl ) {
				return 0;
			}
			var added = 0;
			var stick = isNearBottom();
			msgs.forEach( function ( m ) {
				if ( ! m || state.msgIds[ m.id ] ) {
					return;
				}
				state.msgIds[ m.id ] = true;
				state.messages.push( m );
				if ( m.id > state.lastId ) {
					state.lastId = m.id;
				}
				if ( state.messages.length === 1 ) {
					lastDay = '';
				}
				var dk = dayKey( m.created_at );
				if ( dk && dk !== lastDay ) {
					lastDay = dk;
					messagesEl.appendChild(
						h( 'li', { class: 'wpscb-msg-day' }, h( 'span', { text: tzFormat( m.created_at, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' } ) } ) )
					);
				}
				messagesEl.appendChild( renderMessage( m ) );
				added++;
			} );
			if ( ! state.messages.length && ! messagesEl.firstChild ) {
				messagesEl.appendChild( h( 'li', { class: 'wpscb-msg-empty', text: __( 'No messages in this conversation yet.', 'social-chat-buttons' ) } ) );
			} else if ( added ) {
				var empty = messagesEl.querySelector( '.wpscb-msg-empty' );
				if ( empty ) {
					empty.remove();
				}
			}
			if ( added && stick ) {
				scrollToBottom();
			}
			return added;
		}

		function renderMessage( m ) {
			var sender = m.sender === 'agent' || m.sender === 'system' ? m.sender : 'visitor';
			var who =
				sender === 'visitor'
					? ( state.conv && state.conv.visitor_name ) || __( 'Visitor', 'social-chat-buttons' )
					: sender === 'agent'
					? m.author || __( 'Agent', 'social-chat-buttons' )
					: '';
			return h(
				'li',
				{ class: [ 'wpscb-msg', 'is-' + sender ], dataset: { id: m.id } },
				h( 'div', { class: 'wpscb-msg-bubble', text: m.text || '' } ),
				h(
					'div',
					{ class: 'wpscb-msg-meta' },
					who ? h( 'span', { class: 'wpscb-msg-author', text: who } ) : null,
					timeEl( m.created_at, fmtTime( m.created_at ) )
				)
			);
		}

		function isNearBottom() {
			if ( ! messagesEl ) {
				return true;
			}
			return messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < 80;
		}

		function scrollToBottom() {
			if ( messagesEl ) {
				messagesEl.scrollTop = messagesEl.scrollHeight;
			}
		}

		function saveDraft() {
			if ( composer && state.conv ) {
				state.drafts[ state.conv.id ] = composer.textarea.value;
			}
		}

		function buildComposer() {
			var taId = uid( 'wpscb-reply' );
			var hintId = uid( 'wpscb-reply-hint' );
			var errorEl = h( 'div', { class: 'wpscb-field-msg is-error', role: 'alert', hidden: true } );
			var textarea = h( 'textarea', {
				id: taId,
				class: 'wpscb-textarea',
				rows: '3',
				maxlength: '2000',
				placeholder: __( 'Write a reply…', 'social-chat-buttons' ),
				'aria-describedby': hintId,
			} );
			textarea.value = ( state.conv && state.drafts[ state.conv.id ] ) || '';
			var sendBtn = button( __( 'Send', 'social-chat-buttons' ), { type: 'submit' } );
			var isMac = /Mac|iP(hone|ad|od)/.test( navigator.platform || navigator.userAgent );
			var form = h(
				'form',
				{ class: 'wpscb-composer' },
				h( 'label', { class: 'wpscb-sr-only', for: taId, text: __( 'Reply', 'social-chat-buttons' ) } ),
				textarea,
				h(
					'div',
					{ class: 'wpscb-composer-foot' },
					h( 'span', {
						id: hintId,
						class: 'wpscb-composer-hint',
						text: isMac
							? __( 'Press Cmd+Enter to send', 'social-chat-buttons' )
							: __( 'Press Ctrl+Enter to send', 'social-chat-buttons' ),
					} ),
					sendBtn
				),
				errorEl
			);
			textarea.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' && ( e.ctrlKey || e.metaKey ) ) {
					e.preventDefault();
					send();
				}
			} );
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				send();
			} );

			var sending = false;
			function send() {
				var text = textarea.value.trim();
				if ( ! text || sending || ! state.conv ) {
					return;
				}
				var id = state.conv.id;
				sending = true;
				errorEl.hidden = true;
				setBusy( sendBtn, true, __( 'Sending…', 'social-chat-buttons' ) );
				api( 'admin/conversations/' + encodeURIComponent( id ) + '/reply', 'POST', { text: text } )
					.then( function ( res ) {
						if ( ! state.conv || state.conv.id !== id ) {
							return;
						}
						textarea.value = '';
						delete state.drafts[ id ];
						if ( res && res.message ) {
							addMessages( [ res.message ] );
							scrollToBottom();
						}
						listPoller.now();
					} )
					.catch( function ( err ) {
						errorEl.textContent = errMsg( err );
						errorEl.hidden = false;
					} )
					.then( function () {
						sending = false;
						setBusy( sendBtn, false );
						textarea.focus();
					} );
			}

			return { el: form, textarea: textarea };
		}

		/* ----- Pollers ----- */
		var listPoller = createPoller( function () {
			return loadList( false );
		}, 15000 );

		var msgPoller = createPoller( function () {
			if ( ! state.conv ) {
				return null;
			}
			var id = state.conv.id;
			return api( 'admin/conversations/' + encodeURIComponent( id ) + '/messages' + qs( { after: state.lastId } ) ).then( function ( res ) {
				if ( state.conv && state.conv.id === id && res && res.messages ) {
					addMessages( res.messages );
				}
			} );
		}, 4000 );

		/* ----- Boot ----- */
		renderThreadEmpty();
		replaceContent( listEl, spinner() );
		loadList( true ).then( function () {
			listPoller.start( false );
		} );
		// The agents list needs manage_options; agents who may only answer chats simply don't get the Assign control.
		api( 'admin/agents' )
			.then( function ( res ) {
				state.agents = ( res && res.items ) || [];
				renderThreadHeader();
			} )
			.catch( function () {
				state.agents = [];
			} );
		window.addEventListener( 'beforeunload', function () {
			document.title = baseTitle;
		} );
	}

	/* ================================================================== *
	 * 2. AGENTS & SCHEDULES
	 * ================================================================== */

	function AgentsApp( root ) {
		root.classList.add( 'wpscb-chat-admin', 'wpscb-agents' );

		var state = { agents: [], loaded: false, error: '', presence: null };

		var presenceEl = h( 'section', { class: 'wpscb-presence', 'aria-label': __( 'Who’s online now', 'social-chat-buttons' ), 'aria-live': 'polite' } );
		var countEl = h( 'span', { class: 'wpscb-contact-count', text: '0' } );
		var addBtn = button( __( '+ Add agent', 'social-chat-buttons' ), {
			onClick: function () {
				openAgentModal( null );
			},
		} );
		var gridEl = h( 'div', { class: 'wpscb-agent-grid' } );
		var heatEl = h( 'section', { class: 'wpscb-settings-section wpscb-heatmap-section' } );

		replaceContent(
			root,
			presenceEl,
			h(
				'div',
				{ class: 'wpscb-header wpscb-agents-head' },
				h( 'div', { class: 'wpscb-header-heading' }, h( 'h2', { text: __( 'Agents', 'social-chat-buttons' ) } ), countEl ),
				addBtn
			),
			gridEl,
			heatEl
		);

		/* ----- Presence ----- */
		function loadPresence() {
			return api( 'admin/presence' )
				.then( function ( res ) {
					state.presence = res || { online: [], offline: [] };
					renderPresence();
				} )
				.catch( function ( err ) {
					replaceContent( presenceEl, h( 'span', { class: 'wpscb-presence-title', text: __( 'Who’s online now', 'social-chat-buttons' ) } ), notice( errMsg( err ), 'error' ) );
				} );
		}

		function renderPresence() {
			var p = state.presence || { online: [], offline: [] };
			var online = p.online || [];
			var offline = p.offline || [];
			var onlineList = h( 'ul', { class: 'wpscb-presence-list', role: 'list' } );
			if ( ! online.length ) {
				onlineList.appendChild( h( 'li', { class: 'wpscb-presence-none', text: __( 'Nobody is online right now.', 'social-chat-buttons' ) } ) );
			}
			online.forEach( function ( a ) {
				onlineList.appendChild(
					h(
						'li',
						{ class: 'wpscb-presence-chip is-online' },
						h( 'span', { class: 'wpscb-dot is-online', 'aria-hidden': 'true' } ),
						h( 'strong', { text: a.name } ),
						h( 'span', {
							class: 'wpscb-presence-when',
							text: a.until
								? sprintf(
										/* translators: %s: time when the agent goes offline. */
										__( 'until %s', 'social-chat-buttons' ),
										fmtWeekdayTime( a.until )
								  )
								: __( 'no end scheduled', 'social-chat-buttons' ),
						} )
					)
				);
			} );
			var offlineList = h( 'ul', { class: 'wpscb-presence-list', role: 'list' } );
			offline.forEach( function ( a ) {
				offlineList.appendChild(
					h(
						'li',
						{ class: 'wpscb-presence-chip is-offline' },
						h( 'span', { class: 'wpscb-dot', 'aria-hidden': 'true' } ),
						h( 'span', { text: a.name } ),
						h( 'span', {
							class: 'wpscb-presence-when',
							text: a.next_online
								? sprintf(
										/* translators: %s: day and time when the agent is next online. */
										__( 'next: %s', 'social-chat-buttons' ),
										fmtWeekdayTime( a.next_online )
								  )
								: __( 'not scheduled', 'social-chat-buttons' ),
						} )
					)
				);
			} );
			replaceContent(
				presenceEl,
				h(
					'div',
					{ class: 'wpscb-presence-group' },
					h( 'span', {
						class: 'wpscb-presence-title',
						text: sprintf(
							/* translators: %d: number of agents online right now. */
							__( 'Who’s online now (%d)', 'social-chat-buttons' ),
							online.length
						),
					} ),
					onlineList
				),
				offline.length
					? h(
							'div',
							{ class: 'wpscb-presence-group is-offline' },
							h( 'span', { class: 'wpscb-presence-title', text: __( 'Offline', 'social-chat-buttons' ) } ),
							offlineList
					  )
					: null
			);
		}

		/* ----- Agents ----- */
		function loadAgents() {
			return api( 'admin/agents' )
				.then( function ( res ) {
					state.agents = ( res && res.items ) || [];
					state.loaded = true;
					state.error = '';
					render();
				} )
				.catch( function ( err ) {
					state.error = errMsg( err );
					render();
				} );
		}

		function render() {
			countEl.textContent = String( state.agents.length );
			if ( state.error && ! state.agents.length ) {
				replaceContent( gridEl, notice( state.error, 'error' ) );
			} else if ( ! state.agents.length ) {
				replaceContent(
					gridEl,
					emptyState(
						__( 'No agents yet', 'social-chat-buttons' ),
						__( 'Add the people who answer chats, with their weekly hours. Visitors see the chat as online only while at least one active agent is scheduled.', 'social-chat-buttons' ),
						button( __( '+ Add agent', 'social-chat-buttons' ), {
							onClick: function () {
								openAgentModal( null );
							},
						} )
					)
				);
			} else {
				clear( gridEl );
				state.agents.forEach( function ( a ) {
					gridEl.appendChild( agentCard( a ) );
				} );
			}
			renderHeatmap();
		}

		function agentPayload( a ) {
			return {
				name: a.name || '',
				email: a.email || '',
				photo_id: parseInt( a.photo_id, 10 ) || 0,
				wp_user_id: parseInt( a.wp_user_id, 10 ) || 0,
				telegram_user_id: parseInt( a.telegram_user_id, 10 ) || 0,
				telegram_username: a.telegram_username || '',
				timezone: a.timezone || SITE_TZ,
				schedule: normalizeSchedule( a.schedule ),
				exceptions: Array.isArray( a.exceptions ) ? a.exceptions : [],
				departments: Array.isArray( a.departments ) ? a.departments : [],
				active: !! a.active,
				paused: !! a.paused,
			};
		}

		function replaceAgent( agent ) {
			var found = false;
			state.agents = state.agents.map( function ( x ) {
				if ( x.id === agent.id ) {
					found = true;
					return agent;
				}
				return x;
			} );
			if ( ! found ) {
				state.agents.push( agent );
			}
		}

		function toggleAgent( a, field, value, input ) {
			var payload = agentPayload( a );
			payload[ field ] = value;
			input.disabled = true;
			api( 'admin/agents/' + encodeURIComponent( a.id ), 'POST', payload )
				.then( function ( res ) {
					if ( res && res.agent ) {
						replaceAgent( res.agent );
					} else {
						a[ field ] = value;
					}
					render();
					loadPresence();
				} )
				.catch( function ( err ) {
					input.checked = ! value;
					input.disabled = false;
					toast( errMsg( err ), 'error' );
				} );
		}

		function agentCard( a ) {
			var statusText = ! a.active
				? __( 'Inactive', 'social-chat-buttons' )
				: a.paused
				? __( 'Paused', 'social-chat-buttons' )
				: a.online_now
				? __( 'Online now', 'social-chat-buttons' )
				: __( 'Offline', 'social-chat-buttons' );
			var dotCls = a.active && ! a.paused && a.online_now ? 'is-online' : a.paused || ! a.active ? 'is-paused' : '';
			var nextChange = '';
			if ( a.next_change && a.active && ! a.paused ) {
				nextChange = a.online_now
					? sprintf(
							/* translators: %s: day/time the agent goes offline. */
							__( 'Online until %s', 'social-chat-buttons' ),
							fmtWeekdayTime( a.next_change )
					  )
					: sprintf(
							/* translators: %s: day/time the agent comes online. */
							__( 'Next online %s', 'social-chat-buttons' ),
							fmtWeekdayTime( a.next_change )
					  );
			}
			var deps = Array.isArray( a.departments ) ? a.departments : [];
			var activeSw = switchControl( {
				label: __( 'Active', 'social-chat-buttons' ),
				checked: !! a.active,
				onChange: function ( v, input ) {
					toggleAgent( a, 'active', v, input );
				},
			} );
			var pausedSw = switchControl( {
				label: __( 'Paused', 'social-chat-buttons' ),
				checked: !! a.paused,
				onChange: function ( v, input ) {
					toggleAgent( a, 'paused', v, input );
				},
			} );

			return h(
				'article',
				{ class: [ 'wpscb-agent-card', ! a.active || a.paused ? 'is-muted' : '' ] },
				h(
					'div',
					{ class: 'wpscb-agent-top' },
					h(
						'span',
						{ class: 'wpscb-agent-avatar' },
						avatar( a.name, a.photo_url, 'lg' ),
						h( 'span', { class: [ 'wpscb-dot', 'wpscb-agent-dot', dotCls ], title: statusText } )
					),
					h(
						'div',
						{ class: 'wpscb-agent-id' },
						h( 'h3', { class: 'wpscb-agent-name', text: a.name } ),
						h( 'span', { class: 'wpscb-agent-status', text: statusText } ),
						nextChange ? h( 'span', { class: 'wpscb-agent-next', text: nextChange } ) : null
					),
					h(
						'div',
						{ class: 'wpscb-actions' },
						button( __( 'Edit', 'social-chat-buttons' ), {
							variant: 'outline',
							small: true,
							ariaLabel: sprintf(
								/* translators: %s: agent name. */
								__( 'Edit %s', 'social-chat-buttons' ),
								a.name
							),
							onClick: function () {
								openAgentModal( a );
							},
						} ),
						button( '×', {
							variant: 'outline',
							small: true,
							className: 'wpscb-btn-danger-outline',
							ariaLabel: sprintf(
								/* translators: %s: agent name. */
								__( 'Delete %s', 'social-chat-buttons' ),
								a.name
							),
							title: __( 'Delete', 'social-chat-buttons' ),
							onClick: function () {
								deleteAgent( a );
							},
						} )
					)
				),
				h(
					'ul',
					{ class: 'wpscb-agent-facts', role: 'list' },
					h( 'li', null, h( 'span', { class: 'wpscb-fact-label', text: __( 'Timezone', 'social-chat-buttons' ) } ), h( 'span', { text: a.timezone || SITE_TZ } ) ),
					h(
						'li',
						null,
						h( 'span', { class: 'wpscb-fact-label', text: __( 'Telegram', 'social-chat-buttons' ) } ),
						a.telegram_username
							? h( 'span', { dir: 'ltr', text: '@' + a.telegram_username } )
							: h( 'span', { class: 'wpscb-muted', text: __( 'not set', 'social-chat-buttons' ) } ),
						a.telegram_user_id ? pill( __( 'linked', 'social-chat-buttons' ), 'ok' ) : null
					)
				),
				deps.length
					? h(
							'div',
							{ class: 'wpscb-agent-deps' },
							deps.map( function ( d ) {
								return h( 'span', { class: 'wpscb-network-tag', text: d } );
							} )
					  )
					: null,
				h( 'div', { class: 'wpscb-agent-toggles' }, activeSw, pausedSw )
			);
		}

		function deleteAgent( a ) {
			confirmDialog( {
				title: __( 'Delete agent?', 'social-chat-buttons' ),
				message: sprintf(
					/* translators: %s: agent name. */
					__( '“%s” will be removed with their schedule. Past conversations are kept. This cannot be undone.', 'social-chat-buttons' ),
					a.name
				),
				confirmText: __( 'Delete', 'social-chat-buttons' ),
				danger: true,
			} ).then( function ( ok ) {
				if ( ! ok ) {
					return;
				}
				api( 'admin/agents/' + encodeURIComponent( a.id ), 'DELETE' )
					.then( function () {
						state.agents = state.agents.filter( function ( x ) {
							return x.id !== a.id;
						} );
						render();
						loadPresence();
						toast( __( 'Agent deleted.', 'social-chat-buttons' ) );
					} )
					.catch( function ( err ) {
						toast( errMsg( err ), 'error' );
					} );
			} );
		}

		/* ----- Heatmap ----- */
		function renderHeatmap() {
			var eligible = state.agents.filter( function ( a ) {
				return a.active && ! a.paused;
			} );
			var counts = computeCoverage( eligible );
			var max = 0;
			counts.forEach( function ( row ) {
				row.forEach( function ( n ) {
					max = Math.max( max, n );
				} );
			} );
			function level( n ) {
				if ( ! n ) {
					return 0;
				}
				if ( max <= 1 ) {
					return 4;
				}
				return Math.min( 4, Math.max( 1, Math.ceil( ( n / max ) * 4 ) ) );
			}

			var grid = h( 'div', { class: 'wpscb-heatmap', role: 'table', 'aria-label': __( 'Agents scheduled per hour', 'social-chat-buttons' ) } );
			var headRow = h( 'div', { class: 'wpscb-heat-row is-head', role: 'row' }, h( 'span', { class: 'wpscb-heat-day', role: 'columnheader' }, h( 'span', { class: 'wpscb-sr-only', text: __( 'Day', 'social-chat-buttons' ) } ) ) );
			for ( var hr = 0; hr < 24; hr++ ) {
				headRow.appendChild( h( 'span', { class: 'wpscb-heat-hour', role: 'columnheader', 'aria-label': ( hr < 10 ? '0' : '' ) + hr + ':00', text: hr % 3 === 0 ? String( hr ) : '' } ) );
			}
			grid.appendChild( headRow );
			DAYS.forEach( function ( d, di ) {
				var row = h( 'div', { class: 'wpscb-heat-row', role: 'row' }, h( 'span', { class: 'wpscb-heat-day', role: 'rowheader', title: dayLabel( d ), text: dayShort( d ) } ) );
				counts[ di ].forEach( function ( n, hour ) {
					var hh = ( hour < 10 ? '0' : '' ) + hour;
					var label = sprintf(
						/* translators: 1: weekday, 2: hour range such as 09:00–10:00, 3: number of agents. */
						_n( '%1$s %2$s: %3$d agent', '%1$s %2$s: %3$d agents', n, 'social-chat-buttons' ),
						dayLabel( d ),
						hh + ':00–' + ( hour === 23 ? '24' : ( hour + 1 < 10 ? '0' : '' ) + ( hour + 1 ) ) + ':00',
						n
					);
					row.appendChild( h( 'span', { class: [ 'wpscb-heat-cell', 'lvl-' + level( n ) ], role: 'cell', title: label, 'aria-label': label } ) );
				} );
				grid.appendChild( row );
			} );

			var legend = h( 'div', { class: 'wpscb-heat-legend', 'aria-hidden': 'true' }, h( 'span', { text: __( 'Fewer', 'social-chat-buttons' ) } ) );
			for ( var l = 0; l <= 4; l++ ) {
				legend.appendChild( h( 'span', { class: [ 'wpscb-heat-cell', 'lvl-' + l ] } ) );
			}
			legend.appendChild( h( 'span', { text: max ? sprintf(
				/* translators: %d: maximum number of agents scheduled at the same time. */
				__( 'More (max %d)', 'social-chat-buttons' ),
				max
			) : __( 'More', 'social-chat-buttons' ) } ) );

			replaceContent(
				heatEl,
				h( 'h2', { text: __( 'Weekly coverage', 'social-chat-buttons' ) } ),
				h( 'p', {
					class: 'wpscb-setting-description wpscb-heat-note',
					text: sprintf(
						/* translators: %s: site timezone, e.g. Asia/Tehran. */
						__( 'Approximate, site timezone (%s). Shows how many active, unpaused agents are scheduled in each hour; per-agent timezones and exceptions are ignored here.', 'social-chat-buttons' ),
						SITE_TZ
					),
				} ),
				eligible.length ? h( 'div', { class: 'wpscb-heatmap-scroll' }, grid ) : notice( __( 'No active agents with a schedule yet.', 'social-chat-buttons' ), 'info' ),
				eligible.length ? legend : null
			);
		}

		/* ----- Add / edit modal ----- */
		function openAgentModal( existing ) {
			var editing = !! existing;
			var a = editing
				? clone( existing )
				: {
						name: '',
						email: '',
						photo_id: 0,
						photo_url: '',
						wp_user_id: 0,
						telegram_user_id: 0,
						telegram_username: '',
						timezone: SITE_TZ,
						schedule: emptySchedule(),
						exceptions: [],
						departments: [],
						active: true,
						paused: false,
				  };
			a.schedule = normalizeSchedule( a.schedule );
			a.exceptions = ( Array.isArray( a.exceptions ) ? a.exceptions : [] ).map( function ( ex ) {
				return { from: ex.from || '', to: ex.to || ex.from || '', slots: normalizeRanges( ex.slots ) };
			} );

			function normalizeRanges( r ) {
				return ( Array.isArray( r ) ? r : [] ).map( function ( x ) {
					return { start: String( x.start || '' ).slice( 0, 5 ), end: String( x.end || '' ).slice( 0, 5 ) };
				} );
			}

			function field( label, control, help, opts ) {
				opts = opts || {};
				var helpId = help ? uid( 'wpscb-help' ) : null;
				if ( helpId && control.setAttribute && ! opts.noDescribe ) {
					control.setAttribute( 'aria-describedby', helpId );
				}
				return h(
					'div',
					{ class: [ 'wpscb-field', opts.className || '' ] },
					h( 'label', { for: control.id || null, text: label } ),
					control,
					help ? h( 'p', { class: 'wpscb-help', id: helpId }, help ) : null
				);
			}

			var nameIn = h( 'input', { type: 'text', id: uid( 'wpscb-a-name' ), value: a.name, required: true, autocomplete: 'off' } );
			var emailIn = h( 'input', { type: 'email', id: uid( 'wpscb-a-email' ), value: a.email || '', autocomplete: 'off' } );
			var userIn = h( 'input', { type: 'number', id: uid( 'wpscb-a-user' ), min: '0', step: '1', inputmode: 'numeric', value: a.wp_user_id ? String( a.wp_user_id ) : '' } );
			var tgUserIn = h( 'input', { type: 'text', id: uid( 'wpscb-a-tgu' ), dir: 'ltr', value: a.telegram_username ? '@' + a.telegram_username : '', placeholder: '@username', autocomplete: 'off' } );
			var tgIdIn = h( 'input', { type: 'text', id: uid( 'wpscb-a-tgid' ), dir: 'ltr', inputmode: 'numeric', pattern: '[0-9]*', value: a.telegram_user_id ? String( a.telegram_user_id ) : '', autocomplete: 'off' } );
			var tzSel = h( 'select', { id: uid( 'wpscb-a-tz' ) } );
			var tzList = TIMEZONES.slice();
			if ( a.timezone && tzList.indexOf( a.timezone ) === -1 ) {
				tzList.unshift( a.timezone );
			}
			tzList.forEach( function ( tz ) {
				tzSel.appendChild( h( 'option', { value: tz, selected: tz === ( a.timezone || SITE_TZ ), text: tz } ) );
			} );
			var depIn = h( 'input', { type: 'text', id: uid( 'wpscb-a-dep' ), value: ( a.departments || [] ).join( ', ' ), placeholder: __( 'Sales, Support', 'social-chat-buttons' ) } );

			// Photo
			var photoPreview = h( 'div', { class: 'wpscb-media-preview' } );
			var removePhotoBtn = button( __( 'Remove', 'social-chat-buttons' ), {
				variant: 'outline',
				small: true,
				onClick: function () {
					a.photo_id = 0;
					a.photo_url = '';
					renderPhoto();
				},
			} );
			function renderPhoto() {
				var src = safeUrl( a.photo_url );
				replaceContent(
					photoPreview,
					src ? h( 'img', { src: src, alt: '' } ) : h( 'div', { class: 'wpscb-media-placeholder', 'aria-hidden': 'true', text: initials( nameIn.value || a.name ) } )
				);
				removePhotoBtn.hidden = ! a.photo_id;
			}
			var pickPhotoBtn = button( __( 'Choose photo', 'social-chat-buttons' ), {
				variant: 'outline',
				small: true,
				onClick: function () {
					if ( ! window.wp || ! window.wp.media ) {
						toast( __( 'The media library is not available on this page.', 'social-chat-buttons' ), 'error' );
						return;
					}
					var frame = window.wp.media( {
						title: __( 'Select agent photo', 'social-chat-buttons' ),
						button: { text: __( 'Use this photo', 'social-chat-buttons' ) },
						library: { type: 'image' },
						multiple: false,
					} );
					frame.on( 'select', function () {
						var att = frame.state().get( 'selection' ).first().toJSON();
						a.photo_id = att.id;
						a.photo_url = ( att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url ) || att.url;
						renderPhoto();
					} );
					frame.open();
				},
			} );
			renderPhoto();

			// Schedule editor
			var scheduleEl = h( 'div', { class: 'wpscb-sched' } );
			function renderSchedule() {
				clear( scheduleEl );
				DAYS.forEach( function ( d ) {
					var ranges = a.schedule[ d ];
					scheduleEl.appendChild(
						h(
							'div',
							{ class: 'wpscb-sched-day', role: 'group', 'aria-label': dayLabel( d ) },
							h( 'span', { class: 'wpscb-sched-label', text: dayLabel( d ) } ),
							rangesEditor( ranges, renderSchedule, dayLabel( d ) ),
							h(
								'div',
								{ class: 'wpscb-sched-actions' },
								h( 'button', {
									type: 'button',
									class: 'button-link',
									text: __( '+ add range', 'social-chat-buttons' ),
									on: {
										click: function () {
											var prev = ranges[ ranges.length - 1 ];
											ranges.push( prev ? { start: prev.end, end: prev.end < '20:00' ? '20:00' : '23:59' } : { start: '09:00', end: '17:00' } );
											renderSchedule();
										},
									},
								} ),
								ranges.length
									? h( 'button', {
											type: 'button',
											class: 'button-link button-link-delete',
											text: __( 'clear day', 'social-chat-buttons' ),
											on: {
												click: function () {
													a.schedule[ d ] = [];
													renderSchedule();
												},
											},
									  } )
									: null,
								ranges.length
									? h( 'button', {
											type: 'button',
											class: 'button-link',
											text: __( 'copy to all days', 'social-chat-buttons' ),
											on: {
												click: function () {
													DAYS.forEach( function ( od ) {
														a.schedule[ od ] = clone( ranges );
													} );
													renderSchedule();
												},
											},
									  } )
									: null
							)
						)
					);
				} );
			}
			renderSchedule();

			function presetBtn( label, key ) {
				return button( label, {
					variant: 'outline',
					small: true,
					onClick: function () {
						a.schedule = PRESETS[ key ]();
						renderSchedule();
					},
				} );
			}

			// Exceptions editor
			var exceptionsEl = h( 'div', { class: 'wpscb-exceptions' } );
			function renderExceptions() {
				clear( exceptionsEl );
				if ( ! a.exceptions.length ) {
					exceptionsEl.appendChild( h( 'p', { class: 'wpscb-help', text: __( 'No exceptions. Add holidays, days off or one-off special hours here.', 'social-chat-buttons' ) } ) );
				}
				a.exceptions.forEach( function ( ex, i ) {
					var exLabel = sprintf(
						/* translators: %d: exception number. */
						__( 'Exception %d', 'social-chat-buttons' ),
						i + 1
					);
					var fromId = uid( 'wpscb-ex-from' );
					var toId = uid( 'wpscb-ex-to' );
					var fromIn = h( 'input', {
						type: 'date',
						id: fromId,
						value: ex.from,
						required: true,
						on: {
							input: function () {
								ex.from = fromIn.value;
								if ( ! ex.to || ex.to < ex.from ) {
									ex.to = ex.from;
									toIn.value = ex.from;
								}
							},
						},
					} );
					var toIn = h( 'input', {
						type: 'date',
						id: toId,
						value: ex.to,
						on: {
							input: function () {
								ex.to = toIn.value;
							},
						},
					} );
					var offSw = h( 'input', {
						type: 'checkbox',
						checked: ! ex.slots.length,
						on: {
							change: function () {
								ex.slots = offSw.checked ? [] : [ { start: '09:00', end: '13:00' } ];
								renderExceptions();
							},
						},
					} );
					exceptionsEl.appendChild(
						h(
							'div',
							{ class: 'wpscb-exception', role: 'group', 'aria-label': exLabel },
							h(
								'div',
								{ class: 'wpscb-exception-dates' },
								h( 'label', { for: fromId, text: __( 'From', 'social-chat-buttons' ) } ),
								fromIn,
								h( 'label', { for: toId, text: __( 'To', 'social-chat-buttons' ) } ),
								toIn,
								h( 'label', { class: 'wpscb-check' }, offSw, h( 'span', { text: __( 'Day off', 'social-chat-buttons' ) } ) ),
								h( 'button', {
									type: 'button',
									class: 'wpscb-icon-btn',
									'aria-label': sprintf(
										/* translators: %s: exception label, e.g. "Exception 2". */
										__( 'Remove %s', 'social-chat-buttons' ),
										exLabel
									),
									title: __( 'Remove exception', 'social-chat-buttons' ),
									text: '×',
									on: {
										click: function () {
											a.exceptions.splice( i, 1 );
											renderExceptions();
										},
									},
								} )
							),
							ex.slots.length
								? h(
										'div',
										{ class: 'wpscb-exception-slots' },
										h( 'span', { class: 'wpscb-help', text: __( 'Custom hours on these dates:', 'social-chat-buttons' ) } ),
										rangesEditor( ex.slots, renderExceptions, exLabel ),
										h( 'button', {
											type: 'button',
											class: 'button-link',
											text: __( '+ add range', 'social-chat-buttons' ),
											on: {
												click: function () {
													ex.slots.push( { start: '14:00', end: '18:00' } );
													renderExceptions();
												},
											},
										} )
								  )
								: null
						)
					);
				} );
			}
			renderExceptions();
			var addExBtn = button( __( '+ Add exception', 'social-chat-buttons' ), {
				variant: 'outline',
				small: true,
				onClick: function () {
					var today = new Date();
					var iso = today.getFullYear() + '-' + String( today.getMonth() + 1 ).padStart( 2, '0' ) + '-' + String( today.getDate() ).padStart( 2, '0' );
					a.exceptions.push( { from: iso, to: iso, slots: [] } );
					renderExceptions();
				},
			} );

			var errorBox = h( 'div', { class: 'wpscb-chat-notice is-error', role: 'alert', hidden: true } );
			var saveBtn = button( editing ? __( 'Save changes', 'social-chat-buttons' ) : __( 'Add agent', 'social-chat-buttons' ), {
				onClick: function () {
					save();
				},
			} );
			var cancelBtn = button( __( 'Cancel', 'social-chat-buttons' ), {
				variant: 'outline',
				onClick: function () {
					modal.close();
				},
			} );

			var body = [
				errorBox,
				h(
					'div',
					{ class: 'wpscb-form-grid' },
					field( __( 'Name', 'social-chat-buttons' ), nameIn ),
					field( __( 'Email', 'social-chat-buttons' ), emailIn, __( 'Optional. Used for notifications.', 'social-chat-buttons' ) )
				),
				h(
					'div',
					{ class: 'wpscb-field' },
					h( 'span', { class: 'wpscb-label', text: __( 'Photo', 'social-chat-buttons' ) } ),
					h( 'div', { class: 'wpscb-photo-row' }, photoPreview, pickPhotoBtn, removePhotoBtn ),
					h( 'p', { class: 'wpscb-help', text: __( 'Shown to visitors in the chat header while this agent is online.', 'social-chat-buttons' ) } )
				),
				h(
					'div',
					{ class: 'wpscb-form-grid' },
					field( __( 'Telegram username', 'social-chat-buttons' ), tgUserIn, __( 'Used to @mention the agent in the Telegram support chat.', 'social-chat-buttons' ) ),
					field(
						__( 'Telegram user ID', 'social-chat-buttons' ),
						tgIdIn,
						__( 'Optional. The bot fills this in automatically when this person writes in the support chat, so you can usually leave it empty.', 'social-chat-buttons' )
					)
				),
				h(
					'div',
					{ class: 'wpscb-form-grid' },
					field( __( 'Timezone', 'social-chat-buttons' ), tzSel, __( 'The weekly schedule below is in this timezone.', 'social-chat-buttons' ) ),
					field( __( 'Linked WordPress user ID', 'social-chat-buttons' ), userIn, __( 'Optional. Lets this user answer from the Inbox as this agent.', 'social-chat-buttons' ) )
				),
				field( __( 'Departments', 'social-chat-buttons' ), depIn, __( 'Comma-separated, e.g. Sales, Support.', 'social-chat-buttons' ) ),
				h(
					'fieldset',
					{ class: 'wpscb-fieldset' },
					h( 'legend', { text: __( 'Weekly schedule', 'social-chat-buttons' ) } ),
					h(
						'div',
						{ class: 'wpscb-presets' },
						h( 'span', { class: 'wpscb-help', text: __( 'Quick presets:', 'social-chat-buttons' ) } ),
						presetBtn( __( '24/7', 'social-chat-buttons' ), 'always' ),
						presetBtn( __( 'Mon–Fri 9–17', 'social-chat-buttons' ), 'monfri' ),
						presetBtn( __( 'Sat–Wed 9–17 (Iran)', 'social-chat-buttons' ), 'satwed' )
					),
					scheduleEl,
					h( 'p', { class: 'wpscb-help', text: __( 'A range that ends before it starts (e.g. 22:00–02:00) continues past midnight.', 'social-chat-buttons' ) } )
				),
				h( 'fieldset', { class: 'wpscb-fieldset' }, h( 'legend', { text: __( 'Exceptions', 'social-chat-buttons' ) } ), exceptionsEl, addExBtn ),
			];

			var modal = openModal( {
				title: editing ? __( 'Edit agent', 'social-chat-buttons' ) : __( 'Add agent', 'social-chat-buttons' ),
				body: body,
				footer: [ cancelBtn, saveBtn ],
				wide: true,
				initialFocus: nameIn,
			} );

			function showErrors( list ) {
				clear( errorBox );
				if ( ! list.length ) {
					errorBox.hidden = true;
					return;
				}
				if ( list.length === 1 ) {
					errorBox.textContent = list[ 0 ];
				} else {
					var ul = h( 'ul' );
					list.forEach( function ( e ) {
						ul.appendChild( h( 'li', { text: e } ) );
					} );
					errorBox.appendChild( ul );
				}
				errorBox.hidden = false;
				errorBox.scrollIntoView( { block: 'nearest' } );
			}

			function save() {
				var errors = [];
				[ nameIn, emailIn, userIn, tgIdIn ].forEach( function ( el ) {
					el.removeAttribute( 'aria-invalid' );
				} );
				a.name = nameIn.value.trim();
				a.email = emailIn.value.trim();
				a.wp_user_id = userIn.value.trim();
				a.telegram_username = tgUserIn.value.trim().replace( /^@+/, '' );
				a.telegram_user_id = tgIdIn.value.trim();
				a.timezone = tzSel.value;
				var seen = {};
				a.departments = depIn.value
					.split( ',' )
					.map( function ( s ) {
						return s.trim();
					} )
					.filter( function ( s ) {
						var k = s.toLowerCase();
						if ( ! s || seen[ k ] ) {
							return false;
						}
						seen[ k ] = true;
						return true;
					} );

				if ( ! a.name ) {
					errors.push( __( 'Please enter a name.', 'social-chat-buttons' ) );
					nameIn.setAttribute( 'aria-invalid', 'true' );
				}
				if ( a.email && ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( a.email ) ) {
					errors.push( __( 'Please enter a valid email address.', 'social-chat-buttons' ) );
					emailIn.setAttribute( 'aria-invalid', 'true' );
				}
				if ( a.wp_user_id && ! /^\d+$/.test( a.wp_user_id ) ) {
					errors.push( __( 'The WordPress user ID must be a number.', 'social-chat-buttons' ) );
					userIn.setAttribute( 'aria-invalid', 'true' );
				}
				if ( a.telegram_user_id && ! /^\d+$/.test( a.telegram_user_id ) ) {
					errors.push( __( 'The Telegram user ID must contain digits only.', 'social-chat-buttons' ) );
					tgIdIn.setAttribute( 'aria-invalid', 'true' );
				}
				if ( a.telegram_username && ! /^[A-Za-z0-9_]{4,32}$/.test( a.telegram_username ) ) {
					errors.push( __( 'Telegram usernames contain only letters, digits and underscores.', 'social-chat-buttons' ) );
				}
				DAYS.forEach( function ( d ) {
					validateRanges( a.schedule[ d ], dayLabel( d ), errors );
				} );
				a.exceptions.forEach( function ( ex, i ) {
					var label = sprintf(
						/* translators: %d: exception number. */
						__( 'Exception %d', 'social-chat-buttons' ),
						i + 1
					);
					if ( ! ex.from ) {
						errors.push(
							sprintf(
								/* translators: %s: exception label. */
								__( '%s: choose a start date.', 'social-chat-buttons' ),
								label
							)
						);
					}
					if ( ! ex.to ) {
						ex.to = ex.from;
					}
					if ( ex.from && ex.to < ex.from ) {
						errors.push(
							sprintf(
								/* translators: %s: exception label. */
								__( '%s: the end date is before the start date.', 'social-chat-buttons' ),
								label
							)
						);
					}
					validateRanges( ex.slots, label, errors );
				} );
				showErrors( errors );
				if ( errors.length ) {
					return;
				}

				var payload = agentPayload( a );
				setBusy( saveBtn, true, __( 'Saving…', 'social-chat-buttons' ) );
				api( editing ? 'admin/agents/' + encodeURIComponent( existing.id ) : 'admin/agents', 'POST', payload )
					.then( function ( res ) {
						if ( res && res.agent ) {
							replaceAgent( res.agent );
							render();
						} else {
							loadAgents();
						}
						loadPresence();
						modal.close();
						toast( editing ? __( 'Agent updated.', 'social-chat-buttons' ) : __( 'Agent added.', 'social-chat-buttons' ) );
					} )
					.catch( function ( err ) {
						var list = [ errMsg( err ) ];
						if ( err && err.data && err.data.params ) {
							Object.keys( err.data.params ).forEach( function ( k ) {
								list.push( k + ': ' + err.data.params[ k ] );
							} );
						}
						showErrors( list );
						setBusy( saveBtn, false );
					} );
			}
		}

		/* ----- Boot ----- */
		replaceContent( presenceEl, spinner() );
		replaceContent( gridEl, spinner() );
		loadAgents();
		createPoller( loadPresence, 60000 ).start( true );
	}

	/* ================================================================== *
	 * 3. ADD-ONS
	 * ================================================================== */

	function AddonsApp( root ) {
		root.classList.add( 'wpscb-chat-admin', 'wpscb-addons' );

		var TAB_ALIASES = {
			modules: 'addons',
			addons: 'addons',
			chat: 'chat',
			live_chat: 'chat',
			settings: 'chat',
			chat_settings: 'chat',
			whatsapp: 'chat',
			whatsapp_handoff: 'chat',
			telegram: 'telegram',
			email: 'email',
		};

		var state = { modules: [], modulesLoaded: false };
		var sections = {};
		var moduleListeners = [];

		var hashTab = String( window.location.hash || '' ).replace( /^#/, '' );
		var tabs = buildTabs(
			[
				{ key: 'addons', label: __( 'Add-ons', 'social-chat-buttons' ) },
				{ key: 'chat', label: __( 'Live chat settings', 'social-chat-buttons' ) },
				{ key: 'telegram', label: __( 'Telegram', 'social-chat-buttons' ) },
				{ key: 'email', label: __( 'Email', 'social-chat-buttons' ) },
			],
			TAB_ALIASES[ hashTab ] || 'addons',
			function ( key, prev, user ) {
				if ( user && window.history && window.history.replaceState ) {
					window.history.replaceState( null, '', '#' + key );
				}
				onTab( key );
			}
		);
		replaceContent( root, tabs.el );

		function onTab( key ) {
			if ( ! sections[ key ] ) {
				sections[ key ] = { addons: ModulesTab, chat: ChatSettingsTab, telegram: TelegramTab, email: EmailTab }[ key ]( tabs.panels[ key ] );
			}
			Object.keys( sections ).forEach( function ( k ) {
				if ( sections[ k ].onShow && k === key ) {
					sections[ k ].onShow();
				}
				if ( sections[ k ].onHide && k !== key ) {
					sections[ k ].onHide();
				}
			} );
		}
		onTab( tabs.current() );

		function goTab( key ) {
			tabs.select( TAB_ALIASES[ key ] || key, true );
			var panel = tabs.panels[ TAB_ALIASES[ key ] || key ];
			if ( panel ) {
				panel.focus( { preventScroll: true } );
			}
		}

		function findModule( key ) {
			for ( var i = 0; i < state.modules.length; i++ ) {
				if ( state.modules[ i ].key === key ) {
					return state.modules[ i ];
				}
			}
			return null;
		}

		function loadModules() {
			return api( 'admin/modules' ).then( function ( res ) {
				state.modules = ( res && res.items ) || [];
				state.modulesLoaded = true;
				moduleListeners.forEach( function ( fn ) {
					fn();
				} );
			} );
		}

		/** Small inline notice when a channel's module is switched off. */
		function moduleOffNotice( key, container ) {
			function update() {
				clear( container );
				var m = findModule( key );
				if ( m && ! m.enabled ) {
					container.appendChild(
						h(
							'div',
							{ class: 'wpscb-chat-notice is-warning' },
							fmt(
								/* translators: 1: add-on name, 2: "Add-ons tab" link. */
								__( 'The %1$s add-on is turned off. Turn it on in the %2$s to use it.', 'social-chat-buttons' ),
								h( 'strong', { text: m.name } ),
								h( 'a', { href: '#addons', text: __( 'Add-ons tab', 'social-chat-buttons' ) } )
							)
						)
					);
					var link = container.querySelector( 'a[href="#addons"]' );
					link.addEventListener( 'click', function ( e ) {
						e.preventDefault();
						goTab( 'addons' );
					} );
				}
			}
			moduleListeners.push( update );
			update();
		}

		/* ---------------- Add-ons tab ---------------- */
		function ModulesTab( panel ) {
			var grid = h( 'div', { class: 'wpscb-module-grid' } );
			append(
				panel,
				h(
					'div',
					{ class: 'wpscb-chat-notice is-info wpscb-free-note' },
					__( 'All add-ons are free and ship inside the plugin — nothing is downloaded from external servers.', 'social-chat-buttons' )
				),
				grid
			);

			function statusVariant( s ) {
				return { ok: 'ok', error: 'error', not_configured: 'warning', disabled: 'muted' }[ s ] || 'muted';
			}

			function statusDefault( s ) {
				if ( s === 'ok' ) {
					return __( 'Working', 'social-chat-buttons' );
				}
				if ( s === 'error' ) {
					return __( 'Error', 'social-chat-buttons' );
				}
				if ( s === 'not_configured' ) {
					return __( 'Not configured', 'social-chat-buttons' );
				}
				return __( 'Off', 'social-chat-buttons' );
			}

			function render() {
				if ( ! state.modules.length ) {
					replaceContent( grid, emptyState( __( 'No add-ons found', 'social-chat-buttons' ), null ) );
					return;
				}
				clear( grid );
				state.modules.forEach( function ( m ) {
					var missing = ( m.requires || [] )
						.map( findModule )
						.filter( function ( r ) {
							return r && ! r.enabled;
						} );
					var reqId = missing.length ? uid( 'wpscb-req' ) : null;
					var sw = switchControl( {
						label: m.enabled ? __( 'On', 'social-chat-buttons' ) : __( 'Off', 'social-chat-buttons' ),
						checked: !! m.enabled,
						disabled: missing.length > 0 && ! m.enabled,
						describedBy: reqId,
						onChange: function ( v, input ) {
							input.disabled = true;
							api( 'admin/modules/' + encodeURIComponent( m.key ), 'POST', { enabled: v } )
								.then( function () {
									toast(
										v
											? sprintf(
													/* translators: %s: add-on name. */
													__( '%s turned on.', 'social-chat-buttons' ),
													m.name
											  )
											: sprintf(
													/* translators: %s: add-on name. */
													__( '%s turned off.', 'social-chat-buttons' ),
													m.name
											  )
									);
									// Dependants may change status too, so reload the whole list.
									return loadModules();
								} )
								.catch( function ( err ) {
									input.checked = ! v;
									input.disabled = false;
									toast( errMsg( err ), 'error' );
								} );
						},
					} );
					sw.input.setAttribute(
						'aria-label',
						sprintf(
							/* translators: %s: add-on name. */
							__( 'Enable %s', 'social-chat-buttons' ),
							m.name
						)
					);
					var settingsTab = m.settings_tab ? TAB_ALIASES[ m.settings_tab ] || ( tabs.panels[ m.settings_tab ] ? m.settings_tab : '' ) : '';
					grid.appendChild(
						h(
							'article',
							{ class: [ 'wpscb-module-card', m.enabled ? 'is-enabled' : '' ] },
							h(
								'div',
								{ class: 'wpscb-module-top' },
								h( 'span', { class: 'wpscb-module-icon' }, icon( m.key ) ),
								h( 'h3', { class: 'wpscb-module-name', text: m.name } ),
								pill( m.status_text || statusDefault( m.status ), statusVariant( m.status ) )
							),
							h( 'p', { class: 'wpscb-module-desc', text: m.description || '' } ),
							missing.length
								? h( 'p', {
										class: 'wpscb-module-req',
										id: reqId,
										text: sprintf(
											/* translators: %s: name(s) of the required add-on(s), e.g. "Live Chat". */
											__( 'Requires %s', 'social-chat-buttons' ),
											missing
												.map( function ( r ) {
													return r.name;
												} )
												.join( ', ' )
										),
								  } )
								: null,
							h(
								'div',
								{ class: 'wpscb-module-foot' },
								sw,
								settingsTab
									? button( __( 'Configure', 'social-chat-buttons' ), {
											variant: 'outline',
											small: true,
											ariaLabel: sprintf(
												/* translators: %s: add-on name. */
												__( 'Configure %s', 'social-chat-buttons' ),
												m.name
											),
											onClick: function () {
												goTab( settingsTab );
											},
									  } )
									: null
							)
						)
					);
				} );
			}

			moduleListeners.push( render );
			replaceContent( grid, spinner() );
			loadModules().catch( function ( err ) {
				replaceContent(
					grid,
					notice( errMsg( err ), 'error' ),
					button( __( 'Retry', 'social-chat-buttons' ), {
						variant: 'outline',
						small: true,
						onClick: function () {
							replaceContent( grid, spinner() );
							loadModules().catch( function ( e ) {
								replaceContent( grid, notice( errMsg( e ), 'error' ) );
							} );
						},
					} )
				);
			} );
			return {};
		}

		/* ---------------- Live chat settings tab ---------------- */
		function ChatSettingsTab( panel ) {
			var form = h( 'form', { class: 'wpscb-chat-settings-form', novalidate: true } );
			var topError = h( 'div', { class: 'wpscb-chat-notice is-error', role: 'alert', hidden: true } );
			var noticeWrap = h( 'div' );
			append( panel, noticeWrap, topError, form );
			moduleOffNotice( 'live_chat', noticeWrap );

			var controls = {};
			var fieldErrors = {};

			function row( key, label, control, desc, opts ) {
				opts = opts || {};
				var descId = desc ? uid( 'wpscb-desc' ) : null;
				var errEl = h( 'p', { class: 'wpscb-field-msg is-error', id: uid( 'wpscb-err' ), hidden: true } );
				fieldErrors[ key ] = errEl;
				if ( control.id === undefined || control.id === '' ) {
					control.id = uid( 'wpscb-set' );
				}
				var focusTarget = control.matches && control.matches( 'input,textarea,select' ) ? control : null;
				if ( focusTarget ) {
					focusTarget.setAttribute( 'aria-describedby', [ descId, errEl.id ].filter( Boolean ).join( ' ' ) );
				}
				return h(
					'div',
					{ class: [ 'wpscb-setting-row', opts.stacked ? 'is-stacked' : '', opts.className || '' ], dataset: { key: key } },
					h(
						'div',
						{ class: 'wpscb-setting-text' },
						focusTarget ? h( 'label', { for: control.id, text: label } ) : h( 'span', { class: 'wpscb-setting-label', id: opts.labelId || null, text: label } ),
						desc ? h( 'p', { class: 'wpscb-setting-description', id: descId }, desc ) : null
					),
					h( 'div', { class: 'wpscb-setting-control' }, control, errEl )
				);
			}

			function textInput( key, type, attrs ) {
				var el = h( 'input', Object.assign( { type: type || 'text', class: 'wpscb-input', id: uid( 'wpscb-' + key ) }, attrs || {} ) );
				controls[ key ] = { get: function () { return el.value.trim(); }, set: function ( v ) { el.value = v === null || v === undefined ? '' : String( v ); }, el: el };
				return el;
			}

			function textArea( key, attrs ) {
				var el = h( 'textarea', Object.assign( { class: 'wpscb-textarea', rows: '2', id: uid( 'wpscb-' + key ) }, attrs || {} ) );
				controls[ key ] = { get: function () { return el.value.trim(); }, set: function ( v ) { el.value = v || ''; }, el: el };
				return el;
			}

			function numberInput( key, min, max ) {
				var el = h( 'input', { type: 'number', class: 'wpscb-input wpscb-input-num', min: String( min ), max: max ? String( max ) : null, step: '1', id: uid( 'wpscb-' + key ) } );
				controls[ key ] = { get: function () { return parseInt( el.value, 10 ) || 0; }, set: function ( v ) { el.value = v === null || v === undefined ? '' : String( v ); }, el: el };
				return el;
			}

			function radios( key, options, onChange ) {
				var g = radioGroup( uid( 'wpscb-' + key ), options, options[ 0 ].value, onChange );
				controls[ key ] = {
					get: function () {
						return g.getValue();
					},
					set: function ( v ) {
						Array.prototype.forEach.call( g.querySelectorAll( 'input' ), function ( i ) {
							i.checked = i.value === v;
						} );
					},
					el: g,
				};
				return g;
			}

			function toggle( key, label ) {
				var sw = switchControl( { label: label } );
				controls[ key ] = { get: function () { return !! sw.input.checked; }, set: function ( v ) { sw.input.checked = !! v; }, el: sw.input };
				return sw;
			}

			var waRow;
			function syncConditional() {
				if ( waRow ) {
					waRow.hidden = controls.fallback_channel.get() !== 'whatsapp';
				}
			}

			var prechatLabelId = uid( 'wpscb-lbl' );
			var routingLabelId = uid( 'wpscb-lbl' );
			var fallbackLabelId = uid( 'wpscb-lbl' );

			var secTexts = h(
				'section',
				{ class: 'wpscb-settings-section' },
				h( 'h2', { text: __( 'Chat window texts', 'social-chat-buttons' ) } ),
				row( 'header_title', __( 'Header title', 'social-chat-buttons' ), textInput( 'header_title' ), __( 'Shown at the top of the chat window.', 'social-chat-buttons' ) ),
				row( 'greeting', __( 'Greeting', 'social-chat-buttons' ), textArea( 'greeting' ), __( 'First message visitors see when they open the chat.', 'social-chat-buttons' ), { stacked: true } ),
				row( 'reply_time_text', __( 'Typical reply time', 'social-chat-buttons' ), textInput( 'reply_time_text', 'text', { placeholder: __( 'We usually reply within a few minutes', 'social-chat-buttons' ) } ), __( 'Shown under the header while agents are online.', 'social-chat-buttons' ) ),
				row( 'away_text', __( 'No-reply message', 'social-chat-buttons' ), textArea( 'away_text' ), __( 'Shown when nobody has replied within the timeout below.', 'social-chat-buttons' ), { stacked: true } ),
				row( 'offline_text', __( 'Offline message', 'social-chat-buttons' ), textArea( 'offline_text' ), __( 'Shown when no agent is scheduled right now; visitors can leave a message.', 'social-chat-buttons' ), { stacked: true } ),
				row( 'timeout_minutes', __( 'No-reply timeout (minutes)', 'social-chat-buttons' ), numberInput( 'timeout_minutes', 0, 120 ), __( 'After this many minutes without an answer the visitor sees the no-reply message and the fallback option, and the team gets a reminder. 0 turns this off.', 'social-chat-buttons' ) )
			);

			var secForm = h(
				'section',
				{ class: 'wpscb-settings-section' },
				h( 'h2', { text: __( 'Visitor details & privacy', 'social-chat-buttons' ) } ),
				row(
					'prechat_form',
					__( 'Ask for name and email first', 'social-chat-buttons' ),
					radios( 'prechat_form', [
						{ value: 'off', label: __( 'Off', 'social-chat-buttons' ) },
						{ value: 'optional', label: __( 'Optional', 'social-chat-buttons' ) },
						{ value: 'required', label: __( 'Required', 'social-chat-buttons' ) },
					] ),
					__( 'A short form shown before the first message.', 'social-chat-buttons' ),
					{ labelId: prechatLabelId }
				),
				row( 'require_email_offline', __( 'Require email when offline', 'social-chat-buttons' ), toggle( 'require_email_offline', __( 'Ask for an email so you can answer later', 'social-chat-buttons' ) ), null ),
				row( 'consent_text', __( 'Consent text', 'social-chat-buttons' ), textArea( 'consent_text' ), __( 'Visitors must accept this before their first message. Leave empty to skip the consent checkbox.', 'social-chat-buttons' ), { stacked: true } ),
				row( 'privacy_url', __( 'Privacy policy URL', 'social-chat-buttons' ), textInput( 'privacy_url', 'url', { placeholder: 'https://', dir: 'ltr' } ), __( 'Linked next to the consent text.', 'social-chat-buttons' ) ),
				row( 'retention_days', __( 'Keep conversations for (days)', 'social-chat-buttons' ), numberInput( 'retention_days', 0 ), __( 'Older conversations are deleted automatically every day. 0 keeps them forever.', 'social-chat-buttons' ) )
			);

			var waInput = textInput( 'fallback_whatsapp', 'text', { inputmode: 'tel', dir: 'ltr', placeholder: '989121234567' } );
			waRow = row( 'fallback_whatsapp', __( 'WhatsApp number', 'social-chat-buttons' ), waInput, __( 'International format, digits only (country code first, no + or spaces).', 'social-chat-buttons' ) );

			var secRouting = h(
				'section',
				{ class: 'wpscb-settings-section' },
				h( 'h2', { text: __( 'Routing & fallback', 'social-chat-buttons' ) } ),
				row(
					'routing',
					__( 'Routing', 'social-chat-buttons' ),
					radios( 'routing', [
						{ value: 'broadcast', label: __( 'Broadcast — first to claim', 'social-chat-buttons' ) },
						{ value: 'round_robin', label: __( 'Round robin', 'social-chat-buttons' ) },
					] ),
					__( 'Broadcast notifies every online agent and the first one to claim gets the chat. Round robin assigns new chats to online agents in turn.', 'social-chat-buttons' ),
					{ labelId: routingLabelId }
				),
				row(
					'fallback_channel',
					__( 'Fallback when nobody answers', 'social-chat-buttons' ),
					radios(
						'fallback_channel',
						[
							{ value: 'none', label: __( 'None', 'social-chat-buttons' ) },
							{ value: 'whatsapp', label: __( 'Continue on WhatsApp', 'social-chat-buttons' ) },
							{ value: 'email', label: __( 'Leave an email', 'social-chat-buttons' ) },
						],
						syncConditional
					),
					__( 'Offered when no agent is online or nobody replied in time.', 'social-chat-buttons' ),
					{ labelId: fallbackLabelId }
				),
				waRow
			);

			var secNotify = h(
				'section',
				{ class: 'wpscb-settings-section' },
				h( 'h2', { text: __( 'Notifications', 'social-chat-buttons' ) } ),
				row( 'notify_email', __( 'Notification email', 'social-chat-buttons' ), textInput( 'notify_email', 'email', { dir: 'ltr' } ), __( 'New conversations and offline messages are emailed here. Leave empty to use the site admin email.', 'social-chat-buttons' ) )
			);

			// Group labels for radio groups.
			controls.prechat_form.el.setAttribute( 'aria-labelledby', prechatLabelId );
			controls.routing.el.setAttribute( 'aria-labelledby', routingLabelId );
			controls.fallback_channel.el.setAttribute( 'aria-labelledby', fallbackLabelId );

			var savedEl = h( 'span', { class: 'wpscb-settings-save-indicator', role: 'status', hidden: true }, h( 'span', { class: 'dashicons dashicons-yes', 'aria-hidden': 'true' } ), __( 'Saved', 'social-chat-buttons' ) );
			var saveBtn = button( __( 'Save settings', 'social-chat-buttons' ), { type: 'submit' } );
			var bar = h( 'div', { class: 'wpscb-save-bar' }, saveBtn, savedEl );

			append( form, secTexts, secForm, secRouting, secNotify, bar );
			form.hidden = true;
			var loading = spinner();
			panel.appendChild( loading );

			function fill( s ) {
				Object.keys( controls ).forEach( function ( k ) {
					if ( Object.prototype.hasOwnProperty.call( s, k ) ) {
						controls[ k ].set( s[ k ] );
					}
				} );
				syncConditional();
			}

			function clearErrors() {
				topError.hidden = true;
				Object.keys( fieldErrors ).forEach( function ( k ) {
					fieldErrors[ k ].hidden = true;
					if ( controls[ k ] && controls[ k ].el.removeAttribute ) {
						controls[ k ].el.removeAttribute( 'aria-invalid' );
					}
				} );
			}

			function fieldError( key, msg ) {
				if ( fieldErrors[ key ] ) {
					fieldErrors[ key ].textContent = msg;
					fieldErrors[ key ].hidden = false;
					if ( controls[ key ] && controls[ key ].el.setAttribute ) {
						controls[ key ].el.setAttribute( 'aria-invalid', 'true' );
					}
					return true;
				}
				return false;
			}

			var savedTimer = null;
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				clearErrors();
				var data = {};
				Object.keys( controls ).forEach( function ( k ) {
					data[ k ] = controls[ k ].get();
				} );
				data.fallback_whatsapp = String( data.fallback_whatsapp || '' ).replace( /\D+/g, '' );
				controls.fallback_whatsapp.set( data.fallback_whatsapp );

				var bad = false;
				if ( data.fallback_channel === 'whatsapp' && data.fallback_whatsapp.length < 7 ) {
					bad = fieldError( 'fallback_whatsapp', __( 'Enter the WhatsApp number in international format.', 'social-chat-buttons' ) ) || bad;
				}
				if ( data.notify_email && ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( data.notify_email ) ) {
					bad = fieldError( 'notify_email', __( 'Please enter a valid email address.', 'social-chat-buttons' ) ) || bad;
				}
				if ( data.privacy_url && ! /^https?:\/\//i.test( data.privacy_url ) ) {
					bad = fieldError( 'privacy_url', __( 'The URL must start with http:// or https://.', 'social-chat-buttons' ) ) || bad;
				}
				if ( data.timeout_minutes < 0 || data.timeout_minutes > 120 ) {
					bad = fieldError( 'timeout_minutes', __( 'Enter a number of minutes between 0 and 120.', 'social-chat-buttons' ) ) || bad;
				}
				if ( bad ) {
					var first = form.querySelector( '[aria-invalid="true"]' );
					if ( first ) {
						first.focus();
					}
					return;
				}

				setBusy( saveBtn, true, __( 'Saving…', 'social-chat-buttons' ) );
				api( 'admin/settings/chat', 'POST', data )
					.then( function ( res ) {
						if ( res && typeof res === 'object' ) {
							fill( res.settings || res );
						}
						savedEl.hidden = false;
						clearTimeout( savedTimer );
						savedTimer = setTimeout( function () {
							savedEl.hidden = true;
						}, 3000 );
					} )
					.catch( function ( err ) {
						var shown = false;
						var params = err && err.data && err.data.params;
						if ( params && typeof params === 'object' ) {
							Object.keys( params ).forEach( function ( k ) {
								shown = fieldError( k, String( params[ k ] ) ) || shown;
							} );
						}
						if ( err && err.data && err.data.field ) {
							shown = fieldError( err.data.field, errMsg( err ) ) || shown;
						}
						if ( ! shown || ! params ) {
							topError.textContent = errMsg( err );
							topError.hidden = false;
							topError.scrollIntoView( { block: 'nearest' } );
						}
					} )
					.then( function () {
						setBusy( saveBtn, false );
					} );
			} );

			api( 'admin/settings/chat' )
				.then( function ( s ) {
					fill( ( s && s.settings ) || s || {} );
					loading.remove();
					form.hidden = false;
				} )
				.catch( function ( err ) {
					loading.remove();
					topError.textContent = errMsg( err );
					topError.hidden = false;
				} );

			return {};
		}

		/* ---------------- Telegram tab ---------------- */
		function TelegramTab( panel ) {
			var tg = null;
			var ui = { modeConfirmed: false, replaceToken: false, chosenMode: null };
			var visible = false;

			var noticeWrap = h( 'div' );
			var wizard = h( 'ol', { class: 'wpscb-wizard', 'aria-label': __( 'Telegram setup steps', 'social-chat-buttons' ) } );
			var advanced = h( 'details', { class: 'wpscb-settings-section wpscb-advanced' } );
			append(
				panel,
				noticeWrap,
				h(
					'section',
					{ class: 'wpscb-settings-section' },
					h( 'h2', { text: __( 'Answer chats from Telegram', 'social-chat-buttons' ) } ),
					h( 'p', {
						class: 'wpscb-setting-description wpscb-wide-desc',
						text: __( 'Connect a Telegram bot and your team receives every website chat in Telegram and replies there. Messages go between your site and Telegram only.', 'social-chat-buttons' ),
					} ),
					wizard
				),
				advanced
			);
			moduleOffNotice( 'telegram', noticeWrap );

			var linkPoller = createPoller( function () {
				return api( 'admin/channels/telegram' ).then( function ( res ) {
					var wasLinked = tg && tg.linked;
					// Only re-render when something changed, so focus/copy feedback is not reset every 3 s.
					if ( JSON.stringify( res ) === JSON.stringify( tg ) ) {
						return;
					}
					setState( res );
					if ( tg.linked && ! wasLinked ) {
						toast( __( 'Telegram is linked.', 'social-chat-buttons' ) );
					}
				} );
			}, 3000 );

			function step() {
				if ( ! tg || ! tg.configured ) {
					return 1;
				}
				if ( tg.linked ) {
					return 4;
				}
				return ui.modeConfirmed ? 3 : 2;
			}

			function setState( res ) {
				tg = res || {};
				render();
				syncPolling();
			}

			function syncPolling() {
				if ( visible && step() === 3 ) {
					linkPoller.start( false );
				} else {
					linkPoller.stop();
				}
			}

			function botLink() {
				return tg && tg.bot_username ? 'https://t.me/' + encodeURIComponent( tg.bot_username ) : '';
			}

			function stepItem( n, title, content ) {
				var cur = step();
				var stateCls = n < cur ? 'is-done' : n === cur ? 'is-current' : 'is-upcoming';
				return h(
					'li',
					{ class: [ 'wpscb-step', stateCls ], 'aria-current': n === cur ? 'step' : null },
					h(
						'div',
						{ class: 'wpscb-step-head' },
						h( 'span', { class: 'wpscb-step-num', 'aria-hidden': 'true', text: n < cur ? '✓' : String( n ) } ),
						h( 'h3', { class: 'wpscb-step-title', text: title } ),
						n < cur ? h( 'span', { class: 'wpscb-sr-only', text: __( '(completed)', 'social-chat-buttons' ) } ) : null
					),
					n === cur || ( n < cur && content.summary ) ? h( 'div', { class: 'wpscb-step-body' }, n === cur ? content.body() : content.summary() ) : null
				);
			}

			/* Step 1 — token */
			function tokenBody() {
				var errEl = h( 'p', { class: 'wpscb-field-msg is-error', role: 'alert', hidden: true } );
				var tokenId = uid( 'wpscb-tg-token' );
				var input = h( 'input', {
					type: 'password',
					id: tokenId,
					class: 'wpscb-input wpscb-input-wide',
					dir: 'ltr',
					autocomplete: 'off',
					spellcheck: 'false',
					placeholder: '123456789:AA…',
				} );
				var showBtn = h( 'button', {
					type: 'button',
					class: 'button-link',
					'aria-pressed': 'false',
					text: __( 'Show', 'social-chat-buttons' ),
					on: {
						click: function () {
							var show = input.type === 'password';
							input.type = show ? 'text' : 'password';
							showBtn.textContent = show ? __( 'Hide', 'social-chat-buttons' ) : __( 'Show', 'social-chat-buttons' );
							showBtn.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
						},
					},
				} );
				var saveBtn = button( __( 'Connect bot', 'social-chat-buttons' ), { type: 'submit' } );
				var form = h(
					'form',
					{ class: 'wpscb-step-form' },
					h(
						'ol',
						{ class: 'wpscb-instructions' },
						h(
							'li',
							null,
							fmt(
								/* translators: %s: link to @BotFather. */
								__( 'Open %s in Telegram and send /newbot.', 'social-chat-buttons' ),
								h( 'a', { href: 'https://t.me/BotFather', target: '_blank', rel: 'noopener noreferrer', text: '@BotFather' } )
							)
						),
						h( 'li', { text: __( 'Choose a display name and a username that ends in “bot”.', 'social-chat-buttons' ) } ),
						h( 'li', { text: __( 'BotFather replies with a token. Copy it and paste it below.', 'social-chat-buttons' ) } )
					),
					h( 'label', { for: tokenId, class: 'wpscb-label', text: __( 'Bot token', 'social-chat-buttons' ) } ),
					h( 'div', { class: 'wpscb-inline' }, input, showBtn, saveBtn ),
					h( 'p', { class: 'wpscb-help', text: __( 'The token is stored encrypted and is never shown again. If api.telegram.org is blocked on your server, set a relay under Advanced first.', 'social-chat-buttons' ) } ),
					errEl
				);
				form.addEventListener( 'submit', function ( e ) {
					e.preventDefault();
					var token = input.value.trim();
					errEl.hidden = true;
					if ( ! /^\d+:[A-Za-z0-9_-]{20,}$/.test( token ) ) {
						errEl.textContent = __( 'That does not look like a bot token. It looks like 123456789:AA… (digits, a colon, then letters).', 'social-chat-buttons' );
						errEl.hidden = false;
						input.setAttribute( 'aria-invalid', 'true' );
						input.focus();
						return;
					}
					input.removeAttribute( 'aria-invalid' );
					setBusy( saveBtn, true, __( 'Checking…', 'social-chat-buttons' ) );
					api( 'admin/channels/telegram', 'POST', { token: token } )
						.then( function ( res ) {
							ui.replaceToken = false;
							ui.modeConfirmed = false;
							input.value = '';
							setState( res );
							if ( res && res.bot_username ) {
								toast(
									sprintf(
										/* translators: %s: Telegram bot username. */
										__( 'Connected to @%s.', 'social-chat-buttons' ),
										res.bot_username
									)
								);
							}
						} )
						.catch( function ( err ) {
							errEl.textContent = errMsg( err );
							errEl.hidden = false;
							setBusy( saveBtn, false );
						} );
				} );
				if ( ui.focusToken ) {
					ui.focusToken = false;
					setTimeout( function () {
						if ( document.contains( input ) ) {
							input.focus();
						}
					}, 0 );
				}
				return form;
			}

			function tokenSummary() {
				var link = botLink();
				return h(
					'p',
					{ class: 'wpscb-step-summary' },
					tg.bot_username
						? fmt(
								/* translators: %s: Telegram bot username (linked). */
								__( 'Bot: %s', 'social-chat-buttons' ),
								h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: '@' + tg.bot_username } )
						  )
						: __( 'Bot token saved.', 'social-chat-buttons' ),
					step() < 4
						? h( 'button', {
								type: 'button',
								class: 'button-link',
								text: __( 'Replace token', 'social-chat-buttons' ),
								on: {
									click: function () {
										ui.replaceToken = true;
										ui.focusToken = true;
										render();
									},
								},
						  } )
						: null
				);
			}

			/* Step 2 — mode */
			function modeBody() {
				var mode = ui.chosenMode || ( tg.mode === 'private' ? 'private' : 'group' );
				var link = botLink();
				var name = uid( 'wpscb-tg-mode' );
				var cards = [];
				function card( value, title, desc, steps ) {
					var list = h( 'ol', { class: 'wpscb-instructions', hidden: value !== mode }, steps );
					var input = h( 'input', {
						type: 'radio',
						name: name,
						value: value,
						checked: value === mode,
						on: {
							change: function () {
								if ( ! input.checked ) {
									return;
								}
								mode = value;
								ui.chosenMode = value;
								cards.forEach( function ( c ) {
									var on = c.value === value;
									c.el.classList.toggle( 'is-selected', on );
									c.list.hidden = ! on;
								} );
							},
						},
					} );
					var el = h(
						'label',
						{ class: [ 'wpscb-mode-card', value === mode ? 'is-selected' : '' ] },
						input,
						h( 'span', { class: 'wpscb-mode-title', text: title } ),
						h( 'span', { class: 'wpscb-mode-desc', text: desc } ),
						list
					);
					cards.push( { value: value, el: el, list: list } );
					return el;
				}
				var continueBtn = button( __( 'Continue', 'social-chat-buttons' ), {
					onClick: function () {
						setBusy( continueBtn, true, __( 'Saving…', 'social-chat-buttons' ) );
						api( 'admin/channels/telegram', 'POST', { mode: mode } )
							.then( function ( res ) {
								ui.modeConfirmed = true;
								setState( res );
							} )
							.catch( function ( err ) {
								toast( errMsg( err ), 'error' );
								setBusy( continueBtn, false );
							} );
					},
				} );
				return h(
					'div',
					null,
					h(
						'div',
						{ class: 'wpscb-mode-grid', role: 'radiogroup', 'aria-label': __( 'How will you answer?', 'social-chat-buttons' ) },
						card( 'group', __( 'Group (team)', 'social-chat-buttons' ), __( 'Several agents answer in a Telegram group. Each visitor gets their own topic.', 'social-chat-buttons' ), [
							h( 'li', { text: __( 'Create a Telegram group for your support team.', 'social-chat-buttons' ) } ),
							h( 'li', { text: __( 'In the group settings, turn on Topics.', 'social-chat-buttons' ) } ),
							h(
								'li',
								null,
								fmt(
									/* translators: %s: Telegram bot username. */
									__( 'Add %s to the group as an admin with the “Manage topics” permission.', 'social-chat-buttons' ),
									h( 'strong', { dir: 'ltr', text: tg.bot_username ? '@' + tg.bot_username : __( 'your bot', 'social-chat-buttons' ) } )
								)
							),
						] ),
						card( 'private', __( 'Direct (solo)', 'social-chat-buttons' ), __( 'You answer alone in a private chat with the bot.', 'social-chat-buttons' ), [
							h(
								'li',
								null,
								fmt(
									/* translators: %s: link to the Telegram bot (t.me/username). */
									__( 'Open %s and press Start.', 'social-chat-buttons' ),
									link ? h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: 't.me/' + tg.bot_username } ) : h( 'span', { text: __( 'your bot', 'social-chat-buttons' ) } )
								)
							),
						] )
					),
					h( 'div', { class: 'wpscb-step-actions' }, continueBtn )
				);
			}

			function modeSummary() {
				return h( 'p', { class: 'wpscb-step-summary', text: tg.mode === 'private' ? __( 'Direct (solo)', 'social-chat-buttons' ) : __( 'Group (team)', 'social-chat-buttons' ) } );
			}

			/* Step 3 — link */
			function linkBody() {
				var cmd = tg.link_code ? '/link ' + tg.link_code : '';
				var copyBtn = button( __( 'Copy', 'social-chat-buttons' ), {
					variant: 'outline',
					small: true,
					disabled: ! cmd,
					onClick: function () {
						copyText( cmd ).then(
							function () {
								copyBtn.textContent = __( 'Copied', 'social-chat-buttons' );
								setTimeout( function () {
									copyBtn.textContent = __( 'Copy', 'social-chat-buttons' );
								}, 2000 );
							},
							function () {
								toast( __( 'Could not copy. Select the command and copy it manually.', 'social-chat-buttons' ), 'error' );
							}
						);
					},
				} );
				var link = botLink();
				return h(
					'div',
					null,
					h(
						'p',
						null,
						tg.mode === 'private'
							? fmt(
									/* translators: %s: link to the Telegram bot. */
									__( 'Send this command to %s in your private chat:', 'social-chat-buttons' ),
									link ? h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: '@' + tg.bot_username } ) : __( 'your bot', 'social-chat-buttons' )
							  )
							: __( 'Send this command in your support group (the bot must already be an admin there):', 'social-chat-buttons' )
					),
					h(
						'div',
						{ class: 'wpscb-code-row' },
						cmd ? h( 'code', { class: 'wpscb-code', dir: 'ltr', text: cmd } ) : spinner( __( 'Generating a link code…', 'social-chat-buttons' ) ),
						copyBtn
					),
					h( 'p', { class: 'wpscb-waiting' }, spinner( __( 'Waiting for the command… this page updates automatically.', 'social-chat-buttons' ) ) ),
					h( 'p', { class: 'wpscb-help', text: __( 'The code works once. If it expired, go back one step and continue again to get a new one.', 'social-chat-buttons' ) } ),
					tg.last_error ? notice( tg.last_error, 'error' ) : null,
					h(
						'div',
						{ class: 'wpscb-step-actions' },
						button( __( 'Back', 'social-chat-buttons' ), {
							variant: 'outline',
							small: true,
							onClick: function () {
								ui.modeConfirmed = false;
								render();
								syncPolling();
							},
						} )
					)
				);
			}

			function linkSummary() {
				return h( 'p', {
					class: 'wpscb-step-summary',
					text: sprintf(
						/* translators: %s: Telegram chat or group title. */
						__( 'Linked to “%s”.', 'social-chat-buttons' ),
						tg.chat_title || tg.chat_id || ''
					),
				} );
			}

			/* Step 4 — done */
			function doneBody() {
				var testBtn = button( __( 'Send test message', 'social-chat-buttons' ), {
					onClick: function () {
						setBusy( testBtn, true, __( 'Sending…', 'social-chat-buttons' ) );
						api( 'admin/channels/telegram/test', 'POST', {} )
							.then( function ( res ) {
								toast( ( res && res.message ) || __( 'Test message sent.', 'social-chat-buttons' ), res && res.ok === false ? 'error' : 'success' );
							} )
							.catch( function ( err ) {
								toast( errMsg( err ), 'error' );
							} )
							.then( function () {
								setBusy( testBtn, false );
							} );
					},
				} );
				var disconnectBtn = button( __( 'Disconnect', 'social-chat-buttons' ), {
					variant: 'outline',
					className: 'wpscb-btn-danger-outline',
					onClick: function () {
						confirmDialog( {
							title: __( 'Disconnect Telegram?', 'social-chat-buttons' ),
							message: __( 'The bot token and chat link are removed. Website chats continue in the Inbox. You can connect again at any time.', 'social-chat-buttons' ),
							confirmText: __( 'Disconnect', 'social-chat-buttons' ),
							danger: true,
						} ).then( function ( ok ) {
							if ( ! ok ) {
								return;
							}
							setBusy( disconnectBtn, true );
							api( 'admin/channels/telegram/disconnect', 'POST', {} )
								.then( function ( res ) {
									ui.modeConfirmed = false;
									ui.chosenMode = null;
									setState( res );
									toast( __( 'Telegram disconnected.', 'social-chat-buttons' ) );
								} )
								.catch( function ( err ) {
									toast( errMsg( err ), 'error' );
									setBusy( disconnectBtn, false );
								} );
						} );
					},
				} );
				return h(
					'div',
					null,
					h(
						'p',
						{ class: 'wpscb-success-line' },
						fmt(
							/* translators: 1: Telegram chat or group title, 2: bot username. */
							__( 'Chats are delivered to %1$s via %2$s.', 'social-chat-buttons' ),
							h( 'strong', { text: tg.chat_title || String( tg.chat_id || '' ) } ),
							h( 'strong', { dir: 'ltr', text: tg.bot_username ? '@' + tg.bot_username : '' } )
						)
					),
					h(
						'p',
						{ class: 'wpscb-help', text: tg.mode === 'private'
							? __( 'Reply to the bot’s messages to answer visitors.', 'social-chat-buttons' )
							: __( 'Each visitor gets a topic in the group. Agents just write in the topic; use Claim and Close buttons or /close.', 'social-chat-buttons' ) }
					),
					tg.last_error ? notice( tg.last_error, 'error' ) : null,
					h( 'div', { class: 'wpscb-step-actions' }, testBtn, disconnectBtn )
				);
			}

			function render() {
				if ( ! tg ) {
					replaceContent( wizard, h( 'li', null, spinner() ) );
					return;
				}
				var s = step();
				clear( wizard );
				wizard.appendChild(
					stepItem( 1, __( 'Create a bot and paste its token', 'social-chat-buttons' ), {
						body: tokenBody,
						summary: function () {
							return ui.replaceToken && s < 4 ? tokenBody() : tokenSummary();
						},
					} )
				);
				wizard.appendChild( stepItem( 2, __( 'Choose how your team answers', 'social-chat-buttons' ), { body: modeBody, summary: modeSummary } ) );
				wizard.appendChild( stepItem( 3, __( 'Link the chat', 'social-chat-buttons' ), { body: linkBody, summary: linkSummary } ) );
				wizard.appendChild( stepItem( 4, __( 'Done — test the connection', 'social-chat-buttons' ), { body: doneBody } ) );
				renderAdvanced();
			}

			/* Advanced */
			var advRendered = false;
			var advControls = {};
			var advStatus = h( 'div', { class: 'wpscb-adv-status' } );
			function renderAdvanced() {
				if ( ! advRendered ) {
					advRendered = true;
					var webhookExplain = h( 'p', { class: 'wpscb-setting-description wpscb-wide-desc', text: __( 'Webhook: Telegram pushes messages to your site instantly (needs public HTTPS). Polling: your site asks Telegram for new messages every minute via WP-Cron and while visitors are chatting — use it on local or firewalled hosts without public HTTPS.', 'social-chat-buttons' ) } );
					var modeGroup = radioGroup( uid( 'wpscb-tg-um' ), [
						{ value: 'webhook', label: __( 'Webhook (recommended)', 'social-chat-buttons' ) },
						{ value: 'polling', label: __( 'Polling', 'social-chat-buttons' ) },
					], tg.update_mode || 'webhook', null, __( 'Update mode', 'social-chat-buttons' ) );
					var apiId = uid( 'wpscb-tg-api' );
					var apiInput = h( 'input', { type: 'url', id: apiId, class: 'wpscb-input wpscb-input-wide', dir: 'ltr', placeholder: 'https://api.telegram.org', value: tg.api_base || '' } );
					advControls.mode = modeGroup;
					advControls.api = apiInput;
					var advErr = h( 'p', { class: 'wpscb-field-msg is-error', role: 'alert', hidden: true } );
					var saveBtn = button( __( 'Save advanced settings', 'social-chat-buttons' ), {
						variant: 'outline',
						onClick: function () {
							var base = apiInput.value.trim().replace( /\/+$/, '' );
							advErr.hidden = true;
							if ( base && ! /^https:\/\//i.test( base ) ) {
								advErr.textContent = __( 'The API base must start with https://.', 'social-chat-buttons' );
								advErr.hidden = false;
								return;
							}
							setBusy( saveBtn, true, __( 'Saving…', 'social-chat-buttons' ) );
							api( 'admin/channels/telegram', 'POST', { update_mode: modeGroup.getValue() || 'webhook', api_base: base } )
								.then( function ( res ) {
									setState( res );
									toast( __( 'Advanced settings saved.', 'social-chat-buttons' ) );
								} )
								.catch( function ( err ) {
									advErr.textContent = errMsg( err );
									advErr.hidden = false;
								} )
								.then( function () {
									setBusy( saveBtn, false );
								} );
						},
					} );
					replaceContent(
						advanced,
						h( 'summary', { text: __( 'Advanced', 'social-chat-buttons' ) } ),
						h(
							'div',
							{ class: 'wpscb-adv-body' },
							h( 'div', { class: 'wpscb-setting-row is-stacked' }, h( 'div', { class: 'wpscb-setting-text' }, h( 'span', { class: 'wpscb-setting-label', text: __( 'Update mode', 'social-chat-buttons' ) } ), webhookExplain ), modeGroup ),
							h(
								'div',
								{ class: 'wpscb-setting-row is-stacked' },
								h(
									'div',
									{ class: 'wpscb-setting-text' },
									h( 'label', { for: apiId, text: __( 'Telegram API base URL', 'social-chat-buttons' ) } ),
									h(
										'p',
										{ class: 'wpscb-setting-description wpscb-wide-desc' },
										fmt(
											/* translators: %s: path to the relay README file inside the plugin. */
											__( 'Leave empty to use https://api.telegram.org. If your host cannot reach Telegram, deploy the optional free Cloudflare Worker relay described in %s (inside the plugin folder) and paste its URL here.', 'social-chat-buttons' ),
											h( 'code', { text: 'cloudflare/telegram-relay/README.md' } )
										)
									)
								),
								apiInput
							),
							advStatus,
							advErr,
							h( 'div', { class: 'wpscb-step-actions' }, saveBtn )
						)
					);
				} else if ( ! advanced.contains( document.activeElement ) ) {
					advControls.api.value = tg.api_base || '';
					Array.prototype.forEach.call( advControls.mode.querySelectorAll( 'input' ), function ( i ) {
						i.checked = i.value === ( tg.update_mode || 'webhook' );
					} );
				}

				var rows = [];
				if ( ( tg.update_mode || 'webhook' ) === 'webhook' && tg.webhook_url ) {
					rows.push(
						h(
							'div',
							{ class: 'wpscb-kv' },
							h( 'span', { class: 'wpscb-kv-label', text: __( 'Webhook URL', 'social-chat-buttons' ) } ),
							h( 'code', { class: 'wpscb-code', dir: 'ltr', text: tg.webhook_url } ),
							tg.configured
								? pill( tg.webhook_ok ? __( 'Webhook active', 'social-chat-buttons' ) : __( 'Webhook not registered', 'social-chat-buttons' ), tg.webhook_ok ? 'ok' : 'warning' )
								: null
						)
					);
				}
				if ( tg.last_error ) {
					rows.push(
						h(
							'div',
							{ class: 'wpscb-kv' },
							h( 'span', { class: 'wpscb-kv-label', text: __( 'Last error', 'social-chat-buttons' ) } ),
							h( 'span', { class: 'wpscb-kv-error', text: tg.last_error } )
						)
					);
				}
				replaceContent( advStatus, rows );
			}

			api( 'admin/channels/telegram' )
				.then( setState )
				.catch( function ( err ) {
					replaceContent( wizard, h( 'li', null, notice( errMsg( err ), 'error' ) ) );
				} );
			render();

			return {
				onShow: function () {
					visible = true;
					syncPolling();
				},
				onHide: function () {
					visible = false;
					syncPolling();
				},
			};
		}

		/* ---------------- Email tab ---------------- */
		function EmailTab( panel ) {
			var noticeWrap = h( 'div' );
			var recipient = h( 'strong', { dir: 'ltr', text: '…' } );
			var resultEl = h( 'div', { 'aria-live': 'polite' } );
			var testBtn = button( __( 'Send test email', 'social-chat-buttons' ), {
				onClick: function () {
					clear( resultEl );
					setBusy( testBtn, true, __( 'Sending…', 'social-chat-buttons' ) );
					api( 'admin/channels/email/test', 'POST', {} )
						.then( function ( res ) {
							var ok = ! res || res.ok !== false;
							replaceContent( resultEl, notice( ( res && res.message ) || __( 'Test email sent. Check your inbox (and spam folder).', 'social-chat-buttons' ), ok ? 'success' : 'error' ) );
						} )
						.catch( function ( err ) {
							replaceContent( resultEl, notice( errMsg( err ), 'error' ) );
						} )
						.then( function () {
							setBusy( testBtn, false );
						} );
				},
			} );
			var settingsLink = h( 'a', { href: '#chat', text: __( 'Live chat settings', 'social-chat-buttons' ) } );
			settingsLink.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				goTab( 'chat' );
			} );

			append(
				panel,
				noticeWrap,
				h(
					'section',
					{ class: 'wpscb-settings-section' },
					h( 'h2', { text: __( 'Email notifications', 'social-chat-buttons' ) } ),
					h( 'p', { class: 'wpscb-setting-description wpscb-wide-desc', text: __( 'New conversations, messages left while you are offline and chat transcripts requested by visitors are sent with your site’s normal mail function (wp_mail). If emails do not arrive, install an SMTP plugin — this add-on uses whatever mail setup your site already has.', 'social-chat-buttons' ) } ),
					h(
						'p',
						{ class: 'wpscb-setting-description wpscb-wide-desc' },
						fmt(
							/* translators: 1: notification email address, 2: link to the Live chat settings tab. */
							__( 'Notifications go to %1$s. Change it under %2$s.', 'social-chat-buttons' ),
							recipient,
							settingsLink
						)
					),
					h( 'div', { class: 'wpscb-step-actions' }, testBtn ),
					resultEl
				)
			);
			moduleOffNotice( 'email', noticeWrap );

			function loadRecipient() {
				api( 'admin/settings/chat' )
					.then( function ( s ) {
						s = ( s && s.settings ) || s || {};
						recipient.textContent = s.notify_email || __( 'the site admin email', 'social-chat-buttons' );
					} )
					.catch( function () {} );
			}
			loadRecipient();
			return {
				onShow: loadRecipient,
			};
		}
	}

	/* ================================================================== *
	 * Mount
	 * ================================================================== */

	function mount() {
		var apps = {
			inbox: [ 'wpscb-inbox-app', InboxApp ],
			agents: [ 'wpscb-agents-app', AgentsApp ],
			addons: [ 'wpscb-addons-app', AddonsApp ],
		};
		var def = apps[ CFG.page ];
		if ( ! def ) {
			return;
		}
		var root = document.getElementById( def[ 0 ] );
		if ( root ) {
			def[ 1 ]( root );
		}
	}

	// Exposed for tests / other modules (pure helpers only).
	window.WPSCB_CHAT_ADMIN_UTILS = { esc: esc, computeCoverage: computeCoverage, normalizeSchedule: normalizeSchedule };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mount );
	} else {
		mount();
	}
} )();
