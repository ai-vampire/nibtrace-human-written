/**
 * The reader badge in the block editor (PLAN.md section 9, M6): a placeholder that says what
 * readers see in its place. The badge itself is rendered by the server, for readers only, so
 * the block saves nothing of its own. This script loads in every block editor, the site editor
 * included, apart from the recorder.
 */
import { useBlockProps } from '@wordpress/block-editor';
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

import metadata from '../../blocks/badge/block.json';

/** A badge with a check mark, as the block's icon in the inserter. */
const icon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
		focusable="false"
	>
		<path d="M12 3 4.5 6v5.6c0 4.4 3.1 8.5 7.5 9.4 4.4-.9 7.5-5 7.5-9.4V6L12 3Zm0 1.6 6 2.4v4.6c0 3.6-2.5 7-6 7.9-3.5-.9-6-4.3-6-7.9V7l6-2.4Zm-1 9.7-2.3-2.3-1.1 1.1 3.4 3.4 5.6-5.6-1.1-1.1-4.5 4.5Z" />
	</svg>
);

/**
 * The block in the editor.
 */
function Edit() {
	const blockProps = useBlockProps( {
		className: 'nibtrace-badge-placeholder',
	} );
	return (
		<div { ...blockProps }>
			<p>
				<strong>
					{ __( 'Writing record', 'nibtrace-human-written' ) }
				</strong>
			</p>
			<p>
				{ __(
					'Readers see here how the post was written, when the site places the badge where this block is (Settings > Nibtrace) and the post’s writing record allows it.',
					'nibtrace-human-written'
				) }
			</p>
		</div>
	);
}

registerBlockType( metadata, {
	icon,
	edit: Edit,
	save: () => null,
} );
