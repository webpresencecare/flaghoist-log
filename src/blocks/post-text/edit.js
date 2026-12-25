/**
 * Block `flaghoist-log/post-text` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'post-text',
	__( 'The text of the entry.', 'flaghoist-log' ),
	__( 'This entry has no text.', 'flaghoist-log' )
);
