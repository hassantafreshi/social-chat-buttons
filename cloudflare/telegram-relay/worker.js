/**
 * Social Chat Buttons — optional Telegram Bot API relay (Cloudflare Worker, ES module).
 *
 * Deploy it on YOUR OWN Cloudflare account. It is a transparent reverse proxy for
 * https://api.telegram.org, for WordPress hosts that cannot reach Telegram directly.
 *
 * Routes
 *   GET|POST /bot<TOKEN>/<method>             -> https://api.telegram.org/bot<TOKEN>/<method>
 *   GET      /file/bot<TOKEN>/<file_path>     -> https://api.telegram.org/file/bot<TOKEN>/<file_path>
 *   POST     /hook/<base64url(https-target)>  -> forwards a Telegram webhook update to the target
 *
 * Environment (all optional, see README.md)
 *   ALLOWED_BOT_IDS       comma-separated numeric bot ids (the part of the token before ':').
 *                         Strongly recommended, otherwise anyone who finds the URL can use it.
 *   RELAY_KEY             if set, bot API requests must send header `X-Relay-Key: <value>`.
 *   ALLOWED_TARGET_HOSTS  comma-separated hosts allowed as /hook/ targets. Empty = hook mode off.
 *
 * Privacy: request/response bodies and tokens are never logged or stored by this script.
 */

const TELEGRAM_API = 'https://api.telegram.org';

// Webhook updates from Telegram are small JSON documents; anything bigger is not an update.
const MAX_HOOK_BODY_BYTES = 1024 * 1024;

const BOT_ROUTE = /^\/bot(\d{1,20}):([A-Za-z0-9_-]{10,100})\/([A-Za-z0-9_]{1,64})\/?$/;
const FILE_ROUTE = /^\/file\/bot(\d{1,20}):([A-Za-z0-9_-]{10,100})\/(.+)$/;
const HOOK_ROUTE = /^\/hook\/([A-Za-z0-9_-]+={0,2})\/?$/;

export default {
	async fetch(request, env) {
		const url = new URL(request.url);
		// Some HTTP clients percent-encode the ':' inside the token.
		const path = url.pathname.replace(/%3A/gi, ':');

		if (path === '/' || path === '/health') {
			return text(200, 'ok');
		}

		const hook = path.match(HOOK_ROUTE);
		if (hook) {
			return handleHook(request, env, hook[1]);
		}

		const bot = path.match(BOT_ROUTE);
		const file = bot ? null : path.match(FILE_ROUTE);
		if (!bot && !file) {
			return tgError(404, 'Not Found');
		}

		const method = request.method.toUpperCase();
		if (bot && method !== 'GET' && method !== 'POST') {
			return tgError(405, 'Method Not Allowed');
		}
		if (file && method !== 'GET' && method !== 'HEAD') {
			return tgError(405, 'Method Not Allowed');
		}

		const botId = (bot || file)[1];
		const allowedBots = csv(env.ALLOWED_BOT_IDS);
		if (allowedBots.length && !allowedBots.includes(botId)) {
			return tgError(403, 'Forbidden: this relay is not configured for this bot');
		}

		if (env.RELAY_KEY) {
			const given = request.headers.get('X-Relay-Key') || '';
			if (!safeEqual(given, String(env.RELAY_KEY))) {
				return tgError(403, 'Forbidden: missing or invalid X-Relay-Key');
			}
		}

		return proxyToTelegram(request, path, url.search, method, Boolean(file));
	},
};

async function proxyToTelegram(request, path, search, method, isFile) {
	// Forward only what the Bot API needs. Cookies, client IP headers and the relay key are dropped.
	const headers = new Headers();
	const contentType = request.headers.get('Content-Type');
	if (contentType) {
		headers.set('Content-Type', contentType);
	}
	const accept = request.headers.get('Accept');
	if (accept) {
		headers.set('Accept', accept);
	}
	if (isFile) {
		const range = request.headers.get('Range');
		if (range) {
			headers.set('Range', range);
		}
	}

	const init = {
		method,
		headers,
		redirect: 'manual',
		cache: 'no-store',
	};
	if (method === 'POST') {
		// Buffer the body so Content-Length is preserved (multipart uploads included).
		init.body = await request.arrayBuffer();
	}

	let upstream;
	try {
		upstream = await fetch(TELEGRAM_API + path + search, init);
	} catch (e) {
		return tgError(502, 'Bad Gateway: could not reach api.telegram.org');
	}

	const outHeaders = new Headers(upstream.headers);
	outHeaders.delete('Set-Cookie');
	if (!isFile) {
		outHeaders.set('Cache-Control', 'no-store');
	}
	return new Response(upstream.body, {
		status: upstream.status,
		statusText: upstream.statusText,
		headers: outHeaders,
	});
}

async function handleHook(request, env, encoded) {
	if (request.method.toUpperCase() !== 'POST') {
		return text(405, 'Method Not Allowed');
	}

	const allowedHosts = csv(env.ALLOWED_TARGET_HOSTS).map((h) => h.toLowerCase());
	if (!allowedHosts.length) {
		return text(403, 'Webhook forwarding is disabled (ALLOWED_TARGET_HOSTS is empty)');
	}

	let target;
	try {
		target = new URL(base64UrlDecode(encoded));
	} catch (e) {
		return text(400, 'Invalid target');
	}
	if (target.protocol !== 'https:' || target.username || target.password) {
		return text(400, 'Target must be a plain https:// URL');
	}
	// URL.host omits the default port, so "example.com" allows only https://example.com:443.
	if (!allowedHosts.includes(target.host.toLowerCase())) {
		return text(403, 'Target host is not allowed');
	}

	const declared = Number(request.headers.get('Content-Length') || 0);
	if (declared > MAX_HOOK_BODY_BYTES) {
		return text(413, 'Payload Too Large');
	}
	const body = await request.arrayBuffer();
	if (body.byteLength > MAX_HOOK_BODY_BYTES) {
		return text(413, 'Payload Too Large');
	}

	const headers = new Headers();
	headers.set('Content-Type', request.headers.get('Content-Type') || 'application/json');
	const secret = request.headers.get('X-Telegram-Bot-Api-Secret-Token');
	if (secret) {
		headers.set('X-Telegram-Bot-Api-Secret-Token', secret);
	}

	let res;
	try {
		res = await fetch(target.toString(), {
			method: 'POST',
			headers,
			body,
			redirect: 'manual',
			cache: 'no-store',
		});
	} catch (e) {
		// 5xx makes Telegram retry the delivery later.
		return text(502, 'Bad Gateway');
	}

	// Mirror the status only; Telegram ignores webhook response bodies we do not need to expose.
	return new Response(null, { status: res.status >= 200 && res.status < 600 ? res.status : 502 });
}

function base64UrlDecode(input) {
	let b64 = input.replace(/=+$/, '').replace(/-/g, '+').replace(/_/g, '/');
	while (b64.length % 4) {
		b64 += '=';
	}
	const binary = atob(b64);
	const bytes = new Uint8Array(binary.length);
	for (let i = 0; i < binary.length; i++) {
		bytes[i] = binary.charCodeAt(i);
	}
	return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
}

function csv(value) {
	if (!value) {
		return [];
	}
	return String(value)
		.split(',')
		.map((s) => s.trim())
		.filter(Boolean);
}

// Constant-time string comparison (length is not secret).
function safeEqual(a, b) {
	const enc = new TextEncoder();
	const x = enc.encode(a);
	const y = enc.encode(b);
	if (x.length !== y.length) {
		return false;
	}
	let diff = 0;
	for (let i = 0; i < x.length; i++) {
		diff |= x[i] ^ y[i];
	}
	return diff === 0;
}

function text(status, message) {
	return new Response(message, {
		status,
		headers: { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store' },
	});
}

// Errors in the Bot API's own shape so the plugin can show `description` to the admin.
function tgError(status, description) {
	return new Response(JSON.stringify({ ok: false, error_code: status, description }), {
		status,
		headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' },
	});
}
