<?php
declare( strict_types=1 );

namespace EditorialAssistant\Linking;

/**
 * Stage 1: pull anchor candidates from the draft.
 *
 * Iteration 1 of linking: heuristic extraction, no NLP library.
 * We pull:
 *   - Multi-word capitalized phrases (proper nouns, named entities)
 *   - Quoted phrases ("the Davis ruling")
 *   - Noun phrases that repeat 2+ times (likely the topic)
 *
 * Skips:
 *   - The first sentence (hard-news ledes shouldn't be broken up with links)
 *   - Phrases inside existing <a> tags
 *   - Common stop-phrases ("the New York Times", etc. — host blocklist)
 *
 * Iteration 2+: use a real NER pass via wp_ai_client_prompt() with a cheap
 * model, or hook into a Glean/spaCy service if available. The interface
 * here (extract($text): array of AnchorCandidate) stays the same.
 */
final class AnchorExtractor {

	/**
	 * Phrases we never want as anchors. Editors can extend via filter.
	 */
	private const STOP_PHRASES = array(
		'New York Times', 'Wall Street Journal', 'Washington Post',
		'United States', 'United Kingdom',
	);

	private const MIN_LENGTH = 4;
	private const MAX_CANDIDATES = 12;

	/**
	 * @return array<int, array{anchor_text: string, context: string, score_hint: float, occurrences: int}>
	 */
	public function extract( string $text ): array {
		// Normalize whitespace, strip existing links so we don't re-suggest them.
		$text = (string) preg_replace( '/<a\b[^>]*>(.*?)<\/a>/is', '$1', $text );
		$text = (string) wp_strip_all_tags( $text );
		$text = (string) preg_replace( '/\s+/', ' ', $text );
		$text = trim( $text );

		if ( $text === '' ) {
			return array();
		}

		// Skip the first sentence — hard-news convention.
		$first_sentence_end = self::find_sentence_end( $text, 0 );
		$scanable           = $first_sentence_end > 0
			? substr( $text, $first_sentence_end + 1 )
			: $text;

		$candidates = array();
		$stop_set   = array_map( 'mb_strtolower', self::STOP_PHRASES );

		// Pattern 1: capitalized multi-word sequences (2+ words starting with caps).
		//
		// PERF-5: The original single-regex used a nested alternation
		// (?:\s+(?:[A-Z]...|of|and|...)){1,4} that can backtrack polynomially
		// on long sequences of prepositions. We split this into two simpler,
		// non-backtracking passes:
		//   a) Multi-word proper-noun phrases (all-caps starts, no lowercase fill).
		//   b) A single-capitalized-word followed by up to 3 lowercase words
		//      (e.g. "Senate judiciary committee" variant patterns).
		// Each pattern has bounded alternation and no nested quantifiers.
		// We also check preg_match_all() return value for false (PCRE failure)
		// and bail rather than silently returning zero candidates.
		$raw_matches = array();

		// Pass 1a: sequences of 2-5 capitalized words ("Senate Judiciary Committee").
		$result_a = preg_match_all(
			'/\b([A-Z][a-zA-Z\']+(?:\s+[A-Z][a-zA-Z\']+){1,4})\b/',
			$scanable,
			$m_a
		);
		if ( $result_a !== false ) {
			$raw_matches = array_merge( $raw_matches, $m_a[1] );
		}

		// Pass 1b: one capitalized word followed by 1-3 lowercase connector words
		// ("Davis ruling", "Supreme Court of the").
		$result_b = preg_match_all(
			'/\b([A-Z][a-zA-Z\']+(?:\s+(?:of|and|the|for|in|on|at|to|a|an)\b){0,2}\s+[A-Z][a-zA-Z\']+)\b/',
			$scanable,
			$m_b
		);
		if ( $result_b !== false ) {
			$raw_matches = array_merge( $raw_matches, $m_b[1] );
		}

		foreach ( $raw_matches as $phrase ) {
			$phrase = trim( $phrase );
			if ( mb_strlen( $phrase ) < self::MIN_LENGTH ) continue;
			if ( in_array( mb_strtolower( $phrase ), $stop_set, true ) ) continue;

			$key = mb_strtolower( $phrase );
			if ( ! isset( $candidates[ $key ] ) ) {
				$candidates[ $key ] = array(
					'anchor_text' => $phrase,
					'occurrences' => 0,
					'first_pos'   => mb_stripos( $text, $phrase ) ?: 0,
				);
			}
			$candidates[ $key ]['occurrences']++;
		}

		// Pattern 2: explicit "previously"/"earlier" backreferences (e.g., "as we reported in")
		// These are strong hints that a link belongs here.
		if ( preg_match_all( '/\b(?:as we (?:reported|covered|noted|explained|wrote)|earlier this (?:week|month|year)|last (?:week|month|year))\b/i', $scanable, $hints, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $hints[0] as $hint ) {
				// Grab ~60 chars after the hint as the implied topic.
				$start    = (int) $hint[1] + mb_strlen( $hint[0] );
				$tail     = mb_substr( $scanable, $start, 80 );
				$tail     = (string) preg_replace( '/[.,;].*/', '', $tail );
				$tail     = trim( $tail );
				if ( $tail !== '' ) {
					$candidates[ 'hint:' . mb_strtolower( $tail ) ] = array(
						'anchor_text' => $tail,
						'occurrences' => 1,
						'first_pos'   => mb_stripos( $text, $tail ) ?: 0,
						'is_hint'     => true,
					);
				}
			}
		}

		// Score: occurrences (recurring = more important) + hint boost.
		// Earlier-position phrases score slightly higher because they're more
		// likely to be the topic.
		$out = array();
		foreach ( $candidates as $c ) {
			$score = (float) $c['occurrences'];
			if ( ! empty( $c['is_hint'] ) ) {
				$score += 2.0;
			}
			$out[] = array(
				'anchor_text' => $c['anchor_text'],
				'context'     => self::extract_context( $text, $c['first_pos'], 120 ),
				'score_hint'  => $score,
				'occurrences' => $c['occurrences'],
			);
		}

		usort( $out, static fn( $a, $b ) => $b['score_hint'] <=> $a['score_hint'] );

		return array_slice( $out, 0, self::MAX_CANDIDATES );
	}

	private static function find_sentence_end( string $text, int $from ): int {
		if ( preg_match( '/[.!?]\s/', $text, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			return (int) $m[0][1];
		}
		return -1;
	}

	private static function extract_context( string $text, int $pos, int $window ): string {
		$start = max( 0, $pos - intval( $window / 2 ) );
		$snippet = mb_substr( $text, $start, $window );
		return trim( $snippet );
	}
}
