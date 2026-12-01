/**
 * The text check of the evidence page against the vectors shared with the PHP tests, and the
 * check's outcome on a small post.
 */
import { describe, expect, it } from 'vitest';

import {
	checkText,
	hashParagraph,
	hmacKey,
	normaliseParagraph,
	splitParagraphs,
	wellFormed,
} from '../../plugin/nibtrace-human-written/src/evidence-page/check';
import { countableLength } from '../../plugin/nibtrace-human-written/src/projection/text';
import vectors from '../vectors/text-check.json';

const subtle = globalThis.crypto.subtle;

describe( 'the normal form of the text check', () => {
	it.each( vectors.normalise )( '$name', ( { text, nfc, expected } ) => {
		expect( normaliseParagraph( text, nfc ) ).toBe( expected );
	} );

	it.each( vectors.paragraphs )( '$name', ( { text, nfc, expected } ) => {
		expect( splitParagraphs( text, nfc ) ).toEqual( expected );
	} );

	it.each( vectors.hashes )(
		'hashes "$paragraph" as PHP does',
		async ( { paragraph, hash } ) => {
			const key = await hmacKey( vectors.salt, subtle );
			expect( await hashParagraph( paragraph, key, subtle ) ).toBe(
				hash
			);
		}
	);
} );

describe( 'the text check', () => {
	const salt = vectors.salt;
	const post = [
		'The first paragraph of the post has enough characters to be checked.',
		"The second paragraph says something else, and it's long enough too.",
		'Too short.',
	];

	async function dataFor( paragraphs: readonly string[] ) {
		const key = await hmacKey( salt, subtle );
		const hashes = await Promise.all(
			paragraphs
				.map( ( text ) => normaliseParagraph( text, true ) )
				.filter( ( text ) => text.replace( /\s/g, '' ).length >= 30 )
				.map( ( text ) => hashParagraph( text, key, subtle ) )
		);
		return { salt, nfc: true, minimum: 30, hashes: hashes.sort() };
	}

	it( 'finds the received text whole, whatever happened to its quotes and spaces', async () => {
		const data = await dataFor( post );
		const received =
			'The first  paragraph of the post has enough characters to be checked.\r\n\r\n' +
			'The second paragraph says something else, and it' +
			String.fromCodePoint( 0x2019 ) +
			's long enough too.\n' +
			'Too short.';

		expect( await checkText( received, data, subtle ) ).toEqual( {
			checked: 2,
			unmatched: 0,
			tooShort: 1,
			percent: 100,
		} );
	} );

	it( 'reports an edited paragraph and the share of the text that matches', async () => {
		const data = await dataFor( post );
		const kept = post[ 0 ] ?? '';
		const edited =
			'The second paragraph says something different, and it is long enough.';

		const outcome = await checkText(
			`${ kept }\n${ edited }`,
			data,
			subtle
		);

		expect( outcome.checked ).toBe( 2 );
		expect( outcome.unmatched ).toBe( 1 );
		expect( outcome.percent ).toBe(
			Math.floor(
				( countableLength( kept ) * 100 ) /
					( countableLength( kept ) + countableLength( edited ) )
			)
		);
	} );

	it( 'has nothing to check in short lines alone', async () => {
		expect(
			await checkText( 'Yes.\nNo.', await dataFor( post ), subtle )
		).toEqual( { checked: 0, unmatched: 0, tooShort: 2, percent: null } );
	} );

	it( 'checks every paragraph when one holds half of a surrogate pair', async () => {
		const broken = `${ post[ 1 ] ?? '' } ${ String.fromCharCode( 0xd83d ) }`;

		const outcome = await checkText(
			`${ post[ 0 ] ?? '' }\n${ broken }`,
			await dataFor( post ),
			subtle
		);

		expect( outcome ).toMatchObject( {
			checked: 2,
			unmatched: 1,
			tooShort: 0,
		} );
	} );
} );

describe( 'wellFormed', () => {
	const high = String.fromCharCode( 0xd83d );
	const low = String.fromCharCode( 0xde00 );
	const replacement = String.fromCharCode( 0xfffd );

	it( 'replaces lone surrogates and keeps pairs', () => {
		expect( wellFormed( `a${ high }b${ low }c${ high }${ low }` ) ).toBe(
			`a${ replacement }b${ replacement }c${ high }${ low }`
		);
	} );

	it( 'replaces a high surrogate at the very end', () => {
		expect( wellFormed( `end${ high }` ) ).toBe( `end${ replacement }` );
	} );
} );
