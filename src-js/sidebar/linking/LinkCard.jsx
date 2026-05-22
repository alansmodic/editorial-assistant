/**
 * LinkCard — one internal-link suggestion.
 *
 * Shows: anchor phrase (highlighted), arrow, target post title + permalink,
 * the model's "why this link helps" reason, and a confidence dot.
 */

import {
	Card, CardBody, CardFooter,
	Button,
	__experimentalText as Text,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const ConfidenceDot = ( { value } ) => {
	const color = value >= 0.8 ? '#1a7f37' : value >= 0.6 ? '#9a6700' : '#bf3989';
	return (
		<span
			aria-label={ `confidence ${ Math.round( value * 100 ) }%` }
			style={ {
				display: 'inline-block', width: 8, height: 8, borderRadius: '50%',
				background: color, marginRight: 6, verticalAlign: 'middle',
			} }
		/>
	);
};

const LinkCard = ( { action, onAccept, onReject } ) => {
	const p = action.preview;
	return (
		<Card style={ { marginBottom: 12 } }>
			<CardBody>
				<div style={ { fontSize: 13, lineHeight: 1.5, marginBottom: 8 } }>
					<span style={ {
						background: '#fff3bf', padding: '1px 3px', borderRadius: 2, fontWeight: 600,
					} }>{ p.anchor_text }</span>
					<span style={ { color: '#666', margin: '0 6px' } }>→</span>
					<a href={ p.target_permalink } target="_blank" rel="noreferrer" style={ { textDecoration: 'none' } }>
						{ p.target_title }
					</a>
				</div>
				{ p.target_excerpt && (
					<Text variant="muted" size={ 12 } style={ { display: 'block', marginBottom: 6 } }>
						{ p.target_excerpt.length > 180 ? p.target_excerpt.slice( 0, 180 ) + '…' : p.target_excerpt }
					</Text>
				) }
				{ p.reason && (
					<Text size={ 12 } style={ { display: 'block', marginTop: 6 } }>
						<ConfidenceDot value={ p.confidence || 0 } />
						<em>{ p.reason }</em>
					</Text>
				) }
			</CardBody>
			<CardFooter style={ { gap: 8 } }>
				<Button variant="primary" onClick={ onAccept } size="small">
					{ __( 'Insert link', 'editorial-assistant' ) }
				</Button>
				<Button variant="tertiary" onClick={ onReject } size="small">
					{ __( 'Skip', 'editorial-assistant' ) }
				</Button>
			</CardFooter>
		</Card>
	);
};

export default LinkCard;
