<?php
declare( strict_types=1 );

namespace EditorialAssistant\REST;

use EditorialAssistant\Approvals\PendingActionStore;
use EditorialAssistant\Chat\TranscriptStore;
use EditorialAssistant\Conversation\ContextComposer;
use EditorialAssistant\Conversation\StreamingRunner;
use EditorialAssistant\Conversation\ToolRegistry;
use EditorialAssistant\Linking\AnchorExtractor;
use EditorialAssistant\Linking\AuthorityIndex;
use EditorialAssistant\Linking\CandidateRanker;
use EditorialAssistant\Linking\LinkProposer;
use EditorialAssistant\Memory\VoiceMemory;
use EditorialAssistant\Streaming\BufferingEventSink;
use EditorialAssistant\StyleGuide\Repository as StyleGuideRepository;
use EditorialAssistant\Utils\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST endpoints supporting the chat UI:
 *
 *   GET  /v1/chat/transcript?post_id=N         - load history + pending actions
 *   POST /v1/chat/clear                        - reset thread
 *   POST /v1/chat/send                         - NON-STREAMING fallback (returns events as JSON)
 *   POST /v1/links/suggest                     - one-shot links from sidebar button
 *   POST /v1/links/accept                      - log link acceptance (legacy, kept for compat)
 *   POST /v1/actions/resolve                   - accept/reject any pending action by id
 *
 * The streaming chat endpoint stays in Streaming\ChatStreamEndpoint.
 */
final class ChatController {

	public const NAMESPACE = 'editorial-assistant/v1';

	public function register_routes(): void {
		register_rest_route( self::NAMESPACE, '/chat/transcript', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'transcript' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => array(
				'post_id' => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( self::NAMESPACE, '/chat/clear', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'clear' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => array(
				'post_id' => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( self::NAMESPACE, '/chat/send', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'send_fallback' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => array(
				'post_id'      => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
				// sanitize_textarea_field preserves newlines (needed for multi-line
				// messages) while stripping tags and excess whitespace.
				'message'      => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ),
				'quoted_block' => array( 'required' => false ),
				'request_id'   => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( self::NAMESPACE, '/links/suggest', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'suggest_links' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => array(
				'post_id' => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( self::NAMESPACE, '/links/accept', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'accept_link' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => array(
				'post_id'        => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
				'anchor_text'    => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
				'target_post_id' => array( 'required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint' ),
			),
		) );

		register_rest_route( self::NAMESPACE, '/actions/resolve', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'resolve_action' ),
			'permission_callback' => array( $this, 'can_resolve' ),
			'args'                => array(
				'action_id' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
				'decision'  => array( 'required' => true, 'type' => 'string', 'enum' => array( 'accepted', 'rejected' ) ),
				'reason'    => array( 'required' => false, 'type' => 'string' ),
			),
		) );
	}

	public function can_edit_post( WP_REST_Request $request ): bool|WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		if ( $post_id <= 0 ) return new WP_Error( 'invalid_post', 'Missing post_id', array( 'status' => 400 ) );
		if ( ! current_user_can( 'edit_post', $post_id ) ) return new WP_Error( 'forbidden', 'Cannot edit', array( 'status' => 403 ) );
		return true;
	}

	public function can_resolve( WP_REST_Request $request ): bool|WP_Error {
		$action_id = (string) $request->get_param( 'action_id' );
		if ( $action_id === '' ) return new WP_Error( 'invalid_action_id', 'Missing action_id', array( 'status' => 400 ) );

		$action = ( new PendingActionStore() )->get( $action_id );

		// Return 403 for both "not found" and "not authorized" to prevent
		// action_id enumeration via differential 404 vs 403 responses.
		if ( ! $action ) {
			return new WP_Error( 'forbidden', 'Cannot resolve this action', array( 'status' => 403 ) );
		}

		$post_id = (int) ( $action['workspace_id'] ?? 0 );
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'forbidden', 'Cannot resolve this action', array( 'status' => 403 ) );
		}
		return true;
	}

	public function transcript( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$store   = new TranscriptStore();
		$messages = $store->load( $post_id, get_current_user_id() );

		$visible = array_values( array_filter(
			$messages,
			static fn( $m ) => in_array( $m['role'], array( 'user', 'assistant' ), true )
		) );

		// Pull pending actions so the UI can re-render undecided proposals after reload.
		$pending = ( new PendingActionStore() )->list_for_post( $post_id, array( 'pending' ), 50 );

		return new WP_REST_Response( array(
			'messages'        => $visible,
			'pending_actions' => $pending,
		), 200 );
	}

	public function clear( WP_REST_Request $request ): WP_REST_Response {
		( new TranscriptStore() )->clear( (int) $request->get_param( 'post_id' ), get_current_user_id() );
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	public function send_fallback( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id      = (int) $request->get_param( 'post_id' );
		$message      = (string) $request->get_param( 'message' );
		$quoted_param = $request->get_param( 'quoted_block' );
		$quoted_block = ( is_array( $quoted_param ) && ! empty( $quoted_param['content'] ) ) ? $quoted_param : null;
		$request_id   = (string) ( $request->get_param( 'request_id' ) ?? '' );

		if ( trim( $message ) === '' ) return new WP_Error( 'empty_message', 'Empty message', array( 'status' => 400 ) );

		$user_id = get_current_user_id();
		$limiter = new RateLimiter( 'ai', 10, 60 );
		if ( ! $limiter->allow( $user_id ) ) {
			return new WP_Error(
				'editorial_assistant_rate_limited',
				__( 'Too many requests. Please wait before sending another message.', 'editorial-assistant' ),
				array( 'status' => 429, 'retry_after' => $limiter->retry_after( $user_id ) )
			);
		}

		$sink = new BufferingEventSink();
		$runner = new StreamingRunner(
			new ContextComposer( new StyleGuideRepository(), new VoiceMemory() ),
			new ToolRegistry(),
			new TranscriptStore(),
			$sink
		);

		@set_time_limit( 120 );
		$runner->run( $post_id, $user_id, $message, $quoted_block, $request_id );

		return new WP_REST_Response( array(
			'events' => $sink->events(),
			'done'   => $sink->is_done(),
		), 200 );
	}

	public function suggest_links( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = get_current_user_id();
		$limiter = new RateLimiter( 'ai', 10, 60 );
		if ( ! $limiter->allow( $user_id ) ) {
			return new WP_Error(
				'editorial_assistant_rate_limited',
				__( 'Too many requests. Please wait before finding more links.', 'editorial-assistant' ),
				array( 'status' => 429, 'retry_after' => $limiter->retry_after( $user_id ) )
			);
		}

		$proposer = new LinkProposer(
			new AnchorExtractor(),
			new CandidateRanker( new AuthorityIndex() ),
			new PendingActionStore()
		);
		$result = $proposer->propose( (int) $request->get_param( 'post_id' ) );
		if ( is_wp_error( $result ) ) return $result;
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Legacy link-accept endpoint. Kept for backward compat with v0.2 sidebar
	 * builds; new clients should use /actions/resolve instead.
	 */
	public function accept_link( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Accept or reject a pending action by ID. Generic — works for any kind
	 * (insert-link, set-headline, rewrite-block).
	 *
	 * The actual *application* of the action (mutating the block tree)
	 * happens client-side. This endpoint records the decision.
	 */
	public function resolve_action( WP_REST_Request $request ): WP_REST_Response {
		$store = new PendingActionStore();
		$result = $store->resolve(
			(string) $request->get_param( 'action_id' ),
			(string) $request->get_param( 'decision' ),
			get_current_user_id(),
			array(
				'reason' => (string) ( $request->get_param( 'reason' ) ?? '' ),
				'via'    => 'rest',
			)
		);

		if ( ! $result ) {
			return new WP_REST_Response( array(
				'success' => false,
				'reason'  => 'Action not found or already resolved.',
			), 200 );
		}

		return new WP_REST_Response( array(
			'success'   => true,
			'action_id' => $result['action_id'],
			'status'    => $result['status'],
		), 200 );
	}
}
