/**
 * RewriteCard — accept/reject UI for a proposed block rewrite.
 *
 * Shows original and rewritten side-by-side (stacked, given the narrow
 * sidebar). Uses a simple word-level diff to highlight what changed.
 *
 * Accept dispatches a block-attribute update via the block editor; the
 * client mutation IS the application of the action. Reject just dismisses.
 */

import { Card, CardBody, CardFooter, Button, __experimentalText as Text } from '@wordpress/components';
import { dispatch, select } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

// Cheap word-level diff highlighting. For each word in the new text, mark it
// "added" if it's not in the original; for each word in the original, mark it
// "removed" if it's not in the new. This is a longest-common-subsequence approximation
// that's good enough at the granularity of a paragraph.
function diffWords( oldText, newText ) {
	const oldTokens = tokenize( oldText );
	const newTokens = tokenize( newText );
	const oldSet = new Set( oldTokens.map( ( t ) => t.toLowerCase() ) );
	const newSet = new Set( newTokens.map( ( t ) => t.toLowerCase() ) );

	return {
		oldSpans: oldTokens.map( ( t ) => ( {
			token: t,
			removed: ! newSet.has( t.toLowerCase() ),
		} ) ),
		newSpans: newTokens.map( ( t ) => ( {
			token: t,
			added: ! oldSet.has( t.toLowerCase() ),
		} ) ),
	};
}

function tokenize( s ) {
	// Split on whitespace while preserving punctuation as part of the word.
	// Good enough for inline highlight.
	return s.split( /(\s+)/ ).filter( ( p ) => p.length > 0 );
}

async function applyRewrite( blockClientId, newText ) {
	const block = select( blockEditorStore ).getBlock( blockClientId );
	if ( ! block ) return false;

	// Determine which attribute holds the text content. Most blocks use
	// `content`; some use `value` or `text`. We replace the entire
	// attribute with the new plain text (richtext formatting gets lost
	// for the rewritten block, which is the right tradeoff — the writer
	// asked for the rewrite, they accept the formatting reset).
	for ( const attr of [ 'content', 'value', 'text' ] ) {
		if ( typeof block.attributes?.[ attr ] === 'string' ) {
			await dispatch( blockEditorStore ).updateBlockAttributes( blockClientId, { [ attr ]: newText } );
			return true;
		}
	}
	return false;
}

const RewriteCard = ( { action, onResolved } ) => {
	const p = action.preview;
	const { oldSpans, newSpans } = diffWords( p.original, p.rewritten );

	const handleAccept = async () => {
		const ok = await applyRewrite( p.block_client_id, p.rewritten );
		if ( ! ok ) {
			// The block may have been deleted since the rewrite was generated.
			apiFetch( {
				path: '/editorial-assistant/v1/actions/resolve',
				method: 'POST',
				data: {
					action_id: action.action_id,
					decision: 'rejected',
					reason: 'block_no_longer_exists',
				},
			} ).catch( () => {} );
			onResolved?.( 'rejected' );
			return;
		}
		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: {
				action_id: action.action_id,
				decision: 'accepted',
			},
		} ).catch( () => {} );
		onResolved?.( 'accepted' );
	};

	const handleReject = () => {
		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: {
				action_id: action.action_id,
				decision: 'rejected',
			},
		} ).catch( () => {} );
		onResolved?.( 'rejected' );
	};

	return (
		<Card style={ { marginBottom: 12 } }>
			<CardBody>
				{ p.instruction && (
					<Text size={ 11 } variant="muted" style={ { display: 'block', marginBottom: 6, fontStyle: 'italic' } }>
						"{ p.instruction }"
					</Text>
				) }
				<Text size={ 11 } variant="muted" style={ { textTransform: 'uppercase', letterSpacing: 0.4 } }>
					{ __( 'Original', 'editorial-assistant' ) }
				</Text>
				<div style={ { background: '#fff5f5', padding: 8, borderRadius: 3, fontSize: 13, lineHeight: 1.5, marginBottom: 8 } }>
					{ oldSpans.map( ( s, i ) => (
						<span
							key={ i }
							style={ s.removed ? { background: '#ffd0d0', textDecoration: 'line-through' } : {} }
						>{ s.token }</span>
					) ) }
				</div>
				<Text size={ 11 } variant="muted" style={ { textTransform: 'uppercase', letterSpacing: 0.4 } }>
					{ __( 'Rewritten', 'editorial-assistant' ) }
				</Text>
				<div style={ { background: '#f0fbf3', padding: 8, borderRadius: 3, fontSize: 13, lineHeight: 1.5 } }>
					{ newSpans.map( ( s, i ) => (
						<span
							key={ i }
							style={ s.added ? { background: '#c8efd0', fontWeight: 500 } : {} }
						>{ s.token }</span>
					) ) }
				</div>
			</CardBody>
			<CardFooter style={ { gap: 8, flexDirection: 'column', alignItems: 'stretch' } }>
				<Text size={ 11 } variant="muted" style={ { display: 'block', marginBottom: 4 } }>
					{ __( 'Applying the rewrite resets any bold/italic/link formatting in this block.', 'editorial-assistant' ) }
				</Text>
				<div style={ { display: 'flex', gap: 8 } }>
					<Button variant="primary" onClick={ handleAccept } size="small">
						{ __( 'Apply rewrite', 'editorial-assistant' ) }
					</Button>
					<Button variant="tertiary" onClick={ handleReject } size="small">
						{ __( 'Keep original', 'editorial-assistant' ) }
					</Button>
				</div>
			</CardFooter>
		</Card>
	);
};

export default RewriteCard;
