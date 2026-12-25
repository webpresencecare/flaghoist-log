/**
 * Block `flaghoist-log/thread` in the editor: the label of the entry's thread,
 * and the blocks each post of a thread shows (filled with the thread's first
 * reply when the entry starts one).
 */
import {
	BlockContextProvider,
	useBlockProps,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { stopLinks, useEntry } from '../shared/entry';
import { POST_TYPE } from '../shared/store';

const TEMPLATE = [
	[
		'flaghoist-log/entry-date',
		{ linkTo: 'entry', className: 'flaghoist-log-meta-line' },
	],
	[ 'flaghoist-log/reference' ],
	[ 'flaghoist-log/post-text' ],
	[ 'flaghoist-log/media' ],
	[ 'flaghoist-log/link-card' ],
	[ 'flaghoist-log/quoted-post' ],
];

export default function Edit( { context } ) {
	const entry = useEntry( context );
	const label = entry?.parts?.thread;
	const firstReply = entry?.thread?.posts?.[ 0 ] || 0;
	const itemContext = useMemo(
		() => ( firstReply ? { postId: firstReply, postType: POST_TYPE } : {} ),
		[ firstReply ]
	);
	const blockProps = useBlockProps( { className: 'flaghoist-log-thread' } );
	const innerProps = useInnerBlocksProps(
		{ className: 'flaghoist-log-thread-item' },
		{ template: TEMPLATE, templateInsertUpdatesSelection: false }
	);
	const caption = firstReply
		? __(
				'Each post of the thread, on this page (shown here: the first reply):',
				'flaghoist-log'
			)
		: __(
				'Each post of a thread, on the page of its first post:',
				'flaghoist-log'
			);
	return (
		<section { ...blockProps }>
			<p className="flaghoist-log-thread-label">
				{ label ? (
					<span
						dangerouslySetInnerHTML={ { __html: label.inner } }
						onClickCapture={ stopLinks }
					/>
				) : (
					<span className="flaghoist-log-placeholder">
						{ sprintf(
							/* translators: %d: number of posts in the thread. */
							__( 'Thread, %d posts', 'flaghoist-log' ),
							3
						) }
					</span>
				) }
			</p>
			<p className="flaghoist-log-empty">{ caption }</p>
			<ol className="flaghoist-log-thread-list">
				<BlockContextProvider value={ itemContext }>
					<li { ...innerProps } />
				</BlockContextProvider>
			</ol>
		</section>
	);
}
