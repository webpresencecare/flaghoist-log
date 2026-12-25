/**
 * Block `flaghoist-log/thread`: registration (attributes, supports and assets come
 * from block.json; the icon from `@wordpress/icons`). Dynamic: render.php writes
 * the HTML, the inner blocks are saved.
 */
import { registerBlockType } from '@wordpress/blocks';
import { InnerBlocks } from '@wordpress/block-editor';
import { formatListNumbered as icon } from '@wordpress/icons';

import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	icon,
	edit: Edit,
	save: () => <InnerBlocks.Content />,
} );
