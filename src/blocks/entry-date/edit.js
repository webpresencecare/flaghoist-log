/**
 * Block `flaghoist-log/entry-date` in the editor: the entry's date in the
 * chosen format (the site's, or a PHP date format), and what it links to.
 * Stable controls only: core's date format picker is still experimental.
 */
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	ExternalLink,
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

import { useEntry } from '../shared/entry';

export default function Edit( { attributes, setAttributes, context } ) {
	const entry = useEntry( context );
	const siteFormat = getSettings().formats.date;
	const format = attributes.format || siteFormat;
	const blockProps = useBlockProps( {
		className: entry ? 'flaghoist-log-date' : 'flaghoist-log-placeholder',
	} );
	const date = entry?.date || new Date().toISOString();
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'flaghoist-log' ) }>
					<SelectControl
						label={ __( 'Link to', 'flaghoist-log' ) }
						value={ attributes.linkTo }
						options={ [
							{
								value: 'platform',
								label: __(
									'The post on its platform',
									'flaghoist-log'
								),
							},
							{
								value: 'entry',
								label: __(
									'The entry’s own page',
									'flaghoist-log'
								),
							},
							{
								value: 'none',
								label: __( 'Nothing', 'flaghoist-log' ),
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { linkTo: value } )
						}
						__next40pxDefaultSize
					/>
					<ToggleControl
						label={ __( 'Site’s date format', 'flaghoist-log' ) }
						checked={ ! attributes.format }
						onChange={ ( value ) =>
							setAttributes( { format: value ? '' : siteFormat } )
						}
					/>
					{ !! attributes.format && (
						<TextControl
							label={ __( 'Date format', 'flaghoist-log' ) }
							value={ attributes.format }
							onChange={ ( value ) =>
								setAttributes( { format: value } )
							}
							help={
								<>
									{ dateI18n( format, date ) }{ ' ' }
									<ExternalLink href="https://wordpress.org/documentation/article/customize-date-and-time-format/">
										{ __(
											'Date and time formats',
											'flaghoist-log'
										) }
									</ExternalLink>
								</>
							}
							__next40pxDefaultSize
						/>
					) }
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<time dateTime={ date }>{ dateI18n( format, date ) }</time>
			</div>
		</>
	);
}
