/**
 * VariantCard — one headline variant with its dek, angle, rationale, tradeoffs.
 *
 * The rationale/tradeoffs are the editorial-craft unlock — without them the
 * writer is choosing between five headlines that all sound fine. With them,
 * they're choosing an *editorial frame*.
 */

import {
	Card,
	CardBody,
	CardFooter,
	Button,
	__experimentalText as Text,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const angleLabel = ( angle ) => {
	const labels = {
		news:     __( 'News',     'editorial-assistant' ),
		analysis: __( 'Analysis', 'editorial-assistant' ),
		feature:  __( 'Feature',  'editorial-assistant' ),
		service:  __( 'Service',  'editorial-assistant' ),
		wildcard: __( 'Wildcard', 'editorial-assistant' ),
	};
	return labels[ angle ] || angle;
};

const VariantCard = ( { variant, onAccept, onReject } ) => {
	const p = variant.preview;

	return (
		<Card style={ { marginBottom: 12 } }>
			<CardBody>
				<Text variant="muted" size={ 11 } style={ { textTransform: 'uppercase', letterSpacing: 0.5 } }>
					{ angleLabel( p.angle ) } · { p.char_count } { __( 'chars', 'editorial-assistant' ) }
				</Text>
				<div style={ { fontSize: 15, fontWeight: 600, margin: '6px 0', lineHeight: 1.3 } }>
					{ p.headline }
				</div>
				{ p.dek && (
					<Text style={ { display: 'block', marginBottom: 8 } }>{ p.dek }</Text>
				) }
				{ p.rationale && (
					<Text variant="muted" size={ 12 } style={ { display: 'block', marginTop: 6 } }>
						<strong>{ __( 'Why:', 'editorial-assistant' ) }</strong> { p.rationale }
					</Text>
				) }
				{ p.tradeoffs && (
					<Text variant="muted" size={ 12 } style={ { display: 'block' } }>
						<strong>{ __( 'Tradeoff:', 'editorial-assistant' ) }</strong> { p.tradeoffs }
					</Text>
				) }
			</CardBody>
			<CardFooter style={ { gap: 8 } }>
				<Button variant="primary" onClick={ onAccept } size="small">
					{ __( 'Accept', 'editorial-assistant' ) }
				</Button>
				<Button variant="tertiary" onClick={ onReject } size="small">
					{ __( 'Reject', 'editorial-assistant' ) }
				</Button>
			</CardFooter>
		</Card>
	);
};

export default VariantCard;
