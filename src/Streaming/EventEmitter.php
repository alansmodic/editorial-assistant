<?php
declare( strict_types=1 );

namespace EditorialAssistant\Streaming;

/**
 * Server-Sent Events emitter.
 *
 * SSE format: `event: <name>\ndata: <json>\n\n`
 *
 * Browsers expect text/event-stream, no compression, no buffering. We:
 *   - Set headers (called once, before any output)
 *   - Disable PHP output buffering
 *   - Add a comment-only padding event because some proxies (notably nginx
 *     without proxy_buffering off) hold the first kilobyte of the stream.
 *   - flush() after every event
 *
 * Hosting caveats: Cloudflare, some Apache mod_deflate configs, and
 * php-fpm with output_buffering=On can break this. The headers below tell
 * most of them to stand down, but if streaming silently fails on a given
 * host, the symptom is "events arrive only after the request completes."
 * Iteration 2+: add a non-streaming fallback the frontend can detect and
 * switch to (poll-based, same event shape).
 */
final class EventEmitter implements EventSink {

	private bool $started = false;

	public function start(): void {
		if ( $this->started ) return;
		$this->started = true;

		// Push any open buffers out and turn buffering off.
		while ( ob_get_level() > 0 ) {
			@ob_end_flush();
		}
		@ini_set( 'output_buffering', '0' );
		@ini_set( 'zlib.output_compression', '0' );
		@ini_set( 'implicit_flush', '1' );
		ob_implicit_flush( true );

		// Disable WP's own output buffer if it's around.
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );
		}

		nocache_headers();
		header( 'Content-Type: text/event-stream; charset=utf-8' );
		header( 'X-Accel-Buffering: no' ); // nginx
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );

		// Padding comment to force proxy flush. ~2KB of spaces.
		echo ':' . str_repeat( ' ', 2048 ) . "\n\n";
		@flush();
	}

	public function emit( string $event, array $data ): void {
		if ( ! $this->started ) $this->start();

		// Sanitize the event name so it cannot inject extra SSE fields if a
		// future code path passes user-influenced values here.
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $event ) ) {
			$event = 'unknown_event';
		}

		$payload = wp_json_encode( $data );
		if ( $payload === false ) $payload = '{}';

		echo "event: {$event}\n";
		echo 'data: ' . $payload . "\n\n";
		@flush();
	}

	public function done(): void {
		$this->emit( 'done', array() );
	}

	public function error( string $message, array $context = array() ): void {
		$this->emit( 'error', array_merge( array( 'message' => $message ), $context ) );
	}
}
