/**
 * Block `flaghoist-log/link-card` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'link-card',
	__( 'The link card of the entry.', 'flaghoist-log' ),
	__( 'No link card on this entry.', 'flaghoist-log' )
);
