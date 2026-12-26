/**
 * The timeline entries the editor shows, from GET /flaghoist-log/v1/block-preview
 * (includes/class-block-preview.php).
 *
 * Every block of every entry in a Query Loop asks `getEntry( id )`; the ids
 * asked for in the same moment go out as ONE request (up to 50 ids), and each
 * answer is kept for the session. `null` = not a timeline entry (or not readable).
 * `getYearIndex()` answers the year index's parts.
 *
 * Each block's script and the bindings script bundle this module: the first
 * one to run registers the store, the others find it by its name.
 */
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, register, select } from '@wordpress/data';

export const STORE = 'flaghoist-log/preview';
export const POST_TYPE = 'flaghoist_log_post';

const ROUTE = '/flaghoist-log/v1/block-preview';
const BATCH = 50;

const pending = new Map();
let timer = null;

function flush( dispatch ) {
	timer = null;
	const batch = Array.from( pending.keys() ).slice( 0, BATCH );
	const waiting = batch.map( ( id ) => pending.get( id ) );
	batch.forEach( ( id ) => pending.delete( id ) );
	if ( pending.size ) {
		timer = setTimeout( () => flush( dispatch ), 0 );
	}
	const done = ( answer ) =>
		batch.forEach( ( id, i ) => {
			dispatch.receiveEntry( id, answer?.[ id ] ?? null );
			waiting[ i ]();
		} );
	apiFetch( { path: ROUTE + '?ids=' + batch.join( ',' ) } )
		.then( done )
		.catch( () => done( null ) );
}

const store = createReduxStore( STORE, {
	reducer( state = { entries: {}, years: undefined }, action ) {
		switch ( action.type ) {
			case 'RECEIVE_ENTRY':
				return {
					...state,
					entries: { ...state.entries, [ action.id ]: action.entry },
				};
			case 'RECEIVE_YEARS':
				return { ...state, years: action.parts };
		}
		return state;
	},
	actions: {
		receiveEntry( id, entry ) {
			return { type: 'RECEIVE_ENTRY', id, entry };
		},
		receiveYears( parts ) {
			return { type: 'RECEIVE_YEARS', parts };
		},
	},
	selectors: {
		getEntry( state, id ) {
			return state.entries[ id ];
		},
		getYearIndex( state ) {
			return state.years;
		},
	},
	resolvers: {
		getEntry:
			( id ) =>
			( { dispatch } ) =>
				new Promise( ( resolve ) => {
					if ( ! id ) {
						resolve();
						return;
					}
					pending.set( id, resolve );
					if ( ! timer ) {
						timer = setTimeout( () => flush( dispatch ), 20 );
					}
				} ),
		getYearIndex:
			() =>
			async ( { dispatch } ) => {
				try {
					const answer = await apiFetch( { path: ROUTE + '/years' } );
					dispatch.receiveYears( answer?.parts ?? null );
				} catch {
					dispatch.receiveYears( null );
				}
			},
	},
} );

if ( ! select( STORE ) ) {
	register( store );
}
