/**
 * Parts the admin screens share: their configuration, and a notice that screen readers also hear.
 */
import { Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';

/** The screens' configuration (Admin::config()). */
export const CONFIG = window.flaghoistLogAdmin || {};

/** The REST namespace. */
export const API = '/flaghoist-log/v1';

/**
 * A notice line that screen readers also hear.
 *
 * @return {Array} [ notice element, notify( status, message, actions ) ].
 */
export function useNotice() {
	const [ notice, setNotice ] = useState( null );
	const notify = useCallback( ( status, message, actions = [] ) => {
		setNotice( message ? { status, message, actions } : null );
		if ( message ) {
			speak( message, 'error' === status ? 'assertive' : 'polite' );
		}
	}, [] );
	const element = notice ? (
		<Notice
			status={ notice.status }
			actions={ notice.actions }
			onRemove={ () => setNotice( null ) }
			className="flaghoist-log-notice"
		>
			{ notice.message }
		</Notice>
	) : null;
	return [ element, notify ];
}

/**
 * The actions (links) of a REST error, for a notice.
 *
 * @param {Object} error Error from apiFetch.
 * @return {Array} [ { label, url } ].
 */
export function errorActions( error ) {
	return Array.isArray( error?.data?.actions ) ? error.data.actions : [];
}
