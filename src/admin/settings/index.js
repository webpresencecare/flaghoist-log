/**
 * Settings, read and saved through the plugin's REST routes, in DataForms on cards with one Save button; the result is
 * announced to screen readers.
 *
 * - Site screen (Flaghoist, Log settings, Timeline): the timeline's address word and where it lives, the kinds left out of the
 *   unfiltered feed, the RSS feeds of log posts, the archives' address words, delete this site's timeline on uninstall.
 * - Network screen (Network Admin, Settings, Flaghoist Log; activated for the whole network only): delete the timeline on
 *   every site on uninstall.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Notice,
	Spinner,
} from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews/wp';
import { createRoot, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { API, CONFIG, useNotice } from '../common';
import './screen.scss';

const NETWORK = 'network-settings' === CONFIG.screen;
const PATH = NETWORK ? `${ API }/network-settings` : `${ API }/settings`;
const HOME = CONFIG.homeUrl || '/';
const DEFAULT_BASES = CONFIG.defaultBases || {};
const KINDS = CONFIG.kinds || [];
const WORD = { required: true, maxLength: 100, pattern: '^[^\\s/?#]+$' };

/**
 * The kinds left out of the feed, as checkboxes.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     Settings being edited.
 * @param {Object}                  props.field    The field.
 * @param {(edits: Object) => void} props.onChange Receives the change.
 */
function HiddenKindsEdit( { data, field, onChange } ) {
	const hidden = data.hidden_kinds || [];
	return (
		<fieldset className="flaghoist-log-kinds">
			<legend className="flaghoist-log-label">{ field.label }</legend>
			{ KINDS.map( ( kind ) => (
				<CheckboxControl
					key={ kind.value }
					label={ kind.label }
					checked={ hidden.includes( kind.value ) }
					onChange={ ( checked ) =>
						onChange( {
							hidden_kinds: checked
								? [ ...hidden, kind.value ]
								: hidden.filter(
										( slug ) => slug !== kind.value
									),
						} )
					}
				/>
			) ) }
			<p className="flaghoist-log-help">{ field.description }</p>
		</fieldset>
	);
}

/**
 * An archive's address word as a form field (stored in `bases`).
 *
 * @param {string} key     Base key (network, project…).
 * @param {string} label   Label.
 * @param {Object} current The saved settings (the help shows the address as it is).
 * @return {Object} Field.
 */
function baseField( key, label, current ) {
	return {
		id: `base_${ key }`,
		type: 'text',
		label,
		description: sprintf(
			/* translators: 1: the site's address, 2: the archive's address word. */
			__( 'Address: %1$s%2$s/…', 'flaghoist-log' ),
			HOME,
			current?.bases?.[ key ] || DEFAULT_BASES[ key ] || key
		),
		placeholder: DEFAULT_BASES[ key ] || key,
		getValue: ( { item } ) => item.bases?.[ key ] ?? '',
		setValue: ( { item, value } ) => ( {
			bases: { ...item.bases, [ key ]: value },
		} ),
		isValid: WORD,
	};
}

/**
 * The site's settings fields; their help shows the addresses as they are now.
 *
 * @param {?Object} current The saved settings.
 * @return {Array} Fields.
 */
const siteFields = ( current ) => [
	{
		id: 'wall_slug',
		type: 'text',
		label: __( 'Timeline address word', 'flaghoist-log' ),
		description: sprintf(
			/* translators: 1: the site's address, 2: the timeline's address word. */
			__(
				'Where the public timeline lives: %1$s%2$s/. Changing it moves the address, and nothing redirects the old one.',
				'flaghoist-log'
			),
			HOME,
			current?.wall_slug || 'timeline'
		),
		placeholder: 'timeline',
		isValid: WORD,
	},
	{
		id: 'wall_location',
		type: 'text',
		Edit: 'radio',
		label: __( 'Where the timeline lives', 'flaghoist-log' ),
		description: __(
			'A section: the timeline is its own archive at the address above; the rest of the site is left as it is. The site’s main content: for a site dedicated to the timeline, the home page (with Settings, Reading on “Your latest posts”), the year and month archives and the search show the timeline; use the “Timeline feed” pattern in the theme’s Blog Home template.',
			'flaghoist-log'
		),
		elements: [
			{
				value: 'section',
				label: __( 'A section of this site', 'flaghoist-log' ),
			},
			{
				value: 'main',
				label: __( 'The site’s main content', 'flaghoist-log' ),
			},
		],
	},
	{
		id: 'hidden_kinds',
		type: 'array',
		label: __( 'Left out of the feed', 'flaghoist-log' ),
		description: __(
			'Kinds left out of the unfiltered feed (none by default). Asking for one, with the Kind filter or its archive, still shows it.',
			'flaghoist-log'
		),
		elements: KINDS,
		Edit: HiddenKindsEdit,
	},
	{
		id: 'feeds',
		type: 'boolean',
		Edit: 'toggle',
		label: __( 'RSS feeds of log posts', 'flaghoist-log' ),
		description: sprintf(
			/* translators: %s: the address of the timeline's feed. */
			__(
				'On: the timeline (%s) and its archives have RSS feeds. Off: those addresses answer “not found” and pages no longer announce them; when the timeline is the site’s main content, also the date and search feeds. The site’s other feeds stay, whatever Settings, Reading say.',
				'flaghoist-log'
			),
			`${ HOME }${ current?.wall_slug || 'timeline' }/feed/`
		),
	},
	baseField( 'network', __( 'Network archives', 'flaghoist-log' ), current ),
	baseField( 'project', __( 'Project archives', 'flaghoist-log' ), current ),
	baseField( 'kind', __( 'Kind archives', 'flaghoist-log' ), current ),
	baseField( 'hashtag', __( 'Hashtag archives', 'flaghoist-log' ), current ),
	baseField(
		'language',
		__( 'Language archives', 'flaghoist-log' ),
		current
	),
	{
		id: 'delete_data',
		type: 'boolean',
		Edit: 'toggle',
		label: __(
			'Delete this site’s timeline when the plugin is deleted',
			'flaghoist-log'
		),
		description: __(
			'Its entries, networks, accounts, projects and settings. Deactivating never deletes anything. Deleting the plugin always deletes the accounts’ connection details (tokens and app passwords); off, it keeps everything else. What is deleted cannot be brought back: make a backup first.',
			'flaghoist-log'
		),
	},
];

const NETWORK_FIELDS = [
	{
		id: 'delete_data',
		type: 'boolean',
		Edit: 'toggle',
		label: __(
			'Delete the timeline on every site when the plugin is deleted',
			'flaghoist-log'
		),
		description: __(
			'Its entries, networks, accounts, projects and settings, on every site of the network. Off: each site’s own setting decides. Deleting the plugin always deletes the accounts’ connection details (tokens and app passwords), on every site. What is deleted cannot be brought back: make a backup first.',
			'flaghoist-log'
		),
	},
];

const SECTIONS = NETWORK
	? [ { title: __( 'Data', 'flaghoist-log' ), fields: [ 'delete_data' ] } ]
	: [
			{
				title: __( 'Timeline', 'flaghoist-log' ),
				fields: [
					'wall_slug',
					'wall_location',
					'hidden_kinds',
					'feeds',
				],
			},
			{
				title: __( 'Archive address words', 'flaghoist-log' ),
				intro: __(
					'The word each archive uses in its address. Change one if it clashes with a page you already have; changing a word moves those addresses, and nothing redirects the old ones.',
					'flaghoist-log'
				),
				fields: [
					'base_network',
					'base_project',
					'base_kind',
					'base_hashtag',
					'base_language',
				],
			},
			{ title: __( 'Data', 'flaghoist-log' ), fields: [ 'delete_data' ] },
		];

const ALL = {
	layout: { type: 'regular' },
	fields: SECTIONS.flatMap( ( s ) => s.fields ),
};

/**
 * The values sent and compared.
 *
 * @param {Object} values Settings.
 * @return {Object} The stored keys only.
 */
function stored( values ) {
	if ( NETWORK ) {
		return { delete_data: !! values.delete_data };
	}
	return {
		wall_slug: values.wall_slug,
		wall_location: values.wall_location,
		hidden_kinds: values.hidden_kinds || [],
		feeds: values.feeds !== false,
		bases: values.bases || {},
		delete_data: !! values.delete_data,
	};
}

function App() {
	const [ saved, setSaved ] = useState( null );
	const [ data, setData ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ warnings, setWarnings ] = useState( [] );
	const [ notice, notify ] = useNotice();
	const fields = useMemo(
		() => ( NETWORK ? NETWORK_FIELDS : siteFields( saved ) ),
		[ saved ]
	);
	const { validity, isValid } = useFormValidity( data ?? {}, fields, ALL );
	const forms = useMemo(
		() =>
			SECTIONS.map( ( section ) => ( {
				layout: { type: 'regular' },
				fields: section.fields,
			} ) ),
		[]
	);

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( values ) => {
				setSaved( stored( values ) );
				setData( stored( values ) );
			} )
			.catch( ( error ) => notify( 'error', error.message ) );
	}, [ notify ] );

	if ( ! data ) {
		return notice || <Spinner />;
	}

	const changed =
		JSON.stringify( stored( data ) ) !== JSON.stringify( saved );

	const save = async () => {
		setBusy( true );
		try {
			const values = await apiFetch( {
				path: PATH,
				method: 'POST',
				data: stored( data ),
			} );
			setSaved( stored( values ) );
			setData( stored( values ) );
			setWarnings( values.warnings || [] );
			notify( 'success', __( 'Settings saved.', 'flaghoist-log' ) );
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setBusy( false );
	};

	return (
		<div className="flaghoist-log-settings">
			{ notice }
			{ warnings.map( ( warning ) => (
				<Notice
					key={ warning }
					status="warning"
					onRemove={ () =>
						setWarnings( ( current ) =>
							current.filter( ( item ) => item !== warning )
						)
					}
				>
					{ warning }
				</Notice>
			) ) }
			{ SECTIONS.map( ( section, index ) => (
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
							form={ forms[ index ] }
							validity={ validity }
							onChange={ ( edits ) =>
								setData( ( current ) => ( {
									...current,
									...edits,
								} ) )
							}
						/>
					</CardBody>
				</Card>
			) ) }
			<div className="flaghoist-log-buttons is-start">
				<Button
					__next40pxDefaultSize
					variant="primary"
					isBusy={ busy }
					disabled={ ! changed || ! isValid || busy }
					accessibleWhenDisabled
					onClick={ save }
				>
					{ __( 'Save changes', 'flaghoist-log' ) }
				</Button>
			</div>
		</div>
	);
}

const root = document.getElementById( 'flaghoist-log-' + CONFIG.screen );
if ( root ) {
	createRoot( root ).render( <App /> );
}
