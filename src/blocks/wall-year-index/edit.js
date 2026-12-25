/**
 * Block `flaghoist-log/wall-year-index` in the editor: the site's year index,
 * from the preview route (as the entry blocks get theirs).
 */
import { useBlockProps } from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import { safeAttrs, stopLinks } from '../shared/entry';
import { STORE } from '../shared/store';

export default function Edit() {
	const parts = useSelect( ( select ) => select( STORE ).getYearIndex(), [] );
	const blockProps = useBlockProps( {
		className: parts ? parts.class : 'flaghoist-log-placeholder',
		...( parts ? safeAttrs( parts.attrs ) : {} ),
	} );
	if ( parts ) {
		return (
			<nav
				{ ...blockProps }
				onClickCapture={ stopLinks }
				dangerouslySetInnerHTML={ { __html: parts.inner } }
			/>
		);
	}
	let text = __(
		'The years of the timeline, with their number of entries.',
		'flaghoist-log'
	);
	if ( undefined === parts ) {
		text = __( 'Loading…', 'flaghoist-log' );
	}
	return (
		<div { ...blockProps }>
			<span>{ text }</span>
		</div>
	);
}
