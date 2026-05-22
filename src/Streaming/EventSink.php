<?php
declare( strict_types=1 );

namespace EditorialAssistant\Streaming;

/**
 * Minimal event sink contract. Lets the conversation runner stay
 * transport-agnostic: streaming SSE in production, in-memory buffer
 * for the fallback endpoint, possibly null/log sinks for tests.
 *
 * Maps cleanly onto the Agents API conversation loop's `on_event`
 * observer surface — when we migrate to WP_Agent_Conversation_Loop,
 * we wire this interface to the substrate's emission.
 */
interface EventSink {
	public function start(): void;
	public function emit( string $event, array $data ): void;
	public function done(): void;
	public function error( string $message, array $context = array() ): void;
}
