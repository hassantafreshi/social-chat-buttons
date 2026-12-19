/**
 * Social Chat Buttons – Telegram: the "Telegram" tab on the core Add-ons screen.
 *
 * Registers itself through window.WPSCB_CHAT_ADMIN_TABS (read by core's admin-chat.js) and uses
 * only the helpers core passes in `kit`. Small UI helpers core does not expose are defined
 * locally below. Strings use this add-on's text domain (wpscb-telegram).
 */
( function ( window, document ) {
	'use strict';

	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;

	function TelegramTab( panel, kit ) {
		var h = kit.h;
		var api = kit.api;
		var fmt = kit.fmt;
		var clear = kit.clear;
		var replaceContent = kit.replaceContent;
		var pill = kit.pill;
		var toast = kit.toast;
		var confirmDialog = kit.confirmDialog;
		var uid = kit.uid;
		var moduleOffNotice = kit.moduleOffNotice;

		/* ---------- Local helpers (same behaviour and CSS classes as core's) ---------- */

		function append( el ) {
			for ( var i = 1; i < arguments.length; i++ ) {
				appendOne( el, arguments[ i ] );
			}
			return el;
		}

		function appendOne( el, child ) {
			if ( child === null || child === undefined || child === false || child === '' ) {
				return;
			}
			if ( Array.isArray( child ) ) {
				child.forEach( function ( c ) {
					appendOne( el, c );
				} );
			} else if ( child instanceof window.Node ) {
				el.appendChild( child );
			} else {
				el.appendChild( document.createTextNode( String( child ) ) );
			}
		}

		function errMsg( err ) {
			if ( err && typeof err.message === 'string' && err.message ) {
				return err.message;
			}
			return __( 'Something went wrong. Please try again.', 'wpscb-telegram' );
		}

		/** Interval poller that pauses while the browser tab is hidden. */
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
			};
		}

		function button( label, opts ) {
			opts = opts || {};
			var cls = [ 'wpscb-btn' ];
			if ( opts.variant === 'outline' ) {
				cls.push( 'outline' );
			}
			if ( opts.variant === 'danger' ) {
				cls.push( 'danger' );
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
					on: opts.onClick
						? {
								click: function ( e ) {
									if ( isBusy( e.currentTarget ) ) {
										e.preventDefault();
										return;
									}
									opts.onClick.call( this, e );
								},
						  }
						: null,
				},
				label
			);
		}

		/** True while setBusy() marked the button busy (it stays focusable, so activations are ignored instead). */
		function isBusy( btn ) {
			return !! btn && btn.getAttribute( 'aria-busy' ) === 'true';
		}

		function setBusy( btn, busy, busyLabel ) {
			if ( ! btn ) {
				return;
			}
			// Keep the button focusable (no `disabled`), so keyboard and screen reader focus is not
			// dropped to <body>; button() and the form submit handlers ignore activation while busy.
			if ( busy ) {
				btn.dataset.label = btn.textContent;
				btn.setAttribute( 'aria-disabled', 'true' );
				btn.setAttribute( 'aria-busy', 'true' );
				if ( busyLabel ) {
					btn.textContent = busyLabel;
				}
			} else {
				btn.removeAttribute( 'aria-disabled' );
				btn.removeAttribute( 'aria-busy' );
				if ( btn.dataset.label ) {
					btn.textContent = btn.dataset.label;
				}
			}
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
				label || __( 'Loading…', 'wpscb-telegram' )
			);
		}

		function copyText( text ) {
			if ( window.navigator.clipboard && window.isSecureContext ) {
				return window.navigator.clipboard.writeText( text );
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

		/* ---------- Tab ---------- */

		var tg = null;
		var ui = { modeConfirmed: false, replaceToken: false, chosenMode: null };
		var visible = false;

		var noticeWrap = h( 'div' );
		var wizard = h( 'ol', { class: 'wpscb-wizard', 'aria-label': __( 'Telegram setup steps', 'wpscb-telegram' ) } );
		var advanced = h( 'details', { class: 'wpscb-settings-section wpscb-advanced' } );
		var liveRegion = h( 'div', { class: 'wpscb-sr-only', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true' } );
		var lastStep = null;
		append(
			panel,
			liveRegion,
			noticeWrap,
			h(
				'section',
				{ class: 'wpscb-settings-section' },
				h( 'h2', { text: __( 'Answer chats from Telegram', 'wpscb-telegram' ) } ),
				h( 'p', {
					class: 'wpscb-setting-description wpscb-wide-desc',
					text: __( 'Connect a Telegram bot and your team receives every website chat in Telegram and replies there. Messages go between your site and Telegram only.', 'wpscb-telegram' ),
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
					toast( __( 'Telegram is linked.', 'wpscb-telegram' ) );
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

		/** Announce a message to screen readers through the tab's polite live region. */
		function announce( message ) {
			liveRegion.textContent = '';
			// A fresh text node after a tick, so repeating the same message is announced again.
			setTimeout( function () {
				liveRegion.textContent = message;
			}, 50 );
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
					h( 'h3', { class: 'wpscb-step-title', tabindex: n === cur ? '-1' : null, text: title } ),
					n < cur ? h( 'span', { class: 'wpscb-sr-only', text: __( '(completed)', 'wpscb-telegram' ) } ) : null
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
				text: __( 'Show', 'wpscb-telegram' ),
				on: {
					click: function () {
						var show = input.type === 'password';
						input.type = show ? 'text' : 'password';
						showBtn.textContent = show ? __( 'Hide', 'wpscb-telegram' ) : __( 'Show', 'wpscb-telegram' );
						showBtn.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
					},
				},
			} );
			var saveBtn = button( __( 'Connect bot', 'wpscb-telegram' ), { type: 'submit' } );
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
							__( 'Open %s in Telegram and send /newbot.', 'wpscb-telegram' ),
							h( 'a', { href: 'https://t.me/BotFather', target: '_blank', rel: 'noopener noreferrer', text: '@BotFather' } )
						)
					),
					h( 'li', { text: __( 'Choose a display name and a username that ends in “bot”.', 'wpscb-telegram' ) } ),
					h( 'li', { text: __( 'BotFather replies with a token. Copy it and paste it below.', 'wpscb-telegram' ) } )
				),
				h( 'label', { for: tokenId, class: 'wpscb-label', text: __( 'Bot token', 'wpscb-telegram' ) } ),
				h( 'div', { class: 'wpscb-inline' }, input, showBtn, saveBtn ),
				h( 'p', { class: 'wpscb-help', text: __( 'The token is stored encrypted and is never shown again. If api.telegram.org is blocked on your server, set a relay under Advanced first.', 'wpscb-telegram' ) } ),
				errEl
			);
			form.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				if ( isBusy( saveBtn ) ) {
					return;
				}
				var token = input.value.trim();
				errEl.hidden = true;
				if ( ! /^\d+:[A-Za-z0-9_-]{20,}$/.test( token ) ) {
					errEl.textContent = __( 'That does not look like a bot token. It looks like 123456789:AA… (digits, a colon, then letters).', 'wpscb-telegram' );
					errEl.hidden = false;
					input.setAttribute( 'aria-invalid', 'true' );
					input.focus();
					return;
				}
				input.removeAttribute( 'aria-invalid' );
				setBusy( saveBtn, true, __( 'Checking…', 'wpscb-telegram' ) );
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
									__( 'Connected to @%s.', 'wpscb-telegram' ),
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
							__( 'Bot: %s', 'wpscb-telegram' ),
							h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: '@' + tg.bot_username } )
					  )
					: __( 'Bot token saved.', 'wpscb-telegram' ),
				step() < 4
					? h( 'button', {
							type: 'button',
							class: 'button-link',
							text: __( 'Replace token', 'wpscb-telegram' ),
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
			var continueBtn = button( __( 'Continue', 'wpscb-telegram' ), {
				onClick: function () {
					setBusy( continueBtn, true, __( 'Saving…', 'wpscb-telegram' ) );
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
					{ class: 'wpscb-mode-grid', role: 'radiogroup', 'aria-label': __( 'How will you answer?', 'wpscb-telegram' ) },
					card( 'group', __( 'Group (team)', 'wpscb-telegram' ), __( 'Several agents answer in a Telegram group. Each visitor gets their own topic.', 'wpscb-telegram' ), [
						h( 'li', { text: __( 'Create a Telegram group for your support team.', 'wpscb-telegram' ) } ),
						h( 'li', { text: __( 'In the group settings, turn on Topics.', 'wpscb-telegram' ) } ),
						h(
							'li',
							null,
							fmt(
								/* translators: %s: Telegram bot username. */
								__( 'Add %s to the group as an admin with the “Manage topics” permission.', 'wpscb-telegram' ),
								h( 'strong', { dir: 'ltr', text: tg.bot_username ? '@' + tg.bot_username : __( 'your bot', 'wpscb-telegram' ) } )
							)
						),
					] ),
					card( 'private', __( 'Direct (solo)', 'wpscb-telegram' ), __( 'You answer alone in a private chat with the bot.', 'wpscb-telegram' ), [
						h(
							'li',
							null,
							fmt(
								/* translators: %s: link to the Telegram bot (t.me/username). */
								__( 'Open %s and press Start.', 'wpscb-telegram' ),
								link ? h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: 't.me/' + tg.bot_username } ) : h( 'span', { text: __( 'your bot', 'wpscb-telegram' ) } )
							)
						),
					] )
				),
				h( 'div', { class: 'wpscb-step-actions' }, continueBtn )
			);
		}

		function modeSummary() {
			return h( 'p', { class: 'wpscb-step-summary', text: tg.mode === 'private' ? __( 'Direct (solo)', 'wpscb-telegram' ) : __( 'Group (team)', 'wpscb-telegram' ) } );
		}

		/* Step 3 — link */
		function linkBody() {
			var cmd = tg.link_code ? '/link ' + tg.link_code : '';
			var copyBtn = button( __( 'Copy', 'wpscb-telegram' ), {
				variant: 'outline',
				small: true,
				disabled: ! cmd,
				onClick: function () {
					copyText( cmd ).then(
						function () {
							copyBtn.textContent = __( 'Copied', 'wpscb-telegram' );
							if ( typeof toast === 'function' ) {
								toast( __( 'Copied to the clipboard.', 'wpscb-telegram' ) );
							} else {
								announce( __( 'Copied to the clipboard.', 'wpscb-telegram' ) );
							}
							setTimeout( function () {
								copyBtn.textContent = __( 'Copy', 'wpscb-telegram' );
							}, 2000 );
						},
						function () {
							toast( __( 'Could not copy. Select the command and copy it manually.', 'wpscb-telegram' ), 'error' );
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
								__( 'Send this command to %s in your private chat:', 'wpscb-telegram' ),
								link ? h( 'a', { href: link, target: '_blank', rel: 'noopener noreferrer', dir: 'ltr', text: '@' + tg.bot_username } ) : __( 'your bot', 'wpscb-telegram' )
						  )
						: __( 'Send this command in your support group (the bot must already be an admin there):', 'wpscb-telegram' )
				),
				h(
					'div',
					{ class: 'wpscb-code-row' },
					cmd ? h( 'code', { class: 'wpscb-code', dir: 'ltr', text: cmd } ) : spinner( __( 'Generating a link code…', 'wpscb-telegram' ) ),
					copyBtn
				),
				h( 'p', { class: 'wpscb-waiting' }, spinner( __( 'Waiting for the command… this page updates automatically.', 'wpscb-telegram' ) ) ),
				h( 'p', { class: 'wpscb-help', text: __( 'The code works once. If it expired, go back one step and continue again to get a new one.', 'wpscb-telegram' ) } ),
				tg.last_error ? notice( tg.last_error, 'error' ) : null,
				h(
					'div',
					{ class: 'wpscb-step-actions' },
					button( __( 'Back', 'wpscb-telegram' ), {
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
					__( 'Linked to “%s”.', 'wpscb-telegram' ),
					tg.chat_title || tg.chat_id || ''
				),
			} );
		}

		/* Step 4 — done */
		function doneBody() {
			var testBtn = button( __( 'Send test message', 'wpscb-telegram' ), {
				onClick: function () {
					setBusy( testBtn, true, __( 'Sending…', 'wpscb-telegram' ) );
					api( 'admin/channels/telegram/test', 'POST', {} )
						.then( function ( res ) {
							toast( ( res && res.message ) || __( 'Test message sent.', 'wpscb-telegram' ), res && res.ok === false ? 'error' : 'success' );
						} )
						.catch( function ( err ) {
							toast( errMsg( err ), 'error' );
						} )
						.then( function () {
							setBusy( testBtn, false );
						} );
				},
			} );
			var disconnectBtn = button( __( 'Disconnect', 'wpscb-telegram' ), {
				variant: 'outline',
				className: 'wpscb-btn-danger-outline',
				onClick: function () {
					confirmDialog( {
						title: __( 'Disconnect Telegram?', 'wpscb-telegram' ),
						message: __( 'The bot token and chat link are removed. Website chats continue in the Inbox. You can connect again at any time.', 'wpscb-telegram' ),
						confirmText: __( 'Disconnect', 'wpscb-telegram' ),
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
								toast( __( 'Telegram disconnected.', 'wpscb-telegram' ) );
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
						__( 'Chats are delivered to %1$s via %2$s.', 'wpscb-telegram' ),
						h( 'strong', { text: tg.chat_title || String( tg.chat_id || '' ) } ),
						h( 'strong', { dir: 'ltr', text: tg.bot_username ? '@' + tg.bot_username : '' } )
					)
				),
				h(
					'p',
					{ class: 'wpscb-help', text: tg.mode === 'private'
						? __( 'Reply to the bot’s messages to answer visitors.', 'wpscb-telegram' )
						: __( 'Each visitor gets a topic in the group. Agents just write in the topic; use Claim and Close buttons or /close.', 'wpscb-telegram' ) }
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
			var titles = [
				__( 'Create a bot and paste its token', 'wpscb-telegram' ),
				__( 'Choose how your team answers', 'wpscb-telegram' ),
				__( 'Link the chat', 'wpscb-telegram' ),
				__( 'Done — test the connection', 'wpscb-telegram' ),
			];
			clear( wizard );
			wizard.appendChild(
				stepItem( 1, titles[ 0 ], {
					body: tokenBody,
					summary: function () {
						return ui.replaceToken && s < 4 ? tokenBody() : tokenSummary();
					},
				} )
			);
			wizard.appendChild( stepItem( 2, titles[ 1 ], { body: modeBody, summary: modeSummary } ) );
			wizard.appendChild( stepItem( 3, titles[ 2 ], { body: linkBody, summary: linkSummary } ) );
			wizard.appendChild( stepItem( 4, titles[ 3 ], { body: doneBody } ) );
			renderAdvanced();

			// The rebuild destroyed the focused control: on a step change (not the first render),
			// move focus to the new step's heading and announce where the user is now.
			var changed = lastStep !== null && lastStep !== s;
			lastStep = s;
			if ( changed ) {
				var heading = wizard.querySelector( '.wpscb-step.is-current .wpscb-step-title' );
				if ( heading && visible ) {
					heading.focus();
				}
				announce(
					sprintf(
						/* translators: 1: current step number, 2: total number of steps, 3: step title. */
						__( 'Step %1$d of %2$d: %3$s', 'wpscb-telegram' ),
						s,
						titles.length,
						titles[ s - 1 ]
					)
				);
			}
		}

		/* Advanced */
		var advRendered = false;
		var advControls = {};
		var advStatus = h( 'div', { class: 'wpscb-adv-status' } );
		function renderAdvanced() {
			if ( ! advRendered ) {
				advRendered = true;
				var webhookExplain = h( 'p', { class: 'wpscb-setting-description wpscb-wide-desc', text: __( 'Webhook: Telegram pushes messages to your site instantly (needs public HTTPS). Polling: your site asks Telegram for new messages every minute via WP-Cron and while visitors are chatting — use it on local or firewalled hosts without public HTTPS.', 'wpscb-telegram' ) } );
				var modeGroup = radioGroup( uid( 'wpscb-tg-um' ), [
					{ value: 'webhook', label: __( 'Webhook (recommended)', 'wpscb-telegram' ) },
					{ value: 'polling', label: __( 'Polling', 'wpscb-telegram' ) },
				], tg.update_mode || 'webhook', null, __( 'Update mode', 'wpscb-telegram' ) );
				var apiId = uid( 'wpscb-tg-api' );
				var apiInput = h( 'input', { type: 'url', id: apiId, class: 'wpscb-input wpscb-input-wide', dir: 'ltr', placeholder: 'https://api.telegram.org', value: tg.api_base || '' } );
				advControls.mode = modeGroup;
				advControls.api = apiInput;
				var advErr = h( 'p', { class: 'wpscb-field-msg is-error', role: 'alert', hidden: true } );
				var saveBtn = button( __( 'Save advanced settings', 'wpscb-telegram' ), {
					variant: 'outline',
					onClick: function () {
						var base = apiInput.value.trim().replace( /\/+$/, '' );
						advErr.hidden = true;
						if ( base && ! /^https:\/\//i.test( base ) ) {
							advErr.textContent = __( 'The API base must start with https://.', 'wpscb-telegram' );
							advErr.hidden = false;
							return;
						}
						setBusy( saveBtn, true, __( 'Saving…', 'wpscb-telegram' ) );
						api( 'admin/channels/telegram', 'POST', { update_mode: modeGroup.getValue() || 'webhook', api_base: base } )
							.then( function ( res ) {
								setState( res );
								toast( __( 'Advanced settings saved.', 'wpscb-telegram' ) );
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
					h( 'summary', { text: __( 'Advanced', 'wpscb-telegram' ) } ),
					h(
						'div',
						{ class: 'wpscb-adv-body' },
						h( 'div', { class: 'wpscb-setting-row is-stacked' }, h( 'div', { class: 'wpscb-setting-text' }, h( 'span', { class: 'wpscb-setting-label', text: __( 'Update mode', 'wpscb-telegram' ) } ), webhookExplain ), modeGroup ),
						h(
							'div',
							{ class: 'wpscb-setting-row is-stacked' },
							h(
								'div',
								{ class: 'wpscb-setting-text' },
								h( 'label', { for: apiId, text: __( 'Telegram API base URL', 'wpscb-telegram' ) } ),
								h(
									'p',
									{ class: 'wpscb-setting-description wpscb-wide-desc' },
									fmt(
										/* translators: %s: path to the relay README file inside the plugin. */
										__( 'Leave empty to use https://api.telegram.org. If your host cannot reach Telegram, deploy the optional free Cloudflare Worker relay described in %s (inside the plugin folder) and paste its URL here.', 'wpscb-telegram' ),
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
						h( 'span', { class: 'wpscb-kv-label', text: __( 'Webhook URL', 'wpscb-telegram' ) } ),
						h( 'code', { class: 'wpscb-code', dir: 'ltr', text: tg.webhook_url } ),
						tg.configured
							? pill( tg.webhook_ok ? __( 'Webhook active', 'wpscb-telegram' ) : __( 'Webhook not registered', 'wpscb-telegram' ), tg.webhook_ok ? 'ok' : 'warning' )
							: null
					)
				);
			}
			if ( tg.last_error ) {
				rows.push(
					h(
						'div',
						{ class: 'wpscb-kv' },
						h( 'span', { class: 'wpscb-kv-label', text: __( 'Last error', 'wpscb-telegram' ) } ),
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

	window.WPSCB_CHAT_ADMIN_TABS = window.WPSCB_CHAT_ADMIN_TABS || [];
	window.WPSCB_CHAT_ADMIN_TABS.push( {
		key: 'telegram',
		label: __( 'Telegram', 'wpscb-telegram' ),
		aliases: [ 'telegram' ],
		render: TelegramTab,
	} );
} )( window, document );
