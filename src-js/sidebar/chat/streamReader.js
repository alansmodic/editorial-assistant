/**
 * Stream a chat request, decode as Server-Sent Events, dispatch each event.
 *
 * If we don't see ANY event within FALLBACK_TIMEOUT_MS, we conclude the host
 * is buffering and switch to a non-streaming REST call that returns the
 * complete event list as a JSON array. The events from either path use the
 * same shape, so the consumer's onEvent handler doesn't care which one it
 * got.
 *
 * Why this matters: nginx without `proxy_buffering off`, Cloudflare, php-fpm
 * with output_buffering=On, and shared hosting in general often buffer
 * text/event-stream responses despite the proxy-flush header tricks. Symptom
 * is "spinner for 10s, then full response at once." The fallback gives those
 * hosts a working chat, just non-streamed.
 */

import apiFetch from '@wordpress/api-fetch';

const FALLBACK_TIMEOUT_MS = 3000;

export function streamChat( { streamUrl, fallbackPath, body, headers, onEvent, onError, onDone } ) {
	const controller = new AbortController();
	let sawFirstEvent = false;
	let fallbackTimer = null;

	const startFallbackTimer = () => {
		fallbackTimer = setTimeout( () => {
			if ( sawFirstEvent ) return;
			// Stream is silent — abort and switch to non-streaming.
			controller.abort();
			runFallback();
		}, FALLBACK_TIMEOUT_MS );
	};

	const runFallback = async () => {
		try {
			const data = await apiFetch( {
				path: fallbackPath,
				method: 'POST',
				data: body,
			} );
			for ( const { event, data: eventData } of data.events || [] ) {
				if ( event === 'done' ) { onDone?.(); continue; }
				if ( event === 'error' ) { onError?.( new Error( eventData?.message || 'Stream error' ) ); continue; }
				onEvent?.( { event, data: eventData } );
			}
			if ( ! data.done ) onDone?.();
		} catch ( err ) {
			onError?.( err );
		}
	};

	( async () => {
		try {
			startFallbackTimer();

			const response = await fetch( streamUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...( headers || {} ) },
				body: JSON.stringify( body ),
				signal: controller.signal,
			} );

			if ( ! response.ok ) {
				clearTimeout( fallbackTimer );
				// Try fallback rather than surfacing the streaming error directly.
				runFallback();
				return;
			}

			if ( ! response.body ) {
				clearTimeout( fallbackTimer );
				runFallback();
				return;
			}

			const reader = response.body.getReader();
			const decoder = new TextDecoder();
			let buffer = '';
			let sawDone = false;

			while ( true ) {
				const { value, done } = await reader.read();
				if ( done ) break;
				buffer += decoder.decode( value, { stream: true } );

				let delimiterIdx;
				while ( ( delimiterIdx = buffer.indexOf( '\n\n' ) ) !== -1 ) {
					const rawEvent = buffer.slice( 0, delimiterIdx );
					buffer = buffer.slice( delimiterIdx + 2 );

					if ( rawEvent.startsWith( ':' ) ) continue;

					const parsed = parseEvent( rawEvent );
					if ( ! parsed ) continue;

					// Any real (non-padding) event cancels the fallback timer.
					if ( ! sawFirstEvent ) {
						sawFirstEvent = true;
						clearTimeout( fallbackTimer );
					}

					if ( parsed.event === 'done' ) { sawDone = true; onDone?.(); continue; }
					if ( parsed.event === 'error' ) { onError?.( new Error( parsed.data?.message || 'Stream error' ) ); continue; }
					onEvent?.( parsed );
				}
			}

			if ( ! sawDone ) onDone?.();
		} catch ( err ) {
			if ( err.name === 'AbortError' ) return; // fallback timer already handled this
			clearTimeout( fallbackTimer );
			// Network or stream error — try the fallback path.
			if ( ! sawFirstEvent ) {
				runFallback();
			} else {
				onError?.( err );
			}
		}
	} )();

	return () => {
		clearTimeout( fallbackTimer );
		controller.abort();
	};
}

function parseEvent( raw ) {
	const lines = raw.split( '\n' );
	let eventName = 'message';
	let dataStr = '';
	for ( const line of lines ) {
		if ( line.startsWith( 'event: ' ) ) eventName = line.slice( 7 ).trim();
		else if ( line.startsWith( 'data: ' ) ) dataStr += ( dataStr ? '\n' : '' ) + line.slice( 6 );
	}
	let data = {};
	if ( dataStr ) {
		try { data = JSON.parse( dataStr ); } catch { data = { raw: dataStr }; }
	}
	return { event: eventName, data };
}
