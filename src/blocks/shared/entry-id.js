/**
 * The timeline entry id of a block context, 0 when there is none (a template,
 * another post type). Shared by the blocks and the bindings source.
 */
import { POST_TYPE } from './store';

/**
 * @param {Object} context Block context.
 * @return {number} Entry id.
 */
export function entryId( context ) {
	return context?.postId &&
		( ! context.postType || POST_TYPE === context.postType )
		? Number( context.postId )
		: 0;
}
