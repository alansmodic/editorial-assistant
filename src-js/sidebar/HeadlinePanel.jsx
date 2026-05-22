/**
 * HeadlinePanel — the writer-facing sidebar UI.
 *
 * States:
 *   idle       → "Suggest headlines" button, optional last result still visible
 *   loading    → spinner + "Drafting variants…"
 *   error      → error notice with retry
 *   variants   → 5 (or fewer) variant cards with Accept / Reject
 *   accepted   → confirmation; title and excerpt have been updated
 *
 * The Accept/Reject UI mirrors the substrate's pending-action shape:
 * each variant has action_id, kind, preview, apply_input. In iteration 2
 * we'll persist these as proper WP_Agent_Pending_Action records via the
 * substrate's store. For now they're transient — refresh and they're gone,
 * which is fine because the writer either accepts immediately or moves on.
 */

import { useState, useEffect } from '@wordpress/element';
import {
	PanelBody,
	Button,
	Spinner,
	Notice,
	Card,
	CardBody,
	CardFooter,
	__experimentalText as Text,
	__experimentalHeading as Heading,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

import VariantCard from './VariantCard';

const HeadlinePanel = () => {
	const [ state, setState ] = useState( { kind: 'idle' } );

	const { postId, postTitle } = useSelect(
		( select ) => ( {
			postId: select( editorStore ).getCurrentPostId(),
			postTitle: select( editorStore ).getEditedPostAttribute( 'title' ),
		} ),
		[]
	);

	const { editPost } = useDispatch( editorStore );

	// Rehydrate pending headline variants on mount/post-change. The chat
	// transcript endpoint also returns pending actions for the post; we
	// filter to set-headline kind here. That avoids needing a second endpoint
	// and keeps the pending-action surface unified.
	useEffect( () => {
		if ( ! postId ) return;
		apiFetch( { path: `/editorial-assistant/v1/chat/transcript?post_id=${ postId }` } )
			.then( ( data ) => {
				const headlines = ( data.pending_actions || [] ).filter(
					( a ) => ( a.kind || '' ).endsWith( '/set-headline' )
				);
				if ( headlines.length > 0 ) {
					setState( { kind: 'variants', variants: headlines, warnings: [] } );
				}
			} )
			.catch( () => { /* idle is fine */ } );
	}, [ postId ] );

	const requestSuggestions = async () => {
		setState( { kind: 'loading' } );
		try {
			const data = await apiFetch( {
				path: '/editorial-assistant/v1/headlines/suggest',
				method: 'POST',
				data: { post_id: postId },
			} );
			setState( {
				kind: 'variants',
				variants: data.variants || [],
				warnings: data.warnings || [],
			} );
		} catch ( err ) {
			setState( {
				kind: 'error',
				message: err?.message || __( 'Something went wrong.', 'editorial-assistant' ),
			} );
		}
	};

	const acceptVariant = async ( variant ) => {
		const headline = variant.apply_input.headline;
		const dek = variant.apply_input.dek;

		// Optimistic UI update.
		editPost( {
			title: headline,
			excerpt: dek || undefined,
		} );

		try {
			await apiFetch( {
				path: '/editorial-assistant/v1/headlines/accept',
				method: 'POST',
				data: { post_id: postId, headline, dek },
			} );
			// Resolve the underlying pending action for audit/persistence.
			apiFetch( {
				path: '/editorial-assistant/v1/actions/resolve',
				method: 'POST',
				data: { action_id: variant.action_id, decision: 'accepted' },
			} ).catch( () => {} );
			setState( { kind: 'accepted', headline } );
		} catch ( err ) {
			setState( {
				kind: 'error',
				message: err?.message || __( 'Could not apply headline.', 'editorial-assistant' ),
			} );
		}
	};

	const rejectVariant = ( index ) => {
		if ( state.kind !== 'variants' ) return;
		const dismissed = state.variants[ index ];
		if ( dismissed?.action_id ) {
			apiFetch( {
				path: '/editorial-assistant/v1/actions/resolve',
				method: 'POST',
				data: { action_id: dismissed.action_id, decision: 'rejected' },
			} ).catch( () => {} );
		}
		const remaining = state.variants.filter( ( _, i ) => i !== index );
		if ( remaining.length === 0 ) {
			setState( { kind: 'idle' } );
		} else {
			setState( { ...state, variants: remaining } );
		}
	};

	return (
		<PanelBody>
			<Heading level={ 3 }>{ __( 'Headlines', 'editorial-assistant' ) }</Heading>

			{ postTitle && (
				<Text variant="muted" style={ { display: 'block', marginBottom: 12 } }>
					{ sprintf(
						/* translators: %s: current working title */
						__( 'Current: %s', 'editorial-assistant' ),
						postTitle
					) }
				</Text>
			) }

			{ state.kind === 'idle' && (
				<Button variant="primary" onClick={ requestSuggestions } disabled={ ! postId }>
					{ __( 'Suggest headlines', 'editorial-assistant' ) }
				</Button>
			) }

			{ state.kind === 'loading' && (
				<div style={ { display: 'flex', alignItems: 'center', gap: 8 } }>
					<Spinner />
					<Text>{ __( 'Drafting variants…', 'editorial-assistant' ) }</Text>
				</div>
			) }

			{ state.kind === 'error' && (
				<>
					<Notice status="error" isDismissible={ false }>
						{ state.message }
					</Notice>
					<Button
						variant="secondary"
						onClick={ requestSuggestions }
						style={ { marginTop: 12 } }
					>
						{ __( 'Try again', 'editorial-assistant' ) }
					</Button>
				</>
			) }

			{ state.kind === 'variants' && (
				<>
					{ state.warnings.map( ( w, i ) => (
						<Notice key={ i } status="warning" isDismissible={ false }>
							{ w }
						</Notice>
					) ) }
					{ state.variants.length === 0 ? (
						<Notice status="warning" isDismissible={ false }>
							{ __( 'No variants passed the style rules. Try editing the draft or adjusting the guide.', 'editorial-assistant' ) }
						</Notice>
					) : (
						state.variants.map( ( variant, i ) => (
							<VariantCard
								key={ variant.action_id }
								variant={ variant }
								onAccept={ () => acceptVariant( variant ) }
								onReject={ () => rejectVariant( i ) }
							/>
						) )
					) }
					<Button
						variant="secondary"
						onClick={ requestSuggestions }
						style={ { marginTop: 12 } }
					>
						{ __( 'Regenerate all', 'editorial-assistant' ) }
					</Button>
				</>
			) }

			{ state.kind === 'accepted' && (
				<>
					<Notice status="success" isDismissible={ false }>
						{ __( 'Headline applied to draft.', 'editorial-assistant' ) }
					</Notice>
					<Button
						variant="secondary"
						onClick={ () => setState( { kind: 'idle' } ) }
						style={ { marginTop: 12 } }
					>
						{ __( 'Suggest more', 'editorial-assistant' ) }
					</Button>
				</>
			) }
		</PanelBody>
	);
};

export default HeadlinePanel;
