// @vitest-environment jsdom
/**
 * The TypeScript projector against the vectors shared with the PHP projector.
 */
import { parse } from '@wordpress/block-serialization-default-parser';
import { describe, expect, it } from 'vitest';
import {
	createDomExtractor,
	joinUnits,
	pathIds,
	projectParsed,
} from '../../plugin/nibtrace-human-written/src/projection/project';
import vectors from '../vectors/projection.json';

describe( 'projector', () => {
	const extract = createDomExtractor( document );

	it.each( vectors.cases )( '$name', ( { html, units } ) => {
		expect( projectParsed( parse( html ), pathIds, extract ) ).toEqual(
			units
		);
	} );

	it( 'names units by block path and segment, in document order', () => {
		const html =
			'<!-- wp:group --><div><!-- wp:paragraph --><p>Inner</p><!-- /wp:paragraph -->Tail</div><!-- /wp:group -->';
		const units = projectParsed( parse( html ), pathIds, extract );

		expect( units.map( ( unit ) => unit.id ) ).toEqual( [
			'0.0#0',
			'0#1',
		] );
		expect( joinUnits( units ) ).toBe( 'Inner\nTail' );
	} );

	it( 'uses the ids the caller gives each block path', () => {
		const html = '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->';
		const units = projectParsed(
			parse( html ),
			( path ) => `client-${ path.join( '-' ) }`,
			extract
		);

		expect( units ).toEqual( [
			{ id: 'client-0#0', text: 'Text', excluded: false },
		] );
	} );
} );
