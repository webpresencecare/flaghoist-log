/**
 * What the entry blocks share in the editor: the entry of a block's context
 * (a Query Loop item, the thread), and one block's preview, the same HTML the
 * site prints (Blocks::build_*() through the preview store), on the block's own
 * wrapper so its design settings show as they will on the site. In a template
 * (no entry) a block says what it stands for, dimmed.
 */
import { useBlockProps } from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import { entryId } from './entry-id';
import { STORE } from './store';
import './editor.scss';

export { entryId };

/**
 * The timeline entry of a block's context: undefined while loading, null when
 * there is none (a template, another post type).
 *
 * @param {Object} context Block context.
 * @return {Object|null|undefined} The entry's preview data.
 */
export function useEntry( context ) {
	const id = entryId( context );
	return useSelect(
		( select ) => ( id ? select( STORE ).getEntry( id ) : null ),
		[ id ]
	);
}

/**
 * Wrapper attributes from the server's parts, safe in the editor (no link:
 * a click must select the block, not leave the editor).
 *
 * @param {Object} attrs The parts' attributes.
 * @return {Object} Attributes for React.
 */
export function safeAttrs( attrs ) {
	const out = {};
	Object.entries( attrs || {} ).forEach( ( [ key, value ] ) => {
		if ( ! [ 'href', 'target', 'rel' ].includes( key ) ) {
			out[ key ] = value;
		}
	} );
	return out;
}

/**
 * Keeps clicks on links inside a preview in the editor.
 *
 * @param {Event} event Click.
 */
export function stopLinks( event ) {
	if ( event.target.closest( 'a' ) ) {
		event.preventDefault();
	}
}

/**
 * One entry block: the server's parts on the block's wrapper; or what the
 * block stands for (template), or that this entry has nothing of the kind.
 *
 * @param {Object} props
 * @param {Object} props.context     Block context.
 * @param {string} props.part        Key of the parts in the preview data.
 * @param {string} props.placeholder What the block shows, in words.
 * @param {string} props.empty       Text when the entry has none.
 * @return {Element} Preview.
 */
export function EntryPart( { context, part, placeholder, empty } ) {
	const entry = useEntry( context );
	const parts = entry?.parts?.[ part ] || null;
	let className = 'flaghoist-log-placeholder';
	if ( parts ) {
		className = parts.class;
	} else if ( entry ) {
		className = 'flaghoist-log-empty';
	}
	const blockProps = useBlockProps( {
		className,
		...( parts ? safeAttrs( parts.attrs ) : {} ),
	} );
	if ( parts ) {
		const Tag = 'a' === parts.tag ? 'div' : parts.tag;
		return (
			<Tag
				{ ...blockProps }
				onClickCapture={ stopLinks }
				dangerouslySetInnerHTML={ { __html: parts.inner } }
			/>
		);
	}
	let text = placeholder;
	if ( entry ) {
		text = empty;
	} else if ( undefined === entry ) {
		text = __( 'Loading…', 'flaghoist-log' );
	}
	return (
		<div { ...blockProps }>
			<span>{ text }</span>
		</div>
	);
}

/**
 * The edit component of an entry block.
 *
 * @param {string} part        Parts key.
 * @param {string} placeholder Template text.
 * @param {string} empty       Text when the entry has none.
 * @return {(props: Object) => Element} Edit component.
 */
export function entryEdit( part, placeholder, empty ) {
	return function Edit( { context } ) {
		return (
			<EntryPart
				context={ context }
				part={ part }
				placeholder={ placeholder }
				empty={ empty }
			/>
		);
	};
}
