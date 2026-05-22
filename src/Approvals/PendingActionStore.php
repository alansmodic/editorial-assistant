<?php
declare( strict_types=1 );

namespace EditorialAssistant\Approvals;

/**
 * Durable storage for proposed actions (link suggestions, headline variants,
 * block rewrites) the writer can accept or reject.
 *
 * Schema mirrors the Agents API WP_Agent_Pending_Action contract:
 *   - action_id, kind, summary
 *   - preview JSON, apply_input JSON
 *   - workspace_type, workspace_id (we use 'editorial_post' / post_id)
 *   - agent_slug, creator user_id
 *   - status: pending | accepted | rejected | expired | deleted
 *   - created_at, expires_at, resolved_at timestamps
 *   - resolver (user_id), resolution_metadata JSON
 *
 * This is the concrete store that the substrate's WP_Agent_Pending_Action_Store
 * interface describes. Iteration 4+ can implement the actual substrate
 * interface and pass an instance of this class through to the conversation loop.
 *
 * For now we use the schema and value shapes; the wire format matches what the
 * substrate stores would round-trip.
 */
final class PendingActionStore {

	private const TABLE = 'editorial_assistant_pending_actions';
	private const SCHEMA_VERSION_OPTION = 'editorial_assistant_pa_schema_version';
	private const CURRENT_SCHEMA = 1;

	public function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Ensure the table exists. Idempotent; safe to call on every plugin load,
	 * but we gate it behind a schema version check to avoid repeat dbDelta calls.
	 */
	public static function ensure_schema(): void {
		$stored = (int) get_option( self::SCHEMA_VERSION_OPTION, 0 );
		if ( $stored >= self::CURRENT_SCHEMA ) return;

		global $wpdb;
		$table   = $wpdb->prefix . self::TABLE;
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			action_id VARCHAR(64) NOT NULL,
			kind VARCHAR(80) NOT NULL,
			summary TEXT NOT NULL,
			preview LONGTEXT NOT NULL,
			apply_input LONGTEXT NOT NULL,
			workspace_type VARCHAR(40) NOT NULL DEFAULT 'editorial_post',
			workspace_id VARCHAR(80) NOT NULL,
			agent_slug VARCHAR(80) NOT NULL DEFAULT 'editorial-assistant',
			creator_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created_at INT(11) UNSIGNED NOT NULL,
			expires_at INT(11) UNSIGNED NULL,
			resolved_at INT(11) UNSIGNED NULL,
			resolver_user_id BIGINT(20) UNSIGNED NULL,
			resolution_metadata LONGTEXT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY action_id (action_id),
			KEY workspace (workspace_type, workspace_id, status),
			KEY status_created (status, created_at)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::SCHEMA_VERSION_OPTION, self::CURRENT_SCHEMA, false );
	}

	/**
	 * Store a single pending action. The proposal must already include
	 * action_id, kind, summary, preview, apply_input. We add timestamps,
	 * workspace, creator.
	 *
	 * @param array  $proposal  Action shape as returned by tool implementations.
	 * @param int    $post_id   The editorial post this belongs to.
	 * @param int    $creator   User ID of whoever triggered the proposal.
	 */
	public function store( array $proposal, int $post_id, int $creator ): void {
		global $wpdb;

		$wpdb->insert(
			$this->table_name(),
			array(
				'action_id'       => substr( (string) ( $proposal['action_id'] ?? wp_generate_uuid4() ), 0, 64 ),
				'kind'            => substr( (string) ( $proposal['kind'] ?? '' ), 0, 80 ),
				'summary'         => (string) ( $proposal['summary'] ?? '' ),
				'preview'         => (string) wp_json_encode( $proposal['preview'] ?? array() ),
				'apply_input'     => (string) wp_json_encode( $proposal['apply_input'] ?? array() ),
				'workspace_type'  => 'editorial_post',
				'workspace_id'    => (string) $post_id,
				'agent_slug'      => 'editorial-assistant',
				'creator_user_id' => $creator,
				'status'          => 'pending',
				'created_at'      => time(),
				'expires_at'      => time() + ( 7 * DAY_IN_SECONDS ), // proposals stale after a week
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d' )
		);
	}

	public function store_batch( array $proposals, int $post_id, int $creator ): void {
		foreach ( $proposals as $p ) {
			$this->store( $p, $post_id, $creator );
		}
	}

	/**
	 * Mark an action as accepted or rejected.
	 *
	 * @return array{action_id:string,status:string}|null  The updated record, or null if not found.
	 */
	public function resolve( string $action_id, string $decision, int $resolver, array $metadata = array() ): ?array {
		global $wpdb;
		$status = in_array( $decision, array( 'accepted', 'rejected' ), true ) ? $decision : 'rejected';

		$updated = $wpdb->update(
			$this->table_name(),
			array(
				'status'              => $status,
				'resolved_at'         => time(),
				'resolver_user_id'    => $resolver,
				'resolution_metadata' => (string) wp_json_encode( $metadata ),
			),
			array( 'action_id' => $action_id, 'status' => 'pending' ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%s', '%s' )
		);

		if ( $updated === false || $updated === 0 ) return null;
		return array( 'action_id' => $action_id, 'status' => $status );
	}

	/**
	 * List pending actions for a post + user. Used to rehydrate the chat panel
	 * on reload — accepted/rejected actions stay decided, only pending render
	 * as fresh cards.
	 *
	 * @param string[] $statuses  Subset of pending|accepted|rejected|expired|deleted.
	 */
	public function list_for_post( int $post_id, array $statuses = array( 'pending' ), int $limit = 50 ): array {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = array_merge( array( 'editorial_post', (string) $post_id ), $statuses, array( $limit ) );

		// Select only the columns needed for UI rehydration (PERF-4).
		// apply_input (LONGTEXT) is excluded here because the client uses
		// action.preview for display and the /actions/resolve endpoint for
		// acceptance — it never reads apply_input from the transcript response.
		$sql = "SELECT
				action_id, kind, summary, preview, status,
				workspace_type, workspace_id, agent_slug,
				creator_user_id, created_at, expires_at,
				resolved_at, resolver_user_id, resolution_metadata
			FROM {$this->table_name()}
			WHERE workspace_type = %s AND workspace_id = %s
			AND status IN ({$placeholders})
			ORDER BY created_at DESC
			LIMIT %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $rows ) ) return array();

		return array_map( array( self::class, 'hydrate' ), $rows );
	}

	public function get( string $action_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table_name()} WHERE action_id = %s LIMIT 1", $action_id ),
			ARRAY_A
		);
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Run on cron — mark expired actions and prune very old resolved ones.
	 */
	public function cleanup(): void {
		global $wpdb;
		$now = time();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table_name()} SET status = 'expired'
				WHERE status = 'pending' AND expires_at IS NOT NULL AND expires_at < %d",
				$now
			)
		);
		// Prune resolved records older than 30 days. Keeps audit trail finite.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$this->table_name()}
				WHERE status IN ('accepted','rejected','expired','deleted')
				AND resolved_at IS NOT NULL AND resolved_at < %d",
				$now - ( 30 * DAY_IN_SECONDS )
			)
		);
	}

	private static function hydrate( array $row ): array {
		return array(
			'action_id'           => (string) $row['action_id'],
			'kind'                => (string) $row['kind'],
			'summary'             => (string) $row['summary'],
			'preview'             => json_decode( (string) $row['preview'], true ) ?: array(),
			// apply_input is not included in list_for_post() results (PERF-4);
			// get() returns full rows that include it. Callers that need the full
			// shape should use get().
			'apply_input'         => isset( $row['apply_input'] ) ? ( json_decode( (string) $row['apply_input'], true ) ?: array() ) : array(),
			'workspace_type'      => (string) $row['workspace_type'],
			'workspace_id'        => (string) $row['workspace_id'],
			'agent_slug'          => (string) $row['agent_slug'],
			'creator_user_id'     => (int) $row['creator_user_id'],
			'status'              => (string) $row['status'],
			'created_at'          => (int) $row['created_at'],
			'expires_at'          => isset( $row['expires_at'] ) ? (int) $row['expires_at'] : null,
			'resolved_at'         => isset( $row['resolved_at'] ) ? (int) $row['resolved_at'] : null,
			'resolver_user_id'    => isset( $row['resolver_user_id'] ) ? (int) $row['resolver_user_id'] : null,
			'resolution_metadata' => isset( $row['resolution_metadata'] ) ? ( json_decode( (string) $row['resolution_metadata'], true ) ?: array() ) : array(),
		);
	}
}
