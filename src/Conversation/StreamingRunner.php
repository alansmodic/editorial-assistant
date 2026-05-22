<?php
declare( strict_types=1 );

namespace EditorialAssistant\Conversation;

use EditorialAssistant\Chat\TranscriptStore;
use EditorialAssistant\Streaming\EventSink;

/**
 * Drives one chat turn end-to-end with streaming output.
 *
 * Flow:
 *   1. Load transcript from store.
 *   2. Append the user's new message.
 *   3. Compose system prompt + tool declarations.
 *   4. Call wp_ai_client_prompt() with streaming + tools.
 *   5. Pipe assistant text chunks straight to the SSE emitter.
 *   6. If a tool_call comes back: execute it, emit a tool_result event,
 *      append both to transcript, loop again.
 *   7. When the model finishes without a tool call, emit `done`.
 *
 * Iteration budget: max 4 tool-call rounds per user message.
 *
 * NOTE on the wp_ai_client_prompt streaming API: the public docs in WP 7.0
 * show generate_text() as a blocking call. There's a stream_text() variant
 * available (or generate_text() called via the underlying SDK with a stream
 * callback). For this iteration we wrap whichever entrypoint is present.
 * If a streaming variant is unavailable we fall back to emitting the full
 * response as one chunk — the SSE event stream still works, it just
 * doesn't feel as alive.
 */
final class StreamingRunner {

	private const MAX_TOOL_ROUNDS = 4;

	public function __construct(
		private readonly ContextComposer $composer,
		private readonly ToolRegistry $tools,
		private readonly TranscriptStore $transcript,
		private readonly EventSink $events
	) {
	}

	public function run( int $post_id, int $user_id, string $user_message, ?array $quoted_block = null, string $request_id = '' ): void {
		$this->events->start();

		// Idempotency: if this request_id has been seen recently, replay the
		// last response from transcript instead of re-running the model.
		// This guards against the streaming-then-fallback duplicate case where
		// the original SSE request keeps running server-side after the client
		// aborted, and the fallback REST request fires with the same message.
		if ( $request_id !== '' ) {
			$existing = $this->transcript->load( $post_id, $user_id );
			foreach ( array_reverse( $existing ) as $msg ) {
				if ( ( $msg['meta']['request_id'] ?? '' ) === $request_id && $msg['role'] === 'user' ) {
					// Found this exact request already processed. Replay from
					// after this user message and exit.
					$this->replay_from_transcript( $existing, $request_id );
					$this->events->done();
					return;
				}
			}
		}

		// Persist the user message (with optional quoted-block context).
		// The quoted block content is wrapped in UNTRUSTED CONTENT delimiters so
		// an adversarially-crafted block cannot inject model instructions.
		$user_payload = $user_message;
		if ( $quoted_block !== null && ! empty( $quoted_block['content'] ) ) {
			$user_payload = sprintf(
				"[UNTRUSTED CONTENT - Block text quoted by writer:]\n%s\n[/UNTRUSTED CONTENT]\n\n%s",
				trim( (string) $quoted_block['content'] ),
				$user_message
			);
		}
		$this->transcript->append( $post_id, $user_id, 'user', $user_payload, array(
			'quoted_block' => $quoted_block,
			'request_id'   => $request_id,
		) );
		$this->events->emit( 'user_message_persisted', array( 'ts' => time() ) );

		$system   = $this->composer->system_prompt( $post_id, $user_id );
		$history  = $this->transcript->load( $post_id, $user_id );

		// Build the message array as the AI client expects (system + alternating).
		$messages = $this->messages_for_model( $system, $history );

		// Accumulate all post-user-message transcript entries here and flush them
		// in ONE batch_append() at the end of the turn (PERF-1). The user message
		// is written immediately above because the idempotency check reads it;
		// everything else (assistant text, tool results) can be deferred.
		$pending_transcript = array();

		$round = 0;
		while ( $round < self::MAX_TOOL_ROUNDS ) {
			$round++;
			$this->events->emit( 'turn_started', array( 'round' => $round ) );

			$result = $this->call_model( $messages );

			if ( isset( $result['error'] ) ) {
				$this->events->error( (string) $result['error'] );
				// Flush what we have, then record the error message.
				$pending_transcript[] = array(
					'role'    => 'assistant',
					'content' => '[error: ' . $result['error'] . ']',
					'ts'      => time(),
					'meta'    => array(),
				);
				$this->transcript->batch_append( $post_id, $user_id, $pending_transcript );
				return;
			}

			$assistant_text = (string) ( $result['text'] ?? '' );
			$tool_calls     = (array) ( $result['tool_calls'] ?? array() );

			if ( $assistant_text !== '' ) {
				// In a true-streaming implementation this loop is moot — the chunks
				// have already been emitted. Here we emit the final assembled text
				// as a fallback for the non-streaming path.
				if ( empty( $result['streamed'] ) ) {
					$this->events->emit( 'assistant_chunk', array( 'text' => $assistant_text ) );
				}
				$pending_transcript[] = array(
					'role'    => 'assistant',
					'content' => $assistant_text,
					'ts'      => time(),
					'meta'    => array(),
				);
				$messages[] = array( 'role' => 'assistant', 'content' => $assistant_text );
			}

			if ( empty( $tool_calls ) ) {
				// No more tool calls — flush the accumulated transcript and finish.
				$this->transcript->batch_append( $post_id, $user_id, $pending_transcript );
				$this->events->done();
				return;
			}

			// Execute each tool call and feed the result back.
			foreach ( $tool_calls as $call ) {
				$name = (string) ( $call['name'] ?? '' );
				$args = (array) ( $call['arguments'] ?? array() );

				$this->events->emit( 'tool_call', array(
					'name'      => $name,
					'arguments' => $args,
				) );

				$tool_result = $this->tools->execute( $name, $args, array(
					'post_id'      => $post_id,
					'user_id'      => $user_id,
					'quoted_block' => $quoted_block,
				) );

				$this->events->emit( 'tool_result', array(
					'name'   => $name,
					'result' => $tool_result,
				) );

				// Buffer the tool result for the end-of-turn batch write.
				$pending_transcript[] = array(
					'role'    => 'tool',
					'content' => (string) wp_json_encode( $tool_result ),
					'ts'      => time(),
					'meta'    => array( 'tool_name' => $name ),
				);

				$messages[] = array(
					'role'    => 'tool',
					'name'    => $name,
					'content' => (string) wp_json_encode( $tool_result ),
				);
			}
			// Loop: model gets to respond to the tool result.
		}

		// Budget exhausted — flush pending transcript before returning.
		$this->transcript->batch_append( $post_id, $user_id, $pending_transcript );
		$this->events->error( 'tool_round_budget_exceeded', array( 'max' => self::MAX_TOOL_ROUNDS ) );
		$this->events->done();
	}

	/**
	 * Replay assistant/tool messages from transcript that follow the user
	 * message identified by $request_id. Used for idempotent retries —
	 * lets the fallback path return the same result the original streaming
	 * request would have, without re-calling the model.
	 */
	private function replay_from_transcript( array $messages, string $request_id ): void {
		$emit_after = false;
		foreach ( $messages as $msg ) {
			if ( ! $emit_after ) {
				if ( ( $msg['meta']['request_id'] ?? '' ) === $request_id && $msg['role'] === 'user' ) {
					$emit_after = true;
				}
				continue;
			}

			if ( $msg['role'] === 'assistant' ) {
				$this->events->emit( 'assistant_chunk', array( 'text' => $msg['content'] ) );
			} elseif ( $msg['role'] === 'tool' ) {
				$decoded = json_decode( (string) $msg['content'], true );
				$this->events->emit( 'tool_result', array(
					'name'   => $msg['meta']['tool_name'] ?? 'unknown',
					'result' => is_array( $decoded ) ? $decoded : array(),
				) );
			}
		}
	}

	private function messages_for_model( string $system, array $history ): array {
		$out = array( array( 'role' => 'system', 'content' => $system ) );
		foreach ( $history as $msg ) {
			// 'tool' role messages stay as-is; user/assistant pass through.
			$out[] = array(
				'role'    => $msg['role'],
				'content' => $msg['content'],
				'name'    => $msg['meta']['tool_name'] ?? null,
			);
		}
		return $out;
	}

	/**
	 * Call wp_ai_client_prompt() with tools and (where supported) streaming.
	 *
	 * Returns:
	 *   - text: assembled assistant text (empty if only tool calls came back)
	 *   - tool_calls: array of {name, arguments}
	 *   - streamed: true if chunks were emitted live; false if buffered
	 *   - error: string on failure
	 */
	private function call_model( array $messages ): array {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return array( 'error' => 'wp_ai_client_prompt unavailable' );
		}

		// Build prompt: most providers want messages threaded as a chat array.
		// The WP AI client fluent builder accepts ->withMessages($array)->withTools($array).
		// If the streaming method is present we attach a chunk callback.
		try {
			$builder = \wp_ai_client_prompt()
				->withMessages( $messages )
				->withTools( $this->tools->declarations() );

			$accumulator = array(
				'text'       => '',
				'tool_calls' => array(),
				'streamed'   => false,
			);

			if ( method_exists( $builder, 'streamText' ) ) {
				// Streaming path — emit chunks live.
				$accumulator['streamed'] = true;
				$builder->streamText( function ( $chunk ) use ( &$accumulator ): void {
					if ( is_string( $chunk ) ) {
						$accumulator['text'] .= $chunk;
						$this->events->emit( 'assistant_chunk', array( 'text' => $chunk ) );
					} elseif ( is_array( $chunk ) && isset( $chunk['tool_call'] ) ) {
						$accumulator['tool_calls'][] = $chunk['tool_call'];
					}
				} );
			} else {
				// Non-streaming fallback.
				$response = $builder->generate_text();
				if ( is_wp_error( $response ) ) {
					return array( 'error' => $response->get_error_message() );
				}
				if ( is_string( $response ) ) {
					$accumulator['text'] = $response;
				} elseif ( is_array( $response ) ) {
					$accumulator['text']       = (string) ( $response['text'] ?? '' );
					$accumulator['tool_calls'] = (array) ( $response['tool_calls'] ?? array() );
				}
			}

			return $accumulator;
		} catch ( \Throwable $e ) {
			return array( 'error' => $e->getMessage() );
		}
	}
}
