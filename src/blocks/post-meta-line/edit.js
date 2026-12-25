/**
 * Block `flaghoist-log/post-meta-line` in the editor: a row of blocks (network
 * and account, date, project...).
 */
import { useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';

const TEMPLATE = [
	[ 'flaghoist-log/posted-on' ],
	[ 'flaghoist-log/entry-date' ],
	[ 'core/post-terms', { term: 'flaghoist_log_workspace' } ],
];

export default function Edit() {
	const blockProps = useBlockProps( {
		className: 'flaghoist-log-meta-line',
	} );
	const innerProps = useInnerBlocksProps( blockProps, {
		template: TEMPLATE,
		templateInsertUpdatesSelection: false,
	} );
	return <div { ...innerProps } />;
}
