/**
 * Block `flaghoist-log/reference`: registration (attributes, supports and assets come
 * from block.json; the icon from `@wordpress/icons`). Dynamic: render.php writes
 * the HTML.
 */
import { registerBlockType } from '@wordpress/blocks';
import { commentReplyLink as icon } from '@wordpress/icons';

import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	icon,
	edit: Edit,
	save: () => null,
} );
