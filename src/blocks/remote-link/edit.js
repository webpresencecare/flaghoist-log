/**
 * Block `flaghoist-log/remote-link` in the editor: the link's text, edited in
 * place (empty: the default text).
 */
import { RichText, useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

import { useEntry } from '../shared/entry';

export default function Edit( { attributes, setAttributes, context } ) {
	const entry = useEntry( context );
	const blockProps = useBlockProps( {
		className: 'flaghoist-log-remote-link',
	} );
	return (
		<p { ...blockProps }>
			<RichText
				tagName="a"
				aria-label={ __( 'Link text', 'flaghoist-log' ) }
				placeholder={ __( 'View on the platform →', 'flaghoist-log' ) }
				value={ attributes.label }
				onChange={ ( value ) => setAttributes( { label: value } ) }
				allowedFormats={ [] }
				withoutInteractiveFormatting
			/>
			{ entry && ! entry.remote && (
				<span className="flaghoist-log-empty">
					{ ' ' }
					{ __(
						'(this entry has no address on its platform: nothing is shown)',
						'flaghoist-log'
					) }
				</span>
			) }
		</p>
	);
}
