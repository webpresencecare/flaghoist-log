/**
 * Log a post: records a post made directly on a platform, in three steps.
 *
 * 1. The account it was posted from and its address (optional): `log/read` reads it (Bluesky, the Fediverse,
 *    LinkedIn, video addresses) or gives an empty draft to fill in by hand. Nothing is saved.
 * 2. The draft, to check and change: text, date, kind, the original post it quotes or reposts, link card, pictures.
 * 3. `log/save` saves it through the archive API; the pictures are copied only then.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Notice,
	TextControl,
} from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews/wp';
import { createRoot, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

import { API, CONFIG, errorActions, useNotice } from '../common';
import { OnePicture, PictureList } from '../media';
import './screen.scss';

const KINDS = CONFIG.kinds || [];
const REACTIONS = CONFIG.reactions || [];
// Every account, retired ones last, labelled "Project: Network: Account (@handle)" (Entry_Editor::account_options()).
const ACCOUNTS = CONFIG.accounts || [];

/**
 * Pictures found on a post: ticked ones are copied into the Media Library when saving.
 *
 * @param {Object}                     props
 * @param {string}                     props.label    Legend.
 * @param {Array}                      props.images   [ { url, alt, keep } ].
 * @param {(images: Object[]) => void} props.onChange Receives the pictures.
 */
function FoundPictures( { label, images, onChange } ) {
	if ( ! images?.length ) {
		return null;
	}
	const change = ( index, patch ) =>
		onChange(
			images.map( ( image, i ) =>
				i === index ? { ...image, ...patch } : image
			)
		);
	return (
		<fieldset className="flaghoist-log-pictures">
			<legend className="flaghoist-log-label">{ label }</legend>
			<p className="flaghoist-log-help">
				{ __(
					'Found on the post. Ticked pictures are copied into the Media Library when you save.',
					'flaghoist-log'
				) }
			</p>
			{ images.map( ( image, index ) => (
				<div key={ image.url } className="flaghoist-log-row is-top">
					<img
						className="flaghoist-log-found"
						src={ image.url }
						alt=""
						loading="lazy"
						referrerPolicy="no-referrer"
					/>
					<div className="flaghoist-log-grow">
						<CheckboxControl
							label={ sprintf(
								/* translators: %d: position of the picture. */
								__( 'Copy picture %d', 'flaghoist-log' ),
								index + 1
							) }
							checked={ !! image.keep }
							onChange={ ( keep ) => change( index, { keep } ) }
						/>
						<TextControl
							__next40pxDefaultSize
							label={ sprintf(
								/* translators: %d: position of the picture. */
								__( 'Alt text of picture %d', 'flaghoist-log' ),
								index + 1
							) }
							value={ image.alt }
							disabled={ ! image.keep }
							onChange={ ( alt ) => change( index, { alt } ) }
						/>
					</div>
				</div>
			) ) }
		</fieldset>
	);
}

/**
 * Step 1: the account and the address.
 *
 * @param {Object}                                     props
 * @param {Array}                                      props.accounts Account options.
 * @param {(answer: Object) => void}                   props.onRead   Receives the draft and its notices.
 * @param {(status: ?string, message: string) => void} props.notify   Says something.
 */
function StartForm( { accounts, onRead, notify } ) {
	const [ data, setData ] = useState( {
		account_id: 0,
		url: '',
		relation: 'own',
	} );
	const [ busy, setBusy ] = useState( false );
	const fields = useMemo(
		() => [
			{
				id: 'account_id',
				type: 'integer',
				label: __( 'Posted from', 'flaghoist-log' ),
				elements: accounts,
				getValue: ( { item } ) => item.account_id || '',
				setValue: ( { value } ) => ( {
					account_id: Number( value ) || 0,
				} ),
				isValid: { required: true },
			},
			{
				id: 'url',
				type: 'text',
				label: __( 'Post address', 'flaghoist-log' ),
				placeholder: 'https://bsky.app/profile/name.bsky.social/post/…',
				description: __(
					'Bluesky, Fediverse, LinkedIn and video addresses are read for you. For any other network, leave it empty and fill the form in by hand.',
					'flaghoist-log'
				),
				isValid: { maxLength: 2000 },
			},
			{
				id: 'relation',
				type: 'text',
				Edit: 'radio',
				label: __( 'This address is', 'flaghoist-log' ),
				description: __(
					'A plain repost has no address of its own on Bluesky or most of the Fediverse: log it from the original’s address, and the original is kept as the copy.',
					'flaghoist-log'
				),
				elements: [
					{
						value: 'own',
						label: __(
							'A post I wrote (or a quote or reply of mine)',
							'flaghoist-log'
						),
					},
					{
						value: 'repost',
						label: __(
							'The original of a post I reposted or boosted',
							'flaghoist-log'
						),
					},
				],
			},
		],
		[ accounts ]
	);
	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: [ 'account_id', 'url', 'relation' ],
		} ),
		[]
	);
	const { validity, isValid } = useFormValidity( data, fields, form );

	const read = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		setBusy( true );
		notify( 'info', __( 'Reading the post…', 'flaghoist-log' ) );
		try {
			const answer = await apiFetch( {
				path: `${ API }/log/read`,
				method: 'POST',
				data,
			} );
			notify( null, '' );
			onRead( answer );
		} catch ( error ) {
			setBusy( false );
			notify(
				'error',
				sprintf(
					/* translators: %s: why the post could not be read. */
					__(
						'%s You can still log it by hand: leave the address empty.',
						'flaghoist-log'
					),
					error.message
				)
			);
		}
	};

	if ( ! accounts.length ) {
		return (
			<Notice
				status="info"
				isDismissible={ false }
				actions={ [
					{
						label: __( 'Networks and accounts', 'flaghoist-log' ),
						url: CONFIG.registryUrl,
					},
				] }
			>
				{ __(
					'Add an account first: a logged post belongs to one.',
					'flaghoist-log'
				) }
			</Notice>
		);
	}

	return (
		<Card className="flaghoist-log-card">
			<CardBody>
				<p>
					{ __(
						'For something you posted directly on a platform. Nothing is saved before you have checked it.',
						'flaghoist-log'
					) }
				</p>
				<form onSubmit={ read } noValidate>
					<DataForm
						data={ data }
						fields={ fields }
						form={ form }
						validity={ validity }
						onChange={ ( edits ) =>
							setData( ( current ) => ( {
								...current,
								...edits,
							} ) )
						}
					/>
					<div className="flaghoist-log-buttons is-start">
						<Button
							__next40pxDefaultSize
							variant="primary"
							type="submit"
							isBusy={ busy }
							disabled={ busy || ! isValid }
							accessibleWhenDisabled
						>
							{ data.url.trim()
								? __( 'Read the post', 'flaghoist-log' )
								: __( 'Fill it in by hand', 'flaghoist-log' ) }
						</Button>
					</div>
				</form>
			</CardBody>
		</Card>
	);
}

/**
 * The date, typed in the site's time zone.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     The draft.
 * @param {Object}                  props.field    The field.
 * @param {(edits: Object) => void} props.onChange Receives the change.
 */
function DateEdit( { data, field, onChange } ) {
	return (
		<TextControl
			__next40pxDefaultSize
			type="datetime-local"
			step={ 1 }
			required
			label={ field.label }
			help={ field.description }
			value={ data.published_local }
			onChange={ ( value ) => onChange( { published_local: value } ) }
		/>
	);
}

/**
 * A text field of a nested object of the draft (quoted, link, video).
 *
 * @param {string} group Object key.
 * @param {string} key   Field key.
 * @param {Object} props Field properties.
 * @return {Object} Field.
 */
function nested( group, key, props ) {
	return {
		id: `${ group }_${ key }`,
		type: 'text',
		getValue: ( { item } ) => item[ group ]?.[ key ] ?? '',
		setValue: ( { item, value } ) => ( {
			[ group ]: { ...item[ group ], [ key ]: value },
		} ),
		...props,
	};
}

/**
 * Step 2: the draft to check, then save.
 *
 * @param {Object}                                                        props
 * @param {Object}                                                        props.draft   The draft from log/read.
 * @param {Object}                                                        props.account The account's option.
 * @param {(entry: Object) => void}                                       props.onSaved Receives the new entry.
 * @param {() => void}                                                    props.onReset Starts over.
 * @param {(status: ?string, message: string, actions: Object[]) => void} props.notify  Says something.
 */
function DraftForm( { draft, account, onSaved, onReset, notify } ) {
	const [ data, setData ] = useState( draft );
	const [ busy, setBusy ] = useState( false );
	const [ looking, setLooking ] = useState( false );
	const isVideo = !! draft.is_video;

	const fields = useMemo(
		() => [
			nested( 'video', 'url', {
				type: 'url',
				label: __( 'Video address', 'flaghoist-log' ),
				isValid: { required: true },
			} ),
			nested( 'video', 'title', {
				label: __( 'Title', 'flaghoist-log' ),
			} ),
			{
				id: 'text',
				type: 'text',
				Edit: { control: 'textarea', rows: 8 },
				label: isVideo
					? __( 'Description', 'flaghoist-log' )
					: __( 'Text', 'flaghoist-log' ),
				description: __(
					'A blank line starts a new paragraph. Left as it was read, its links and mentions are kept as they were.',
					'flaghoist-log'
				),
			},
			{
				id: 'published_local',
				type: 'text',
				label: __( 'Posted on', 'flaghoist-log' ),
				description: sprintf(
					/* translators: %s: the site's time zone. */
					__( 'In the site’s time zone (%s).', 'flaghoist-log' ),
					CONFIG.timezone || 'UTC'
				),
				Edit: DateEdit,
				isValid: { required: true },
			},
			{
				id: 'kind',
				type: 'text',
				label: __( 'Kind', 'flaghoist-log' ),
				elements: KINDS,
			},
			{
				id: 'reaction',
				type: 'text',
				label: __( 'Reaction', 'flaghoist-log' ),
				elements: REACTIONS,
				isVisible: ( item ) => 'reaction' === item.kind,
			},
			{
				id: 'reaction_target',
				type: 'text',
				Edit: 'radio',
				label: __( 'Given to', 'flaghoist-log' ),
				elements: [
					{ value: 'post', label: __( 'A post', 'flaghoist-log' ) },
					{
						value: 'comment',
						label: __( 'A comment', 'flaghoist-log' ),
					},
				],
				isVisible: ( item ) => 'reaction' === item.kind,
			},
			{
				id: 'reference_url',
				type: 'url',
				label: __( 'Replied to, quoted or reposted', 'flaghoist-log' ),
				description: __(
					'The address of the other post, for a reply, quote, repost or reaction.',
					'flaghoist-log'
				),
			},
			{
				id: 'remote_post_url',
				type: 'url',
				label: __( 'Link to the live post', 'flaghoist-log' ),
			},
			{
				id: 'hashtags',
				type: 'array',
				label: __( 'Hashtags', 'flaghoist-log' ),
				description: __(
					'Without #. Hashtags written in the text are found automatically.',
					'flaghoist-log'
				),
			},
			{
				id: 'language',
				type: 'text',
				label: __( 'Language', 'flaghoist-log' ),
				description: __( 'A code such as en or fr.', 'flaghoist-log' ),
				isValid: { maxLength: 12 },
			},
			nested( 'quoted', 'author_name', {
				label: __( 'Author name', 'flaghoist-log' ),
			} ),
			nested( 'quoted', 'author_handle', {
				label: __( 'Handle', 'flaghoist-log' ),
			} ),
			nested( 'quoted', 'text', {
				label: __( 'Its text', 'flaghoist-log' ),
				Edit: { control: 'textarea', rows: 5 },
			} ),
			nested( 'quoted', 'images', {
				label: __( 'Its pictures', 'flaghoist-log' ),
				Edit: ( { data: item, field, onChange } ) => (
					<FoundPictures
						label={ field.label }
						images={ item.quoted?.images }
						onChange={ ( images ) =>
							onChange( { quoted: { ...item.quoted, images } } )
						}
					/>
				),
			} ),
			{
				id: 'quoted_link_url',
				type: 'url',
				label: __( 'Link it shared', 'flaghoist-log' ),
				description: __(
					'If the original post shared a link, its card (title and picture) is kept with the copy; it is looked up when you save if it is not known yet.',
					'flaghoist-log'
				),
				getValue: ( { item } ) => item.quoted?.link?.url ?? '',
				setValue: ( { item, value } ) => ( {
					quoted: {
						...item.quoted,
						link: { ...item.quoted?.link, url: value },
					},
				} ),
			},
			nested( 'link', 'url', {
				type: 'url',
				label: __( 'Address', 'flaghoist-log' ),
				description: __(
					'The page the post shared. A missing title or picture is looked up when you save (from the Wayback Machine for an old link).',
					'flaghoist-log'
				),
			} ),
			nested( 'link', 'title', {
				label: __( 'Title', 'flaghoist-log' ),
			} ),
			nested( 'link', 'description', {
				label: __( 'Description', 'flaghoist-log' ),
				Edit: { control: 'textarea', rows: 2 },
			} ),
			nested( 'link', 'image_id', {
				type: 'integer',
				label: __( 'Picture of the link card', 'flaghoist-log' ),
				Edit: ( { data: item, field, onChange } ) => (
					<OnePicture
						label={ field.label }
						id={ item.link?.image_id || 0 }
						onChange={ ( id ) =>
							onChange( {
								link: { ...item.link, image_id: id },
							} )
						}
					/>
				),
			} ),
			{
				id: 'images',
				type: 'text',
				label: __( 'Pictures found on the post', 'flaghoist-log' ),
				Edit: ( { data: item, field, onChange } ) => (
					<FoundPictures
						label={ field.label }
						images={ item.images }
						onChange={ ( images ) => onChange( { images } ) }
					/>
				),
			},
			{
				id: 'media_ids',
				type: 'text',
				label: __( 'Pictures from the Media Library', 'flaghoist-log' ),
				Edit: ( { data: item, field, onChange } ) => (
					<PictureList
						label={ field.label }
						ids={ item.media_ids }
						alts={ null }
						onChange={ ( ids ) => onChange( { media_ids: ids } ) }
					/>
				),
			},
		],
		[ isVideo ]
	);

	const sections = useMemo(
		() =>
			[
				{
					title: __( 'The post', 'flaghoist-log' ),
					fields: [
						...( isVideo ? [ 'video_url', 'video_title' ] : [] ),
						'text',
						'published_local',
						'kind',
						'reaction',
						'reaction_target',
						'reference_url',
						'remote_post_url',
						'hashtags',
						'language',
					],
				},
				! isVideo && {
					title: __( 'The original post', 'flaghoist-log' ),
					intro: __(
						'For a quote, repost, boost, reply or reaction: who wrote the other post and what it said. A copy is kept with yours, so the timeline still shows it if the original disappears. Leave empty for an ordinary post.',
						'flaghoist-log'
					),
					fields: [
						'quoted_author_name',
						'quoted_author_handle',
						'quoted_text',
						'quoted_images',
						'quoted_link_url',
					],
				},
				! isVideo && {
					title: __( 'Link card', 'flaghoist-log' ),
					fields: [
						'link_url',
						'link_title',
						'link_description',
						'link_image_id',
					],
					lookup: true,
				},
				{
					title: __( 'Pictures', 'flaghoist-log' ),
					fields: [ 'images', 'media_ids' ],
				},
			].filter( Boolean ),
		[ isVideo ]
	);
	const all = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: sections.flatMap( ( section ) => section.fields ),
		} ),
		[ sections ]
	);
	const { validity, isValid } = useFormValidity( data, fields, all );

	const lookUp = async () => {
		setLooking( true );
		try {
			const card = await apiFetch( {
				path: `${ API }/link-card`,
				method: 'POST',
				data: { url: data.link.url },
			} );
			setData( ( current ) => ( {
				...current,
				link: {
					...current.link,
					title: current.link.title || card.title,
					description: current.link.description || card.description,
					image_id: current.link.image_id || card.image_id,
				},
			} ) );
			speak( __( 'Link card filled in.', 'flaghoist-log' ) );
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setLooking( false );
	};

	const save = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		setBusy( true );
		notify( 'info', __( 'Saving to the timeline…', 'flaghoist-log' ) );
		try {
			onSaved(
				await apiFetch( {
					path: `${ API }/log/save`,
					method: 'POST',
					data: { ...data, is_video: undefined },
				} )
			);
		} catch ( error ) {
			setBusy( false );
			notify( 'error', error.message, errorActions( error ) );
		}
	};

	return (
		<form onSubmit={ save } noValidate>
			<p className="flaghoist-log-row">
				<span>
					{ sprintf(
						/* translators: %s: the account (Project: Network: Account). */
						__( 'Logging a post from %s.', 'flaghoist-log' ),
						account?.label ?? ''
					) }
				</span>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onReset }
				>
					{ __( 'Start over', 'flaghoist-log' ) }
				</Button>
			</p>
			{ sections.map( ( section ) => (
				<Card key={ section.title } className="flaghoist-log-card">
					<CardHeader>
						<h2 className="flaghoist-log-card-title">
							{ section.title }
						</h2>
					</CardHeader>
					<CardBody>
						{ section.intro && <p>{ section.intro }</p> }
						<DataForm
							data={ data }
							fields={ fields }
							form={ {
								layout: { type: 'regular' },
								fields: section.fields,
							} }
							validity={ validity }
							onChange={ ( edits ) =>
								setData( ( current ) => ( {
									...current,
									...edits,
								} ) )
							}
						/>
						{ section.lookup && (
							<div className="flaghoist-log-buttons is-start">
								<Button
									__next40pxDefaultSize
									variant="secondary"
									isBusy={ looking }
									disabled={ looking || ! data.link?.url }
									accessibleWhenDisabled
									onClick={ lookUp }
								>
									{ __(
										'Look up the card',
										'flaghoist-log'
									) }
								</Button>
							</div>
						) }
					</CardBody>
				</Card>
			) ) }
			<div className="flaghoist-log-buttons is-start">
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isBusy={ busy }
					disabled={ busy || ! isValid }
					accessibleWhenDisabled
				>
					{ __( 'Save to the timeline', 'flaghoist-log' ) }
				</Button>
			</div>
		</form>
	);
}

function App() {
	const [ step, setStep ] = useState( { name: 'start' } );
	const [ notice, notify ] = useNotice();
	const [ notes, setNotes ] = useState( [] );

	const reset = () => {
		setNotes( [] );
		notify( null, '' );
		setStep( { name: 'start' } );
	};

	return (
		<div className="flaghoist-log-log-post">
			{ notice }
			{ notes.map( ( note ) => (
				<Notice
					key={ note.message }
					status={ note.status }
					actions={ note.actions }
					isDismissible={ false }
				>
					{ note.message }
				</Notice>
			) ) }
			{ 'start' === step.name && (
				<StartForm
					accounts={ ACCOUNTS }
					notify={ notify }
					onRead={ ( answer ) => {
						setNotes( answer.notices || [] );
						setStep( { name: 'edit', draft: answer.item } );
						speak(
							__(
								'The post was read: check it below, then save it to the timeline.',
								'flaghoist-log'
							)
						);
					} }
				/>
			) }
			{ 'edit' === step.name && (
				<DraftForm
					draft={ step.draft }
					account={ ACCOUNTS.find(
						( option ) => option.value === step.draft.account_id
					) }
					notify={ notify }
					onReset={ reset }
					onSaved={ ( entry ) => {
						setNotes( [] );
						notify(
							'success',
							__( 'Saved to the timeline.', 'flaghoist-log' )
						);
						setStep( { name: 'done', entry } );
					} }
				/>
			) }
			{ 'done' === step.name && (
				<div className="flaghoist-log-buttons is-start">
					{ step.entry.view_url && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							href={ step.entry.view_url }
						>
							{ __( 'View it on the timeline', 'flaghoist-log' ) }
						</Button>
					) }
					{ step.entry.edit_url && (
						<Button
							__next40pxDefaultSize
							variant="secondary"
							href={ step.entry.edit_url }
						>
							{ __( 'Edit it', 'flaghoist-log' ) }
						</Button>
					) }
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ reset }
					>
						{ __( 'Log another', 'flaghoist-log' ) }
					</Button>
				</div>
			) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-log-log-post' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
