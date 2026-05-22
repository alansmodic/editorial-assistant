/**
 * LinksPanel — direct invocation (not via chat).
 *
 * Writer clicks "Find related links" → fires propose_internal_links via REST →
 * renders cards. Accept inserts the link into the draft via block mutation.
 *
 * Same pending-action shape as headlines. Each card shows: anchor phrase,
 * target post title + excerpt, why-this-link reason, confidence.
 */

import { useState, useEffect } from '@wordpress/element';
import {
	PanelBody,
	Button,
	Spinner,
	Notice,
	__experimentalText as Text,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import LinkCard from './LinkCard';
import { insertLinkInBlocks } from '../shared/blockMutations';

const LinksPanel = () => {
	const [ state, setState ] = useState( { kind: 'idle' } );

	const postId = useSelect(
		( select ) => select( editorStore ).getCurrentPostId(),
		[]
	);

	// Rehydrate pending link suggestions from the post's action queue.
	useEffect( () => {
		if ( ! postId ) return;
		apiFetch( { path: `/editorial-assistant/v1/chat/transcript?post_id=${ postId }` } )
			.then( ( data ) => {
				const links = ( data.pending_actions || [] ).filter(
					( a ) => ( a.kind || '' ).endsWith( '/insert-link' )
				);
				if ( links.length > 0 ) {
					setState( { kind: 'results', actions: links, warnings: [] } );
				}
			} )
			.catch( () => {} );
	}, [ postId ] );

	const requestSuggestions = async () => {
		setState( { kind: 'loading' } );
		try {
			// Reuse the linking tool through a REST shim. We register a /links/suggest
			// route that mirrors the chat-tool path; for iteration cleanliness we use
			// the same backend.
			const data = await apiFetch( {
				path: '/editorial-assistant/v1/links/suggest',
				method: 'POST',
				data: { post_id: postId },
			} );
			setState( {
				kind: 'results',
				actions: data.actions || [],
				warnings: data.warnings || [],
			} );
		} catch ( err ) {
			setState( {
				kind: 'error',
				message: err?.message || __( 'Could not fetch link suggestions.', 'editorial-assistant' ),
			} );
		}
	};

	const acceptLink = async ( action ) => {
		const { anchor_text, target_permalink, target_title } = action.preview;

		const inserted = await insertLinkInBlocks( anchor_text, target_permalink, target_title );

		if ( ! inserted ) {
			setState( ( prev ) => ( {
				...prev,
				inlineNotice: __( 'Could not find that phrase in the draft. Did you edit it?', 'editorial-assistant' ),
			} ) );
			// Resolve as rejected since the splice couldn't apply.
			apiFetch( {
				path: '/editorial-assistant/v1/actions/resolve',
				method: 'POST',
				data: { action_id: action.action_id, decision: 'rejected', reason: 'anchor_not_found_in_blocks' },
			} ).catch( () => {} );
			return;
		}

		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: { action_id: action.action_id, decision: 'accepted' },
		} ).catch( () => {} );

		setState( ( prev ) => ( {
			...prev,
			actions: ( prev.actions || [] ).filter( ( a ) => a.action_id !== action.action_id ),
			inlineNotice: null,
		} ) );
	};

	const rejectLink = ( action ) => {
		apiFetch( {
			path: '/editorial-assistant/v1/actions/resolve',
			method: 'POST',
			data: { action_id: action.action_id, decision: 'rejected' },
		} ).catch( () => {} );
		setState( ( prev ) => ( {
			...prev,
			actions: ( prev.actions || [] ).filter( ( a ) => a.action_id !== action.action_id ),
		} ) );
	};

	return (
		<PanelBody title={ __( 'Internal links', 'editorial-assistant' ) } initialOpen={ false }>
			{ state.kind === 'idle' && (
				<Button variant="primary" onClick={ requestSuggestions } disabled={ ! postId }>
					{ __( 'Find related links', 'editorial-assistant' ) }
				</Button>
			) }

			{ state.kind === 'loading' && (
				<div style={ { display: 'flex', alignItems: 'center', gap: 8 } }>
					<Spinner />
					<Text>{ __( 'Searching the archive…', 'editorial-assistant' ) }</Text>
				</div>
			) }

			{ state.kind === 'error' && (
				<>
					<Notice status="error" isDismissible={ false }>
						{ state.message }
					</Notice>
					<Button variant="secondary" onClick={ requestSuggestions } style={ { marginTop: 12 } }>
						{ __( 'Try again', 'editorial-assistant' ) }
					</Button>
				</>
			) }

			{ state.kind === 'results' && (
				<>
					{ state.warnings.map( ( w, i ) => (
						<Notice key={ i } status="warning" isDismissible={ false }>{ w }</Notice>
					) ) }
					{ state.inlineNotice && (
						<Notice status="warning" isDismissible={ false } onRemove={ () => setState( ( p ) => ( { ...p, inlineNotice: null } ) ) }>
							{ state.inlineNotice }
						</Notice>
					) }
					{ state.actions.length === 0 ? (
						<Notice status="info" isDismissible={ false }>
							{ __( 'No high-quality link suggestions for this draft right now.', 'editorial-assistant' ) }
						</Notice>
					) : (
						state.actions.map( ( action ) => (
							<LinkCard
								key={ action.action_id }
								action={ action }
								onAccept={ () => acceptLink( action ) }
								onReject={ () => rejectLink( action ) }
							/>
						) )
					) }
					<Button variant="secondary" onClick={ requestSuggestions } style={ { marginTop: 12 } }>
						{ __( 'Search again', 'editorial-assistant' ) }
					</Button>
				</>
			) }
		</PanelBody>
	);
};

export default LinksPanel;
