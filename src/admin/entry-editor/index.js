/**
 * A timeline entry in the block editor: its details in four panels of the post sidebar (where it was posted; link card
 * and video; pictures; the post it answers, quotes or reposts). They edit one REST field, `flaghoist_log_entry` (edit
 * context, site administrators only); the server checks it before anything is saved and refuses the whole save with
 * the reasons when something is wrong (a platform id another entry holds, a thread that would loop…).
 * Choices (accounts, kinds, reactions, languages) come from window.flaghoistLogEntry (Entry_Editor::enqueue()).
 */
import {
	ExternalLink,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { dispatch, select, useDispatch, useSelect } from '@wordpress/data';
import {
	PluginDocumentSettingPanel,
	store as editorStore,
} from '@wordpress/editor';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { store as preferencesStore } from '@wordpress/preferences';

import { OnePicture, PictureList } from '../media';
import './screen.scss';

const FIELD = 'flaghoist_log_entry';
const PLUGIN = 'flaghoist-log-entry';
const SCOPE = 'flaghoist-log';
const CHOICES = window.flaghoistLogEntry || {};

/**
 * The entry's details and a function to change some of them.
 *
 * @return {Array} [ value (null: the panels do not apply), set( patch ) ].
 */
function useEntry() {
	const value = useSelect(
		( s ) => s( editorStore ).getEditedPostAttribute( FIELD ),
		[]
	);
	const { editPost } = useDispatch( editorStore );
	const set = ( patch ) => editPost( { [ FIELD ]: { ...value, ...patch } } );
	return [ value || null, set ];
}

/**
 * A count, empty when unknown.
 *
 * @param {Object}                   props
 * @param {string}                   props.label    Label.
 * @param {?number}                  props.value    Count.
 * @param {(count: ?number) => void} props.onChange Receives the count (null: unknown).
 */
function CountControl( { label, value, onChange } ) {
	return (
		<TextControl
			__next40pxDefaultSize
			type="number"
			min={ 0 }
			label={ label }
			value={ value ?? '' }
			onChange={ ( raw ) =>
				onChange(
					'' === raw ? null : Math.max( 0, Number( raw ) || 0 )
				)
			}
		/>
	);
}

function OriginPanel() {
	const [ v, set ] = useEntry();
	if ( ! v ) {
		return null;
	}
	const accounts = CHOICES.accounts || [];
	const known = accounts.some( ( a ) => a.value === v.account_id );
	const stats = v.stats || {};
	const setStat = ( key, count ) =>
		set( { stats: { ...stats, [ key ]: count } } );
	return (
		<PluginDocumentSettingPanel
			name="origin"
			title={ __( 'Where it was posted', 'flaghoist-log' ) }
			className="flaghoist-log-panel"
		>
			<SelectControl
				__next40pxDefaultSize
				label={ __( 'Account', 'flaghoist-log' ) }
				value={ String( v.account_id || 0 ) }
				options={ [
					...( known
						? []
						: [
								{
									value: '0',
									label: __( 'None', 'flaghoist-log' ),
								},
							] ),
					...accounts.map( ( a ) => ( {
						value: String( a.value ),
						label: a.label,
					} ) ),
				] }
				help={ __(
					'Changing it moves the entry to that account’s network and project.',
					'flaghoist-log'
				) }
				onChange={ ( x ) => set( { account_id: Number( x ) } ) }
			/>
			<SelectControl
				__next40pxDefaultSize
				label={ __( 'Kind', 'flaghoist-log' ) }
				value={ v.kind }
				options={ CHOICES.kinds || [] }
				onChange={ ( x ) => set( { kind: x } ) }
			/>
			{ 'reaction' === v.kind && (
				<>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'Reaction', 'flaghoist-log' ) }
						value={ v.reaction }
						options={ CHOICES.reactions || [] }
						onChange={ ( x ) => set( { reaction: x } ) }
					/>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'Given to', 'flaghoist-log' ) }
						value={ v.reaction_target }
						options={ [
							{
								value: 'post',
								label: __( 'A post', 'flaghoist-log' ),
							},
							{
								value: 'comment',
								label: __( 'A comment', 'flaghoist-log' ),
							},
						] }
						onChange={ ( x ) => set( { reaction_target: x } ) }
					/>
				</>
			) }
			<TextControl
				__next40pxDefaultSize
				label={ __( 'Language', 'flaghoist-log' ) }
				help={ __(
					'A code such as en or fr; empty for none.',
					'flaghoist-log'
				) }
				value={ v.language }
				maxLength={ 30 }
				list="flaghoist-log-languages"
				onChange={ ( x ) => set( { language: x } ) }
			/>
			<datalist id="flaghoist-log-languages">
				{ ( CHOICES.languages || [] ).map( ( slug ) => (
					<option key={ slug } value={ slug } />
				) ) }
			</datalist>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Address on the platform', 'flaghoist-log' ) }
				help={ __(
					'Where the post lives on its network: it links the entry’s date and “View on the platform”. Empty for none.',
					'flaghoist-log'
				) }
				value={ v.remote_post_url }
				onChange={ ( x ) => set( { remote_post_url: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				label={ __( 'The platform’s own id', 'flaghoist-log' ) }
				help={ __(
					'How a later import recognises this post, so it is not added twice. Change it only if you know what it is: one that another entry has is refused.',
					'flaghoist-log'
				) }
				value={ v.remote_post_id }
				onChange={ ( x ) => set( { remote_post_id: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				type="number"
				min={ 0 }
				label={ __( 'Previous post in the thread', 'flaghoist-log' ) }
				help={
					v.parent_title
						? sprintf(
								/* translators: %s: title of the previous post. */
								__( 'Now: %s', 'flaghoist-log' ),
								v.parent_title
							)
						: __(
								'The id of the entry this one continues; empty for none.',
								'flaghoist-log'
							)
				}
				value={ v.parent_id || '' }
				onChange={ ( x ) => set( { parent_id: Number( x ) || 0 } ) }
			/>
			<fieldset className="flaghoist-log-counts">
				<legend className="flaghoist-log-label">
					{ __( 'Counts when it was saved', 'flaghoist-log' ) }
				</legend>
				<CountControl
					label={ __( 'Likes', 'flaghoist-log' ) }
					value={ stats.likes }
					onChange={ ( x ) => setStat( 'likes', x ) }
				/>
				<CountControl
					label={ __( 'Reposts', 'flaghoist-log' ) }
					value={ stats.reposts }
					onChange={ ( x ) => setStat( 'reposts', x ) }
				/>
				<CountControl
					label={ __( 'Replies', 'flaghoist-log' ) }
					value={ stats.replies }
					onChange={ ( x ) => setStat( 'replies', x ) }
				/>
				<p className="flaghoist-log-help">
					{ __(
						'For your information only: not shown on the timeline.',
						'flaghoist-log'
					) }
				</p>
			</fieldset>
			<p>
				{ sprintf(
					/* translators: %s: how the entry got onto the timeline (Import, Logged by hand…). */
					__( 'Origin: %s', 'flaghoist-log' ),
					v.origin_label
				) }
			</p>
		</PluginDocumentSettingPanel>
	);
}

function LinkPanel() {
	const [ v, set ] = useEntry();
	if ( ! v ) {
		return null;
	}
	const link = v.link || {};
	const setLink = ( patch ) => set( { link: { ...link, ...patch } } );
	return (
		<PluginDocumentSettingPanel
			name="link"
			title={ __( 'Link card and video', 'flaghoist-log' ) }
			className="flaghoist-log-panel"
		>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Link card address', 'flaghoist-log' ) }
				help={ __(
					'The page the post shared, shown as a card. Empty removes the card.',
					'flaghoist-log'
				) }
				value={ link.url }
				onChange={ ( x ) => setLink( { url: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				label={ __( 'Link card title', 'flaghoist-log' ) }
				value={ link.title }
				onChange={ ( x ) => setLink( { title: x } ) }
			/>
			<TextareaControl
				label={ __( 'Link card description', 'flaghoist-log' ) }
				value={ link.description }
				rows={ 3 }
				onChange={ ( x ) => setLink( { description: x } ) }
			/>
			<OnePicture
				label={ __( 'Link card picture', 'flaghoist-log' ) }
				id={ link.image_id }
				onChange={ ( id ) => setLink( { image_id: id } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Video address', 'flaghoist-log' ) }
				help={ __(
					'A YouTube or PeerTube address, embedded on the timeline. Empty for none.',
					'flaghoist-log'
				) }
				value={ v.video_url }
				onChange={ ( x ) => set( { video_url: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Video thumbnail address', 'flaghoist-log' ) }
				value={ v.video_thumbnail_url }
				onChange={ ( x ) => set( { video_thumbnail_url: x } ) }
			/>
		</PluginDocumentSettingPanel>
	);
}

function PicturesPanel() {
	const [ v, set ] = useEntry();
	if ( ! v ) {
		return null;
	}
	return (
		<PluginDocumentSettingPanel
			name="pictures"
			title={ __( 'Pictures', 'flaghoist-log' ) }
			className="flaghoist-log-panel"
		>
			<PictureList
				label={ __( 'Pictures of the entry', 'flaghoist-log' ) }
				ids={ v.media_ids }
				alts={ v.alts || {} }
				onChange={ ( ids, alts ) => set( { media_ids: ids, alts } ) }
			/>
		</PluginDocumentSettingPanel>
	);
}

function OriginalPanel() {
	const [ v, set ] = useEntry();
	if ( ! v ) {
		return null;
	}
	const q = v.quoted || {};
	const setQ = ( patch ) => set( { quoted: { ...q, ...patch } } );
	const qLink = q.link || {};
	const setQLink = ( patch ) => setQ( { link: { ...qLink, ...patch } } );
	return (
		<PluginDocumentSettingPanel
			name="original"
			title={ __(
				'The post it answers, quotes or reposts',
				'flaghoist-log'
			) }
			className="flaghoist-log-panel"
		>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Address of that post', 'flaghoist-log' ) }
				help={ __(
					'For a reply, quote, repost or reaction: the other post. It makes the “Replying to / Quoting / Reposted from” line a link.',
					'flaghoist-log'
				) }
				value={ v.reference_url }
				onChange={ ( x ) => set( { reference_url: x } ) }
			/>
			{ v.reference_url ? (
				<p>
					<ExternalLink href={ v.reference_url }>
						{ __( 'Open that post', 'flaghoist-log' ) }
					</ExternalLink>
				</p>
			) : null }
			<ToggleControl
				label={ __(
					'That post was deleted (or its account is private or blocks you)',
					'flaghoist-log'
				) }
				help={ __(
					'With nothing known of it, the timeline then says “Reposted a deleted post” (or “Replying to / Quoting a deleted post”) instead of linking to it.',
					'flaghoist-log'
				) }
				checked={ !! q.unavailable }
				onChange={ ( x ) => setQ( { unavailable: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				label={ __( 'Its author', 'flaghoist-log' ) }
				value={ q.author_name }
				onChange={ ( x ) => setQ( { author_name: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				label={ __( 'Handle, without @', 'flaghoist-log' ) }
				value={ q.author_handle }
				onChange={ ( x ) => setQ( { author_handle: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Profile address', 'flaghoist-log' ) }
				value={ q.author_url }
				onChange={ ( x ) => setQ( { author_url: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				type="datetime-local"
				step={ 1 }
				label={ __( 'When it was posted', 'flaghoist-log' ) }
				help={ __(
					'In the site’s time zone; empty when unknown.',
					'flaghoist-log'
				) }
				value={ q.published }
				onChange={ ( x ) => setQ( { published: x } ) }
			/>
			<TextareaControl
				label={ __( 'Its text', 'flaghoist-log' ) }
				help={ __(
					'The copy of the original, kept in case it is deleted. A blank line starts a paragraph. Left as it is, its links and formatting are kept.',
					'flaghoist-log'
				) }
				value={ q.text }
				rows={ 6 }
				onChange={ ( x ) => setQ( { text: x } ) }
			/>
			<PictureList
				label={ __( 'Its pictures', 'flaghoist-log' ) }
				ids={ q.image_ids }
				alts={ v.alts || {} }
				onChange={ ( ids, alts ) =>
					set( { quoted: { ...q, image_ids: ids }, alts } )
				}
			/>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'The link card it carried', 'flaghoist-log' ) }
				value={ qLink.url }
				onChange={ ( x ) => setQLink( { url: x } ) }
			/>
			<TextControl
				__next40pxDefaultSize
				label={ __( 'Title of its link card', 'flaghoist-log' ) }
				value={ qLink.title }
				onChange={ ( x ) => setQLink( { title: x } ) }
			/>
			<TextareaControl
				label={ __( 'Description of its link card', 'flaghoist-log' ) }
				value={ qLink.description }
				rows={ 3 }
				onChange={ ( x ) => setQLink( { description: x } ) }
			/>
			<OnePicture
				label={ __( 'Picture of its link card', 'flaghoist-log' ) }
				id={ qLink.image_id }
				onChange={ ( id ) => setQLink( { image_id: id } ) }
			/>
		</PluginDocumentSettingPanel>
	);
}

const PANELS = [ 'origin', 'link', 'pictures', 'original' ].map(
	( name ) => `${ PLUGIN }/${ name }`
);

/**
 * Plugin panels start closed: ours are opened once per user, then the editor remembers what they do with them.
 */
function Setup() {
	const [ v ] = useEntry();
	const applies = !! v;
	useEffect( () => {
		if (
			! applies ||
			select( preferencesStore ).get( SCOPE, 'entryPanelsOpened' )
		) {
			return;
		}
		PANELS.forEach( ( name ) => {
			if ( ! select( editorStore ).isEditorPanelOpened( name ) ) {
				dispatch( editorStore ).toggleEditorPanelOpened( name );
			}
		} );
		dispatch( preferencesStore ).set( SCOPE, 'entryPanelsOpened', true );
	}, [ applies ] );
	return null;
}

registerPlugin( PLUGIN, {
	render: () => (
		<>
			<Setup />
			<OriginPanel />
			<LinkPanel />
			<PicturesPanel />
			<OriginalPanel />
		</>
	),
} );
