#!/usr/bin/env node
/**
 * Fake Telegram Bot API for local end-to-end tests of the wpscb-telegram add-on.
 *
 * Dependency-free (node:http only). Implements the Bot API subset the add-on uses and a few
 * control endpoints that let tests play the support team. See dev/mock-telegram/README.md.
 *
 *   node dev/mock-telegram/server.mjs            # listens on 0.0.0.0:8081
 *   PORT=9000 node dev/mock-telegram/server.mjs
 *
 * Local testing only: there is no authentication on the control endpoints.
 */
import http from 'node:http';

const PORT = Number.parseInt( process.env.PORT || '8081', 10 );
const HOST = process.env.HOST || '0.0.0.0';
const MAX_LONG_POLL = 50; // seconds, like Telegram.
const TOKEN_RE = /^(\d+):[A-Za-z0-9_-]{35}$/;
const DEFAULT_TOPIC_COLOR = 7322096;

/* ------------------------------------------------------------------ */
/* State                                                               */
/* ------------------------------------------------------------------ */

let state;

function freshState() {
	return {
		nextUpdateId: 100000001,
		nextMessageId: 1,
		nextThreadId: 1001,
		nextCallbackId: 1,
		updates: [], // queued updates (polling mode)
		waiters: new Set(), // pending getUpdates long-polls
		webhook: null, // { url, secret_token, allowed_updates, max_connections, last_error_date, last_error_message }
		messages: new Map(), // `${chat_id}:${message_id}` -> Message
		topics: new Map(), // `${chat_id}:${thread_id}` -> { message_thread_id, name, icon_color, closed }
		log: [],
		bot: null, // last bot seen (from the token)
	};
}
state = freshState();

const now = () => Math.floor( Date.now() / 1000 );

function botUser( botId ) {
	return {
		id: Number( botId ),
		is_bot: true,
		first_name: 'Mock Support Bot',
		username: 'mock_support_bot',
		can_join_groups: true,
		can_read_all_group_messages: false,
		supports_inline_queries: false,
		can_connect_to_business: false,
		has_main_web_app: false,
	};
}

function chatObject( chatId ) {
	const raw = String( chatId );
	if ( raw.startsWith( '@' ) ) {
		return { id: -1001000000000, title: raw.slice( 1 ), username: raw.slice( 1 ), type: 'channel' };
	}
	const id = Number( raw );
	if ( id < 0 ) {
		return { id, title: 'Mock Support Group', type: 'supergroup', is_forum: true };
	}
	return { id, first_name: 'Mock', last_name: 'Agent', username: 'mock_agent', type: 'private' };
}

function defaultAgent( from ) {
	return Object.assign( { id: 424242, is_bot: false, first_name: 'Agent', username: 'mock_agent', language_code: 'en' }, from || {} );
}

const msgKey = ( chatId, messageId ) => `${ Number( chatId ) || String( chatId ) }:${ Number( messageId ) }`;
const topicKey = ( chatId, threadId ) => `${ Number( chatId ) || String( chatId ) }:${ Number( threadId ) }`;

/* ------------------------------------------------------------------ */
/* HTTP helpers                                                         */
/* ------------------------------------------------------------------ */

function send( res, status, body ) {
	const json = JSON.stringify( body );
	res.writeHead( status, {
		'Content-Type': 'application/json',
		'Content-Length': Buffer.byteLength( json ),
		'Cache-Control': 'no-store',
	} );
	res.end( json );
}

const ok = ( res, result, description ) => send( res, 200, description ? { ok: true, result, description } : { ok: true, result } );
const fail = ( res, code, description, extra ) => send( res, code, Object.assign( { ok: false, error_code: code, description }, extra || {} ) );

function readBody( req ) {
	return new Promise( ( resolve, reject ) => {
		const chunks = [];
		let size = 0;
		req.on( 'data', ( c ) => {
			size += c.length;
			if ( size > 1024 * 1024 ) {
				reject( new Error( 'Request entity too large' ) );
				req.destroy();
				return;
			}
			chunks.push( c );
		} );
		req.on( 'end', () => resolve( Buffer.concat( chunks ).toString( 'utf8' ) ) );
		req.on( 'error', reject );
	} );
}

/** Parse params like Telegram does: query string, JSON or form-urlencoded body. */
async function readParams( req, url ) {
	const params = Object.fromEntries( url.searchParams.entries() );
	if ( req.method !== 'POST' ) {
		return params;
	}
	const raw = await readBody( req );
	if ( ! raw ) {
		return params;
	}
	const type = String( req.headers[ 'content-type' ] || '' );
	if ( type.includes( 'application/json' ) ) {
		const data = JSON.parse( raw );
		return Object.assign( params, data && typeof data === 'object' ? data : {} );
	}
	if ( type.includes( 'application/x-www-form-urlencoded' ) ) {
		for ( const [ k, v ] of new URLSearchParams( raw ) ) {
			params[ k ] = v;
		}
		return params;
	}
	// Unknown content type: try JSON, then form encoding.
	try {
		return Object.assign( params, JSON.parse( raw ) );
	} catch {
		for ( const [ k, v ] of new URLSearchParams( raw ) ) {
			params[ k ] = v;
		}
		return params;
	}
}

/** Form-encoded params arrive as strings; JSON-ish ones (reply_markup etc.) may need parsing. */
function maybeJson( v ) {
	if ( typeof v !== 'string' ) {
		return v;
	}
	const t = v.trim();
	if ( t.startsWith( '{' ) || t.startsWith( '[' ) ) {
		try {
			return JSON.parse( t );
		} catch {
			return v;
		}
	}
	return v;
}

const isSet = ( v ) => v !== undefined && v !== null && v !== '';

function logCall( entry ) {
	state.log.push( Object.assign( { at: new Date().toISOString() }, entry ) );
	if ( state.log.length > 2000 ) {
		state.log.splice( 0, state.log.length - 2000 );
	}
}

/* ------------------------------------------------------------------ */
/* Updates: queue + long-poll + webhook                                 */
/* ------------------------------------------------------------------ */

function pendingFor( offset, limit, allowed ) {
	return state.updates
		.filter( ( u ) => u.update_id >= offset )
		.filter( ( u ) => ! allowed || ! allowed.length || allowed.some( ( t ) => t in u ) )
		.slice( 0, limit );
}

function wakeWaiters() {
	for ( const w of [ ...state.waiters ] ) {
		const list = pendingFor( w.offset, w.limit, w.allowed );
		if ( list.length ) {
			w.finish( list );
		}
	}
}

async function deliver( update ) {
	if ( state.webhook && state.webhook.url ) {
		const headers = { 'Content-Type': 'application/json' };
		if ( state.webhook.secret_token ) {
			headers[ 'X-Telegram-Bot-Api-Secret-Token' ] = state.webhook.secret_token;
		}
		try {
			const r = await fetch( state.webhook.url, {
				method: 'POST',
				headers,
				body: JSON.stringify( update ),
				signal: AbortSignal.timeout( 15000 ),
			} );
			const text = await r.text();
			if ( ! r.ok ) {
				state.webhook.last_error_date = now();
				state.webhook.last_error_message = `Wrong response from the webhook: ${ r.status } ${ r.statusText }`;
			}
			logCall( { method: '(webhook)', params: { url: state.webhook.url, update_id: update.update_id }, response: { status: r.status, body: text.slice( 0, 500 ) } } );
			return { delivered: 'webhook', status: r.status };
		} catch ( e ) {
			state.webhook.last_error_date = now();
			state.webhook.last_error_message = String( ( e && e.message ) || e );
			logCall( { method: '(webhook)', params: { url: state.webhook.url, update_id: update.update_id }, response: { error: state.webhook.last_error_message } } );
			return { delivered: 'webhook', status: 0, error: state.webhook.last_error_message };
		}
	}
	state.updates.push( update );
	wakeWaiters();
	return { delivered: 'queued' };
}

function newUpdate( fields ) {
	return Object.assign( { update_id: state.nextUpdateId++ }, fields );
}

/* ------------------------------------------------------------------ */
/* Bot API methods                                                      */
/* ------------------------------------------------------------------ */

function storeBotMessage( botId, p, extra ) {
	if ( ! isSet( p.chat_id ) ) {
		return { error: [ 400, 'Bad Request: chat_id is empty' ] };
	}
	const chat = chatObject( p.chat_id );
	const message = {
		message_id: state.nextMessageId++,
		from: botUser( botId ),
		chat,
		date: now(),
	};
	if ( isSet( p.message_thread_id ) ) {
		const thread = Number( p.message_thread_id );
		const topic = state.topics.get( topicKey( chat.id, thread ) );
		if ( ! topic ) {
			return { error: [ 400, 'Bad Request: message thread not found' ] };
		}
		if ( topic.closed ) {
			return { error: [ 400, 'Bad Request: TOPIC_CLOSED' ] };
		}
		message.message_thread_id = thread;
		message.is_topic_message = true;
	}
	const replyParams = maybeJson( p.reply_parameters );
	const replyTo = isSet( p.reply_to_message_id ) ? Number( p.reply_to_message_id ) : replyParams && replyParams.message_id ? Number( replyParams.message_id ) : 0;
	if ( replyTo ) {
		const orig = state.messages.get( msgKey( chat.id, replyTo ) );
		message.reply_to_message = orig ? Object.assign( {}, orig, { reply_to_message: undefined } ) : { message_id: replyTo, chat, date: now() };
	}
	Object.assign( message, extra );
	if ( isSet( p.reply_markup ) ) {
		const markup = maybeJson( p.reply_markup );
		if ( markup && markup.inline_keyboard ) {
			message.reply_markup = markup;
		}
	}
	state.messages.set( msgKey( chat.id, message.message_id ), message );
	return { message };
}

function findMessage( p ) {
	if ( ! isSet( p.chat_id ) || ! isSet( p.message_id ) ) {
		return { error: [ 400, 'Bad Request: message identifier is not specified' ] };
	}
	const chat = chatObject( p.chat_id );
	const message = state.messages.get( msgKey( chat.id, p.message_id ) );
	if ( ! message ) {
		return { error: [ 400, 'Bad Request: message to edit not found' ] };
	}
	return { message };
}

function findTopic( p ) {
	if ( ! isSet( p.chat_id ) || ! isSet( p.message_thread_id ) ) {
		return { error: [ 400, 'Bad Request: message thread not found' ] };
	}
	const chat = chatObject( p.chat_id );
	const topic = state.topics.get( topicKey( chat.id, p.message_thread_id ) );
	return topic ? { topic } : { error: [ 400, 'Bad Request: message thread not found' ] };
}

/** Each handler returns { result, description? } or { error: [code, description] } or a Promise of it. */
const METHODS = {
	getMe( botId ) {
		return { result: botUser( botId ) };
	},

	setWebhook( botId, p ) {
		const url = String( p.url || '' );
		if ( ! url ) {
			state.webhook = null;
			return { result: true, description: 'Webhook was deleted' };
		}
		if ( ! /^https?:\/\//i.test( url ) ) {
			return { error: [ 400, 'Bad Request: bad webhook: An HTTPS URL must be provided for webhook' ] };
		}
		if ( isSet( p.secret_token ) && ! /^[A-Za-z0-9_-]{1,256}$/.test( String( p.secret_token ) ) ) {
			return { error: [ 400, 'Bad Request: secret token contains unallowed characters' ] };
		}
		const same = state.webhook && state.webhook.url === url;
		state.webhook = {
			url,
			secret_token: isSet( p.secret_token ) ? String( p.secret_token ) : '',
			allowed_updates: maybeJson( p.allowed_updates ) || [],
			max_connections: Number( p.max_connections || 40 ),
		};
		if ( p.drop_pending_updates === true || p.drop_pending_updates === 'true' ) {
			state.updates = [];
		}
		return { result: true, description: same ? 'Webhook is already set' : 'Webhook was set' };
	},

	deleteWebhook( botId, p ) {
		const had = !! state.webhook;
		state.webhook = null;
		if ( p.drop_pending_updates === true || p.drop_pending_updates === 'true' ) {
			state.updates = [];
		}
		return { result: true, description: had ? 'Webhook was deleted' : 'Webhook is already deleted' };
	},

	getWebhookInfo() {
		const w = state.webhook;
		const info = {
			url: w ? w.url : '',
			has_custom_certificate: false,
			pending_update_count: w ? 0 : state.updates.length,
		};
		if ( w ) {
			info.max_connections = w.max_connections;
			info.ip_address = '127.0.0.1';
			if ( w.allowed_updates && w.allowed_updates.length ) {
				info.allowed_updates = w.allowed_updates;
			}
			if ( w.last_error_date ) {
				info.last_error_date = w.last_error_date;
				info.last_error_message = w.last_error_message;
			}
		}
		return { result: info };
	},

	getUpdates( botId, p, req ) {
		if ( state.webhook && state.webhook.url ) {
			return { error: [ 409, "Conflict: can't use getUpdates method while webhook is active; use deleteWebhook to delete the webhook first" ] };
		}
		const offset = isSet( p.offset ) ? Number( p.offset ) : 0;
		const limit = Math.max( 1, Math.min( 100, isSet( p.limit ) ? Number( p.limit ) : 100 ) );
		const timeout = Math.max( 0, Math.min( MAX_LONG_POLL, isSet( p.timeout ) ? Number( p.timeout ) : 0 ) );
		const allowed = maybeJson( p.allowed_updates );
		// Like Telegram: an offset confirms (and forgets) every earlier update.
		if ( offset > 0 ) {
			state.updates = state.updates.filter( ( u ) => u.update_id >= offset );
		} else if ( offset < 0 ) {
			state.updates = state.updates.slice( offset );
		}
		const effectiveOffset = offset > 0 ? offset : 0;
		const list = pendingFor( effectiveOffset, limit, Array.isArray( allowed ) ? allowed : null );
		if ( list.length || ! timeout ) {
			return { result: list };
		}
		return new Promise( ( resolve ) => {
			const waiter = {
				offset: effectiveOffset,
				limit,
				allowed: Array.isArray( allowed ) ? allowed : null,
				finish( result ) {
					clearTimeout( waiter.timer );
					state.waiters.delete( waiter );
					resolve( { result } );
				},
			};
			waiter.timer = setTimeout( () => waiter.finish( [] ), timeout * 1000 );
			req.on( 'close', () => {
				if ( state.waiters.has( waiter ) ) {
					clearTimeout( waiter.timer );
					state.waiters.delete( waiter );
					resolve( { result: [], aborted: true } );
				}
			} );
			state.waiters.add( waiter );
		} );
	},

	sendMessage( botId, p ) {
		if ( ! isSet( p.text ) ) {
			return { error: [ 400, 'Bad Request: message text is empty' ] };
		}
		const text = String( p.text );
		if ( text.length > 4096 ) {
			return { error: [ 400, 'Bad Request: message is too long' ] };
		}
		const r = storeBotMessage( botId, p, { text } );
		return r.error ? r : { result: r.message };
	},

	editMessageText( botId, p ) {
		if ( ! isSet( p.text ) ) {
			return { error: [ 400, 'Bad Request: text must be non-empty' ] };
		}
		const r = findMessage( p );
		if ( r.error ) {
			return r;
		}
		const markup = maybeJson( p.reply_markup );
		if ( r.message.text === String( p.text ) && JSON.stringify( markup || null ) === JSON.stringify( r.message.reply_markup || null ) ) {
			return { error: [ 400, 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same as a current content and reply markup of the message' ] };
		}
		r.message.text = String( p.text );
		r.message.edit_date = now();
		if ( markup && markup.inline_keyboard ) {
			r.message.reply_markup = markup;
		} else {
			delete r.message.reply_markup;
		}
		return { result: r.message };
	},

	editMessageReplyMarkup( botId, p ) {
		const r = findMessage( p );
		if ( r.error ) {
			return r;
		}
		const markup = maybeJson( p.reply_markup );
		if ( markup && markup.inline_keyboard && markup.inline_keyboard.length ) {
			r.message.reply_markup = markup;
		} else {
			delete r.message.reply_markup;
		}
		r.message.edit_date = now();
		return { result: r.message };
	},

	createForumTopic( botId, p ) {
		if ( ! isSet( p.chat_id ) ) {
			return { error: [ 400, 'Bad Request: chat_id is empty' ] };
		}
		const chat = chatObject( p.chat_id );
		if ( ! chat.is_forum ) {
			return { error: [ 400, 'Bad Request: the chat is not a forum' ] };
		}
		const name = String( p.name || '' );
		if ( ! name || name.length > 128 ) {
			return { error: [ 400, 'Bad Request: TOPIC_TITLE_EMPTY' ] };
		}
		const topic = {
			message_thread_id: state.nextThreadId++,
			name,
			icon_color: isSet( p.icon_color ) ? Number( p.icon_color ) : DEFAULT_TOPIC_COLOR,
		};
		if ( isSet( p.icon_custom_emoji_id ) ) {
			topic.icon_custom_emoji_id = String( p.icon_custom_emoji_id );
		}
		state.topics.set( topicKey( chat.id, topic.message_thread_id ), Object.assign( { closed: false }, topic ) );
		// Telegram also posts a "topic created" service message whose id equals the thread id.
		state.messages.set( msgKey( chat.id, topic.message_thread_id ), {
			message_id: topic.message_thread_id,
			from: botUser( botId ),
			chat,
			date: now(),
			message_thread_id: topic.message_thread_id,
			forum_topic_created: { name: topic.name, icon_color: topic.icon_color },
			is_topic_message: true,
		} );
		return { result: topic };
	},

	editForumTopic( botId, p ) {
		const r = findTopic( p );
		if ( r.error ) {
			return r;
		}
		if ( isSet( p.name ) ) {
			r.topic.name = String( p.name );
		}
		if ( isSet( p.icon_custom_emoji_id ) ) {
			r.topic.icon_custom_emoji_id = String( p.icon_custom_emoji_id );
		}
		return { result: true };
	},

	closeForumTopic( botId, p ) {
		const r = findTopic( p );
		if ( r.error ) {
			return r;
		}
		if ( r.topic.closed ) {
			return { error: [ 400, 'Bad Request: TOPIC_NOT_MODIFIED' ] };
		}
		r.topic.closed = true;
		return { result: true };
	},

	reopenForumTopic( botId, p ) {
		const r = findTopic( p );
		if ( r.error ) {
			return r;
		}
		if ( ! r.topic.closed ) {
			return { error: [ 400, 'Bad Request: TOPIC_NOT_MODIFIED' ] };
		}
		r.topic.closed = false;
		return { result: true };
	},

	answerCallbackQuery( botId, p ) {
		if ( ! isSet( p.callback_query_id ) ) {
			return { error: [ 400, 'Bad Request: query is too old and response timeout expired or query ID is invalid' ] };
		}
		return { result: true };
	},

	getChat( botId, p ) {
		if ( ! isSet( p.chat_id ) ) {
			return { error: [ 400, 'Bad Request: chat not found' ] };
		}
		const chat = chatObject( p.chat_id );
		const full = Object.assign( {}, chat, { accent_color_id: 0, max_reaction_count: 11 } );
		if ( chat.type === 'supergroup' ) {
			full.permissions = { can_send_messages: true, can_manage_topics: false };
		}
		return { result: full };
	},
};

/* ------------------------------------------------------------------ */
/* Control endpoints                                                    */
/* ------------------------------------------------------------------ */

function commandEntities( text ) {
	const m = /^\/[A-Za-z0-9_]+(@[A-Za-z0-9_]+)?/.exec( text );
	return m ? [ { offset: 0, length: m[ 0 ].length, type: 'bot_command' } ] : undefined;
}

async function control( req, res, url ) {
	const route = url.pathname.replace( /\/+$/, '' );
	if ( route === '/_control/log' && req.method === 'GET' ) {
		return ok( res, state.log );
	}
	if ( route === '/_control/state' && req.method === 'GET' ) {
		return ok( res, {
			webhook: state.webhook,
			queued_updates: state.updates,
			waiting_long_polls: state.waiters.size,
			topics: [ ...state.topics.values() ],
			messages: state.messages.size,
		} );
	}
	if ( req.method !== 'POST' ) {
		return fail( res, 405, 'Method Not Allowed' );
	}
	let p;
	try {
		p = await readParams( req, url );
	} catch ( e ) {
		return fail( res, 400, 'Bad Request: ' + e.message );
	}

	if ( route === '/_control/reset' ) {
		for ( const w of state.waiters ) {
			w.finish( [] );
		}
		state = freshState();
		return ok( res, true );
	}

	if ( route === '/_control/agent-message' ) {
		if ( ! isSet( p.chat_id ) || ! isSet( p.text ) ) {
			return fail( res, 400, 'Bad Request: chat_id and text are required' );
		}
		const chat = chatObject( p.chat_id );
		const text = String( p.text );
		const message = {
			message_id: state.nextMessageId++,
			from: defaultAgent( maybeJson( p.from ) ),
			chat,
			date: now(),
			text,
		};
		const entities = commandEntities( text );
		if ( entities ) {
			message.entities = entities;
		}
		if ( isSet( p.thread_id ) ) {
			message.message_thread_id = Number( p.thread_id );
			message.is_topic_message = true;
		}
		const replyId = isSet( p.reply_to_message_id ) ? Number( p.reply_to_message_id ) : isSet( p.thread_id ) ? Number( p.thread_id ) : 0;
		if ( replyId ) {
			const orig = state.messages.get( msgKey( chat.id, replyId ) );
			message.reply_to_message = orig ? Object.assign( {}, orig ) : { message_id: replyId, chat, date: now() };
			delete message.reply_to_message.reply_to_message;
		}
		state.messages.set( msgKey( chat.id, message.message_id ), message );
		const update = newUpdate( { message } );
		const delivery = await deliver( update );
		return ok( res, Object.assign( { update }, delivery ) );
	}

	if ( route === '/_control/callback' ) {
		if ( ! isSet( p.data ) || ! isSet( p.message_id ) || ! isSet( p.chat_id ) ) {
			return fail( res, 400, 'Bad Request: data, message_id and chat_id are required' );
		}
		const chat = chatObject( p.chat_id );
		let message = state.messages.get( msgKey( chat.id, p.message_id ) );
		if ( ! message ) {
			message = { message_id: Number( p.message_id ), chat, date: now(), text: '' };
			if ( isSet( p.thread_id ) ) {
				message.message_thread_id = Number( p.thread_id );
				message.is_topic_message = true;
			}
		}
		const callback = {
			id: String( 900000000000 + state.nextCallbackId++ ),
			from: defaultAgent( maybeJson( p.from ) ),
			message,
			chat_instance: '-' + String( Math.abs( chat.id ) ),
			data: String( p.data ),
		};
		const update = newUpdate( { callback_query: callback } );
		const delivery = await deliver( update );
		return ok( res, Object.assign( { update }, delivery ) );
	}

	return fail( res, 404, 'Not Found' );
}

/* ------------------------------------------------------------------ */
/* Server                                                               */
/* ------------------------------------------------------------------ */

const server = http.createServer( async ( req, res ) => {
	let url;
	try {
		url = new URL( req.url, 'http://localhost' );
	} catch {
		return fail( res, 400, 'Bad Request' );
	}

	try {
		if ( url.pathname.startsWith( '/_control/' ) ) {
			return await control( req, res, url );
		}

		if ( url.pathname === '/' ) {
			return ok( res, { service: 'mock-telegram-bot-api', methods: Object.keys( METHODS ), control: [ 'POST /_control/agent-message', 'POST /_control/callback', 'GET /_control/log', 'GET /_control/state', 'POST /_control/reset' ] } );
		}

		const m = /^\/bot([^/]+)\/([A-Za-z]+)$/.exec( url.pathname );
		if ( ! m ) {
			return fail( res, 404, 'Not Found' );
		}
		const tokenMatch = TOKEN_RE.exec( decodeURIComponent( m[ 1 ] ) );
		if ( ! tokenMatch ) {
			return fail( res, 401, 'Unauthorized' );
		}
		if ( req.method !== 'GET' && req.method !== 'POST' ) {
			return fail( res, 405, 'Method Not Allowed' );
		}
		const botId = tokenMatch[ 1 ];
		state.bot = botId;
		// Telegram method names are case-insensitive.
		const method = Object.keys( METHODS ).find( ( k ) => k.toLowerCase() === m[ 2 ].toLowerCase() );
		let params;
		try {
			params = await readParams( req, url );
		} catch ( e ) {
			return fail( res, 400, 'Bad Request: ' + e.message );
		}
		if ( ! method ) {
			logCall( { bot: botId, method: m[ 2 ], params, response: { error: 'method not found' } } );
			return fail( res, 404, 'Not Found: method not found' );
		}
		const out = await METHODS[ method ]( botId, params, req );
		if ( out.aborted ) {
			return undefined; // Client went away during a long poll.
		}
		logCall( { bot: botId, method, params, response: out.error ? { error_code: out.error[ 0 ], description: out.error[ 1 ] } : out.result } );
		if ( out.error ) {
			const extra = out.error[ 0 ] === 429 ? { parameters: { retry_after: 1 } } : undefined;
			return fail( res, out.error[ 0 ], out.error[ 1 ], extra );
		}
		return ok( res, out.result, out.description );
	} catch ( e ) {
		if ( ! res.headersSent ) {
			return fail( res, 500, 'Internal Server Error: ' + ( ( e && e.message ) || e ) );
		}
		return undefined;
	}
} );

// Long polls can last up to 50 s; keep sockets open long enough.
server.requestTimeout = ( MAX_LONG_POLL + 15 ) * 1000;
server.headersTimeout = 30 * 1000;

server.listen( PORT, HOST, () => {
	process.stdout.write( `mock Telegram Bot API listening on http://${ HOST === '0.0.0.0' ? 'localhost' : HOST }:${ PORT }/\n` );
} );

function shutdown() {
	for ( const w of state.waiters ) {
		w.finish( [] );
	}
	server.close( () => process.exit( 0 ) );
	setTimeout( () => process.exit( 0 ), 1000 ).unref();
}
process.on( 'SIGINT', shutdown );
process.on( 'SIGTERM', shutdown );
