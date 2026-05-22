<?php
declare( strict_types=1 );

namespace EditorialAssistant\Chat;

/**
 * Per-post chat transcript persistence.
 *
 * Iteration 1: post_meta. One JSON blob per post, keyed by the writer's user ID
 * so two writers editing the same draft each get their own transcript.
 *
 * Iteration 2+: migrate to AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store
 * with proper workspace scoping (workspace_type=editorial_post, workspace_id=$post_id),
 * agent_slug=editorial-assistant, and provider_response_id for OpenAI-style
 * conversation continuity. The interface here (load/append/clear) stays stable.
 *
 * Concurrency notes:
 *   append() and batch_append() use a best-effort transient lock to reduce the
 *   TOCTOU race between a concurrent streaming request and its fallback. The lock
 *   is advisory (WordPress transients don't offer atomic test-and-set), but it
 *   shrinks the race window from "full request duration" down to the 50 ms poll
 *   interval in almost all cases.
 */
final class TranscriptStore {

	private const META_KEY_PREFIX = '_editorial_assistant_chat_';
	private const MAX_MESSAGES    = 100;
	/** Maximum time to spin-wait for the advisory lock (milliseconds). */
	private const LOCK_WAIT_MS    = 500;
	/** Poll interval while waiting for the lock (milliseconds). */
	private const LOCK_POLL_MS    = 50;
	/** Transient TTL for the lock itself (seconds). */
	private const LOCK_TTL_SECS   = 5;

	public function meta_key( int $user_id ): string {
		return self::META_KEY_PREFIX . $user_id;
	}

	/**
	 * @return array<int, array{role:string, content:string, ts:int, meta?:array}>
	 */
	public function load( int $post_id, int $user_id ): array {
		$raw = get_post_meta( $post_id, $this->meta_key( $user_id ), true );
		if ( ! is_array( $raw ) ) return array();
		return $raw;
	}

	/**
	 * Append a single message under an advisory lock (SEC-3).
	 *
	 * Prefer batch_append() when you have multiple messages to write in the same
	 * logical unit — it issues one read-modify-write instead of N (PERF-1).
	 */
	public function append( int $post_id, int $user_id, string $role, string $content, array $meta = array() ): void {
		$this->locked_write(
			$post_id,
			$user_id,
			static function ( array $messages ) use ( $role, $content, $meta ): array {
				$messages[] = array(
					'role'    => $role,
					'content' => $content,
					'ts'      => time(),
					'meta'    => $meta,
				);
				return $messages;
			}
		);
	}

	/**
	 * Append multiple messages in a single read-modify-write (PERF-1).
	 *
	 * Each item in $new_messages must already be shaped as
	 * {role, content, ts, meta}. Use this inside StreamingRunner to flush
	 * all non-user messages at the end of a turn with one write.
	 *
	 * @param array<int, array{role:string, content:string, ts:int, meta:array}> $new_messages
	 */
	public function batch_append( int $post_id, int $user_id, array $new_messages ): void {
		if ( empty( $new_messages ) ) return;
		$this->locked_write(
			$post_id,
			$user_id,
			static function ( array $messages ) use ( $new_messages ): array {
				foreach ( $new_messages as $m ) {
					$messages[] = $m;
				}
				return $messages;
			}
		);
	}

	public function clear( int $post_id, int $user_id ): void {
		delete_post_meta( $post_id, $this->meta_key( $user_id ) );
	}

	// -----------------------------------------------------------------------
	// Internal helpers
	// -----------------------------------------------------------------------

	/**
	 * Run a read-modify-write under a best-effort advisory lock.
	 *
	 * $mutator receives the current messages array and returns the updated one.
	 * The lock is a transient that we spin-poll; because get/set are not atomic
	 * in WordPress this is advisory, but it substantially reduces the race
	 * window between concurrent requests for the same (post_id, user_id).
	 *
	 * @param callable(array):array $mutator
	 */
	private function locked_write( int $post_id, int $user_id, callable $mutator ): void {
		$lock_key = 'ea_tl_' . $post_id . '_' . $user_id;
		$acquired = $this->acquire_lock( $lock_key );

		try {
			$messages = $this->load( $post_id, $user_id );
			$messages = $mutator( $messages );

			// Hard cap so the meta blob doesn't grow unbounded.
			if ( count( $messages ) > self::MAX_MESSAGES ) {
				$messages = array_slice( $messages, -self::MAX_MESSAGES );
			}

			update_post_meta( $post_id, $this->meta_key( $user_id ), $messages );
		} finally {
			if ( $acquired ) {
				delete_transient( $lock_key );
			}
		}
	}

	/**
	 * Spin-wait until the advisory lock is free, then claim it.
	 * Returns true if we claimed the lock, false if we timed out and proceeded
	 * anyway (fail-open — correctness is more important than strict exclusion).
	 */
	private function acquire_lock( string $key ): bool {
		$elapsed_ms = 0;
		while ( $elapsed_ms < self::LOCK_WAIT_MS ) {
			if ( ! get_transient( $key ) ) {
				set_transient( $key, 1, self::LOCK_TTL_SECS );
				return true;
			}
			usleep( self::LOCK_POLL_MS * 1000 );
			$elapsed_ms += self::LOCK_POLL_MS;
		}
		// Timed out: proceed without the lock (fail open).
		return false;
	}
}
