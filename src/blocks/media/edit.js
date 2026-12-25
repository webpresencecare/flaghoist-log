/**
 * Block `flaghoist-log/media` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'media',
	__( 'The pictures of the entry.', 'flaghoist-log' ),
	__( 'No pictures on this entry.', 'flaghoist-log' )
);
