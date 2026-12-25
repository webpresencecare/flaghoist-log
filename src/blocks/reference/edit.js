/**
 * Block `flaghoist-log/reference` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'reference',
	__(
		'Replying to / Quoting / Reposted from… (and the copy of the post a reply answers).',
		'flaghoist-log'
	),
	__(
		'This entry does not answer, quote, repost or react to a post.',
		'flaghoist-log'
	)
);
