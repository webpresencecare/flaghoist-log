/**
 * Block `flaghoist-log/posted-on` in the editor: "Posted on {network} as
 * {handle}" for the entry of its context, with or without the network's icon.
 */
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { EntryPart } from '../shared/entry';

export default function Edit( { attributes, setAttributes, context } ) {
	const showIcon = false !== attributes.showIcon;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'flaghoist-log' ) }>
					<ToggleControl
						label={ __( 'Network icon', 'flaghoist-log' ) }
						help={ __(
							'The picture chosen for the network (Networks and accounts), before its name.',
							'flaghoist-log'
						) }
						checked={ showIcon }
						onChange={ ( value ) =>
							setAttributes( { showIcon: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<EntryPart
				context={ context }
				part={ showIcon ? 'posted-on' : 'posted-on-bare' }
				placeholder={ __(
					'Posted on Network as @account',
					'flaghoist-log'
				) }
				empty={ __(
					'This entry has no known network.',
					'flaghoist-log'
				) }
			/>
		</>
	);
}
