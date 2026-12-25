/**
 * The editor side of the `flaghoist-log/entry` block bindings source (the
 * server side is includes/class-bindings.php, which loads this script in the
 * block editor).
 *
 * - `getFieldsList`: the entry's values appear in a block's Attributes panel
 *   (Paragraph, Heading, Button, Image...), to connect by choosing from a list.
 * - `getValues`: the editor shows the entry's real value (from the blocks'
 *   preview store); in a template (no entry) the value's name.
 * - Read-only: values are edited in the entry's own sidebar panels.
 */
import { registerBlockBindingsSource } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

import { entryId } from '../../blocks/shared/entry-id';
import { STORE } from '../../blocks/shared/store';

const SOURCE = 'flaghoist-log/entry';

function keys() {
	return {
		remote_url: __(
			'Address of the post on its platform',
			'flaghoist-log'
		),
		network: __( 'Network', 'flaghoist-log' ),
		account: __( 'Account (handle)', 'flaghoist-log' ),
		account_url: __( 'Account profile address', 'flaghoist-log' ),
		project: __( 'Project', 'flaghoist-log' ),
		link_url: __( 'Link card: address', 'flaghoist-log' ),
		link_title: __( 'Link card: title', 'flaghoist-log' ),
		link_description: __( 'Link card: description', 'flaghoist-log' ),
		link_image: __( 'Link card: picture address', 'flaghoist-log' ),
		video_url: __( 'Video address', 'flaghoist-log' ),
		reference_url: __(
			'Address of the post it answers, quotes or reposts',
			'flaghoist-log'
		),
		reference_author: __(
			'Author of the post it answers, quotes or reposts',
			'flaghoist-log'
		),
	};
}

registerBlockBindingsSource( {
	name: SOURCE,
	label: __( 'Timeline post', 'flaghoist-log' ),
	usesContext: [ 'postId', 'postType' ],
	getValues( { select, context, bindings } ) {
		const id = entryId( context );
		const entry = id ? select( STORE ).getEntry( id ) : null;
		const labels = keys();
		const values = {};
		Object.entries( bindings ).forEach( ( [ attribute, binding ] ) => {
			const key = binding?.args?.key;
			values[ attribute ] =
				entry?.bindings && key in entry.bindings
					? entry.bindings[ key ]
					: labels[ key ] || key;
		} );
		return values;
	},
	canUserEditValue() {
		return false;
	},
	getFieldsList() {
		return Object.entries( keys() ).map( ( [ key, label ] ) => ( {
			label,
			type: 'string',
			args: { key },
		} ) );
	},
} );
