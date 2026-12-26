/**
 * Picture pickers on core's media window (wp.media: loaded by wp_enqueue_media() on the admin screens, and by the block
 * editor), shared by Networks and accounts, Log a post and the entry's sidebar.
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { Button, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronUp } from '@wordpress/icons';
// Provided by WordPress as wp-media-utils when the page runs, not bundled: package.json lists it for the build only.
import { MediaUpload } from '@wordpress/media-utils';

/**
 * A small preview of an attachment of the Media Library.
 *
 * @param {Object} props
 * @param {number} props.id Attachment id.
 */
export function Thumb( { id } ) {
	const media = useSelect(
		( select ) => ( id ? select( coreStore ).getMedia( id ) : null ),
		[ id ]
	);
	const src =
		media?.media_details?.sizes?.thumbnail?.source_url || media?.source_url;
	if ( ! src ) {
		return <span className="flaghoist-log-thumb is-empty" />;
	}
	return (
		<img
			className="flaghoist-log-thumb"
			src={ src }
			alt=""
			width={ 48 }
			height={ 48 }
		/>
	);
}

/**
 * One picture of the Media Library: choose, replace, remove.
 *
 * @param {Object}               props
 * @param {string}               props.label    What the picture is for (read with the buttons).
 * @param {number}               props.id       Attachment id, 0 for none.
 * @param {(id: number) => void} props.onChange Receives the attachment id (0: none).
 */
export function OnePicture( { label, id, onChange } ) {
	return (
		<fieldset className="flaghoist-log-picture">
			<legend className="flaghoist-log-label">{ label }</legend>
			<div className="flaghoist-log-row">
				{ id ? <Thumb id={ id } /> : null }
				<MediaUpload
					allowedTypes={ [ 'image' ] }
					value={ id || undefined }
					title={ label }
					onSelect={ ( item ) => onChange( item?.id || 0 ) }
					render={ ( { open } ) => (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ open }
						>
							{ id
								? /* translators: Button of a picture field that has a picture; it opens the Media Library to choose another one. */
									__( 'Replace the picture', 'flaghoist-log' )
								: __( 'Choose a picture', 'flaghoist-log' ) }
						</Button>
					) }
				/>
				{ id ? (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						isDestructive
						onClick={ () => onChange( 0 ) }
					>
						{ __( 'Remove the picture', 'flaghoist-log' ) }
					</Button>
				) : null }
			</div>
		</fieldset>
	);
}

/**
 * An ordered list of pictures of the Media Library with their alt text: add, move, take off (the picture stays in the
 * Media Library).
 *
 * @param {Object}                                 props
 * @param {string}                                 props.label    What the pictures are (legend).
 * @param {number[]}                               props.ids      Attachment ids, in order.
 * @param {Object}                                 props.alts     id → alt text (null: no alt text fields).
 * @param {(ids: number[], alts: ?Object) => void} props.onChange Receives the pictures and alt texts.
 */
export function PictureList( { label, ids, alts, onChange } ) {
	const list = Array.isArray( ids ) ? ids : [];
	const move = ( from, to ) => {
		const next = [ ...list ];
		const [ item ] = next.splice( from, 1 );
		next.splice( to, 0, item );
		onChange( next, alts );
	};
	return (
		<fieldset className="flaghoist-log-pictures">
			<legend className="flaghoist-log-label">{ label }</legend>
			{ list.map( ( id, index ) => (
				<div key={ id } className="flaghoist-log-row is-top">
					<Thumb id={ id } />
					<div className="flaghoist-log-grow">
						{ alts ? (
							<TextControl
								__next40pxDefaultSize
								label={ sprintf(
									/* translators: %d: position of the picture. */
									__(
										'Alt text of picture %d',
										'flaghoist-log'
									),
									index + 1
								) }
								value={ alts[ id ] ?? '' }
								onChange={ ( value ) =>
									onChange( list, { ...alts, [ id ]: value } )
								}
							/>
						) : null }
						<div className="flaghoist-log-row">
							<Button
								size="compact"
								icon={ chevronUp }
								label={ sprintf(
									/* translators: %d: position of the picture. */
									__( 'Move picture %d up', 'flaghoist-log' ),
									index + 1
								) }
								disabled={ 0 === index }
								accessibleWhenDisabled
								onClick={ () => move( index, index - 1 ) }
							/>
							<Button
								size="compact"
								icon={ chevronDown }
								label={ sprintf(
									/* translators: %d: position of the picture. */
									__(
										'Move picture %d down',
										'flaghoist-log'
									),
									index + 1
								) }
								disabled={ index === list.length - 1 }
								accessibleWhenDisabled
								onClick={ () => move( index, index + 1 ) }
							/>
							<Button
								size="compact"
								variant="tertiary"
								isDestructive
								onClick={ () =>
									onChange(
										list.filter( ( x ) => x !== id ),
										alts
									)
								}
							>
								{ sprintf(
									/* translators: %d: position of the picture. */
									__(
										'Take picture %d off',
										'flaghoist-log'
									),
									index + 1
								) }
							</Button>
						</div>
					</div>
				</div>
			) ) }
			<MediaUpload
				allowedTypes={ [ 'image' ] }
				multiple
				title={ label }
				onSelect={ ( items ) => {
					const chosen = Array.isArray( items ) ? items : [ items ];
					const nextAlts = alts ? { ...alts } : null;
					chosen.forEach( ( item ) => {
						if (
							nextAlts &&
							item?.id &&
							! ( item.id in nextAlts )
						) {
							nextAlts[ item.id ] = item.alt || '';
						}
					} );
					const added = chosen
						.map( ( item ) => item?.id )
						.filter( ( id ) => id && ! list.includes( id ) );
					onChange( [ ...list, ...added ], nextAlts );
				} }
				render={ ( { open } ) => (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ open }
					>
						{ __( 'Add from the Media Library', 'flaghoist-log' ) }
					</Button>
				) }
			/>
			<p className="flaghoist-log-help">
				{ __(
					'Taking a picture off here leaves it in the Media Library. Alt text is saved on the picture itself.',
					'flaghoist-log'
				) }
			</p>
		</fieldset>
	);
}
