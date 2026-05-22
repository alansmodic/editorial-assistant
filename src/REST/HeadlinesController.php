<?php
declare( strict_types=1 );

namespace EditorialAssistant\REST;

use EditorialAssistant\Approvals\PendingActionStore;
use EditorialAssistant\Memory\VoiceMemory;
use EditorialAssistant\StyleGuide\Repository as StyleGuideRepository;
use EditorialAssistant\Tools\HeadlineGenerator;
use EditorialAssistant\Utils\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST endpoints used by the block editor sidebar.
 *
 *   POST /editorial-assistant/v1/headlines/suggest  - generate variants
 *   POST /editorial-assistant/v1/headlines/accept   - apply a variant + write voice memory
 */
final class HeadlinesController {

	public const NAMESPACE = 'editorial-assistant/v1';

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/headlines/suggest',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/headlines/accept',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'accept' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => array(
					'post_id'  => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'headline' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dek'      => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					),
				),
			)
		);
	}

	public function can_edit_post( WP_REST_Request $request ): bool|WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		if ( $post_id <= 0 ) {
			return new WP_Error( 'editorial_assistant_invalid_post', __( 'Missing post_id.', 'editorial-assistant' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'editorial_assistant_forbidden', __( 'You cannot edit this post.', 'editorial-assistant' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public function suggest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		$user_id = get_current_user_id();

		$limiter = new RateLimiter( 'ai', 10, 60 );
		if ( ! $limiter->allow( $user_id ) ) {
			return new WP_Error(
				'editorial_assistant_rate_limited',
				__( 'Too many requests. Please wait before requesting more suggestions.', 'editorial-assistant' ),
				array( 'status' => 429, 'retry_after' => $limiter->retry_after( $user_id ) )
			);
		}

		$generator = new HeadlineGenerator(
			new StyleGuideRepository(),
			new VoiceMemory(),
			new PendingActionStore()
		);

		$result = $generator->generate( $post_id, $user_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	public function accept( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id  = (int) $request->get_param( 'post_id' );
		$headline = (string) $request->get_param( 'headline' );
		$dek      = (string) $request->get_param( 'dek' );

		if ( $headline === '' ) {
			return new WP_Error( 'editorial_assistant_empty_headline', __( 'Headline cannot be empty.', 'editorial-assistant' ), array( 'status' => 400 ) );
		}

		// Apply: update post title (and excerpt with the dek if provided).
		$update = array(
			'ID'         => $post_id,
			'post_title' => $headline,
		);
		if ( $dek !== '' ) {
			$update['post_excerpt'] = $dek;
		}

		$result = wp_update_post( $update, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Record voice memory.
		$post  = get_post( $post_id );
		$body  = $post ? wp_strip_all_tags( $post->post_content ) : '';
		$body  = trim( (string) preg_replace( '/\s+/', ' ', $body ) );
		$voice = new VoiceMemory();
		$voice->record_acceptance( get_current_user_id(), $headline, $body );

		return new WP_REST_Response(
			array(
				'success'  => true,
				'post_id'  => $post_id,
				'headline' => $headline,
				'dek'      => $dek,
			),
			200
		);
	}
}
