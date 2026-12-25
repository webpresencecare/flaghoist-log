/**
 * Block `flaghoist-log/also-posted-to` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'also-posted-to',
	__( 'Also posted to: the other networks.', 'flaghoist-log' ),
	__( 'This entry was not posted to other networks.', 'flaghoist-log' )
);
