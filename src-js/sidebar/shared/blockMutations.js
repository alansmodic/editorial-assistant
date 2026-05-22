/**
 * Block editor mutation helpers used by both the link panel and the chat panel.
 *
 * The hard one is splicing an <a> into existing RichText content without
 * destroying surrounding formatting. We use @wordpress/rich-text's applyFormat()
 * which knows how to thread a format range through an existing value.
 */

import { select, dispatch } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { create, applyFormat, toHTMLString } from '@wordpress/rich-text';

/**
 * Find the first block whose RichText content (the `content`, `text`, or `value`
 * attribute most blocks expose) contains the given anchor phrase. Returns the
 * block plus the attribute name that holds the text and the character offsets
 * of the first match.
 *
 * Skips blocks where the phrase is already inside an existing link.
 */
export function findAnchorInBlocks( anchorText ) {
	const blocks = select( blockEditorStore ).getBlocks();
	const needle = anchorText.toLowerCase();

	// The set of attributes we'll probe for text content. Paragraph blocks use
	// `content`; heading uses `content`; list-items use `content`; quote uses
	// `value` (legacy). Add more as needed for richer block coverage.
	const textAttrs = [ 'content', 'value', 'text' ];

	const walk = ( blocks ) => {
		for ( const block of blocks ) {
			for ( const attr of textAttrs ) {
				const raw = block.attributes?.[ attr ];
				if ( typeof raw !== 'string' || raw === '' ) continue;

				// Convert from HTML to plain text for the search. RichText.create
				// gives us text + formats so we can detect existing-link overlap.
				const richValue = create( { html: raw } );
				const plain = richValue.text.toLowerCase();
				const idx = plain.indexOf( needle );
				if ( idx === -1 ) continue;

				// Check that the matched range doesn't already overlap an `a` format.
				const end = idx + anchorText.length;
				const formatsInRange = ( richValue.formats || [] ).slice( idx, end );
				const alreadyLinked = formatsInRange.some(
					( fmts ) => Array.isArray( fmts ) && fmts.some( ( f ) => f && f.type === 'core/link' )
				);
				if ( alreadyLinked ) continue;

				return { block, attr, richValue, start: idx, end };
			}

			if ( block.innerBlocks?.length ) {
				const inner = walk( block.innerBlocks );
				if ( inner ) return inner;
			}
		}
		return null;
	};

	return walk( blocks );
}

/**
 * Insert a link into the first matching block. Returns true on success.
 */
export async function insertLinkInBlocks( anchorText, targetUrl, targetTitle ) {
	const match = findAnchorInBlocks( anchorText );
	if ( ! match ) return false;

	const { block, attr, richValue, start, end } = match;

	const linkedValue = applyFormat(
		richValue,
		{
			type: 'core/link',
			attributes: {
				url: targetUrl,
				title: targetTitle || '',
			},
		},
		start,
		end
	);

	const newHTML = toHTMLString( { value: linkedValue } );

	await dispatch( blockEditorStore ).updateBlockAttributes( block.clientId, {
		[ attr ]: newHTML,
	} );

	return true;
}

/**
 * For chat quote-reply: read the currently-selected block (if any) and
 * return its plain-text content for use as message context.
 */
export function getSelectedBlockText() {
	const blockEditor = select( blockEditorStore );
	const selectedId = blockEditor.getSelectedBlockClientId();
	if ( ! selectedId ) return null;

	const block = blockEditor.getBlock( selectedId );
	if ( ! block ) return null;

	for ( const attr of [ 'content', 'value', 'text' ] ) {
		const raw = block.attributes?.[ attr ];
		if ( typeof raw === 'string' && raw !== '' ) {
			const plain = create( { html: raw } ).text;
			if ( plain ) {
				return {
					blockClientId: selectedId,
					blockName: block.name,
					content: plain,
				};
			}
		}
	}
	return null;
}
