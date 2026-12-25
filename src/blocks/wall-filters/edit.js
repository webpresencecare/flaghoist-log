/**
 * Block `flaghoist-log/wall-filters` in the editor: its filter controls and
 * year index, then the Filter button (inert here).
 */
import { useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

import { FILTER_FIELDS } from '../wall-filter/fields';

const TEMPLATE = [
	...FILTER_FIELDS.map( ( field ) => [
		'flaghoist-log/wall-filter',
		{ field },
	] ),
	[ 'flaghoist-log/wall-year-index' ],
];

export default function Edit() {
	const blockProps = useBlockProps( { className: 'flaghoist-log-filters' } );
	const innerProps = useInnerBlocksProps(
		{ className: 'flaghoist-log-filters-form' },
		{
			template: TEMPLATE,
			templateInsertUpdatesSelection: false,
			orientation: 'horizontal',
		}
	);
	return (
		<div { ...blockProps }>
			<div { ...innerProps } />
			<p className="flaghoist-log-filter-actions">
				<button
					type="button"
					className="wp-element-button"
					tabIndex={ -1 }
				>
					{ __( 'Filter', 'flaghoist-log' ) }
				</button>
			</p>
		</div>
	);
}
