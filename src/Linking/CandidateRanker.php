<?php
declare( strict_types=1 );

namespace EditorialAssistant\Linking;

/**
 * Stages 2 and 3 of the link pipeline: retrieve candidate targets, then rank.
 *
 * For each anchor, this fans out three search strategies in parallel
 * (well, sequentially — we could parallelize via WP cron if it matters,
 * but for ~8 anchors it's a few hundred ms of DB time, acceptable).
 *
 * Scoring formula (all sub-scores in 0..1):
 *   total = 0.5 * relevance + 0.2 * recency + 0.15 * authority + 0.15 * anchor_strength
 *
 * Tunable. The relevance weight dominates on purpose — a recent low-relevance
 * link is worse than an older high-relevance one.
 */
final class CandidateRanker {

	private const PER_ANCHOR_LIMIT      = 5;
	private const TOTAL_CANDIDATE_LIMIT = 15;

	public function __construct(
		private readonly AuthorityIndex $authority
	) {
	}

	/**
	 * @param array<int, array{anchor_text: string, context: string, score_hint: float, occurrences: int}> $anchors
	 * @param int $exclude_post_id  Current draft — never link to self.
	 * @return array<int, array{
	 *   anchor_text: string,
	 *   target_post_id: int,
	 *   target_title: string,
	 *   target_excerpt: string,
	 *   target_permalink: string,
	 *   score: float,
	 *   breakdown: array{relevance: float, recency: float, authority: float, anchor_strength: float}
	 * }>
	 */
	public function rank( array $anchors, int $exclude_post_id ): array {
		$this->authority->ensure_fresh();

		$max_authority = $this->compute_max_authority();
		$all_candidates = array();

		foreach ( $anchors as $anchor ) {
			$found = $this->retrieve_for_anchor( $anchor['anchor_text'], $exclude_post_id );

			foreach ( $found as $row ) {
				$relevance = $this->relevance_score( $anchor['anchor_text'], $row );
				$recency   = $this->recency_score( $row['post_date_gmt'] );
				$authority = $max_authority > 0
					? min( 1.0, $this->authority->score_for( (int) $row['ID'] ) / $max_authority )
					: 0.0;
				$strength  = min( 1.0, $anchor['score_hint'] / 5.0 );

				$score = 0.5 * $relevance
					+ 0.2 * $recency
					+ 0.15 * $authority
					+ 0.15 * $strength;

				$all_candidates[] = array(
					'anchor_text'      => $anchor['anchor_text'],
					'target_post_id'   => (int) $row['ID'],
					'target_title'     => (string) $row['post_title'],
					'target_excerpt'   => self::derive_excerpt( $row ),
					'target_permalink' => (string) get_permalink( (int) $row['ID'] ),
					'score'            => $score,
					'breakdown'        => array(
						'relevance'       => $relevance,
						'recency'         => $recency,
						'authority'       => $authority,
						'anchor_strength' => $strength,
					),
				);
			}
		}

		// Dedupe by (anchor_text, target_post_id), keep highest score.
		$deduped = array();
		foreach ( $all_candidates as $c ) {
			$key = $c['anchor_text'] . '|' . $c['target_post_id'];
			if ( ! isset( $deduped[ $key ] ) || $deduped[ $key ]['score'] < $c['score'] ) {
				$deduped[ $key ] = $c;
			}
		}

		$candidates = array_values( $deduped );
		usort( $candidates, static fn( $a, $b ) => $b['score'] <=> $a['score'] );

		// Also cap per-anchor to avoid one phrase dominating the list.
		$per_anchor = array();
		$result     = array();
		foreach ( $candidates as $c ) {
			$key = $c['anchor_text'];
			$per_anchor[ $key ] = ( $per_anchor[ $key ] ?? 0 ) + 1;
			if ( $per_anchor[ $key ] <= self::PER_ANCHOR_LIMIT ) {
				$result[] = $c;
			}
			if ( count( $result ) >= self::TOTAL_CANDIDATE_LIMIT ) break;
		}

		return $result;
	}

	/**
	 * Single anchor → up to N candidate target posts.
	 *
	 * Strategy (PERF-2 — replaces the expensive WP_Query s= full-text scan):
	 *   1. Title LIKE match via direct wpdb query — uses the index on post_title
	 *      more predictably than WP_Query's s= which adds JOIN/meta clauses.
	 *   2. Body LIKE match — only run to top up if title search didn't fill the
	 *      slot, limiting expensive full-content scans to the common case where
	 *      the phrase IS in some titles.
	 *
	 * Both strategies still perform a LIKE '%phrase%' scan on post_content for
	 * strategy 2. For sites > 10K posts, adding a FULLTEXT index on post_content
	 * would be the next step. This is a meaningful improvement over the original
	 * WP_Query approach which always ran the costlier path.
	 */
	private function retrieve_for_anchor( string $phrase, int $exclude ): array {
		global $wpdb;

		$results      = array();
		$phrase_like  = '%' . $wpdb->esc_like( $phrase ) . '%';
		$limit        = self::PER_ANCHOR_LIMIT;

		// Strategy 1: title contains the phrase.
		$title_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_excerpt, post_content, post_date_gmt
				 FROM {$wpdb->posts}
				 WHERE post_type = 'post' AND post_status = 'publish'
				   AND ID != %d AND post_title LIKE %s
				 ORDER BY post_date DESC LIMIT %d",
				$exclude,
				$phrase_like,
				$limit
			),
			ARRAY_A
		);
		if ( is_array( $title_rows ) ) {
			foreach ( $title_rows as $row ) {
				$results[ (int) $row['ID'] ] = $row;
			}
		}

		// Strategy 2: body contains the phrase — only if title search left room.
		if ( count( $results ) < $limit ) {
			$needed       = $limit - count( $results );
			$exclude_ids  = array_merge( array( $exclude ), array_keys( $results ) );
			$placeholders = implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) );
			$body_args    = array_merge( $exclude_ids, array( $phrase_like, $needed ) );

			$body_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_excerpt, post_content, post_date_gmt
					 FROM {$wpdb->posts}
					 WHERE post_type = 'post' AND post_status = 'publish'
					   AND ID NOT IN ({$placeholders})
					   AND post_content LIKE %s
					 ORDER BY post_date DESC LIMIT %d",
					...$body_args
				),
				ARRAY_A
			);
			if ( is_array( $body_rows ) ) {
				foreach ( $body_rows as $row ) {
					$results[ (int) $row['ID'] ] = $row;
				}
			}
		}

		return array_values( $results );
	}

	/**
	 * How relevant is this post to the anchor phrase?
	 *
	 *   1.0  - phrase in title (exact, case-insensitive)
	 *   0.7  - phrase in first 200 chars of body
	 *   0.4  - phrase appears multiple times in body
	 *   0.2  - phrase appears once in body
	 *   0.0  - no occurrence (shouldn't happen given retrieval, but guard)
	 */
	private function relevance_score( string $anchor, array $row ): float {
		$anchor_l = mb_strtolower( $anchor );
		$title_l  = mb_strtolower( (string) $row['post_title'] );
		$body_l   = mb_strtolower( (string) wp_strip_all_tags( (string) $row['post_content'] ) );

		if ( str_contains( $title_l, $anchor_l ) ) {
			return 1.0;
		}

		$lede = mb_substr( $body_l, 0, 200 );
		if ( str_contains( $lede, $anchor_l ) ) {
			return 0.7;
		}

		$count = mb_substr_count( $body_l, $anchor_l );
		if ( $count >= 3 ) return 0.4;
		if ( $count === 1 || $count === 2 ) return 0.2;

		return 0.0;
	}

	/**
	 * Recency: 1.0 = today; decays to ~0.3 at one year, ~0.1 at two years.
	 * For evergreen topics this is too aggressive; iteration 2+ detects evergreen
	 * beats via taxonomy and flattens the curve.
	 */
	private function recency_score( string $date_gmt ): float {
		$ts = strtotime( $date_gmt . ' UTC' );
		if ( ! $ts ) return 0.5;

		$age_days = max( 0, ( time() - $ts ) / DAY_IN_SECONDS );

		// Exponential decay, half-life ~180 days.
		return (float) exp( -$age_days / 260.0 );
	}

	private function compute_max_authority(): int {
		$index = get_option( 'editorial_assistant_authority_index', array() );
		if ( ! is_array( $index ) || empty( $index['counts'] ) ) return 0;
		return max( $index['counts'] );
	}

	private static function derive_excerpt( array $row ): string {
		if ( ! empty( $row['post_excerpt'] ) ) {
			return wp_strip_all_tags( (string) $row['post_excerpt'] );
		}
		$body = wp_strip_all_tags( (string) $row['post_content'] );
		return mb_substr( trim( (string) preg_replace( '/\s+/', ' ', $body ) ), 0, 200 );
	}
}
