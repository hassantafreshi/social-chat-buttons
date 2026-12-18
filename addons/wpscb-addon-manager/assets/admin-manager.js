/**
 * Social Chat Buttons – Add-on Manager: the "Add-on Manager" tab on the core Add-ons screen.
 *
 * Registers itself through window.WPSCB_CHAT_ADMIN_TABS (read by core's admin-chat.js). It talks
 * to its own REST namespace (wpscb-am/v1) with wp.apiFetch, which adds the REST nonce. Uses the
 * optional helpers in `kit` (toast, reloadModules) when core provides them. All text is inserted
 * as text nodes, never as HTML. Strings use the text domain wpscb-addon-manager.
 */
( function ( window, document ) {
	'use strict';

	var wp = window.wp || {};
	if ( ! wp.i18n || ! wp.apiFetch ) {
		return;
	}

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;
	var CFG = window.WPSCB_AM || {};
	var REST = typeof CFG.restPath === 'string' ? CFG.restPath : '/wpscb-am/v1/';

	/* ---------- Small helpers ---------- */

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
			} else if ( k === 'disabled' ) {
				el.disabled = !! v;
			} else {
				el.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			append( el, arguments[ i ] );
		}
		return el;
	}

	/** Append one or more children (nodes, strings, arrays) to el. */
	function append( el, child ) {
		if ( arguments.length > 2 ) {
			for ( var a = 1; a < arguments.length; a++ ) {
				append( el, arguments[ a ] );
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
		} else if ( child instanceof window.Node ) {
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

	function api( route, method, data ) {
		var opts = { path: REST + route, method: method || 'GET' };
		if ( data !== undefined ) {
			opts.data = data;
		}
		return apiFetch( opts );
	}

	function errMsg( err ) {
		if ( err && typeof err.message === 'string' && err.message ) {
			return err.message;
		}
		return __( 'Something went wrong. Please try again.', 'wpscb-addon-manager' );
	}

	function fmtDate( iso ) {
		if ( ! iso ) {
			return __( 'Never', 'wpscb-addon-manager' );
		}
		var d = new Date( iso );
		if ( isNaN( d.getTime() ) ) {
			return String( iso );
		}
		try {
			return new Intl.DateTimeFormat( document.documentElement.lang || undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
			} ).format( d );
		} catch ( e ) {
			return d.toLocaleString();
		}
	}

	function safeHttpUrl( url ) {
		return typeof url === 'string' && /^https?:\/\//i.test( url ) ? url : '';
	}

	/* ---------- The tab ---------- */

	function ManagerTab( panel, kit ) {
		kit = kit || window.WPSCB_CHAT_ADMIN_KIT || {};
		var busy = false;
		var data = null;

		var root = h( 'div', { class: 'wpscb-am' } );
		var statusBox = h( 'div', { class: 'wpscb-am-status' } );
		var factsBox = h( 'div', { class: 'wpscb-am-facts-box' } );
		// The "Check now" button is created once and only updated, so keyboard focus stays on it
		// while the list is refreshed. It stays focusable while busy (aria-disabled, not disabled).
		var checkBtn = h( 'button', {
			type: 'button',
			class: 'button',
			text: __( 'Check now', 'wpscb-addon-manager' ),
			on: { click: refresh },
		} );
		var noticesBox = h( 'div', { class: 'wpscb-am-notices' } );
		append( statusBox, factsBox, h( 'div', { class: 'wpscb-am-actions' }, checkBtn ), noticesBox );
		var listBox = h( 'div', { class: 'wpscb-am-list' } );
		// Results are announced only through this status region (the list itself is not live).
		var live = h( 'p', { class: 'wpscb-am-sr', role: 'status', 'aria-live': 'polite', tabindex: '-1' } );
		append( root, h( 'h2', { class: 'wpscb-am-title', text: __( 'Add-on Manager', 'wpscb-addon-manager' ) } ), statusBox, listBox, live );
		append( panel, root );

		function notify( message, variant ) {
			if ( typeof kit.toast === 'function' ) {
				kit.toast( message, variant );
			}
			live.textContent = message;
		}

		function afterChange() {
			if ( typeof kit.reloadModules === 'function' ) {
				try {
					kit.reloadModules();
				} catch ( e ) {}
			}
		}

		/** Marks a button busy (or not) without disabling it, so it keeps keyboard focus. */
		function setBusy( btn, on, text ) {
			if ( on ) {
				btn.setAttribute( 'aria-busy', 'true' );
				btn.setAttribute( 'aria-disabled', 'true' );
			} else {
				btn.removeAttribute( 'aria-busy' );
				btn.removeAttribute( 'aria-disabled' );
			}
			if ( text ) {
				btn.textContent = text;
			}
		}

		function isBusyButton( btn ) {
			return !! btn && btn.getAttribute( 'aria-disabled' ) === 'true';
		}

		/** After an install or update: focus the row's new action control, else the status region. */
		function focusAfterAction( slug ) {
			var target = null;
			var rows = listBox.querySelectorAll( 'tr[data-slug]' );
			for ( var i = 0; i < rows.length; i++ ) {
				if ( rows[ i ].getAttribute( 'data-slug' ) === slug ) {
					target = rows[ i ].querySelector( '.wpscb-am-col-action a[href], .wpscb-am-col-action button:not([disabled])' );
					break;
				}
			}
			( target || live ).focus();
		}

		function renderStatus() {
			setBusy( checkBtn, busy, busy ? __( 'Checking…', 'wpscb-addon-manager' ) : __( 'Check now', 'wpscb-addon-manager' ) );
			clear( factsBox );
			clear( noticesBox );
			var registry = ( data && data.registry_url ) || CFG.registryUrl || '';
			append(
				factsBox,
				h(
					'dl',
					{ class: 'wpscb-am-facts' },
					h( 'div', { class: 'wpscb-am-fact' }, h( 'dt', { text: __( 'Registry', 'wpscb-addon-manager' ) } ), h( 'dd', null, h( 'code', { class: 'wpscb-am-url', dir: 'ltr', text: registry } ) ) ),
					h( 'div', { class: 'wpscb-am-fact' }, h( 'dt', { text: __( 'Last checked', 'wpscb-addon-manager' ) } ), h( 'dd', { text: data ? fmtDate( data.fetched_at ) : '…' } ) )
				)
			);
			if ( data && data.error ) {
				append( noticesBox, h( 'div', { class: 'wpscb-chat-notice is-error wpscb-am-notice', text: data.error } ) );
			}
			if ( data && data.fs_direct === false ) {
				append(
					noticesBox,
					h( 'div', {
						class: 'wpscb-chat-notice is-warning wpscb-am-notice',
						text: __( 'WordPress cannot write plugin files on this server without FTP or SSH credentials, so one-click install and update are not available. Download the .zip files and upload them in Plugins → Add New → Upload Plugin.', 'wpscb-addon-manager' ),
					} )
				);
			}
		}

		function statusPill( item ) {
			var text;
			var variant;
			if ( ! item.installed ) {
				text = __( 'Not installed', 'wpscb-addon-manager' );
				variant = 'muted';
			} else if ( item.update_available ) {
				text = __( 'Update available', 'wpscb-addon-manager' );
				variant = 'warning';
			} else if ( item.active ) {
				text = __( 'Active', 'wpscb-addon-manager' );
				variant = 'ok';
			} else {
				text = __( 'Inactive', 'wpscb-addon-manager' );
				variant = 'muted';
			}
			return h( 'span', { class: [ 'wpscb-pill', 'wpscb-am-pill', 'is-' + variant ], text: text } );
		}

		function actionFor( item ) {
			var canWrite = data && data.fs_direct !== false;
			if ( ! item.installed && item.kind !== 'manager' ) {
				if ( ! data.can_install || ! canWrite ) {
					var url = safeHttpUrl( item.download_url );
					return url ? h( 'a', { class: 'button', href: url, rel: 'noopener', text: __( 'Download (.zip)', 'wpscb-addon-manager' ) } ) : null;
				}
				return h( 'button', {
					type: 'button',
					class: 'button button-primary',
					disabled: ! item.requirements_met,
					'aria-disabled': busy ? 'true' : null,
					text: __( 'Install', 'wpscb-addon-manager' ),
					'aria-label': sprintf(
						/* translators: %s: add-on name. */
						__( 'Install %s', 'wpscb-addon-manager' ),
						item.name
					),
					on: {
						click: function ( ev ) {
							run( 'install', item, ev.currentTarget );
						},
					},
				} );
			}
			if ( item.installed && item.update_available && data.can_update && canWrite ) {
				return h( 'button', {
					type: 'button',
					class: 'button button-primary',
					disabled: ! item.requirements_met,
					'aria-disabled': busy ? 'true' : null,
					text: sprintf(
						/* translators: %s: version number, e.g. 1.2.0. */
						__( 'Update to %s', 'wpscb-addon-manager' ),
						item.version
					),
					'aria-label': sprintf(
						/* translators: 1: add-on name, 2: version number. */
						__( 'Update %1$s to %2$s', 'wpscb-addon-manager' ),
						item.name,
						item.version
					),
					on: {
						click: function ( ev ) {
							run( 'update', item, ev.currentTarget );
						},
					},
				} );
			}
			if ( item.installed && ! item.active && item.kind !== 'manager' ) {
				return h( 'a', { class: 'button', href: CFG.pluginsUrl || 'plugins.php', text: __( 'Activate in Plugins', 'wpscb-addon-manager' ) } );
			}
			return h( 'span', { class: 'wpscb-am-muted', text: __( 'Up to date', 'wpscb-addon-manager' ) } );
		}

		function cell( label, content, cls ) {
			return h( 'td', { class: cls || null, 'data-label': label }, content );
		}

		function renderList() {
			clear( listBox );
			if ( ! data ) {
				append( listBox, h( 'p', { class: 'wpscb-chat-loading' }, h( 'span', { class: 'wpscb-spinner', 'aria-hidden': 'true' } ), __( 'Loading…', 'wpscb-addon-manager' ) ) );
				return;
			}
			var items = Array.isArray( data.addons ) ? data.addons : [];
			if ( ! items.length ) {
				append( listBox, h( 'p', { class: 'wpscb-am-empty', text: __( 'No add-ons are available from the registry right now.', 'wpscb-addon-manager' ) } ) );
				return;
			}
			var labels = {
				name: __( 'Add-on', 'wpscb-addon-manager' ),
				installed: __( 'Installed', 'wpscb-addon-manager' ),
				latest: __( 'Latest', 'wpscb-addon-manager' ),
				status: __( 'Status', 'wpscb-addon-manager' ),
				action: __( 'Action', 'wpscb-addon-manager' ),
			};
			var tbody = h( 'tbody' );
			items.forEach( function ( item ) {
				var nameCell = h(
					'div',
					{ class: 'wpscb-am-name' },
					h( 'strong', { text: item.name || item.slug } ),
					item.description ? h( 'span', { class: 'wpscb-am-desc', text: item.description } ) : null,
					item.requirements_met === false
						? h( 'span', {
								class: 'wpscb-am-req',
								text: sprintf(
									/* translators: 1: Social Chat Buttons version, 2: WordPress version, 3: PHP version. Empty values are shown as a dash. */
									__( 'Requires Social Chat Buttons %1$s, WordPress %2$s, PHP %3$s.', 'wpscb-addon-manager' ),
									item.requires_core || '–',
									item.requires_wp || '–',
									item.requires_php || '–'
								),
						  } )
						: null
				);
				append(
					tbody,
					h(
						'tr',
						{ 'data-slug': item.slug },
						cell( labels.name, nameCell, 'wpscb-am-col-name' ),
						cell( labels.installed, h( 'span', { dir: 'ltr', text: item.installed_version || '—' } ) ),
						cell( labels.latest, h( 'span', { dir: 'ltr', text: item.version || '—' } ) ),
						cell( labels.status, statusPill( item ) ),
						cell( labels.action, actionFor( item ), 'wpscb-am-col-action' )
					)
				);
			} );
			append(
				listBox,
				h(
					'table',
					{ class: 'wpscb-am-table widefat striped' },
					h( 'caption', { class: 'wpscb-am-sr', text: __( 'Add-ons available from the registry', 'wpscb-addon-manager' ) } ),
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							h( 'th', { scope: 'col', text: labels.name } ),
							h( 'th', { scope: 'col', text: labels.installed } ),
							h( 'th', { scope: 'col', text: labels.latest } ),
							h( 'th', { scope: 'col', text: labels.status } ),
							h( 'th', { scope: 'col', text: labels.action } )
						)
					),
					tbody
				)
			);
		}

		function render() {
			renderStatus();
			renderList();
		}

		function load() {
			return api( 'catalog' )
				.then( function ( res ) {
					data = res;
					render();
				} )
				.catch( function ( err ) {
					data = { addons: [], error: errMsg( err ), fetched_at: null };
					render();
					live.textContent = data.error;
				} );
		}

		function refresh() {
			if ( busy ) {
				return;
			}
			busy = true;
			renderStatus();
			api( 'refresh', 'POST' )
				.then( function ( res ) {
					data = res;
					busy = false;
					render();
					notify( res && res.error ? res.error : __( 'The add-on list is up to date.', 'wpscb-addon-manager' ), res && res.error ? 'error' : 'success' );
				} )
				.catch( function ( err ) {
					busy = false;
					render();
					notify( errMsg( err ), 'error' );
				} );
		}

		function run( action, item, btn ) {
			if ( busy || isBusyButton( btn ) ) {
				return;
			}
			busy = true;
			// Update in place (no re-render) so the clicked button keeps keyboard focus.
			renderStatus();
			var buttons = listBox.querySelectorAll( '.wpscb-am-col-action button' );
			for ( var b = 0; b < buttons.length; b++ ) {
				setBusy( buttons[ b ], true );
			}
			if ( btn ) {
				setBusy( btn, true, action === 'install' ? __( 'Installing…', 'wpscb-addon-manager' ) : __( 'Updating…', 'wpscb-addon-manager' ) );
			}
			notify(
				action === 'install'
					? sprintf(
							/* translators: %s: add-on name. */
							__( 'Installing %s…', 'wpscb-addon-manager' ),
							item.name
					  )
					: sprintf(
							/* translators: %s: add-on name. */
							__( 'Updating %s…', 'wpscb-addon-manager' ),
							item.name
					  ),
				'info'
			);
			api( action, 'POST', { slug: item.slug } )
				.then( function ( res ) {
					busy = false;
					var msg;
					if ( action === 'install' ) {
						msg = res && res.activated
							? sprintf(
									/* translators: 1: add-on name, 2: version number. */
									__( '%1$s %2$s is installed and active.', 'wpscb-addon-manager' ),
									item.name,
									res.version
							  )
							: sprintf(
									/* translators: 1: add-on name, 2: version number. */
									__( '%1$s %2$s is installed. Activate it on the Plugins screen.', 'wpscb-addon-manager' ),
									item.name,
									res && res.version ? res.version : item.version
							  );
					} else {
						msg = sprintf(
							/* translators: 1: add-on name, 2: version number. */
							__( '%1$s was updated to %2$s.', 'wpscb-addon-manager' ),
							item.name,
							res && res.version ? res.version : item.version
						);
					}
					afterChange();
					return load().then( function () {
						notify( msg, 'success' );
						focusAfterAction( item.slug );
					} );
				} )
				.catch( function ( err ) {
					busy = false;
					render();
					notify( errMsg( err ), 'error' );
					focusAfterAction( item.slug );
				} );
		}

		var loaded = false;
		function ensureLoaded() {
			if ( ! loaded ) {
				loaded = true;
				load();
			}
		}

		render();
		// Load right away when the tab is already visible (e.g. opened by URL); otherwise on first show.
		window.setTimeout( function () {
			if ( panel.offsetParent !== null ) {
				ensureLoaded();
			}
		}, 0 );

		return {
			onShow: ensureLoaded,
		};
	}

	window.WPSCB_CHAT_ADMIN_TABS = window.WPSCB_CHAT_ADMIN_TABS || [];
	window.WPSCB_CHAT_ADMIN_TABS.push( {
		key: 'manager',
		label: __( 'Add-on Manager', 'wpscb-addon-manager' ),
		aliases: [ 'addon-manager' ],
		render: ManagerTab,
	} );
} )( window, document );
