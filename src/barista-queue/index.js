import { registerBlockType } from '@wordpress/blocks';

import './style.scss';
import Edit from './edit';
import metadata from './block.json';

// Dynamic block: the queue is drawn live on the page, nothing is saved in post content.
registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
