<?php
declare( strict_types=1 );

namespace EditorialAssistant\Linking;

/**
 * Tracks how often each post is linked to from other posts.
 *
 * Used as a ranking signal — posts the publication links to often are
 * probably good link targets.
 *
 * Two ingestion paths:
 *
 *   1. INCREMENTAL (primary): on every save_post, compute the diff between
 *      old and new outbound links for that post, then increment/decrement
 *      target counts. Constant-time per save, scales to any archive size.
 *
 *   2. FULL REBUILD (fallback): a weekly cron that scans every published
 *      post. Catches drift from edits made before the plugin was installed,
 *      direct DB writes, or bugs in the incremental path. Throttled to
 *      weekly because for large archives a full scan can run several
 *      minutes.
 *
 * The previous daily-rebuild approach is now replaced; if a v0.2 user
 * upgrades the existing daily cron is unscheduled by register_cron().
 */
final class AuthorityIndex {

	private const OPTION_KEY     = 'editorial_assistant_authority_index';
	private const CRON_HOOK      = 'editorial_assistant_rebuild_authority';
	private const LEGACY_DAILY   = 'editorial_assistant_rebuild_authority'; // same hook name, different schedule
	private const TTL_SECS       = 7 * DAY_IN_SECONDS;

	public static function register_hooks(): void {
		add_action( 'save_post', array( self::class, 'on_save_post' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_delete_post' ) );
		add_action( 'transition_post_status', array( self::class, 'on_transition_status' ), 10, 3 );
		add_action( self::CRON_HOOK, array( self::class, 'rebuild' ) );
	}

	/**
	 * Schedule the weekly drift-recovery rebuild. Called from the plugin
	 * activation hook. Idempotent — won't double-schedule. Also handles
	 * upgrade from v0.2's daily schedule by clearing the old one first.
	 */
	public static function schedule_cron(): void {
		$existing_schedule = wp_get_schedule( self::CRON_HOOK );
		if ( $existing_schedule && $existing_schedule !== 'weekly' ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::CRON_HOOK );
		}
	}

	public static function register_cron(): void {
		// Backward compat: v0.2 callers may still invoke this. Delegate to
		// the split methods.
		self::register_hooks();
		self::schedule_cron();
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public function score_for( int $post_id ): int {
		$index = $this->get_index();
		return (int) ( $index['counts'][ $post_id ] ?? 0 );
	}

	/**
	 * Ensure the index has been initialized at least once. For new installs
	 * we run a full rebuild lazily on first read.
	 */
	public function ensure_fresh(): void {
		$index = $this->get_index();
		if ( ! empty( $index['built_at'] ) ) {
			// Trust the incremental updates unless the index is older than TTL.
			if ( ( time() - (int) $index['built_at'] ) < self::TTL_SECS ) return;
		}
		self::rebuild();
	}

	/**
	 * Hooked on save_post. Computes the link delta and updates the index.
	 *
	 * @param int       $source_id  Saved post.
	 * @param \WP_Post  $post       Current post object (after save).
	 * @param bool      $update     True if updating, false if new post.
	 */
	public static function on_save_post( int $source_id, $post, bool $update ): void {
		// Only track published posts. Drafts shouldn't count toward authority.
		if ( ! $post instanceof \WP_Post ) return;
		if ( $post->post_type !== 'post' ) return;
		if ( wp_is_post_revision( $source_id ) ) return;
		if ( wp_is_post_autosave( $source_id ) ) return;

		$new_targets = self::extract_target_ids( $post->post_content, $source_id );

		// We store the last-known outbound set per source post in post meta
		// so we can compute deltas without re-reading old revisions from DB.
		$meta_key = '_editorial_assistant_outbound_targets';
		$prev     = get_post_meta( $source_id, $meta_key, true );
		$prev     = is_array( $prev ) ? array_map( 'intval', $prev ) : array();

		// Only post-save changes to PUBLISHED posts affect the index.
		// transition_post_status handles publish/unpublish transitions separately.
		if ( $post->post_status !== 'publish' ) {
			// If unpublishing, the old outbound count needs to be removed.
			// Handled in on_transition_status; here we just store the new set
			// for the case where it goes back to publish later.
			update_post_meta( $source_id, $meta_key, $new_targets );
			return;
		}

		// Compute delta.
		$added   = array_diff( $new_targets, $prev );
		$removed = array_diff( $prev, $new_targets );

		if ( ! empty( $added ) || ! empty( $removed ) ) {
			self::apply_delta( $added, $removed );
		}

		update_post_meta( $source_id, $meta_key, $new_targets );
	}

	/**
	 * On status transitions, treat publish→other as removing the outbound set
	 * and other→publish as adding it.
	 */
	public static function on_transition_status( string $new_status, string $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post ) return;
		if ( $post->post_type !== 'post' ) return;
		if ( $new_status === $old_status ) return;

		$meta_key = '_editorial_assistant_outbound_targets';
		$targets  = get_post_meta( $post->ID, $meta_key, true );
		$targets  = is_array( $targets ) ? array_map( 'intval', $targets ) : array();
		if ( empty( $targets ) ) return;

		if ( $old_status === 'publish' && $new_status !== 'publish' ) {
			// Removing from the public archive — subtract outbound counts.
			self::apply_delta( array(), $targets );
		} elseif ( $new_status === 'publish' && $old_status !== 'publish' ) {
			// Publishing — add outbound counts.
			self::apply_delta( $targets, array() );
		}
	}

	public static function on_delete_post( int $source_id ): void {
		$meta_key = '_editorial_assistant_outbound_targets';
		$targets  = get_post_meta( $source_id, $meta_key, true );
		$targets  = is_array( $targets ) ? array_map( 'intval', $targets ) : array();
		if ( empty( $targets ) ) return;
		self::apply_delta( array(), $targets );
		delete_post_meta( $source_id, $meta_key );
	}

	private static function apply_delta( array $added, array $removed ): void {
		// Advisory transient lock to reduce the read-modify-write race when
		// concurrent save_post events fire simultaneously (SEC-4). Not atomic —
		// WordPress transients don't offer test-and-set — but substantially
		// narrows the race window.
		$lock_key = 'ea_authority_delta_lock';
		$acquired = false;
		$elapsed  = 0;
		while ( $elapsed < 500 ) { // spin up to 500 ms
			if ( ! get_transient( $lock_key ) ) {
				set_transient( $lock_key, 1, 5 );
				$acquired = true;
				break;
			}
			usleep( 25000 ); // 25 ms
			$elapsed += 25;
		}

		try {
			$index  = get_option( self::OPTION_KEY, array() );
			$counts = is_array( $index['counts'] ?? null ) ? $index['counts'] : array();

			foreach ( $added as $id ) {
				$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
			}
			foreach ( $removed as $id ) {
				if ( isset( $counts[ $id ] ) ) {
					$counts[ $id ] = max( 0, $counts[ $id ] - 1 );
					if ( $counts[ $id ] === 0 ) unset( $counts[ $id ] );
				}
			}

			update_option( self::OPTION_KEY, array(
				'counts'   => $counts,
				'built_at' => time(),
				'method'   => 'incremental',
			), false );
		} finally {
			if ( $acquired ) {
				delete_transient( $lock_key );
			}
		}
	}

	/**
	 * Weekly full rebuild. Reconciles drift from any case the incremental path
	 * missed (manual DB edits, plugin gaps).
	 *
	 * Improvements over v0.3 (PERF-3):
	 *   - No hard 1000-post cap: paginates in batches of 100 until done.
	 *   - Preloads post_content in batch (one query per batch) instead of
	 *     N separate get_post_field() calls.
	 *   - Preloads existing outbound-target meta in batch to skip unchanged
	 *     posts (avoids N update_post_meta calls when nothing changed).
	 */
	public static function rebuild(): void {
		global $wpdb;

		$counts     = array();
		$batch_size = 100;
		$offset     = 0;
		$meta_key   = '_editorial_assistant_outbound_targets';

		do {
			// Fetch the next page of published post IDs (ordered by ID for
			// stable pagination — date ordering can shift between pages if
			// posts are published while the cron is running).
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'post' AND post_status = 'publish'
				 ORDER BY ID ASC LIMIT %d OFFSET %d",
				$batch_size,
				$offset
			) );

			if ( empty( $ids ) || ! is_array( $ids ) ) {
				break;
			}

			$int_ids         = array_map( 'intval', $ids );
			$id_placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );

			// Preload post_content for the batch — one query instead of N get_post_field() calls.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN ({$id_placeholders})",
					...$int_ids
				),
				ARRAY_A
			);

			// Preload existing outbound-target meta for the batch — one query
			// instead of N get_post_meta() calls. We use this to skip unchanged
			// posts and avoid spurious update_post_meta() writes.
			$args_meta         = array_merge( array( $meta_key ), $int_ids );
			$existing_meta_raw = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta}
					 WHERE meta_key = %s AND post_id IN ({$id_placeholders})",
					...$args_meta
				),
				ARRAY_A
			);
			$existing_meta = array();
			foreach ( (array) $existing_meta_raw as $row ) {
				$existing_meta[ (int) $row['post_id'] ] = maybe_unserialize( $row['meta_value'] );
			}

			foreach ( (array) $rows as $row ) {
				$source_id = (int) $row['ID'];
				$content   = (string) $row['post_content'];
				if ( $content === '' ) continue;

				$new_targets = self::extract_target_ids( $content, $source_id );
				$old_targets = is_array( $existing_meta[ $source_id ] ?? null )
					? array_map( 'intval', $existing_meta[ $source_id ] )
					: null;

				// Only write meta when the outbound set has actually changed.
				if ( $old_targets === null || array_diff( $new_targets, $old_targets ) || array_diff( $old_targets, $new_targets ) ) {
					update_post_meta( $source_id, $meta_key, $new_targets );
				}

				foreach ( $new_targets as $target_id ) {
					$counts[ $target_id ] = ( $counts[ $target_id ] ?? 0 ) + 1;
				}
			}

			$offset += $batch_size;
		} while ( count( $ids ) === $batch_size );

		update_option( self::OPTION_KEY, array(
			'counts'   => $counts,
			'built_at' => time(),
			'method'   => 'full',
		), false );
	}

	private static function extract_target_ids( string $content, int $exclude_source_id ): array {
		if ( $content === '' ) return array();

		$targets = array();
		if ( preg_match_all( '/<a\b[^>]*href=["\']([^"\']+)["\']/i', $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$target_id = url_to_postid( $url );
				if ( $target_id > 0 && $target_id !== $exclude_source_id ) {
					$targets[ $target_id ] = true;
				}
			}
		}
		return array_keys( $targets );
	}

	private function get_index(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		return is_array( $raw ) ? $raw : array();
	}
}
