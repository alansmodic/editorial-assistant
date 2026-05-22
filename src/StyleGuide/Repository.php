<?php
declare( strict_types=1 );

namespace EditorialAssistant\StyleGuide;

/**
 * Reads (and stores) the publication's style guide.
 *
 * Iteration 1: a single wp_option. Two parts:
 *   - rules: structured Tier A constraints (banned terms, headline length, case).
 *   - principles: short prose describing house voice for the model.
 *
 * Iteration 2+: migrate to `wp_guideline` posts with workspace_shared scope so
 * the Agents API memory/guideline substrate can layer authority tiers and
 * conflict resolution on top. The Repository interface stays the same; only
 * the storage backend swaps.
 */
final class Repository {

	private const OPTION_KEY = 'editorial_assistant_style_guide';

	/**
	 * @return array{
	 *   rules: array{
	 *     banned_terms: array<int, array{term: string, replacement: string, severity: string}>,
	 *     title: array{min_chars: int, max_chars: int, case: string},
	 *     dek: array{max_chars: int}
	 *   },
	 *   principles: string
	 * }
	 */
	public function get(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		return self::merge_with_defaults( is_array( $stored ) ? $stored : array() );
	}

	public function save( array $data ): void {
		$clean = self::merge_with_defaults( $data );
		update_option( self::OPTION_KEY, $clean, false );
	}

	/**
	 * Render principles + key rules into a compact text block for prompt injection.
	 * Kept terse on purpose — every token goes in every call.
	 */
	public function as_prompt_block(): string {
		$g = $this->get();

		$lines = array();
		$lines[] = '## Publication Style Guide';

		if ( ! empty( $g['principles'] ) ) {
			$lines[] = trim( $g['principles'] );
		}

		$rules = array();
		$rules[] = sprintf( 'Headlines: %d-%d characters, %s case.', $g['rules']['title']['min_chars'], $g['rules']['title']['max_chars'], $g['rules']['title']['case'] );
		$rules[] = sprintf( 'Deks: up to %d characters.', $g['rules']['dek']['max_chars'] );

		if ( ! empty( $g['rules']['banned_terms'] ) ) {
			$banned = array_map(
				static fn( $row ) => $row['term'],
				$g['rules']['banned_terms']
			);
			$rules[] = 'Never use: ' . implode( ', ', $banned ) . '.';
		}

		$lines[] = 'Rules: ' . implode( ' ', $rules );

		return implode( "\n", $lines );
	}

	private static function merge_with_defaults( array $data ): array {
		$defaults = array(
			'rules'      => array(
				'banned_terms' => array(
					array( 'term' => 'utilize',  'replacement' => 'use',  'severity' => 'error' ),
					array( 'term' => 'leverage', 'replacement' => 'use',  'severity' => 'warning' ),
				),
				'title' => array(
					'min_chars' => 20,
					'max_chars' => 70,
					'case'      => 'sentence', // sentence | title
				),
				'dek'   => array(
					'max_chars' => 160,
				),
			),
			'principles' => "We write tight, direct headlines. We avoid hedging and clichés. We don't tease — the headline tells the reader what the story is. We use sentence case. We never open with a question.",
		);

		// Shallow-deep merge; users editing the form will overwrite full sub-arrays.
		return array(
			'rules'      => array_replace_recursive( $defaults['rules'], $data['rules'] ?? array() ),
			'principles' => isset( $data['principles'] ) && is_string( $data['principles'] )
				? trim( $data['principles'] )
				: $defaults['principles'],
		);
	}
}
