/**
 * Block `flaghoist-log/wall-filter` in the editor: its label, edited in place
 * (empty: the default label), and an inert control. The variations (one per
 * field) are in block.json.
 */
import {
	InspectorControls,
	RichText,
	useBlockProps,
} from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { FILTER_FIELDS, filterLabels } from './fields';

export default function Edit( { attributes, setAttributes } ) {
	const labels = filterLabels();
	const field = FILTER_FIELDS.includes( attributes.field )
		? attributes.field
		: 'network';
	const blockProps = useBlockProps( {
		className:
			'flaghoist-log-filter' +
			( 'search' === field ? ' flaghoist-log-filter-search' : '' ),
	} );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'flaghoist-log' ) }>
					<SelectControl
						label={ __( 'Filter by', 'flaghoist-log' ) }
						value={ field }
						options={ FILTER_FIELDS.map( ( value ) => ( {
							value,
							label: labels[ value ],
						} ) ) }
						help={ __(
							'Only what has entries is offered on the site; the year filter adds the month once a year is chosen.',
							'flaghoist-log'
						) }
						onChange={ ( value ) =>
							setAttributes( { field: value } )
						}
						__next40pxDefaultSize
					/>
				</PanelBody>
			</InspectorControls>
			<p { ...blockProps }>
				<RichText
					tagName="label"
					aria-label={ __( 'Label', 'flaghoist-log' ) }
					placeholder={ labels[ field ] }
					value={ attributes.label }
					onChange={ ( value ) => setAttributes( { label: value } ) }
					allowedFormats={ [] }
					withoutInteractiveFormatting
				/>
				{ 'search' === field ? (
					<input type="search" disabled />
				) : (
					<select disabled>
						<option>
							{ 'year' === field
								? __( 'Any year', 'flaghoist-log' )
								: __( 'All', 'flaghoist-log' ) }
						</option>
					</select>
				) }
			</p>
		</>
	);
}
