<?php
declare( strict_types=1 );

namespace EditorialAssistant;

/**
 * Agent registration with the Agents API substrate.
 *
 * Per the README, registration goes in a wp_agents_api_init callback and
 * declares: identity, supported modes, tool policy, action policy, and
 * source provenance for diagnostics.
 *
 * The actual tool *execution* doesn't go through the agent runtime in
 * iteration 1 — the sidebar hits our REST endpoint directly. Registering
 * the agent now means:
 *   - We're a well-behaved substrate consumer from day one.
 *   - When iteration 2 introduces the chat panel + multi-turn loop, the
 *     agent already exists and we wire the conversation runner to it.
 *   - Admin screens and diagnostics can find this agent by slug.
 */
final class Agent {

	public const SLUG = 'editorial-assistant';

	public static function register(): void {
		\wp_register_agent(
			self::SLUG,
			array(
				'label'       => __( 'Editorial Assistant', 'editorial-assistant' ),
				'description' => __( 'Suggests headlines, internal links, and style fixes for the current draft.', 'editorial-assistant' ),

				// Modes the agent supports. In iteration 1 only single-shot is wired;
				// chat is reserved for iteration 2.
				'modes'       => array( 'single_shot', 'chat' ),

				// Tool policy: allow-list approach. We only expose the propose/* tools.
				// All propose tools are `preview` action policy — they NEVER mutate the
				// post directly, they return pending actions for writer accept/reject.
				'tool_policy'   => array(
					'mode'  => 'allow',
					'tools' => array(
						'editorial-assistant/propose-headlines',
						'editorial-assistant/propose-internal-links',
					),
				),

				'action_policy' => array(
					'categories' => array(
						'propose' => 'preview',
					),
					'tools' => array(
						'editorial-assistant/propose-headlines'      => 'preview',
						'editorial-assistant/propose-internal-links' => 'preview',
					),
				),

				// Provenance — helps the substrate's registration diagnostics
				// identify the source if there's a slug collision.
				'meta'        => array(
					'source_plugin'  => 'editorial-assistant/editorial-assistant.php',
					'source_type'    => 'bundled-agent',
					'source_package' => 'editorial-assistant',
					'source_version' => EDITORIAL_ASSISTANT_VERSION,
				),
			)
		);
	}
}
