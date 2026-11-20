import { describe, expect, it, vi } from 'vitest';

import type { RecordDeletion } from '../../plugin/nibtrace-human-written/src/record/controller';
import { RecordingController } from '../../plugin/nibtrace-human-written/src/record/controller';
import { isRecordingOn } from '../../plugin/nibtrace-human-written/src/record/preferences';
import type {
	Recorder,
	RecorderStatus,
} from '../../plugin/nibtrace-human-written/src/record/recorder';

vi.mock( '../../plugin/nibtrace-human-written/src/record/preferences', () => ( {
	isRecordingOn: vi.fn( async () => true ),
	setRecording: vi.fn( async ( on: boolean ) => on ),
} ) );

/**
 * A recorder that only logs what the controller asks of it.
 *
 * @param log Log of the calls.
 */
function fakeRecorder( log: string[] ): Recorder {
	const status: RecorderStatus = {
		phase: 'recording',
		sending: 'ok',
		canvas: 'ok',
		storage: 'ok',
		stopReason: null,
	};
	return {
		status,
		subscribe: () => () => undefined,
		start: async () => {
			log.push( 'start' );
		},
		stop: async () => {
			log.push( 'stop' );
		},
		discard: () => {
			log.push( 'discard' );
		},
		beforeSave: async () => undefined,
	} as unknown as Recorder;
}

/**
 * A deletion that logs and answers as given.
 *
 * @param log    Log of the calls.
 * @param answer What the server answers: a count, or an error to reject with.
 */
function deletion( log: string[], answer: number | object ): RecordDeletion {
	return {
		deleteRecord: async ( post ) => {
			log.push( `delete:${ post }` );
			if ( typeof answer !== 'number' ) {
				throw answer;
			}
			return answer;
		},
		forgetUnsent: ( post ) => {
			log.push( `forget:${ post }` );
		},
	};
}

describe( 'RecordingController.deleteRecord', () => {
	it( 'deletes on the server first, then drops what the recorder has not sent and records on in a new session', async () => {
		const log: string[] = [];
		const controller = new RecordingController(
			() => fakeRecorder( log ),
			deletion( log, 2 )
		);
		await controller.init();

		expect( await controller.deleteRecord( 7 ) ).toBe( 2 );

		expect( log ).toEqual( [
			'start',
			'delete:7',
			'discard',
			'forget:7',
			'start',
		] );
		expect( controller.getState().kind ).toBe( 'on' );
	} );

	it( 'changes nothing in the tab when the server does not delete', async () => {
		const log: string[] = [];
		const controller = new RecordingController(
			() => fakeRecorder( log ),
			deletion( log, { code: 'fetch_error' } )
		);
		await controller.init();

		await expect( controller.deleteRecord( 7 ) ).rejects.toEqual( {
			code: 'fetch_error',
		} );

		expect( log ).toEqual( [ 'start', 'delete:7' ] );
		expect( controller.getState().kind ).toBe( 'on' );
	} );

	it( 'forgets the unsent batches and starts no recorder while recording is off', async () => {
		vi.mocked( isRecordingOn ).mockResolvedValueOnce( false );
		const log: string[] = [];
		const controller = new RecordingController(
			() => fakeRecorder( log ),
			deletion( log, 1 )
		);
		await controller.init();

		await controller.deleteRecord( 7 );

		expect( log ).toEqual( [ 'delete:7', 'forget:7' ] );
		expect( controller.getState().kind ).toBe( 'off' );
	} );
} );
