/**
 * Block `flaghoist-log/video` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'video',
	__( 'The video of the entry.', 'flaghoist-log' ),
	__( 'No video on this entry.', 'flaghoist-log' )
);
