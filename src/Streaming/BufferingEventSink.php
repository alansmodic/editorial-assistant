<?php
declare( strict_types=1 );

namespace EditorialAssistant\Streaming;

/**
 * Drop-in replacement for EventEmitter that buffers events in memory
 * instead of writing them to the output stream.
 *
 * Used by the non-streaming fallback endpoint: same runner, same flow,
 * but at the end we return the buffered events as a single JSON response
 * so clients on buffering hosts can poll for the result.
 *
 * Both classes implement the same shape (start/emit/done/error). The runner
 * doesn't care which one it's using — that's the whole point of the
 * substrate's observer-pattern event model.
 */
final class BufferingEventSink implements EventSink {

	private array $events = array();
	private bool $done = false;

	public function start(): void {
		// no-op
	}

	public function emit( string $event, array $data ): void {
		$this->events[] = array( 'event' => $event, 'data' => $data );
	}

	public function done(): void {
		$this->done = true;
		$this->events[] = array( 'event' => 'done', 'data' => array() );
	}

	public function error( string $message, array $context = array() ): void {
		$this->events[] = array(
			'event' => 'error',
			'data'  => array_merge( array( 'message' => $message ), $context ),
		);
	}

	/** @return array<int, array{event:string, data:array}> */
	public function events(): array {
		return $this->events;
	}

	public function is_done(): bool {
		return $this->done;
	}
}
