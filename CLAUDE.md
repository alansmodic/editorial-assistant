# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
npm install
npm run build      # Production build of sidebar JS → build/sidebar/
npm run start      # Watch mode
npm run lint:js    # wp-scripts ESLint
npm run format     # wp-scripts formatter
```

There is no PHP test suite. Activation must run after schema or cron changes (it creates the `editorial_assistant_pending_actions` table, flushes rewrites for `/editorial-assistant/chat-stream`, and schedules the weekly authority-rebuild + daily pending-action-cleanup crons). When upgrading in place across schema changes, deactivate + reactivate.

## Requirements

- WordPress 7.0+ (needs `wp_ai_client_prompt()`)
- PHP 8.1+ (uses `declare(strict_types=1)`, `str_starts_with`, etc.)
- Node 20+ for builds
- Agents API plugin is optional; absence is handled — `Agent::register()` only runs inside `wp_agents_api_init` when `wp_register_agent()` exists.

## Architecture

PHP code in `src/` is loaded by a small PSR-4-ish autoloader in `editorial-assistant.php` mapping `EditorialAssistant\` → `src/`. No Composer.

JS in `src-js/sidebar/` compiles via `@wordpress/scripts` to `build/sidebar/`. The sidebar registers as a `PluginSidebar` in the block editor with three panels: Headlines, Links, Chat.

### Key flows

**Pending-action store (`Approvals\PendingActionStore`).** All accept/reject decisions across headlines, links, and rewrites go through a single `/v1/actions/resolve` endpoint backed by a custom DB table whose schema mirrors the Agents API `WP_Agent_Pending_Action` value object — so when we wire to the substrate's store directly, the data shape is already correct. Actions expire weekly; resolved records prune at 30 days.

**Rehydration.** On mount, each sidebar panel queries the pending-action store for the current post and re-renders undecided proposals as live cards. There is no React-only ephemeral state for proposals.

**Streaming + fallback.** Chat uses a custom non-REST endpoint `POST /editorial-assistant/chat-stream` (`Streaming\ChatStreamEndpoint`) emitting SSE through `Streaming\EventEmitter` with proxy-flush padding. The frontend `streamReader.js` starts a 3-second timer; if no event arrives it aborts and POSTs to a REST fallback that runs the *same* `Conversation\StreamingRunner` against a `Streaming\BufferingEventSink` — identical events, just batched. Both paths satisfy `Streaming\EventSink`.

**Idempotency.** Because the stream-then-fallback flow can fire two requests with the same payload, the client generates a per-send `request_id`. The server tags the user message in the transcript with it, and any second request replays from transcript rather than re-prompting the model. Preserve this contract when modifying chat send paths.

**Incremental authority indexing (`Linking\AuthorityIndex`).** Inbound link counts update on `save_post` (diff old vs new outbound links), `transition_post_status` (whole-set add/subtract on publish/unpublish), and `before_delete_post`. The weekly full rebuild is drift-recovery, not the primary path — don't rely on it for correctness during a session.

**Link suggestion pipeline.** `AnchorExtractor` → archive search → `CandidateRanker` (0.5 relevance + 0.2 recency + 0.15 authority + 0.15 anchor strength) → top ~10 to `LinkProposer` for model filter → up to 6 cards persisted via the pending-action store. Inserting splices `<a>` via `@wordpress/rich-text` `applyFormat()` to preserve formatting.

**Block rewrites (`Tools\BlockRewriter`).** Requires a quoted block as context. Runs a >95% word-overlap similarity check and suppresses the card with a "be more specific" message if the model essentially returned the input. Applying a rewrite writes to the block's text attribute, which resets inline formatting — this is intentional and surfaced in `RewriteCard.jsx`.

### Graceful degradation

- Agents API missing → agent registration skipped; everything else (REST, sidebar, headlines via direct `wp_ai_client_prompt()`) still works.
- `wp_ai_client_prompt()` missing → admin notice on plugins/dashboard screens.
- Streaming blocked by host → 3s fallback to buffered REST response.

## Conventions

- Namespaced `EditorialAssistant\<Subpath>`; one class per file matching the path.
- PHP files start with `declare( strict_types=1 );`.
- Settings/style guide lives in `StyleGuide\Repository`; per-user accepted-headline memory is in `Memory\VoiceMemory` (still on `user_meta`, slated to migrate to Agents API memory store).
- Chat transcripts are stored in `post_meta` via `Chat\TranscriptStore`.
