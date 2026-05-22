/**
 * ChatPanel — multi-turn writer-facing chat tied to the current post.
 *
 * Behavior:
 *   - On mount, fetches the persisted transcript AND the pending-action
 *     queue for this post. Undecided proposals render as fresh cards on
 *     a synthetic "system" message so the writer can resume where they
 *     left off.
 *   - When the writer sends a message, opens a streaming connection.
 *     If the stream is silent for 3 seconds (buffering host), falls back
 *     to the non-streaming REST endpoint transparently.
 *   - Tool results render inline as accept/reject cards. propose_internal_links
 *     produces LinkCards; rewrite_block produces RewriteCards.
 *   - Quote-reply: select a block, click "Quote selected block", and the
 *     block content attaches as context. rewrite_block requires a quoted block.
 */

import { useState, useEffect, useRef, useCallback } from '@wordpress/element';
import {
	PanelBody, Button, TextareaControl, Notice, Spinner,
	__experimentalText as Text,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import { streamChat } from './streamReader';
import { getSelectedBlockText, insertLinkInBlocks } from '../shared/blockMutations';
import LinkCard from '../linking/LinkCard';
import RewriteCard from './RewriteCard';

const ChatPanel = () => {
	const postId = useSelect( ( s ) => s( editorStore ).getCurrentPostId(), [] );

	const [ messages, setMessages ] = useState( [] );
	const [ input, setInput ] = useState( '' );
	const [ streaming, setStreaming ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ quotedBlock, setQuotedBlock ] = useState( null );

	const abortRef = useRef( null );
	const scrollRef = useRef( null );

	// Load transcript + pending actions on mount and when post changes.
	useEffect( () => {
		if ( ! postId ) return;
		apiFetch( { path: `/editorial-assistant/v1/chat/transcript?post_id=${ postId }` } )
			.then( ( data ) => {
				const hydrated = data.messages || [];
				// If pending actions exist, append a synthetic assistant message
				// that hosts them, so they re-render as actionable cards. This
				// is iteration-3 "tool result rehydration" — proposals survive
				// page reloads.
				if ( ( data.pending_actions || [] ).length > 0 ) {
					const byKind = groupPendingByKind( data.pending_actions );
					hydrated.push( {
						role: 'assistant',
						content: __( 'Resumed pending suggestions from your previous session.', 'editorial-assistant' ),
						toolResults: synthesizeToolResults( byKind ),
						resumed: true,
					} );
				}
				setMessages( hydrated );
			} )
			.catch( () => setMessages( [] ) );
	}, [ postId ] );

	useEffect( () => {
		if ( scrollRef.current ) {
			scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
		}
	}, [ messages, streaming ] );

	const sendMessage = useCallback( async () => {
		const message = input.trim();
		if ( ! message || streaming ) return;

		const userEntry = { role: 'user', content: message, quoted: quotedBlock };
		setMessages( ( prev ) => [ ...prev, userEntry, { role: 'assistant', content: '', toolResults: [] } ] );
		setInput( '' );
		setStreaming( true );
		setError( null );

		const currentQuote = quotedBlock;
		setQuotedBlock( null );

		// Request ID lets the server deduplicate: when the stream times out and
		// the client falls back to REST, both requests reach the runner. The
		// runner replays from transcript instead of running the model twice.
		const requestId = `req-${ Date.now() }-${ Math.random().toString( 36 ).slice( 2, 8 ) }`;

		const abort = streamChat( {
			streamUrl: window.editorialAssistant?.streamUrl,
			fallbackPath: '/editorial-assistant/v1/chat/send',
			body: {
				post_id: postId,
				message,
				quoted_block: currentQuote,
				request_id: requestId,
				_wpnonce: window.editorialAssistant?.streamNonce,
			},
			onEvent: ( { event, data } ) => {
				if ( event === 'assistant_chunk' ) {
					setMessages( ( prev ) => {
						const next = [ ...prev ];
						const last = next[ next.length - 1 ];
						if ( last && last.role === 'assistant' ) {
							next[ next.length - 1 ] = {
								...last,
								content: ( last.content || '' ) + ( data.text || '' ),
							};
						}
						return next;
					} );
				} else if ( event === 'tool_result' ) {
					setMessages( ( prev ) => {
						const next = [ ...prev ];
						const last = next[ next.length - 1 ];
						if ( last && last.role === 'assistant' ) {
							next[ next.length - 1 ] = {
								...last,
								toolResults: [ ...( last.toolResults || [] ), data ],
							};
						}
						return next;
					} );
				}
			},
			onError: ( err ) => {
				setError( err.message );
				setStreaming( false );
			},
			onDone: () => setStreaming( false ),
		} );

		abortRef.current = abort;
	}, [ input, streaming, postId, quotedBlock ] );

	const captureSelectedBlock = () => {
		const selected = getSelectedBlockText();
		if ( selected ) setQuotedBlock( selected );
	};

	const clearThread = async () => {
		if ( streaming && abortRef.current ) abortRef.current();
		await apiFetch( {
			path: '/editorial-assistant/v1/chat/clear',
			method: 'POST',
			data: { post_id: postId },
		} );
		setMessages( [] );
		setError( null );
	};

	const acceptLinkFromChat = async ( action ) => {
		const { anchor_text, target_permalink, target_title } = action.preview;
		const inserted = await insertLinkInBlocks( anchor_text, target_permalink, target_title );
		// Always resolve — accepted if the splice worked, rejected (with reason) otherwise.
		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: {
				action_id: action.action_id,
				decision: inserted ? 'accepted' : 'rejected',
				reason: inserted ? '' : 'anchor_not_found_in_blocks',
			},
		} ).catch( () => {} );
		return inserted;
	};

	const rejectActionFromChat = ( actionId ) => {
		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: { action_id: actionId, decision: 'rejected' },
		} ).catch( () => {} );
	};

	return (
		<PanelBody title={ __( 'Chat', 'editorial-assistant' ) } initialOpen={ false }>
			<div
				ref={ scrollRef }
				style={ {
					maxHeight: 400, overflowY: 'auto', padding: '8px 0',
					borderTop: '1px solid #e0e0e0', borderBottom: '1px solid #e0e0e0',
					marginBottom: 8,
				} }
			>
				{ messages.length === 0 && ! streaming && (
					<Text variant="muted" style={ { padding: 8, display: 'block' } }>
						{ __( 'Ask about this draft. Try: "find related links", "make the lede tighter", or quote a block and ask to rewrite it.', 'editorial-assistant' ) }
					</Text>
				) }
				{ messages.map( ( msg, i ) => (
					<MessageBubble
						key={ i }
						msg={ msg }
						onAcceptLink={ acceptLinkFromChat }
						onRejectAction={ rejectActionFromChat }
					/>
				) ) }
				{ streaming && messages[ messages.length - 1 ]?.content === '' && (
					<div style={ { padding: 8 } }>
						<Spinner /> <Text variant="muted">{ __( 'Thinking…', 'editorial-assistant' ) }</Text>
					</div>
				) }
			</div>

			{ error && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }

			{ quotedBlock && (
				<div style={ {
					background: '#f0f6fc', padding: '6px 8px', borderLeft: '3px solid #2271b1',
					marginBottom: 6, fontSize: 12, position: 'relative',
				} }>
					<Text size={ 11 } variant="muted">{ __( 'About this block:', 'editorial-assistant' ) }</Text>
					<div style={ { fontStyle: 'italic', marginTop: 2 } }>
						{ quotedBlock.content.length > 120 ? quotedBlock.content.slice( 0, 120 ) + '…' : quotedBlock.content }
					</div>
					<Button
						variant="link"
						size="small"
						onClick={ () => setQuotedBlock( null ) }
						style={ { position: 'absolute', top: 4, right: 4 } }
					>×</Button>
				</div>
			) }

			<TextareaControl
				value={ input }
				onChange={ setInput }
				placeholder={ __( 'Ask about this draft…', 'editorial-assistant' ) }
				rows={ 3 }
				disabled={ streaming }
			/>

			<div style={ { display: 'flex', gap: 8, marginTop: 8, alignItems: 'center' } }>
				<Button variant="primary" onClick={ sendMessage } disabled={ ! input.trim() || streaming }>
					{ __( 'Send', 'editorial-assistant' ) }
				</Button>
				<Button variant="tertiary" size="small" onClick={ captureSelectedBlock } disabled={ streaming }>
					{ __( 'Quote selected block', 'editorial-assistant' ) }
				</Button>
				<div style={ { flex: 1 } } />
				{ messages.length > 0 && (
					<Button variant="tertiary" size="small" onClick={ clearThread } disabled={ streaming }>
						{ __( 'Clear', 'editorial-assistant' ) }
					</Button>
				) }
			</div>
		</PanelBody>
	);
};

// ---------- helpers ----------

function groupPendingByKind( actions ) {
	const out = { 'insert-link': [], 'rewrite-block': [], 'set-headline': [] };
	for ( const a of actions ) {
		// kind format: 'editorial-assistant/<short>' — strip the namespace
		const shortKind = ( a.kind || '' ).split( '/' ).pop();
		if ( ! out[ shortKind ] ) out[ shortKind ] = [];
		out[ shortKind ].push( a );
	}
	return out;
}

function synthesizeToolResults( byKind ) {
	const results = [];
	if ( byKind[ 'insert-link' ]?.length ) {
		results.push( {
			name: 'propose_internal_links',
			result: { success: true, actions: byKind[ 'insert-link' ], warnings: [] },
		} );
	}
	if ( byKind[ 'rewrite-block' ]?.length ) {
		for ( const a of byKind[ 'rewrite-block' ] ) {
			results.push( { name: 'rewrite_block', result: { success: true, action: a } } );
		}
	}
	// headline pending actions live in the Headlines panel, not the chat;
	// skip them in the chat rehydration.
	return results;
}

const MessageBubble = ( { msg, onAcceptLink, onRejectAction } ) => {
	const isUser = msg.role === 'user';
	return (
		<div style={ { padding: '6px 8px', marginBottom: 4 } }>
			<Text size={ 11 } variant="muted" style={ { textTransform: 'uppercase', letterSpacing: 0.4 } }>
				{ isUser
					? __( 'You', 'editorial-assistant' )
					: ( msg.resumed
						? __( 'Resumed', 'editorial-assistant' )
						: __( 'Assistant', 'editorial-assistant' ) ) }
			</Text>
			{ msg.quoted && (
				<div style={ {
					background: '#f0f6fc', borderLeft: '3px solid #2271b1',
					padding: '4px 8px', margin: '4px 0', fontSize: 12, fontStyle: 'italic',
				} }>
					{ msg.quoted.content.length > 120 ? msg.quoted.content.slice( 0, 120 ) + '…' : msg.quoted.content }
				</div>
			) }
			<div style={ { whiteSpace: 'pre-wrap', fontSize: 13, lineHeight: 1.5 } }>
				{ msg.content }
			</div>
			{ msg.toolResults?.map( ( tr, i ) => (
				<ToolResultRender
					key={ i }
					toolResult={ tr }
					onAcceptLink={ onAcceptLink }
					onRejectAction={ onRejectAction }
				/>
			) ) }
		</div>
	);
};

const ToolResultRender = ( { toolResult, onAcceptLink, onRejectAction } ) => {
	if ( ! toolResult?.result?.success ) {
		return (
			<Notice status="warning" isDismissible={ false } style={ { marginTop: 6 } }>
				{ toolResult?.result?.error || __( 'Tool error.', 'editorial-assistant' ) }
			</Notice>
		);
	}

	if ( toolResult.name === 'propose_internal_links' ) {
		return (
			<LinkResultBlock
				actions={ toolResult.result.actions || [] }
				onAcceptLink={ onAcceptLink }
				onRejectAction={ onRejectAction }
			/>
		);
	}

	if ( toolResult.name === 'rewrite_block' ) {
		return (
			<RewriteResultBlock
				action={ toolResult.result.action }
				onRejectAction={ onRejectAction }
			/>
		);
	}

	return null;
};

const LinkResultBlock = ( { actions, onAcceptLink, onRejectAction } ) => {
	const [ remaining, setRemaining ] = useState( actions );
	useEffect( () => setRemaining( actions ), [ actions ] );

	if ( remaining.length === 0 ) {
		return (
			<Text variant="muted" size={ 12 } style={ { display: 'block', marginTop: 6 } }>
				{ __( 'All suggestions handled.', 'editorial-assistant' ) }
			</Text>
		);
	}

	return (
		<div style={ { marginTop: 8 } }>
			{ remaining.map( ( action ) => (
				<LinkCard
					key={ action.action_id }
					action={ action }
					onAccept={ async () => {
						const ok = await onAcceptLink( action );
						if ( ok ) setRemaining( ( prev ) => prev.filter( ( a ) => a.action_id !== action.action_id ) );
					} }
					onReject={ () => {
						onRejectAction( action.action_id );
						setRemaining( ( prev ) => prev.filter( ( a ) => a.action_id !== action.action_id ) );
					} }
				/>
			) ) }
		</div>
	);
};

const RewriteResultBlock = ( { action, onRejectAction } ) => {
	const [ resolved, setResolved ] = useState( null );
	if ( ! action ) return null;
	if ( resolved === 'accepted' ) {
		return (
			<Text variant="muted" size={ 12 } style={ { display: 'block', marginTop: 6 } }>
				{ __( 'Rewrite applied.', 'editorial-assistant' ) }
			</Text>
		);
	}
	if ( resolved === 'rejected' ) {
		return (
			<Text variant="muted" size={ 12 } style={ { display: 'block', marginTop: 6 } }>
				{ __( 'Original kept.', 'editorial-assistant' ) }
			</Text>
		);
	}
	return (
		<div style={ { marginTop: 8 } }>
			<RewriteCard action={ action } onResolved={ setResolved } />
		</div>
	);
};

export default ChatPanel;
