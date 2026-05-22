<?php
declare( strict_types=1 );

namespace EditorialAssistant\Streaming;

use EditorialAssistant\Chat\TranscriptStore;
use EditorialAssistant\Conversation\ContextComposer;
use EditorialAssistant\Conversation\StreamingRunner;
use EditorialAssistant\Conversation\ToolRegistry;
use EditorialAssistant\Memory\VoiceMemory;
use EditorialAssistant\StyleGuide\Repository as StyleGuideRepository;
use EditorialAssistant\Utils\RateLimiter;

/**
 * Custom POST endpoint at /editorial-assistant/chat-stream
 *
 * Reasons not to use WP REST for this:
 *   - WP REST wraps responses in WP_REST_Response which flushes once at the end.
 *     Hard to coax it into Server-Sent Events.
 *   - REST also runs late filters that can re-buffer.
 *
 * Reasons not to use admin-ajax:
 *   - Same buffering issues, plus admin-ajax is a deprecated pattern.
 *
 * The clean approach: register a query var, hook 'parse_request', detect our
 * sentinel, run the streaming runner, exit before WP's template/REST handling.
 *
 * Authentication: relies on the WordPress auth cookie (same browser session).
 * The frontend uses fetch() with credentials: 'same-origin'. We verify a
 * nonce passed in the POST body (printed into the page via wp_localize_script).
 */
final class ChatStreamEndpoint {

	private const QUERY_VAR = 'editorial_assistant_chat_stream';
	public const  NONCE_ACTION = 'editorial_assistant_chat';

	public static function register(): void {
		add_action( 'init', array( self::class, 'add_rewrite' ) );
		add_action( 'parse_request', array( self::class, 'maybe_handle' ) );
	}

	public static function add_rewrite(): void {
		add_rewrite_rule(
			'^editorial-assistant/chat-stream/?$',
			'index.php?' . self::QUERY_VAR . '=1',
			'top'
		);
		add_rewrite_tag( '%' . self::QUERY_VAR . '%', '1' );
	}

	public static function maybe_handle( \WP $wp ): void {
		if ( empty( $wp->query_vars[ self::QUERY_VAR ] ) ) return;
		if ( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
			status_header( 405 );
			exit;
		}

		// Decode JSON body.
		$raw = file_get_contents( 'php://input' );
		$body = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $body ) ) {
			status_header( 400 );
			echo 'Invalid JSON body';
			exit;
		}

		$nonce = (string) ( $body['_wpnonce'] ?? '' );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			status_header( 403 );
			echo 'Bad nonce';
			exit;
		}

		$post_id    = (int) ( $body['post_id'] ?? 0 );
		$message    = sanitize_textarea_field( (string) ( $body['message'] ?? '' ) );
		$request_id = sanitize_text_field( (string) ( $body['request_id'] ?? '' ) );

		// Sanitize the quoted block if present. blockClientId is used as a DOM
		// identifier client-side; sanitize it to a safe text value.
		$quoted = null;
		if ( isset( $body['quoted_block'] ) && is_array( $body['quoted_block'] ) ) {
			$qb = $body['quoted_block'];
			$quoted = array(
				'blockClientId' => sanitize_text_field( (string) ( $qb['blockClientId'] ?? '' ) ),
				'content'       => sanitize_textarea_field( (string) ( $qb['content'] ?? '' ) ),
			);
			if ( $quoted['content'] === '' ) {
				$quoted = null;
			}
		}

		if ( $post_id <= 0 || $message === '' ) {
			status_header( 400 );
			echo 'Missing post_id or message';
			exit;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			status_header( 403 );
			echo 'Cannot edit this post';
			exit;
		}

		// Rate limit: 10 AI calls per user per 60 seconds across all chat requests.
		$limiter = new RateLimiter( 'ai', 10, 60 );
		if ( ! $limiter->allow( get_current_user_id() ) ) {
			status_header( 429 );
			header( 'Retry-After: ' . $limiter->retry_after( get_current_user_id() ) );
			echo 'Too many requests. Please wait before sending another message.';
			exit;
		}

		// Build the runner and go.
		$emitter   = new EventEmitter();
		$composer  = new ContextComposer( new StyleGuideRepository(), new VoiceMemory() );
		$tools     = new ToolRegistry();
		$transcript = new TranscriptStore();

		$runner = new StreamingRunner( $composer, $tools, $transcript, $emitter );

		@set_time_limit( 120 );
		ignore_user_abort( false );

		$runner->run( $post_id, get_current_user_id(), $message, $quoted, $request_id );

		exit;
	}
}
