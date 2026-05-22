<?php
/**
 * Plugin Name:       Editorial Assistant
 * Description:       An AI editorial assistant for WordPress publishers. Headlines, links, chat, block rewrites.
 * Version:           0.3.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            (your team)
 * License:           GPL-2.0-or-later
 * Text Domain:       editorial-assistant
 *
 * @package EditorialAssistant
 */

declare( strict_types=1 );

namespace EditorialAssistant;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EDITORIAL_ASSISTANT_VERSION', '0.3.0' );
define( 'EDITORIAL_ASSISTANT_FILE', __FILE__ );
define( 'EDITORIAL_ASSISTANT_DIR', __DIR__ );
define( 'EDITORIAL_ASSISTANT_URL', plugin_dir_url( __FILE__ ) );

// Tiny PSR-4-ish autoloader for src/. Real projects should use Composer; this keeps the iteration self-contained.
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$path     = EDITORIAL_ASSISTANT_DIR . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

/**
 * Agent registration runs on wp_agents_api_init.
 *
 * This is the substrate's designated registration hook. If Agents API isn't
 * loaded, the hook never fires and the plugin degrades gracefully — the REST
 * endpoint and sidebar still work because the headline tool calls
 * wp_ai_client_prompt() directly. The agent registration is the right *forward*
 * shape for when we add chat (iteration 2+).
 */
add_action(
	'wp_agents_api_init',
	static function (): void {
		if ( ! function_exists( 'wp_register_agent' ) ) {
			return;
		}
		Agent::register();
	}
);

// REST controllers, admin screen, streaming endpoint, cron, and editor assets load on standard hooks.
add_action(
	'rest_api_init',
	static function (): void {
		( new REST\HeadlinesController() )->register_routes();
		( new REST\ChatController() )->register_routes();
	}
);

// Custom streaming endpoint (not REST — see Streaming\ChatStreamEndpoint for why).
Streaming\ChatStreamEndpoint::register();

// Authority index: hooks save_post/transition/delete for incremental updates.
// The weekly drift-recovery cron is scheduled at activation.
Linking\AuthorityIndex::register_hooks();

// Pending action store: ensure the DB table exists (idempotent, no-op when
// schema is current), and register the cleanup cron callback.
add_action( 'init', static function (): void {
	Approvals\PendingActionStore::ensure_schema();
} );
add_action( 'editorial_assistant_pending_action_cleanup', static function (): void {
	( new Approvals\PendingActionStore() )->cleanup();
} );

// Flush rewrites + schedule crons on activation. Doing this on activation
// (rather than on every page load) means no per-request wp_next_scheduled
// query overhead and a deterministic install moment.
register_activation_hook(
	__FILE__,
	static function (): void {
		Streaming\ChatStreamEndpoint::add_rewrite();
		Approvals\PendingActionStore::ensure_schema();
		Linking\AuthorityIndex::schedule_cron();

		if ( ! wp_next_scheduled( 'editorial_assistant_pending_action_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'editorial_assistant_pending_action_cleanup' );
		}

		flush_rewrite_rules();
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		Linking\AuthorityIndex::unschedule();
		wp_clear_scheduled_hook( 'editorial_assistant_pending_action_cleanup' );
		flush_rewrite_rules();
	}
);

add_action(
	'admin_menu',
	static function (): void {
		( new Settings\StyleGuideAdmin() )->register();
	}
);

add_action(
	'enqueue_block_editor_assets',
	static function (): void {
		$asset_file = EDITORIAL_ASSISTANT_DIR . '/build/sidebar/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			$asset = array(
				'dependencies' => array( 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-core-data', 'wp-block-editor', 'wp-rich-text' ),
				'version'      => EDITORIAL_ASSISTANT_VERSION,
			);
		} else {
			$asset = require $asset_file;
		}

		wp_enqueue_script(
			'editorial-assistant-sidebar',
			EDITORIAL_ASSISTANT_URL . 'build/sidebar/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		// Localize the streaming endpoint URL + nonce so the chat panel can POST to it.
		wp_localize_script(
			'editorial-assistant-sidebar',
			'editorialAssistant',
			array(
				'streamUrl'  => home_url( '/editorial-assistant/chat-stream' ),
				'streamNonce' => wp_create_nonce( Streaming\ChatStreamEndpoint::NONCE_ACTION ),
			)
		);

		wp_set_script_translations( 'editorial-assistant-sidebar', 'editorial-assistant' );
	}
);

/**
 * Health check shown on the plugins screen if dependencies are missing.
 * Editorial Assistant requires WordPress 7.0+ for wp_ai_client_prompt().
 */
add_action(
	'admin_notices',
	static function (): void {
		if ( function_exists( 'wp_ai_client_prompt' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>Editorial Assistant:</strong> ';
		echo esc_html__( 'wp_ai_client_prompt() is not available. This plugin requires WordPress 7.0 or higher with the AI Client enabled.', 'editorial-assistant' );
		echo '</p></div>';
	}
);
