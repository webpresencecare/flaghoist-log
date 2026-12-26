/**
 * Networks and accounts: one screen, three tabs (Accounts, Networks, Projects). Each tab is a DataViews list with
 * filters and actions; adding and editing happen in a DataForm in a dialog. Everything is read and saved through the
 * plugin's REST routes (Rest). An account's connection details are write-only: the screen only learns which fields
 * are saved, never their values.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Modal,
	Notice,
	TabPanel,
	TextControl,
} from '@wordpress/components';
import {
	DataForm,
	DataViews,
	filterSortAndPaginate,
	useFormValidity,
} from '@wordpress/dataviews/wp';
import {
	createRoot,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

import { API, CONFIG, useNotice } from '../common';
import { OnePicture } from '../media';
import './screen.scss';

const PROTOCOLS = CONFIG.protocols || [];
const HANDLE_STYLES = CONFIG.handleStyles || [];
const CONTENT_STYLES = CONFIG.contentStyles || [];
const TAB_NAMES = [ 'accounts', 'networks', 'projects' ];

/**
 * A dialog with a DataForm and Save.
 *
 * @param {Object}                          props
 * @param {string}                          props.title       Dialog title.
 * @param {Object}                          props.initial     The item to start from.
 * @param {Array}                           props.fields      DataForm fields.
 * @param {string[]}                        props.fieldIds    Fields shown, in order.
 * @param {(data: Object) => Promise<void>} props.onSubmit    Saves; throws on error.
 * @param {() => void}                      props.onClose     Closes the dialog.
 * @param {string}                          props.submitLabel Save button text.
 * @param {Object}                          props.children    Shown above the form.
 */
function FormModal( {
	title,
	initial,
	fields,
	fieldIds,
	onSubmit,
	onClose,
	submitLabel,
	children,
} ) {
	const [ data, setData ] = useState( initial );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const form = useMemo(
		() => ( { layout: { type: 'regular' }, fields: fieldIds } ),
		[ fieldIds ]
	);
	const { validity, isValid } = useFormValidity( data, fields, form );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await onSubmit( data );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};

	return (
		<Modal
			title={ title }
			onRequestClose={ onClose }
			size="medium"
			className="flaghoist-log-modal"
		>
			<form onSubmit={ submit } noValidate>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ children }
				<DataForm
					data={ data }
					fields={ fields }
					form={ form }
					validity={ validity }
					onChange={ ( edits ) =>
						setData( ( current ) => ( { ...current, ...edits } ) )
					}
				/>
				<div className="flaghoist-log-buttons">
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onClose }
					>
						{ __( 'Cancel', 'flaghoist-log' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || ! isValid }
						accessibleWhenDisabled
					>
						{ submitLabel }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * Confirms deleting an item; the server says why when it refuses.
 *
 * @param {Object}              props
 * @param {string}              props.message  The question.
 * @param {() => Promise<void>} props.onDelete Deletes; throws on error.
 * @param {() => void}          props.onClose  Closes the dialog.
 */
function DeleteConfirm( { message, onDelete, onClose } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const remove = async () => {
		setBusy( true );
		try {
			await onDelete();
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};
	return (
		<div className="flaghoist-log-confirm">
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>{ message }</p>
			<div className="flaghoist-log-buttons">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Cancel', 'flaghoist-log' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ remove }
				>
					{ __( 'Delete', 'flaghoist-log' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * A tab: a card with a heading, an Add button, an introduction and the list.
 *
 * @param {Object}        props
 * @param {string}        props.title       Card heading.
 * @param {string}        props.addLabel    Add button text.
 * @param {?(() => void)} props.onAdd       Opens the add dialog (null: no Add button).
 * @param {Object}        props.intro       Introduction.
 * @param {Array}         props.items       Items (null while loading).
 * @param {Array}         props.fields      DataViews fields.
 * @param {Array}         props.actions     DataViews actions.
 * @param {Object}        props.defaultView The view to start from.
 * @param {string}        props.searchLabel Search box label.
 * @param {Object}        props.empty       Shown when there is nothing.
 */
function ListCard( {
	title,
	addLabel,
	onAdd,
	intro,
	items,
	fields,
	actions,
	defaultView,
	searchLabel,
	empty,
} ) {
	const [ view, setView ] = useState( defaultView );
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items ?? [], view, fields ),
		[ items, view, fields ]
	);
	return (
		<Card className="flaghoist-log-card">
			<CardHeader>
				<h2 className="flaghoist-log-card-title">{ title }</h2>
				{ onAdd && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ onAdd }
						disabled={ null === items }
						accessibleWhenDisabled
					>
						{ addLabel }
					</Button>
				) }
			</CardHeader>
			<CardBody>{ intro }</CardBody>
			<CardBody className="flaghoist-log-table">
				<DataViews
					data={ data }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					defaultLayouts={ { table: {} } }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ null === items }
					searchLabel={ searchLabel }
					empty={ <p>{ empty }</p> }
				/>
			</CardBody>
		</Card>
	);
}

/**
 * The connection fields an account's network uses.
 *
 * @param {Object} network The account's network.
 * @return {Array} [ { id, label } ].
 */
function connectionFields( network ) {
	const fields = [
		{ id: 'server', label: __( 'Server', 'flaghoist-log' ) },
		{ id: 'access_token', label: __( 'Access token', 'flaghoist-log' ) },
	];
	if ( 'bluesky' === network?.publisher ) {
		fields.push(
			{ id: 'identifier', label: __( 'Identifier', 'flaghoist-log' ) },
			{ id: 'app_password', label: __( 'App password', 'flaghoist-log' ) }
		);
	}
	return fields;
}

/**
 * An account's connection details: typed values replace the saved ones; saved values are never shown.
 *
 * @param {Object}                       props
 * @param {Object}                       props.account The account.
 * @param {Object}                       props.network Its network.
 * @param {(forgotten: boolean) => void} props.onSaved Told whether everything was forgotten.
 * @param {() => void}                   props.onClose Closes the dialog.
 */
function ConnectionForm( { account, network, onSaved, onClose } ) {
	const fields = connectionFields( network );
	const saved = account.connection_fields || [];
	const [ typed, setTyped ] = useState( {} );
	const [ forget, setForget ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const send = async ( request, forgotten = false ) => {
		setBusy( true );
		setError( '' );
		try {
			await apiFetch( request );
			onSaved( forgotten );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};

	const submit = ( event ) => {
		event.preventDefault();
		const body = {};
		fields.forEach( ( { id } ) => {
			if ( forget[ id ] ) {
				body[ id ] = '';
			} else if ( typed[ id ]?.trim() ) {
				body[ id ] = typed[ id ].trim();
			}
		} );
		send( {
			path: `${ API }/accounts/${ account.id }/connection`,
			method: 'POST',
			data: body,
		} );
	};

	const changed = fields.some(
		( { id } ) => forget[ id ] || typed[ id ]?.trim()
	);

	return (
		<form onSubmit={ submit } noValidate>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>
				{ __(
					'Only needed to read posts that need a login, for example on a server that hides posts from visitors. Most accounts need none.',
					'flaghoist-log'
				) }
			</p>
			<p>
				{ __(
					'Stored encrypted in this site’s database. Saved values are never shown again, here or anywhere else. If the site’s security keys and salts change, enter them again.',
					'flaghoist-log'
				) }
			</p>
			{ fields.map( ( { id, label } ) => {
				const isSaved = saved.includes( id );
				return (
					<div key={ id } className="flaghoist-log-secret">
						<TextControl
							__next40pxDefaultSize
							type={ 'server' === id ? 'url' : 'password' }
							autoComplete={
								'server' === id ? 'off' : 'new-password'
							}
							label={ label }
							help={
								isSaved
									? __(
											'Saved. Leave empty to keep it, or type a new value to replace it.',
											'flaghoist-log'
										)
									: __( 'Not saved.', 'flaghoist-log' )
							}
							value={ typed[ id ] ?? '' }
							disabled={ !! forget[ id ] }
							onChange={ ( value ) =>
								setTyped( ( current ) => ( {
									...current,
									[ id ]: value,
								} ) )
							}
						/>
						{ isSaved && (
							<CheckboxControl
								label={ sprintf(
									/* translators: %s: a connection field (Server, Access token). */
									__(
										'Forget the saved %s',
										'flaghoist-log'
									),
									label
								) }
								checked={ !! forget[ id ] }
								onChange={ ( checked ) =>
									setForget( ( current ) => ( {
										...current,
										[ id ]: checked,
									} ) )
								}
							/>
						) }
					</div>
				);
			} ) }
			<div className="flaghoist-log-buttons">
				{ saved.length > 0 && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						isDestructive
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () =>
							send(
								{
									path: `${ API }/accounts/${ account.id }/connection`,
									method: 'DELETE',
								},
								true
							)
						}
					>
						{ __( 'Forget all', 'flaghoist-log' ) }
					</Button>
				) }
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Cancel', 'flaghoist-log' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isBusy={ busy }
					disabled={ busy || ! changed }
					accessibleWhenDisabled
				>
					{ __( 'Save connection details', 'flaghoist-log' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * The network's icon picture in a DataForm.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     The network being edited.
 * @param {Object}                  props.field    The field.
 * @param {(edits: Object) => void} props.onChange Receives the change.
 */
function IconPictureEdit( { data, field, onChange } ) {
	return (
		<div>
			<OnePicture
				label={ field.label }
				id={ data.icon_image || 0 }
				onChange={ ( id ) => onChange( { icon_image: id } ) }
			/>
			<p className="flaghoist-log-help">{ field.description }</p>
		</div>
	);
}

function App() {
	const [ state, setState ] = useState( {
		networks: null,
		accounts: null,
		projects: null,
	} );
	const [ editing, setEditing ] = useState( null );
	const [ notice, notify ] = useNotice();

	const load = useCallback( async () => {
		try {
			const [ networks, accounts, projects ] = await Promise.all(
				[ 'networks', 'accounts', 'projects' ].map( ( base ) =>
					apiFetch( { path: `${ API }/${ base }` } )
				)
			);
			setState( { networks, accounts, projects } );
		} catch ( error ) {
			// Lists already shown stay; a first load that fails shows empty lists.
			setState( ( current ) => ( {
				networks: current.networks ?? [],
				accounts: current.accounts ?? [],
				projects: current.projects ?? [],
			} ) );
			notify( 'error', error.message );
		}
	}, [ notify ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const networks = useMemo( () => state.networks ?? [], [ state ] );
	const projects = useMemo( () => state.projects ?? [], [ state ] );
	const networkOptions = useMemo(
		() =>
			networks.map( ( network ) => ( {
				value: network.id,
				label: network.label,
			} ) ),
		[ networks ]
	);
	const projectOptions = useMemo(
		() => [
			{ value: 0, label: __( 'None', 'flaghoist-log' ) },
			...projects.map( ( project ) => ( {
				value: project.id,
				label: project.name,
			} ) ),
		],
		[ projects ]
	);

	/**
	 * Saves through REST, says so, then reloads every list (a failed reload then says so too).
	 *
	 * @param {Object} request apiFetch request.
	 * @param {string} message Said once saved.
	 */
	const save = async ( request, message ) => {
		await apiFetch( request );
		setEditing( null );
		notify( 'success', message );
		await load();
	};

	/**
	 * The Delete action of a list: asks first; the server says why when it refuses.
	 *
	 * @param {Object}                   options
	 * @param {string}                   options.base     REST base (networks, accounts, projects).
	 * @param {string}                   options.header   Dialog title.
	 * @param {(item: Object) => string} options.question The question for an item.
	 * @param {(item: Object) => string} options.done     Said once deleted.
	 * @return {Object} DataViews action.
	 */
	const deleteAction = ( { base, header, question, done } ) => ( {
		id: 'delete',
		label: __( 'Delete', 'flaghoist-log' ),
		isDestructive: true,
		modalHeader: header,
		RenderModal: ( { items, closeModal } ) => (
			<DeleteConfirm
				message={ question( items[ 0 ] ) }
				onClose={ closeModal }
				onDelete={ async () => {
					await apiFetch( {
						path: `${ API }/${ base }/${ items[ 0 ].id }`,
						method: 'DELETE',
					} );
					closeModal();
					notify( 'success', done( items[ 0 ] ) );
					await load();
				} }
			/>
		),
	} );

	// Accounts.

	const accountFields = useMemo(
		() => [
			{
				id: 'label',
				type: 'text',
				label: __( 'Account', 'flaghoist-log' ),
				placeholder: __(
					'e.g. Mastodon, main profile',
					'flaghoist-log'
				),
				enableHiding: false,
				enableGlobalSearch: true,
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'handle',
				type: 'text',
				label: __( 'Handle', 'flaghoist-log' ),
				description: __(
					'Your own handle on this account, without the leading @ (name@server.example on the Fediverse). It builds profile links and tells your own posts from other people’s.',
					'flaghoist-log'
				),
				placeholder: 'name@server.example',
				enableGlobalSearch: true,
				isValid: { maxLength: 255 },
			},
			{
				id: 'network_id',
				type: 'integer',
				label: __( 'Network', 'flaghoist-log' ),
				elements: networkOptions,
				filterBy: { operators: [ 'is', 'isNot' ] },
				getValue: ( { item } ) => item.network_id || '',
				setValue: ( { value } ) => ( {
					network_id: Number( value ) || 0,
				} ),
				isValid: { required: true },
			},
			{
				id: 'workspace_id',
				type: 'integer',
				label: __( 'Project', 'flaghoist-log' ),
				elements: projectOptions,
				filterBy: { operators: [ 'is', 'isNot' ] },
				getValue: ( { item } ) => item.workspace_id ?? 0,
				setValue: ( { value } ) => ( {
					workspace_id: Number( value ) || 0,
				} ),
			},
			{
				id: 'profile_url',
				type: 'url',
				label: __( 'Profile address', 'flaghoist-log' ),
				description: __(
					'Optional: where your profile is, for the timeline’s “Posted on … as @you” line. Built from the handle when empty, but servers differ, so type it when that is not right.',
					'flaghoist-log'
				),
				placeholder: 'https://server.example/@name',
				enableSorting: false,
				isValid: { maxLength: 255 },
			},
			{
				id: 'retired',
				type: 'boolean',
				Edit: 'toggle',
				label: __( 'Retired', 'flaghoist-log' ),
				description: __(
					'No longer used: it keeps its log posts, and is offered last when logging a post.',
					'flaghoist-log'
				),
				elements: [
					{ value: true, label: __( 'Retired', 'flaghoist-log' ) },
					{ value: false, label: __( 'In use', 'flaghoist-log' ) },
				],
				filterBy: { operators: [ 'is' ] },
				render: ( { item } ) =>
					item.retired
						? __( 'Retired', 'flaghoist-log' )
						: __( 'In use', 'flaghoist-log' ),
			},
			{
				id: 'has_connection',
				type: 'boolean',
				label: __( 'Connection details', 'flaghoist-log' ),
				enableSorting: false,
				render: ( { item } ) =>
					item.has_connection
						? __( 'Saved', 'flaghoist-log' )
						: __( 'None', 'flaghoist-log' ),
			},
			{
				id: 'entry_count',
				type: 'integer',
				label: __( 'Log posts', 'flaghoist-log' ),
			},
		],
		[ networkOptions, projectOptions ]
	);

	const accountForm = ( account ) => (
		<FormModal
			title={
				account.id
					? __( 'Edit account', 'flaghoist-log' )
					: __( 'Add account', 'flaghoist-log' )
			}
			initial={ account }
			fields={ accountFields }
			fieldIds={ [
				'network_id',
				'label',
				'handle',
				'profile_url',
				'workspace_id',
				...( account.id ? [] : [ 'retired' ] ),
			] }
			submitLabel={
				account.id
					? __( 'Save account', 'flaghoist-log' )
					: __( 'Add account', 'flaghoist-log' )
			}
			onClose={ () => setEditing( null ) }
			onSubmit={ ( data ) =>
				save(
					{
						path: account.id
							? `${ API }/accounts/${ account.id }`
							: `${ API }/accounts`,
						method: 'POST',
						data: {
							label: data.label,
							network_id: data.network_id,
							workspace_id: data.workspace_id || 0,
							handle: data.handle || '',
							profile_url: data.profile_url || '',
							...( account.id
								? {}
								: { retired: !! data.retired } ),
						},
					},
					account.id
						? sprintf(
								/* translators: %s: account name. */
								__( 'Account “%s” saved.', 'flaghoist-log' ),
								data.label
							)
						: sprintf(
								/* translators: %s: account name. */
								__( 'Account “%s” added.', 'flaghoist-log' ),
								data.label
							)
				)
			}
		/>
	);

	const accountActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-log' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( { type: 'account', item } ),
		},
		{
			id: 'connection',
			label: __( 'Connection details', 'flaghoist-log' ),
			modalHeader: __( 'Connection details', 'flaghoist-log' ),
			RenderModal: ( { items, closeModal } ) => (
				<ConnectionForm
					account={ items[ 0 ] }
					network={ networks.find(
						( network ) => network.id === items[ 0 ].network_id
					) }
					onClose={ closeModal }
					onSaved={ ( forgotten ) => {
						closeModal();
						notify(
							'success',
							forgotten
								? sprintf(
										/* translators: %s: account name. */
										__(
											'Connection details of “%s” forgotten.',
											'flaghoist-log'
										),
										items[ 0 ].label
									)
								: sprintf(
										/* translators: %s: account name. */
										__(
											'Connection details of “%s” saved.',
											'flaghoist-log'
										),
										items[ 0 ].label
									)
						);
						load();
					} }
				/>
			),
		},
		{
			id: 'retire',
			label: __( 'Retire', 'flaghoist-log' ),
			isEligible: ( item ) => ! item.retired,
			callback: ( [ item ] ) => retire( item, true ),
		},
		{
			id: 'bring-back',
			label: __( 'Bring back', 'flaghoist-log' ),
			isEligible: ( item ) => item.retired,
			callback: ( [ item ] ) => retire( item, false ),
		},
		deleteAction( {
			base: 'accounts',
			header: __( 'Delete account', 'flaghoist-log' ),
			question: ( item ) =>
				sprintf(
					/* translators: %s: account name. */
					__(
						'Delete the account “%s” and its connection details? An account that still has log posts cannot be deleted: retire it instead.',
						'flaghoist-log'
					),
					item.label
				),
			done: ( item ) =>
				sprintf(
					/* translators: %s: account name. */
					__( 'Account “%s” deleted.', 'flaghoist-log' ),
					item.label
				),
		} ),
	];

	/**
	 * Retires an account, or brings it back.
	 *
	 * @param {Object}  account The account.
	 * @param {boolean} retired Retired.
	 */
	async function retire( account, retired ) {
		try {
			await apiFetch( {
				path: `${ API }/accounts/${ account.id }/retired`,
				method: 'POST',
				data: { retired },
			} );
			notify(
				'success',
				retired
					? sprintf(
							/* translators: %s: account name. */
							__( 'Account “%s” retired.', 'flaghoist-log' ),
							account.label
						)
					: sprintf(
							/* translators: %s: account name. */
							__(
								'Account “%s” is in use again.',
								'flaghoist-log'
							),
							account.label
						)
			);
			await load();
		} catch ( error ) {
			notify( 'error', error.message );
		}
	}

	// Networks.

	const networkFields = useMemo(
		() => [
			{
				id: 'label',
				type: 'text',
				label: __( 'Network', 'flaghoist-log' ),
				placeholder: __( 'e.g. Fediverse', 'flaghoist-log' ),
				description: __( 'Its name on the timeline.', 'flaghoist-log' ),
				enableHiding: false,
				enableGlobalSearch: true,
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'network_key',
				type: 'text',
				label: __( 'Key', 'flaghoist-log' ),
				placeholder: 'fediverse',
				description: __(
					'A short unique word: lowercase letters, digits, dashes and underscores. It is also the network’s archive address (/network/fediverse/): changing it moves that address.',
					'flaghoist-log'
				),
				enableGlobalSearch: true,
				isValid: {
					required: true,
					pattern: '^[a-z0-9_-]+$',
					maxLength: 60,
				},
			},
			{
				id: 'publisher',
				type: 'text',
				label: __( 'Protocol', 'flaghoist-log' ),
				description: __(
					'How a post is read from its address: a Fediverse server with the Mastodon-compatible API (Mastodon, Friendica, Akkoma, GoToSocial…), the AT Protocol (Bluesky and compatible providers), LinkedIn… One network per protocol is usually enough, even with accounts on several servers.',
					'flaghoist-log'
				),
				elements: PROTOCOLS,
				filterBy: { operators: [ 'is', 'isNot' ] },
				getValue: ( { item } ) => item.publisher ?? '',
			},
			{
				id: 'handle_style',
				type: 'text',
				label: __( 'Handle style', 'flaghoist-log' ),
				elements: HANDLE_STYLES,
				getValue: ( { item } ) => item.handle_style || 'simple',
			},
			{
				id: 'url_template',
				type: 'text',
				label: __( 'Profile address pattern', 'flaghoist-log' ),
				placeholder: 'https://example.com/{handle}',
				description: __(
					'For the simple handle style: {handle} is replaced with the account’s handle.',
					'flaghoist-log'
				),
				enableSorting: false,
				isVisible: ( item ) =>
					'simple' === ( item.handle_style || 'simple' ),
				isValid: { maxLength: 500 },
			},
			{
				id: 'example',
				type: 'text',
				label: __( 'Example handle', 'flaghoist-log' ),
				placeholder: __( 'name', 'flaghoist-log' ),
				enableSorting: false,
				isValid: { maxLength: 200 },
			},
			{
				id: 'content_style',
				type: 'text',
				label: __( 'Content style', 'flaghoist-log' ),
				description: CONTENT_STYLES.map(
					( style ) =>
						style.description &&
						sprintf(
							/* translators: 1: content style name, 2: its description. */
							_x(
								'%1$s: %2$s',
								'content style and description',
								'flaghoist-log'
							),
							style.label,
							style.description
						)
				)
					.filter( Boolean )
					.join( ' ' ),
				elements: CONTENT_STYLES.map( ( { value, label } ) => ( {
					value,
					label,
				} ) ),
				getValue: ( { item } ) => item.content_style || 'short_text',
			},
			{
				id: 'icon',
				type: 'text',
				label: __( 'Icon keyword', 'flaghoist-log' ),
				placeholder: 'mastodon',
				description: __(
					'A plain word for themes and code that style a network; the picture below is what the timeline shows.',
					'flaghoist-log'
				),
				enableSorting: false,
				isValid: { maxLength: 60 },
			},
			{
				id: 'icon_image',
				type: 'integer',
				label: __( 'Icon picture', 'flaghoist-log' ),
				description: __(
					'Shown before the network’s name in each timeline post: a small square picture, such as the network’s logo.',
					'flaghoist-log'
				),
				enableSorting: false,
				Edit: IconPictureEdit,
				render: ( { item } ) =>
					item.icon_image_url ? (
						<img
							className="flaghoist-log-icon"
							src={ item.icon_image_url }
							alt=""
							width={ 24 }
							height={ 24 }
						/>
					) : (
						'—'
					),
			},
			{
				id: 'account_count',
				type: 'integer',
				label: __( 'Accounts', 'flaghoist-log' ),
			},
		],
		[]
	);

	const networkForm = ( network ) => (
		<FormModal
			title={
				network.id
					? __( 'Edit network', 'flaghoist-log' )
					: __( 'Add network', 'flaghoist-log' )
			}
			initial={ network }
			fields={ networkFields }
			fieldIds={ [
				'label',
				'network_key',
				'publisher',
				'handle_style',
				'url_template',
				'example',
				'content_style',
				'icon',
				'icon_image',
			] }
			submitLabel={
				network.id
					? __( 'Save network', 'flaghoist-log' )
					: __( 'Add network', 'flaghoist-log' )
			}
			onClose={ () => setEditing( null ) }
			onSubmit={ ( data ) =>
				save(
					{
						path: network.id
							? `${ API }/networks/${ network.id }`
							: `${ API }/networks`,
						method: 'POST',
						data: {
							label: data.label,
							network_key: data.network_key,
							publisher: data.publisher ?? '',
							handle_style: data.handle_style || 'simple',
							url_template: data.url_template || '',
							example: data.example || '',
							content_style: data.content_style || 'short_text',
							icon: data.icon || '',
							icon_image: data.icon_image || 0,
						},
					},
					network.id
						? sprintf(
								/* translators: %s: network name. */
								__( 'Network “%s” saved.', 'flaghoist-log' ),
								data.label
							)
						: sprintf(
								/* translators: %s: network name. */
								__( 'Network “%s” added.', 'flaghoist-log' ),
								data.label
							)
				)
			}
		/>
	);

	const networkActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-log' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( { type: 'network', item } ),
		},
		deleteAction( {
			base: 'networks',
			header: __( 'Delete network', 'flaghoist-log' ),
			question: ( item ) =>
				sprintf(
					/* translators: %s: network name. */
					__(
						'Delete the network “%s”? A network that still has accounts cannot be deleted.',
						'flaghoist-log'
					),
					item.label
				),
			done: ( item ) =>
				sprintf(
					/* translators: %s: network name. */
					__( 'Network “%s” deleted.', 'flaghoist-log' ),
					item.label
				),
		} ),
	];

	// Projects.

	const projectFields = useMemo(
		() => [
			{
				id: 'name',
				type: 'text',
				label: __( 'Project', 'flaghoist-log' ),
				placeholder: __( 'e.g. My company', 'flaghoist-log' ),
				enableHiding: false,
				enableGlobalSearch: true,
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'slug',
				type: 'text',
				label: __( 'Address word', 'flaghoist-log' ),
				description: __(
					'The project archive’s address (/project/my-company/). Made from the name when empty.',
					'flaghoist-log'
				),
				isValid: { maxLength: 200 },
			},
			{
				id: 'color',
				type: 'color',
				label: __( 'Colour', 'flaghoist-log' ),
				description: __(
					'Optional, as #rrggbb: tells projects apart.',
					'flaghoist-log'
				),
				enableSorting: false,
				isValid: { pattern: '^(#[0-9a-fA-F]{6})?$' },
			},
			{
				id: 'account_count',
				type: 'integer',
				label: __( 'Accounts', 'flaghoist-log' ),
			},
		],
		[]
	);

	const projectForm = ( project ) => (
		<FormModal
			title={
				project.id
					? __( 'Edit project', 'flaghoist-log' )
					: __( 'Add project', 'flaghoist-log' )
			}
			initial={ project }
			fields={ projectFields }
			fieldIds={ [ 'name', 'slug', 'color' ] }
			submitLabel={
				project.id
					? __( 'Save project', 'flaghoist-log' )
					: __( 'Add project', 'flaghoist-log' )
			}
			onClose={ () => setEditing( null ) }
			onSubmit={ ( data ) =>
				save(
					{
						path: project.id
							? `${ API }/projects/${ project.id }`
							: `${ API }/projects`,
						method: 'POST',
						data: {
							name: data.name,
							slug: data.slug || '',
							color: data.color || '',
						},
					},
					project.id
						? sprintf(
								/* translators: %s: project name. */
								__( 'Project “%s” saved.', 'flaghoist-log' ),
								data.name
							)
						: sprintf(
								/* translators: %s: project name. */
								__( 'Project “%s” added.', 'flaghoist-log' ),
								data.name
							)
				)
			}
		/>
	);

	const projectActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-log' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( { type: 'project', item } ),
		},
		deleteAction( {
			base: 'projects',
			header: __( 'Delete project', 'flaghoist-log' ),
			question: ( item ) =>
				sprintf(
					/* translators: %s: project name. */
					__(
						'Delete the project “%s”? A project that still has accounts cannot be deleted.',
						'flaghoist-log'
					),
					item.name
				),
			done: ( item ) =>
				sprintf(
					/* translators: %s: project name. */
					__( 'Project “%s” deleted.', 'flaghoist-log' ),
					item.name
				),
		} ),
	];

	const startTab = new URLSearchParams( window.location.search ).get( 'tab' );

	const tabs = [
		{ name: 'accounts', title: __( 'Accounts', 'flaghoist-log' ) },
		{ name: 'networks', title: __( 'Networks', 'flaghoist-log' ) },
		{ name: 'projects', title: __( 'Projects', 'flaghoist-log' ) },
	];

	const renderTab = ( tab ) => {
		if ( 'networks' === tab.name ) {
			return (
				<ListCard
					// One list per tab: without a key React keeps the first tab's view (its columns) when the tab changes.
					key={ tab.name }
					title={ __( 'Networks', 'flaghoist-log' ) }
					addLabel={ __( 'Add network', 'flaghoist-log' ) }
					onAdd={ () =>
						setEditing( {
							type: 'network',
							item: {
								publisher: '',
								handle_style: 'simple',
								content_style: 'short_text',
							},
						} )
					}
					intro={
						<p>
							{ __(
								'The places you post to. Nothing is pre-loaded: add the ones you use. A network is a protocol, not one server: your accounts on several Fediverse servers can share one network.',
								'flaghoist-log'
							) }
						</p>
					}
					items={ state.networks }
					fields={ networkFields }
					actions={ networkActions }
					defaultView={ {
						type: 'table',
						search: '',
						filters: [],
						page: 1,
						perPage: 20,
						sort: { field: 'label', direction: 'asc' },
						titleField: 'label',
						fields: [
							'icon_image',
							'network_key',
							'publisher',
							'account_count',
						],
						layout: {},
					} }
					searchLabel={ __( 'Search networks', 'flaghoist-log' ) }
					empty={ __(
						'No network yet: add the first one.',
						'flaghoist-log'
					) }
				/>
			);
		}
		if ( 'projects' === tab.name ) {
			return (
				<ListCard
					// One list per tab: without a key React keeps the first tab's view (its columns) when the tab changes.
					key={ tab.name }
					title={ __( 'Projects', 'flaghoist-log' ) }
					addLabel={ __( 'Add project', 'flaghoist-log' ) }
					onAdd={ () =>
						setEditing( { type: 'project', item: { color: '' } } )
					}
					intro={
						<p>
							{ __(
								'Brands or projects your accounts belong to. Each has its archive on the timeline; the lists here filter by project.',
								'flaghoist-log'
							) }
						</p>
					}
					items={ state.projects }
					fields={ projectFields }
					actions={ projectActions }
					defaultView={ {
						type: 'table',
						search: '',
						filters: [],
						page: 1,
						perPage: 20,
						sort: { field: 'name', direction: 'asc' },
						titleField: 'name',
						fields: [ 'slug', 'color', 'account_count' ],
						layout: {},
					} }
					searchLabel={ __( 'Search projects', 'flaghoist-log' ) }
					empty={ __( 'No project yet.', 'flaghoist-log' ) }
				/>
			);
		}
		return (
			<ListCard
				// One list per tab: without a key React keeps the first tab's view (its columns) when the tab changes.
				key={ tab.name }
				title={ __( 'Accounts', 'flaghoist-log' ) }
				addLabel={ __( 'Add account', 'flaghoist-log' ) }
				onAdd={
					networks.length
						? () =>
								setEditing( {
									type: 'account',
									item: {
										network_id: networks[ 0 ].id,
										workspace_id: 0,
										retired: false,
									},
								} )
						: null
				}
				intro={
					<>
						<p>
							{ __(
								'Your own profiles on each network: who posted, for the timeline’s “Posted on … as @you” line. A retired account keeps its entries.',
								'flaghoist-log'
							) }
						</p>
						{ null !== state.networks && ! networks.length && (
							<Notice status="info" isDismissible={ false }>
								{ __(
									'Add a network first, in the Networks tab: an account belongs to one.',
									'flaghoist-log'
								) }
							</Notice>
						) }
					</>
				}
				items={ state.accounts }
				fields={ accountFields }
				actions={ accountActions }
				defaultView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 20,
					sort: { field: 'label', direction: 'asc' },
					titleField: 'label',
					fields: [
						'handle',
						'network_id',
						'workspace_id',
						'retired',
						'has_connection',
						'entry_count',
					],
					layout: {},
				} }
				searchLabel={ __( 'Search accounts', 'flaghoist-log' ) }
				empty={ __( 'No account yet.', 'flaghoist-log' ) }
			/>
		);
	};

	// Inside Log settings, its tab bar chooses the list: one list, no tabs of its own.
	const pageTab = TAB_NAMES.includes( CONFIG.tab ) ? CONFIG.tab : '';
	if ( pageTab ) {
		return (
			<div className="flaghoist-log-registry">
				{ notice }
				{ renderTab( tabs.find( ( tab ) => tab.name === pageTab ) ) }
				{ 'account' === editing?.type && accountForm( editing.item ) }
				{ 'network' === editing?.type && networkForm( editing.item ) }
				{ 'project' === editing?.type && projectForm( editing.item ) }
			</div>
		);
	}

	return (
		<div className="flaghoist-log-registry">
			{ notice }
			<TabPanel
				className="flaghoist-log-tabs"
				tabs={ tabs }
				initialTabName={
					TAB_NAMES.includes( startTab ) ? startTab : 'accounts'
				}
				onSelect={ ( name ) => {
					const url = new URL( window.location.href );
					url.searchParams.set( 'tab', name );
					window.history.replaceState( null, '', url );
				} }
			>
				{ renderTab }
			</TabPanel>
			{ 'account' === editing?.type && accountForm( editing.item ) }
			{ 'network' === editing?.type && networkForm( editing.item ) }
			{ 'project' === editing?.type && projectForm( editing.item ) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-log-registry' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
