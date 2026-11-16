/**
 * The block editor adapter (PLAN.md section 5): the post being edited, its blocks and the
 * text units they project to, through public data-store selectors only.
 */
import { parse } from '@wordpress/block-serialization-default-parser';
import { serialize } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { select, subscribe } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';

import type { ExtractText, ParsedBlock, Unit } from '../projection/project';
import { projectParsed } from '../projection/project';

/** The part of a block the recorder reads. */
export interface EditorBlock {
	readonly clientId: string;
	readonly innerBlocks: readonly EditorBlock[];
}

/** The post the editor is showing. */
export interface EditedPost {
	readonly id: number;
	readonly type: string;
}

interface CoreSelectors {
	getEditedEntityRecord: (
		kind: 'postType',
		name: string,
		id: number
	) => { blocks?: unknown; content?: unknown } | false | undefined;
	getEntityRecord: (
		kind: 'postType',
		name: string,
		id: number
	) => { content?: { raw?: unknown } } | null | undefined;
}

interface EditorSelectors {
	getCurrentPostId: () => number | string | null;
	getCurrentPostType: () => string | null;
}

/**
 * Reads the editor through the `core` data store, never the block editor store, which can hold
 * revision or template content.
 */
export class BlockEditorAdapter {
	private readonly cache = new WeakMap< EditorBlock, Unit[] >();

	/**
	 * @param extract Text extraction of the projector.
	 */
	constructor( private readonly extract: ExtractText ) {}

	/**
	 * The post being edited, once the editor knows it and has loaded its record.
	 */
	post(): EditedPost | null {
		const editor = select( editorStore ) as unknown as EditorSelectors;
		const id = Number( editor.getCurrentPostId() );
		const type = editor.getCurrentPostType();
		if ( ! Number.isInteger( id ) || id < 1 || typeof type !== 'string' ) {
			return null;
		}
		const core = select( coreStore ) as unknown as CoreSelectors;
		return core.getEntityRecord( 'postType', type, id )
			? { id, type }
			: null;
	}

	/**
	 * The edited blocks, or undefined until the editor has its first blocks value.
	 *
	 * @param post Post.
	 */
	blocks( post: EditedPost ): readonly EditorBlock[] | undefined {
		const core = select( coreStore ) as unknown as CoreSelectors;
		const record = core.getEditedEntityRecord(
			'postType',
			post.type,
			post.id
		);
		const blocks = record ? record.blocks : undefined;
		return Array.isArray( blocks )
			? ( blocks as readonly EditorBlock[] )
			: undefined;
	}

	/**
	 * The content the session starts from: the edited blocks serialised, or the edited or saved
	 * content while the editor has no blocks value yet.
	 *
	 * @param post   Post.
	 * @param blocks Edited blocks, if any.
	 */
	startContent(
		post: EditedPost,
		blocks: readonly EditorBlock[] | undefined
	): string {
		if ( blocks ) {
			return blocks
				.map( ( block ) => this.serializeBlock( block ) )
				.join( '\n\n' );
		}
		const core = select( coreStore ) as unknown as CoreSelectors;
		const edited = core.getEditedEntityRecord(
			'postType',
			post.type,
			post.id
		);
		if ( edited && typeof edited.content === 'string' ) {
			return edited.content;
		}
		const raw = core.getEntityRecord( 'postType', post.type, post.id )
			?.content?.raw;
		return typeof raw === 'string' ? raw : '';
	}

	/**
	 * Projects blocks into units. A block is projected again only when its object changed;
	 * unit ids are the blocks' clientIds.
	 *
	 * @param blocks Edited blocks.
	 */
	project( blocks: readonly EditorBlock[] ): Unit[] {
		const units: Unit[] = [];
		for ( const block of blocks ) {
			let cached = this.cache.get( block );
			if ( ! cached ) {
				cached = this.projectBlock( block );
				this.cache.set( block, cached );
			}
			units.push( ...cached );
		}
		return units;
	}

	/**
	 * Calls the listener on every change of the `core` store.
	 *
	 * @param listener Listener.
	 * @return Unsubscribe function.
	 */
	subscribe( listener: () => void ): () => void {
		return subscribe( listener, coreStore );
	}

	/**
	 * Serialises one top-level block and reads it back with the default parser, as the PHP
	 * projector reads the saved content.
	 *
	 * @param block Top-level block.
	 */
	private projectBlock( block: EditorBlock ): Unit[] {
		const parsed = parse( this.serializeBlock( block ) ) as ParsedBlock[];
		const idFor = ( path: readonly number[] ): string => {
			if ( path[ 0 ] !== 0 ) {
				return `${ block.clientId }/extra-${ path.join( '.' ) }`;
			}
			let current: EditorBlock | undefined = block;
			for ( const index of path.slice( 1 ) ) {
				current = current?.innerBlocks[ index ];
			}
			return (
				current?.clientId ?? `${ block.clientId }/${ path.join( '.' ) }`
			);
		};
		return projectParsed( parsed, idFor, this.extract );
	}

	private serializeBlock( block: EditorBlock ): string {
		return serialize( block as Parameters< typeof serialize >[ 0 ] );
	}
}
