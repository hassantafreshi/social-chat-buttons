/**
 * Social Chat Buttons – visitor live chat bundle (v2.0).
 *
 * Lazy-loaded by front.js on first interaction. Exposes
 *   window.WPSCB_CHAT = { mount(containerEl, options), unmount() }
 * options = { config: WPSCB_FRONT.chat, position: 'left'|'right', onBack?: fn, onClose?: fn }
 *
 * No dependencies. Server-provided text is only ever inserted with textContent /
 * createTextNode (the single exception is i18n.poweredBy, which is escaped server-side).
 * See docs/live-chat-architecture.md for the REST contract.
 */
(function (w, d) {
	'use strict';

	if (w.WPSCB_CHAT) return;

	const EN = {
		chatWithUs: 'Chat with us',
		replyTime: 'We typically reply in a few minutes',
		online: 'Online',
		away: 'Away',
		offline: 'Offline',
		weAreAway: 'We are away right now',
		backAt: 'Back %s',
		typeMessage: 'Type a message…',
		send: 'Send',
		yourName: 'Your name',
		yourEmail: 'Your email',
		emailOptional: 'Email (optional)',
		consentLabel: 'I agree to the privacy policy',
		startChat: 'Start chat',
		leaveMessage: 'Leave a message',
		stillWaiting: 'Sorry for the wait. Our team has not replied yet.',
		continueOnWhatsApp: 'Continue on WhatsApp',
		emailUs: 'Get the answer by email',
		emailTranscript: 'Email transcript',
		transcriptSent: 'Transcript sent.',
		newConversation: 'Start new conversation',
		endConversation: 'End conversation',
		conversationClosed: 'This conversation has ended.',
		sending: 'Sending…',
		failed: 'Not sent',
		retry: 'Retry',
		close: 'Close',
		back: 'Back',
		you: 'You',
		today: 'Today',
		offlineThanks: 'Thanks! We will get back to you as soon as possible.',
		requiredField: 'This field is required.',
		invalidEmail: 'Please enter a valid email address.',
		orContinueIn: 'or continue in',
		errorGeneric: 'Something went wrong. Please try again.',
		rateLimited: 'Too many messages. Please wait a moment.',
		spamBlocked: 'Your message could not be sent.',
		tooLong: 'Your message is too long.',
		consentRequired: 'Please accept the privacy terms.',
		emailRequired: 'Please enter your email address.',
		chatDisabled: 'Chat is not available right now.',
		menu: 'Menu',
	};

	const ERR = {
		rate_limited: 'rateLimited',
		spam: 'spamBlocked',
		too_long: 'tooLong',
		invalid_email: 'invalidEmail',
		consent_required: 'consentRequired',
		email_required: 'emailRequired',
		chat_disabled: 'chatDisabled',
		empty_message: 'requiredField',
		name_required: 'requiredField',
	};
	const FIELD_OF = { invalid_email: 'email', email_required: 'email', consent_required: 'consent', name_required: 'name' };

	const MAX_LEN = 2000;
	const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	const URL_RE = /\bhttps?:\/\/[^\s<>"'`]+/gi;
	const LANG = d.documentElement.getAttribute('lang') || undefined;
	const SVG = ' viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="';
	const ICONS = {
		back: '<svg' + SVG + 'M15.4 7.4 14 6l-6 6 6 6 1.4-1.4-4.6-4.6z"/></svg>',
		close: '<svg' + SVG + 'M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4l5.6 5.6L5 17.6 6.4 19l5.6-5.6 5.6 5.6 1.4-1.4-5.6-5.6z"/></svg>',
		menu: '<svg' + SVG + 'M12 8a2 2 0 1 0 0-4 2 2 0 0 0 0 4zm0 2a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm0 6a2 2 0 1 0 0 4 2 2 0 0 0 0-4z"/></svg>',
		send: '<svg' + SVG + 'M3.4 20.4 21 12 3.4 3.6v6.5l12.6 1.9-12.6 1.9z"/></svg>',
	};

	const mem = {};
	let uidN = 0;
	let instance = null;

	/* ---------- small helpers ---------- */

	function lsGet(k) {
		let v = null;
		try { v = w.localStorage.getItem(k); } catch (e) {}
		return null === v && Object.prototype.hasOwnProperty.call(mem, k) ? mem[k] : v;
	}

	function lsSet(k, v) {
		mem[k] = String(v);
		try { w.localStorage.setItem(k, String(v)); } catch (e) {}
	}

	function visitorToken() {
		let tok = lsGet('wpscb_visitor');
		if (! tok || ! /^[0-9a-f]{64}$/.test(tok)) {
			const a = new Uint8Array(32);
			w.crypto.getRandomValues(a);
			tok = Array.from(a, (b) => (b < 16 ? '0' : '') + b.toString(16)).join('');
			lsSet('wpscb_visitor', tok);
		}
		return tok;
	}

	function uid(p) {
		uidN++;
		return 'wpscb-chat-' + p + '-' + uidN;
	}

	/** Create an element. attrs: class, text, on<event>, booleans (true → empty attr, false/null → skipped). */
	function h(tag, attrs, kids) {
		const n = d.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach((k) => {
				const v = attrs[k];
				if (null == v || false === v) return;
				if ('class' === k) {
					n.className = v;
				} else if ('text' === k) {
					n.textContent = v;
				} else if ('on' === k.slice(0, 2) && 'function' === typeof v) {
					n.addEventListener(k.slice(2), v);
				} else {
					n.setAttribute(k, true === v ? '' : String(v));
				}
			});
		}
		(kids || []).forEach((c) => {
			if (null != c && false !== c) n.appendChild('string' === typeof c ? d.createTextNode(c) : c);
		});
		return n;
	}

	function safeUrl(u) {
		if (! u) return '';
		try {
			const x = new URL(String(u), w.location.href);
			return /^https?:$/.test(x.protocol) ? x.href : '';
		} catch (e) {
			return '';
		}
	}

	/** Append text to node, turning http(s) URLs into safe links. */
	function richText(node, text) {
		const s = null == text ? '' : String(text);
		let last = 0;
		s.replace(URL_RE, (m, idx) => {
			let url = m;
			const trail = url.match(/[.,!?;:)\]}]+$/);
			if (trail) url = url.slice(0, -trail[0].length);
			node.appendChild(d.createTextNode(s.slice(last, idx)));
			const href = safeUrl(url);
			node.appendChild(href ? h('a', { href, target: '_blank', rel: 'noopener nofollow ugc', text: url }) : d.createTextNode(url));
			last = idx + url.length;
			return m;
		});
		node.appendChild(d.createTextNode(s.slice(last)));
	}

	function parseDate(iso) {
		const dt = iso ? new Date(iso) : new Date();
		return isNaN(dt.getTime()) ? new Date() : dt;
	}

	function fmt(date, o) {
		try {
			return new Intl.DateTimeFormat(LANG, o).format(date);
		} catch (e) {
			try {
				return new Intl.DateTimeFormat(undefined, o).format(date);
			} catch (e2) {
				return date.toLocaleString();
			}
		}
	}

	function sameDay(a, b) {
		return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
	}

	function isAbort(e) {
		return e && 'AbortError' === e.name;
	}

	function isSendKey(e) {
		return 'Enter' === e.key && ! e.shiftKey && ! e.isComposing && 229 !== e.keyCode;
	}

	function submitForm(form) {
		if (form.requestSubmit) {
			form.requestSubmit();
		} else {
			form.dispatchEvent(new Event('submit', { cancelable: true }));
		}
	}

	/* ---------- chat instance ---------- */

	function create(container, opts) {
		const cfg = opts.config || {};
		const set = cfg.settings || {};
		const L = cfg.i18n || {};
		const t = (k) => (null != L[k] && '' !== L[k] ? String(L[k]) : EN[k] || '');
		const ac = 'function' === typeof AbortController ? new AbortController() : null;
		const cleanup = [];
		const ids = new Set();
		const known = { name: '', email: '' };

		let alive = true;
		let status = null;
		let conv = null;
		let view = '';
		let fields = null;
		let forceEmail = false;
		let busy = false;
		let lastId = 0;
		let lastSender = '';
		let lastVisitorAt = 0;
		let firstVisitorAt = 0;
		let agentReplied = false;
		let idle = 0;
		let polling = false;
		let pollErrors = 0;
		let pollTimer = 0;
		let waitTimer = 0;
		let noticeTimer = 0;
		let waitShown = false;
		let waitCard = null;
		let thanksShown = false;
		let shownAt = Date.now();
		let dayKey = '';
		let lastAuthor = '';
		let agentSig = '';

		/* --- skeleton --- */
		const titleId = uid('title');
		const menuId = uid('menu');
		const root = h('section', {
			class: 'wpscb-chat wpscb-chat--' + ('left' === opts.position ? 'left' : 'right'),
			tabindex: '-1',
			'aria-labelledby': titleId,
		});
		const head = h('div', { class: 'wpscb-chat-head' });
		if ('function' === typeof opts.onBack) head.appendChild(iconBtn('back', t('back'), () => opts.onBack(), 'wpscb-chat-back'));
		const avatars = h('div', { class: 'wpscb-chat-avatars', 'aria-hidden': 'true', hidden: true });
		const dot = h('span', { class: 'wpscb-chat-dot', 'aria-hidden': 'true' });
		const statusText = h('span', { class: 'wpscb-chat-status-text' });
		head.appendChild(avatars);
		head.appendChild(h('div', { class: 'wpscb-chat-heading' }, [
			h('h2', { class: 'wpscb-chat-title', id: titleId, text: set.header_title || t('chatWithUs') }),
			h('div', { class: 'wpscb-chat-status' }, [dot, statusText]),
		]));
		const menuBtn = iconBtn('menu', t('menu'), toggleMenu, 'wpscb-chat-menu-btn');
		menuBtn.setAttribute('aria-expanded', 'false');
		menuBtn.setAttribute('aria-controls', menuId);
		menuBtn.hidden = true;
		const endItem = h('button', { type: 'button', class: 'wpscb-chat-menu-item', text: t('endConversation'), onclick: onEnd });
		const menu = h('div', { class: 'wpscb-chat-menu', id: menuId, hidden: true }, [
			h('button', { type: 'button', class: 'wpscb-chat-menu-item', text: t('emailTranscript'), onclick: onTranscript }),
			endItem,
		]);
		head.appendChild(menuBtn);
		head.appendChild(iconBtn('close', t('close'), requestClose, 'wpscb-chat-close'));
		head.appendChild(menu);

		const notice = h('div', { class: 'wpscb-chat-notice', role: 'alert' });
		const live = h('div', { class: 'wpscb-chat-sr', role: 'status', 'aria-live': 'polite' });
		const log = h('div', { class: 'wpscb-chat-log', role: 'log', 'aria-live': 'polite', 'aria-relevant': 'additions', 'aria-labelledby': titleId });
		const extra = h('div', { class: 'wpscb-chat-extra' });
		const scroller = h('div', { class: 'wpscb-chat-scroll' }, [log, extra]);
		const ta = h('textarea', {
			class: 'wpscb-chat-input',
			rows: '1',
			maxlength: String(MAX_LEN),
			dir: 'auto',
			placeholder: t('typeMessage'),
			'aria-label': t('typeMessage'),
		});
		const sendBtn = iconBtn('send', t('send'), null, 'wpscb-chat-send');
		sendBtn.type = 'submit';
		const composer = h('form', { class: 'wpscb-chat-composer', novalidate: true, hidden: true }, [hpField(), ta, sendBtn]);
		const foot = h('div', { class: 'wpscb-chat-foot' });
		if (L.poweredBy) {
			foot.innerHTML = String(L.poweredBy); // Server-escaped HTML (contract exception).
		}
		[head, notice, scroller, composer, foot, live].forEach((n) => root.appendChild(n));

		ta.addEventListener('input', grow);
		ta.addEventListener('keydown', (e) => {
			if (isSendKey(e)) {
				e.preventDefault();
				submitForm(composer);
			}
		});
		composer.addEventListener('submit', (e) => {
			e.preventDefault();
			onComposerSubmit();
		});
		root.addEventListener('keydown', onKey);

		listen(d, 'visibilitychange', () => {
			if (d.hidden) {
				clearTimeout(pollTimer);
				pollTimer = 0;
			} else {
				schedule(300);
			}
		});
		listen(d, 'click', (e) => {
			if (! menu.hidden && ! menu.contains(e.target) && ! menuBtn.contains(e.target)) closeMenu(false);
		});
		// Keep the composer above the on-screen keyboard (mobile full-screen layout uses these vars).
		const vv = w.visualViewport;
		if (vv) {
			const fit = () => {
				root.style.setProperty('--wpscb-chat-vh', vv.height + 'px');
				root.style.setProperty('--wpscb-chat-vt', vv.offsetTop + 'px');
			};
			fit();
			listen(vv, 'resize', fit);
			listen(vv, 'scroll', fit);
		}
		// Body scroll lock; the CSS only applies it at ≤480px where the panel is full-screen.
		d.documentElement.classList.add('wpscb-chat-lock');
		cleanup.push(() => d.documentElement.classList.remove('wpscb-chat-lock'));

		container.appendChild(root);
		lsSet('wpscb_unread', '0');
		root.focus({ preventScroll: true });
		init();

		/* --- lifecycle --- */

		async function init() {
			setView('loading');
			root.setAttribute('aria-busy', 'true');
			const settle = (p) => p.then((v) => ({ v }), (e) => ({ e }));
			const res = await Promise.all([settle(api('GET', 'chat/status')), settle(api('GET', 'chat/conversation'))]);
			if (! alive) return;
			root.removeAttribute('aria-busy');
			const s = res[0];
			const c = res[1];
			if ((s.e && 'chat_disabled' === s.e.code) || (c.e && 'chat_disabled' === c.e.code)) {
				disable();
				return;
			}
			if (s.v) status = s.v;
			const data = c.v || {};
			updateHeader();
			renderGreeting();
			if (data.conversation) {
				startConversation(data.conversation);
				addMessages(data.messages, false);
				if ('open' === conv.status) {
					setView('chat');
					if (false === conv.online && ! agentReplied) showThanks(false);
					armWait();
					schedule();
				} else {
					setView('closed');
				}
			} else {
				setView('intro');
				if (c.e && ! isAbort(c.e)) showNotice(errText(c.e));
			}
			scrollEnd(true);
			focusFirst();
		}

		function destroy() {
			if (! alive) return;
			alive = false;
			clearTimeout(pollTimer);
			clearTimeout(waitTimer);
			clearTimeout(noticeTimer);
			if (ac) {
				try { ac.abort(); } catch (e) {}
			}
			cleanup.forEach((fn) => {
				try { fn(); } catch (e) {}
			});
			if (root.parentNode) root.parentNode.removeChild(root);
		}

		function requestClose() {
			if ('function' === typeof opts.onClose) {
				opts.onClose();
			} else {
				destroy();
			}
		}

		function listen(target, ev, fn) {
			target.addEventListener(ev, fn);
			cleanup.push(() => target.removeEventListener(ev, fn));
		}

		/* --- network --- */

		function api(method, path, body, query) {
			let url = (cfg.restUrl || '') + path;
			if (query) {
				url += (url.indexOf('?') >= 0 ? '&' : '?') + query; // Works with ?rest_route= bases too.
			}
			const headers = { Accept: 'application/json' };
			if ('chat/status' !== path) {
				try { headers['X-WPSCB-Visitor'] = visitorToken(); } catch (e) { return Promise.reject(e); }
			}
			if (body) headers['Content-Type'] = 'application/json';
			return fetch(url, {
				method,
				headers,
				body: body ? JSON.stringify(body) : undefined,
				credentials: 'omit',
				cache: 'no-store',
				signal: ac ? ac.signal : undefined,
			}).then((r) => r.text().then((txt) => {
				let data = null;
				try { data = txt ? JSON.parse(txt) : null; } catch (e) {}
				if (! r.ok) {
					const err = new Error((data && data.message) || 'HTTP ' + r.status);
					err.code = (data && data.code) || (429 === r.status ? 'rate_limited' : 'http_' + r.status);
					err.status = r.status;
					throw err;
				}
				return data || {};
			}));
		}

		function errText(e) {
			const k = e && ERR[e.code];
			return t(k || 'errorGeneric');
		}

		function hpValue() {
			let v = '';
			root.querySelectorAll('input[name="hp"]').forEach((i) => {
				if (i.value) v = i.value;
			});
			return v;
		}

		/* --- polling --- */

		function schedule(delay) {
			clearTimeout(pollTimer);
			pollTimer = 0;
			if (! alive || ! conv || 'open' !== conv.status || d.hidden || 'disabled' === view) return;
			pollTimer = setTimeout(poll, null != delay ? delay : nextDelay());
		}

		function nextDelay() {
			if (pollErrors) return Math.min(60000, 10000 * Math.pow(2, pollErrors - 1));
			if ('visitor' === lastSender) {
				const waited = Date.now() - lastVisitorAt;
				if (waited < 120000) return 3000;
				return waited < 600000 ? 10000 : 30000;
			}
			return idle < 6 ? 10000 : 30000;
		}

		async function poll() {
			pollTimer = 0;
			if (! alive || polling || ! conv) return;
			polling = true;
			try {
				const r = await api('GET', 'chat/messages', null, 'after=' + encodeURIComponent(lastId));
				if (! alive) return;
				pollErrors = 0;
				if (r.conversation) startConversation(r.conversation);
				idle = addMessages(r.messages, true) ? 0 : idle + 1;
				if ('open' !== conv.status) {
					clearTimeout(waitTimer);
					setView('closed');
					return;
				}
			} catch (e) {
				if (! alive || isAbort(e)) return;
				if ('no_conversation' === e.code) {
					conv.status = 'closed';
					setView('closed');
					return;
				}
				if ('chat_disabled' === e.code) {
					disable();
					return;
				}
				pollErrors++;
			} finally {
				polling = false;
			}
			schedule();
		}

		/* --- conversation state --- */

		function isOnline() {
			if (status) return !! status.online;
			return !! (conv && conv.online);
		}

		function startConversation(c) {
			if (! c) return false;
			const isNew = ! conv || conv.id !== c.id;
			conv = c;
			if (isNew) {
				firstVisitorAt = 0;
				agentReplied = false;
				waitShown = false;
				thanksShown = false;
				clearTimeout(waitTimer);
			}
			const sig = JSON.stringify(c.agent || null);
			if (isNew || sig !== agentSig) {
				agentSig = sig;
				updateHeader();
			}
			menuBtn.hidden = false;
			return isNew;
		}

		function track(m, isLive) {
			const at = isLive ? Date.now() : parseDate(m.created_at).getTime();
			if ('visitor' === m.sender) {
				lastSender = 'visitor';
				lastVisitorAt = at;
				if (! firstVisitorAt) firstVisitorAt = at;
			} else if ('agent' === m.sender) {
				lastSender = 'agent';
				agentReplied = true;
				clearTimeout(waitTimer);
				if (waitCard) {
					waitCard.remove();
					waitCard = null;
				}
			}
		}

		function addMessages(list, isLive) {
			let added = 0;
			const stick = nearBottom();
			(list || []).forEach((m) => {
				if (! m || null == m.id || ids.has(m.id)) return;
				ids.add(m.id);
				if (+m.id > lastId) lastId = +m.id;
				const n = placeMessage(m.sender, m.author, m.text, parseDate(m.created_at));
				n.setAttribute('data-id', m.id);
				track(m, isLive);
				added++;
			});
			if (added) scrollEnd(stick || ! isLive);
			return added;
		}

		/* --- rendering --- */

		function setView(v) {
			view = v;
			extra.textContent = '';
			fields = null;
			waitCard = null;
			menuBtn.hidden = ! conv || 'disabled' === v;
			endItem.hidden = ! conv || 'open' !== conv.status;
			if (! menu.hidden) closeMenu(false);
			const pf = prechat();
			composer.hidden = ! ('chat' === v || ('intro' === v && 'off' === pf));
			if ('loading' === v) {
				extra.appendChild(h('div', { class: 'wpscb-chat-typing', 'aria-hidden': 'true' }, [h('span'), h('span'), h('span')]));
			} else if ('intro' === v) {
				buildIntro(pf);
			} else if ('closed' === v) {
				extra.appendChild(card([
					h('p', { class: 'wpscb-chat-card-text', text: t('conversationClosed') }),
					h('button', { type: 'button', class: 'wpscb-chat-btn wpscb-chat-btn--primary', text: t('newConversation'), onclick: startNew }),
				]));
			}
		}

		function updateHeader() {
			const online = isOnline();
			const next = status && status.next_online;
			dot.classList.toggle('is-online', online);
			dot.title = online ? t('online') : (next ? t('away') : t('offline'));
			let txt = '';
			if (status || conv) {
				if (online) {
					txt = t('online');
					const rt = (status && status.reply_time_text) || set.reply_time_text || t('replyTime');
					txt += rt ? ' · ' + rt : '';
				} else {
					txt = t('weAreAway');
					const b = next ? backText(next) : '';
					txt += b ? ' · ' + b : '';
				}
			}
			statusText.textContent = txt;

			avatars.textContent = '';
			const list = [];
			const seen = {};
			const push = (a) => {
				if (a && a.name && ! seen[a.name]) {
					seen[a.name] = 1;
					list.push(a);
				}
			};
			push(conv && conv.agent);
			if (online && status && Array.isArray(status.agents)) status.agents.forEach(push);
			list.slice(0, 3).forEach((a) => {
				const src = safeUrl(a.photo);
				avatars.appendChild(src ?
					h('img', { class: 'wpscb-chat-avatar', src, alt: '', loading: 'lazy' }) :
					h('span', { class: 'wpscb-chat-avatar', text: Array.from(String(a.name).trim())[0] || '?' }));
			});
			avatars.hidden = ! avatars.firstChild;
		}

		function backText(iso) {
			const dt = new Date(iso);
			if (isNaN(dt.getTime())) return '';
			const now = new Date();
			const o = { hour: 'numeric', minute: '2-digit' };
			if (! sameDay(dt, now)) {
				if (dt - now < 6 * 864e5) {
					o.weekday = 'long';
				} else {
					o.month = 'short';
					o.day = 'numeric';
				}
			}
			const s = fmt(dt, o);
			const tpl = t('backAt');
			return tpl.indexOf('%s') >= 0 ? tpl.replace('%s', s) : tpl + ' ' + s;
		}

		function dayLabel(dt) {
			const now = new Date();
			if (sameDay(dt, now)) return t('today');
			const y = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
			if (sameDay(dt, y) && w.Intl && Intl.RelativeTimeFormat) {
				try {
					return new Intl.RelativeTimeFormat(LANG, { numeric: 'auto' }).format(-1, 'day');
				} catch (e) {}
			}
			const o = { weekday: 'short', month: 'short', day: 'numeric' };
			if (dt.getFullYear() !== now.getFullYear()) o.year = 'numeric';
			return fmt(dt, o);
		}

		function renderGreeting() {
			const old = log.querySelector('.wpscb-chat-greeting');
			if (old) old.remove();
			const away = status && status.next_online;
			const text = isOnline() ? set.greeting : (away ? set.away_text || set.offline_text : set.offline_text || set.away_text);
			if (! text) return;
			const b = h('div', { class: 'wpscb-chat-bubble', dir: 'auto' });
			richText(b, text);
			log.insertBefore(h('div', { class: 'wpscb-chat-msg wpscb-chat-msg--agent wpscb-chat-greeting' }, [b]), log.firstChild);
		}

		function placeMessage(sender, author, text, date) {
			const k = date.getFullYear() + '-' + date.getMonth() + '-' + date.getDate();
			if (k !== dayKey) {
				dayKey = k;
				lastAuthor = '';
				log.appendChild(h('div', { class: 'wpscb-chat-day', text: dayLabel(date) }));
			}
			const s = 'agent' === sender || 'system' === sender ? sender : 'visitor';
			const n = h('div', { class: 'wpscb-chat-msg wpscb-chat-msg--' + s });
			if ('agent' === s && author && author !== lastAuthor) {
				n.appendChild(h('div', { class: 'wpscb-chat-author', text: author }));
			}
			lastAuthor = 'agent' === s ? author || '' : '';
			if ('visitor' === s) {
				n.appendChild(h('span', { class: 'wpscb-chat-sr', text: t('you') + ': ' }));
			}
			const b = h('div', { class: 'wpscb-chat-bubble', dir: 'auto' });
			richText(b, text);
			n.appendChild(b);
			if ('system' !== s) {
				n.appendChild(h('div', { class: 'wpscb-chat-meta' }, [timeEl(date)]));
			}
			log.appendChild(n);
			return n;
		}

		function timeEl(date) {
			return h('time', { datetime: date.toISOString(), text: fmt(date, { hour: 'numeric', minute: '2-digit' }) });
		}

		function card(kids, cls) {
			return h('div', { class: 'wpscb-chat-card' + (cls ? ' ' + cls : '') }, kids);
		}

		function hpField() {
			const id = uid('hp');
			return h('div', { class: 'wpscb-chat-hp', 'aria-hidden': 'true' }, [
				h('label', { for: id, text: 'Website' }),
				h('input', { type: 'text', id, name: 'hp', tabindex: '-1', autocomplete: 'off', value: '' }),
			]);
		}

		/* --- intro / pre-chat --- */

		function prechat() {
			const p = set.prechat_form;
			return 'optional' === p || 'required' === p ? p : 'off';
		}

		function buildFields() {
			const pf = prechat();
			const emailReq = 'required' === pf || forceEmail || (! isOnline() && !! set.require_email_offline);
			const f = { node: h('div', { class: 'wpscb-chat-fields' }), items: {}, count: 0 };
			if ('off' !== pf) addField(f, 'name', 'text', t('yourName'), 'required' === pf, known.name);
			if ('off' !== pf || emailReq) addField(f, 'email', 'email', emailReq ? t('yourEmail') : t('emailOptional'), emailReq, known.email);
			const ct = String(set.consent_text || '').trim();
			if (ct) {
				const id = uid('consent');
				const err = h('div', { class: 'wpscb-chat-ferr', id: id + '-err' });
				const cb = h('input', { type: 'checkbox', id, name: 'consent', 'aria-required': 'true', 'aria-describedby': id + '-txt ' + id + '-err' });
				const privacy = safeUrl(set.privacy_url);
				// consent_text explains the processing (linked to privacy_url); i18n.consentLabel labels the checkbox.
				f.node.appendChild(h('p', { class: 'wpscb-chat-consent-text', id: id + '-txt', dir: 'auto' }, [
					privacy ? h('a', { href: privacy, target: '_blank', rel: 'noopener', text: ct }) : ct,
				]));
				f.node.appendChild(h('div', { class: 'wpscb-chat-consent' }, [
					cb,
					h('div', {}, [h('label', { for: id, text: t('consentLabel') }), err]),
				]));
				f.items.consent = { input: cb, err, required: true };
				f.count++;
			}
			f.validate = () => {
				let first = null;
				const fail = (it, msg) => {
					it.err.textContent = msg;
					it.input.setAttribute('aria-invalid', 'true');
					first = first || it.input;
				};
				Object.keys(f.items).forEach((k) => {
					f.items[k].err.textContent = '';
					f.items[k].input.removeAttribute('aria-invalid');
				});
				const it = f.items;
				if (it.name && it.name.required && ! it.name.input.value.trim()) fail(it.name, t('requiredField'));
				if (it.email) {
					const v = it.email.input.value.trim();
					if (! v && it.email.required) {
						fail(it.email, t('requiredField'));
					} else if (v && ! EMAIL_RE.test(v)) {
						fail(it.email, t('invalidEmail'));
					}
				}
				if (it.consent && ! it.consent.input.checked) fail(it.consent, t('consentRequired'));
				if (first) first.focus();
				return ! first;
			};
			f.values = () => {
				const out = {};
				if (f.items.name && f.items.name.input.value.trim()) out.name = f.items.name.input.value.trim();
				if (f.items.email && f.items.email.input.value.trim()) out.email = f.items.email.input.value.trim();
				if (f.items.consent) out.consent = !! f.items.consent.input.checked;
				return out;
			};
			f.setError = (key, msg) => {
				const it = key && f.items[key];
				if (! it) return false;
				it.err.textContent = msg;
				it.input.setAttribute('aria-invalid', 'true');
				it.input.focus();
				return true;
			};
			return f;
		}

		function addField(f, key, type, label, required, value) {
			const id = uid(key);
			const err = h('div', { class: 'wpscb-chat-ferr', id: id + '-err' });
			const input = h('input', {
				type,
				id,
				name: key,
				autocomplete: key,
				maxlength: '190',
				required,
				'aria-required': required ? 'true' : null,
				'aria-describedby': id + '-err',
				inputmode: 'email' === type ? 'email' : null,
				dir: 'email' === type ? 'ltr' : 'auto',
				spellcheck: 'email' === type ? 'false' : null,
			});
			input.value = value || '';
			f.node.appendChild(h('div', { class: 'wpscb-chat-field' }, [
				h('label', { for: id }, [label, required ? h('span', { 'aria-hidden': 'true', text: ' *' }) : null]),
				input,
				err,
			]));
			f.items[key] = { input, err, required };
			f.count++;
		}

		function buildIntro(pf) {
			shownAt = Date.now();
			const f = buildFields();
			fields = f;
			if ('off' === pf) {
				if (f.count) extra.appendChild(card([f.node]));
				return;
			}
			const id = uid('msg');
			const area = h('textarea', { id, class: 'wpscb-chat-input wpscb-chat-input--block', rows: '3', maxlength: String(MAX_LEN), dir: 'auto', 'aria-describedby': id + '-err' });
			const areaErr = h('div', { class: 'wpscb-chat-ferr', id: id + '-err' });
			const submit = h('button', { type: 'submit', class: 'wpscb-chat-btn wpscb-chat-btn--primary', text: isOnline() ? t('startChat') : t('leaveMessage') });
			const form = h('form', { class: 'wpscb-chat-card wpscb-chat-prechat', novalidate: true }, [
				f.node,
				h('div', { class: 'wpscb-chat-field' }, [h('label', { for: id, text: t('typeMessage') }), area, areaErr]),
				hpField(),
				submit,
			]);
			area.addEventListener('keydown', (e) => {
				if (isSendKey(e)) {
					e.preventDefault();
					submitForm(form);
				}
			});
			form.addEventListener('submit', (e) => {
				e.preventDefault();
				areaErr.textContent = '';
				area.removeAttribute('aria-invalid');
				if (! f.validate()) return;
				if (! area.value.trim()) {
					areaErr.textContent = t('requiredField');
					area.setAttribute('aria-invalid', 'true');
					area.focus();
					return;
				}
				sendFirst(area.value, f, submit);
			});
			extra.appendChild(form);
		}

		/* --- sending --- */

		function onComposerSubmit() {
			const text = ta.value;
			if (! text.trim() || busy) return;
			if (! conv || 'open' !== conv.status) {
				if (fields && ! fields.validate()) return;
				sendFirst(text, fields, sendBtn);
				return;
			}
			ta.value = '';
			grow();
			sendMsg(text);
		}

		async function sendFirst(raw, f, btn) {
			const text = raw.trim();
			if (text.length > MAX_LEN) {
				showNotice(t('tooLong'));
				return;
			}
			busy = true;
			btn.disabled = true;
			btn.setAttribute('aria-busy', 'true');
			clearNotice();
			const vals = f ? f.values() : {};
			const body = Object.assign({
				text,
				hp: hpValue(),
				t: Date.now() - shownAt,
				page_url: w.location.href,
				locale: LANG || navigator.language || '',
			}, vals);
			try {
				const r = await api('POST', 'chat/messages', body);
				if (! alive) return;
				known.name = vals.name || known.name;
				known.email = vals.email || known.email;
				forceEmail = false;
				startConversation(r.conversation);
				setView('chat');
				ta.value = '';
				grow();
				addMessages(r.message ? [r.message] : [], true);
				lastSender = 'visitor';
				lastVisitorAt = Date.now();
				firstVisitorAt = firstVisitorAt || lastVisitorAt;
				if (conv && 'boolean' === typeof conv.online ? ! conv.online : ! isOnline()) showThanks(true);
				armWait();
				schedule(3000);
				focusFirst();
			} catch (e) {
				if (! alive || isAbort(e)) return;
				const msg = errText(e);
				if ('email_required' === e.code && ! (f && f.items.email)) {
					// Availability changed since the form was built: rebuild with a required email field.
					forceEmail = true;
					setView('intro');
					const area = extra.querySelector('textarea');
					if (area) area.value = raw;
					if (fields) fields.setError('email', msg);
				} else if (! (f && f.setError(FIELD_OF[e.code], msg))) {
					showNotice(msg);
				}
				if ('chat_disabled' === e.code) disable();
			} finally {
				busy = false;
				if (alive) {
					btn.disabled = false;
					btn.removeAttribute('aria-busy');
				}
			}
		}

		function sendMsg(raw) {
			const text = raw.trim();
			if (text.length > MAX_LEN) {
				ta.value = raw;
				showNotice(t('tooLong'));
				return;
			}
			const node = placeMessage('visitor', null, text, new Date());
			lastSender = 'visitor';
			lastVisitorAt = Date.now();
			idle = 0;
			scrollEnd(true);
			deliver(node, text);
		}

		async function deliver(node, text) {
			setPending(node, 'sending');
			try {
				const r = await api('POST', 'chat/messages', { text, hp: hpValue(), t: Date.now() - shownAt });
				if (! alive) return;
				clearNotice();
				const isNew = startConversation(r.conversation);
				confirmMsg(node, r.message);
				if (isNew) {
					// The server opened a new conversation (the previous one was closed meanwhile).
					firstVisitorAt = firstVisitorAt || Date.now();
					if (false === conv.online) showThanks(true);
					armWait();
				}
				schedule(3000);
			} catch (e) {
				if (! alive || isAbort(e)) return;
				if ('email_required' === e.code || 'consent_required' === e.code || 'name_required' === e.code) {
					// The conversation ended on the server (closed, marked spam or deleted) and a new one
					// needs the intro form: go back to it and keep what the visitor typed.
					node.remove();
					const msg = errText(e);
					startNew().then(() => {
						if (! alive) return;
						const area = extra.querySelector('textarea');
						if (area) area.value = text;
						showNotice(msg);
					});
					return;
				}
				setPending(node, 'failed', () => deliver(node, text));
				showNotice(errText(e));
				if ('chat_disabled' === e.code) disable();
			}
		}

		function setPending(node, state, retry) {
			const meta = node.querySelector('.wpscb-chat-meta');
			node.classList.toggle('is-pending', 'sending' === state);
			node.classList.toggle('is-failed', 'failed' === state);
			meta.textContent = '';
			if ('sending' === state) {
				meta.appendChild(d.createTextNode(t('sending')));
			} else {
				meta.appendChild(d.createTextNode(t('failed') + ' – '));
				meta.appendChild(h('button', { type: 'button', class: 'wpscb-chat-retry', text: t('retry'), onclick: retry }));
			}
		}

		function confirmMsg(node, m) {
			node.classList.remove('is-pending', 'is-failed');
			const meta = node.querySelector('.wpscb-chat-meta');
			meta.textContent = '';
			if (! m || null == m.id) {
				meta.appendChild(timeEl(new Date()));
				return;
			}
			if (ids.has(m.id)) {
				node.remove(); // Already rendered by a poll that raced the POST.
				return;
			}
			ids.add(m.id);
			if (+m.id > lastId) lastId = +m.id;
			node.setAttribute('data-id', m.id);
			meta.appendChild(timeEl(parseDate(m.created_at)));
		}

		/* --- offline thanks / no-reply fallback --- */

		function showThanks(announceIt) {
			if (thanksShown) return;
			thanksShown = true;
			extra.appendChild(card([h('p', { class: 'wpscb-chat-card-text', text: t('offlineThanks') })], 'wpscb-chat-thanks'));
			if (announceIt) announce(t('offlineThanks'));
			scrollEnd(true);
		}

		function armWait() {
			clearTimeout(waitTimer);
			const mins = parseFloat(set.timeout_minutes) || 0;
			if (mins <= 0 || ! conv || 'open' !== conv.status || false === conv.online || agentReplied || waitShown || thanksShown || ! firstVisitorAt) return;
			const delay = firstVisitorAt + mins * 60000 - Date.now();
			waitTimer = setTimeout(showWait, Math.min(2147483647, Math.max(0, delay)));
		}

		function showWait() {
			if (! alive || agentReplied || waitShown || ! conv || 'open' !== conv.status) return;
			waitShown = true;
			const fb = set.fallback || {};
			const kids = [h('p', { class: 'wpscb-chat-card-text', text: t('stillWaiting') })];
			const wa = 'whatsapp' === fb.type ? safeUrl(fb.url) : '';
			if (wa) {
				const ref = encodeURIComponent('Ref #' + String(conv.id).slice(0, 8));
				kids.push(h('a', {
					class: 'wpscb-chat-btn wpscb-chat-btn--primary',
					href: wa + (wa.indexOf('?') >= 0 ? '&' : '?') + 'text=' + ref,
					target: '_blank',
					rel: 'noopener',
					text: fb.label || t('continueOnWhatsApp'),
				}));
			}
			if (! wa || ! isOnline()) kids.push(emailOffer());
			waitCard = card(kids, 'wpscb-chat-wait');
			extra.appendChild(waitCard);
			announce(t('stillWaiting'));
			scrollEnd(true);
		}

		function emailOffer() {
			const box = h('div', { class: 'wpscb-chat-offer' });
			const thanks = () => {
				box.textContent = '';
				box.appendChild(h('p', { class: 'wpscb-chat-card-text', text: t('offlineThanks') }));
				announce(t('offlineThanks'));
			};
			if (known.email) {
				box.appendChild(h('p', { class: 'wpscb-chat-card-text', text: t('offlineThanks') }));
				return box;
			}
			box.appendChild(h('button', {
				type: 'button',
				class: 'wpscb-chat-btn',
				text: t('emailUs'),
				onclick: () => {
					box.textContent = '';
					const form = emailForm(t('emailUs'), (addr) => api('POST', 'chat/contact', { email: addr }).then(() => {
						if (! alive) return;
						known.email = addr;
						thanks();
					}));
					box.appendChild(form);
					form.querySelector('input').focus();
				},
			}));
			return box;
		}

		function emailForm(label, onSubmit) {
			const id = uid('em');
			const err = h('div', { class: 'wpscb-chat-ferr', id: id + '-err' });
			const input = h('input', { type: 'email', id, name: 'email', autocomplete: 'email', inputmode: 'email', dir: 'ltr', spellcheck: 'false', 'aria-required': 'true', 'aria-describedby': id + '-err' });
			input.value = known.email;
			const btn = h('button', { type: 'submit', class: 'wpscb-chat-btn wpscb-chat-btn--primary', text: label });
			const form = h('form', { class: 'wpscb-chat-inline-form', novalidate: true }, [
				h('label', { for: id, text: t('yourEmail') }),
				input,
				err,
				btn,
			]);
			form.addEventListener('submit', (e) => {
				e.preventDefault();
				const v = input.value.trim();
				let bad = '';
				if (! v) {
					bad = t('requiredField');
				} else if (! EMAIL_RE.test(v)) {
					bad = t('invalidEmail');
				}
				err.textContent = bad;
				if (bad) {
					input.setAttribute('aria-invalid', 'true');
					input.focus();
					return;
				}
				input.removeAttribute('aria-invalid');
				btn.disabled = true;
				Promise.resolve()
					.then(() => onSubmit(v))
					.catch((ex) => {
						if (alive && ! isAbort(ex)) err.textContent = errText(ex);
					})
					.then(() => {
						btn.disabled = false;
					});
			});
			return form;
		}

		/* --- header menu actions --- */

		function toggleMenu() {
			if (menu.hidden) {
				menu.hidden = false;
				menuBtn.setAttribute('aria-expanded', 'true');
				menu.querySelector('button').focus();
			} else {
				closeMenu(true);
			}
		}

		function closeMenu(refocus) {
			menu.hidden = true;
			menuBtn.setAttribute('aria-expanded', 'false');
			if (refocus) menuBtn.focus();
		}

		function onTranscript() {
			closeMenu(false);
			if (! conv) return;
			if (known.email) {
				sendTranscript(known.email).catch((e) => {
					if (alive && ! isAbort(e)) showNotice(errText(e));
				});
				return;
			}
			const existing = extra.querySelector('.wpscb-chat-transcript input');
			if (existing) {
				existing.focus();
				return;
			}
			let box = null;
			const form = emailForm(t('emailTranscript'), (addr) => sendTranscript(addr).then((ok) => {
				if (ok && box) {
					box.remove();
					focusFirst();
				}
			}));
			box = card([form], 'wpscb-chat-transcript');
			extra.appendChild(box);
			scrollEnd(true);
			form.querySelector('input').focus();
		}

		function sendTranscript(addr) {
			return api('POST', 'chat/transcript', { email: addr }).then(() => {
				if (! alive) return false;
				known.email = addr;
				showNotice(t('transcriptSent'), true);
				return true;
			});
		}

		function onEnd() {
			closeMenu(false);
			if (! conv) return;
			const done = () => {
				conv.status = 'closed';
				clearTimeout(pollTimer);
				clearTimeout(waitTimer);
				setView('closed');
				focusFirst();
			};
			api('POST', 'chat/close', {}).then(() => alive && done()).catch((e) => {
				if (! alive || isAbort(e)) return;
				if ('no_conversation' === e.code) {
					done();
				} else {
					showNotice(errText(e));
				}
			});
		}

		function startNew() {
			conv = null;
			agentSig = '';
			log.textContent = '';
			dayKey = '';
			lastAuthor = '';
			lastSender = '';
			firstVisitorAt = 0;
			agentReplied = false;
			waitShown = false;
			thanksShown = false;
			clearTimeout(pollTimer);
			clearTimeout(waitTimer);
			setView('loading');
			// Refresh availability so the right greeting / required fields are shown.
			return api('GET', 'chat/status').then((s) => {
				status = s;
			}, () => {}).then(() => {
				if (! alive) return;
				updateHeader();
				renderGreeting();
				setView('intro');
				focusFirst();
			});
		}

		function disable() {
			clearTimeout(pollTimer);
			clearTimeout(waitTimer);
			view = 'disabled';
			extra.textContent = '';
			composer.hidden = true;
			menuBtn.hidden = true;
			showNotice(t('chatDisabled'));
		}

		/* --- misc UI --- */

		function showNotice(msg, ok) {
			clearTimeout(noticeTimer);
			notice.classList.toggle('is-ok', !! ok);
			notice.textContent = msg;
			if ('disabled' !== view) noticeTimer = setTimeout(clearNotice, ok ? 4000 : 8000);
		}

		function clearNotice() {
			if ('disabled' !== view) notice.textContent = '';
		}

		function announce(msg) {
			live.textContent = '';
			setTimeout(() => {
				live.textContent = msg;
			}, 50);
		}

		function grow() {
			ta.style.height = 'auto';
			ta.style.height = Math.min(ta.scrollHeight, 140) + 'px';
		}

		function nearBottom() {
			return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 80;
		}

		function scrollEnd(force) {
			if (force) scroller.scrollTop = scroller.scrollHeight;
		}

		function focusFirst() {
			if (! alive) return;
			let el = null;
			if ('intro' === view) el = extra.querySelector('input:not([tabindex="-1"]), textarea');
			if (! el && ! composer.hidden) el = ta;
			if (! el) el = extra.querySelector('button, a[href]');
			(el || root).focus({ preventScroll: true });
		}

		function onKey(e) {
			if (('Escape' !== e.key && 'Esc' !== e.key) || e.isComposing) return;
			e.stopPropagation();
			if (! menu.hidden) {
				closeMenu(true);
				return;
			}
			requestClose();
		}

		function iconBtn(name, label, onClick, cls) {
			const b = h('button', { type: 'button', class: 'wpscb-chat-iconbtn ' + cls, 'aria-label': label, title: label, onclick: onClick });
			b.innerHTML = ICONS[name]; // Static, trusted SVG.
			return b;
		}

		return { destroy, container };
	}

	/* ---------- public API ---------- */

	function mount(container, options) {
		if (! container || ! container.appendChild) return null;
		unmount();
		instance = create(container, options || {});
		return instance;
	}

	function unmount() {
		if (instance) {
			const i = instance;
			instance = null;
			i.destroy();
		}
	}

	w.WPSCB_CHAT = { mount, unmount };
}(window, document));
