/**
 * Block `flaghoist-log/quoted-post` in the editor: the real entry of its context, as the
 * site shows it (../shared/entry.js).
 */
import { __ } from '@wordpress/i18n';

import { entryEdit } from '../shared/entry';

export default entryEdit(
	'quoted-post',
	__( 'The copy of the quoted or reposted post.', 'flaghoist-log' ),
	__( 'This entry does not quote or repost a post.', 'flaghoist-log' )
);
