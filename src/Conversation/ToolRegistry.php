<?php
declare( strict_types=1 );

namespace EditorialAssistant\Conversation;

use EditorialAssistant\Approvals\PendingActionStore;
use EditorialAssistant\Linking\AnchorExtractor;
use EditorialAssistant\Linking\AuthorityIndex;
use EditorialAssistant\Linking\CandidateRanker;
use EditorialAssistant\Linking\LinkProposer;
use EditorialAssistant\Memory\VoiceMemory;
use EditorialAssistant\StyleGuide\Repository as StyleGuideRepository;
use EditorialAssistant\Tools\BlockRewriter;

/**
 * Tool declarations for the chat agent + dispatch to PHP implementations.
 *
 * Tool inventory:
 *   - propose_internal_links: invokes the linking pipeline
 *   - rewrite_block: rewrites the currently-quoted block per writer instruction
 *
 * Future tools: propose_headlines, find_archive, draft_diagnose, extract_quotes.
 */
final class ToolRegistry {

	public function declarations(): array {
		return array(
			array(
				'name'        => 'propose_internal_links',
				'description' => 'Find internal link suggestions for the current draft. Returns up to 6 high-quality links as pending actions for the writer to accept or reject. Use this whenever the writer asks for links, related posts, or backlinks.',
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'focus' => array(
							'type'        => 'string',
							'description' => 'Optional. A specific phrase or topic to focus the link search on. Leave empty for whole-draft analysis.',
						),
					),
					'required'   => array(),
				),
			),
			array(
				'name'        => 'rewrite_block',
				'description' => 'Rewrite a specific paragraph or block of the draft according to the writer\'s instruction. Only available when the writer has quoted a specific block. The block content is provided automatically via the conversation context — do NOT pass it as a parameter.',
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'instruction' => array(
							'type'        => 'string',
							'description' => 'What to change about the block. Examples: "make it tighter", "remove hedging", "match the formal tone of the rest", "split into two sentences".',
						),
					),
					'required'   => array( 'instruction' ),
				),
			),
		);
	}

	/**
	 * Execute a tool call from the model. Returns a JSON-friendly array that
	 * gets appended to the conversation as a tool_result message AND emitted
	 * to the streaming client as a `tool_result` event.
	 *
	 * @param array $context  Turn context. Keys:
	 *   - post_id (int)
	 *   - user_id (int)
	 *   - quoted_block (?array) - { blockClientId, content } from the request body
	 */
	public function execute( string $tool_name, array $arguments, array $context ): array {
		$post_id = (int) ( $context['post_id'] ?? 0 );
		$user_id = (int) ( $context['user_id'] ?? 0 );

		switch ( $tool_name ) {
			case 'propose_internal_links':
				$proposer = new LinkProposer(
					new AnchorExtractor(),
					new CandidateRanker( new AuthorityIndex() ),
					new PendingActionStore()
				);
				$result = $proposer->propose( $post_id );

				if ( is_wp_error( $result ) ) {
					return array(
						'tool'    => $tool_name,
						'success' => false,
						'error'   => $result->get_error_message(),
					);
				}

				return array(
					'tool'     => $tool_name,
					'success'  => true,
					'actions'  => $result['actions'],
					'warnings' => $result['warnings'],
				);

			case 'rewrite_block':
				$quoted = $context['quoted_block'] ?? null;
				if ( ! is_array( $quoted ) || empty( $quoted['content'] ) ) {
					return array(
						'tool'    => $tool_name,
						'success' => false,
						'error'   => 'No block quoted. Ask the writer to quote-reply to a block before requesting a rewrite.',
					);
				}

				$rewriter = new BlockRewriter(
					new StyleGuideRepository(),
					new VoiceMemory(),
					new PendingActionStore()
				);
				$result = $rewriter->rewrite(
					$post_id,
					$user_id,
					(string) ( $quoted['blockClientId'] ?? '' ),
					(string) $quoted['content'],
					(string) ( $arguments['instruction'] ?? '' )
				);

				if ( is_wp_error( $result ) ) {
					return array(
						'tool'    => $tool_name,
						'success' => false,
						'error'   => $result->get_error_message(),
					);
				}

				return array(
					'tool'    => $tool_name,
					'success' => true,
					'action'  => $result['action'],
				);

			default:
				return array(
					'tool'    => $tool_name,
					'success' => false,
					'error'   => 'Unknown tool: ' . $tool_name,
				);
		}
	}
}
