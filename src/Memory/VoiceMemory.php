<?php
declare( strict_types=1 );

namespace EditorialAssistant\Memory;

/**
 * Per-writer voice memory.
 *
 * Iteration 1: user_meta. Stores the last N accepted headlines (variant + draft
 * excerpt) so subsequent calls can feed a "your recent voice" mini-prompt into
 * the model.
 *
 * Iteration 2+: swap to AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store
 * with scope ('user', workspace, user_id, agent_id, 'voice') and metadata
 * (source_type: user_asserted, authority: workspace_private, confidence: 0.9).
 * The interface here stays the same; this class becomes the in-memory adapter
 * that materializes against the substrate store.
 */
final class VoiceMemory {

	private const META_KEY = '_editorial_assistant_voice';
	private const MAX_ENTRIES = 20;

	public function for_user( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::META_KEY, true );
		return is_array( $raw ) ? $raw : array();
	}

	public function record_acceptance( int $user_id, string $headline, string $draft_excerpt ): void {
		$entries = $this->for_user( $user_id );

		array_unshift(
			$entries,
			array(
				'headline'      => $headline,
				'draft_excerpt' => mb_substr( $draft_excerpt, 0, 240 ),
				'accepted_at'   => time(),
			)
		);

		$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
		update_user_meta( $user_id, self::META_KEY, $entries );
	}

	/**
	 * Render the writer's voice as a short prompt block.
	 * Only includes up to 5 most recent entries to keep token cost predictable.
	 */
	public function as_prompt_block( int $user_id ): string {
		$entries = array_slice( $this->for_user( $user_id ), 0, 5 );

		if ( empty( $entries ) ) {
			return '';
		}

		$lines = array( '## Writer voice (recent accepted headlines)' );
		foreach ( $entries as $entry ) {
			$lines[] = '- ' . $entry['headline'];
		}

		return implode( "\n", $lines );
	}
}
