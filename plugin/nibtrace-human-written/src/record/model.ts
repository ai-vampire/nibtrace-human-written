/**
 * Data shapes of the writing record, shared with the PHP side (includes/Recording). Positions
 * and lengths are Unicode code points.
 */
import type { Unit } from '../projection/project';

/** Where a character of the current text came from (PLAN.md section 3.2). */
export type Origin = 'typed' | 'pasted' | 'unattributed' | 'unrecorded';

export const ORIGINS: readonly Origin[] = [
	'typed',
	'pasted',
	'unattributed',
	'unrecorded',
];

/** Run-length encoded origins: [length in code points, origin]. */
export type Run = readonly [ number, Origin ];

/** One change to the unit list, with the origins of any inserted text. */
export type Op =
	| { readonly op: 'rename'; readonly from: string; readonly to: string }
	| { readonly op: 'remove'; readonly id: string }
	| {
			readonly op: 'exclude';
			readonly id: string;
			readonly excluded: boolean;
	  }
	| {
			readonly op: 'edit';
			readonly id: string;
			readonly at: number;
			readonly del: number;
			readonly ins: string;
			readonly runs: readonly Run[];
			readonly moved?: true;
	  }
	| {
			readonly op: 'insert';
			readonly id: string;
			readonly after: string | null;
			readonly text: string;
			readonly excluded: boolean;
			readonly runs: readonly Run[];
			readonly moved?: true;
	  }
	| {
			readonly op: 'move';
			readonly id: string;
			readonly after: string | null;
	  };

/**
 * Counts of input events in one sample window. Counts only: no key identities and no key
 * timings are kept (decision V2).
 */
export interface EventCounts {
	/** Text-input events that count as typing (PLAN.md section 3.2, typed). */
	typedEvents: number;
	/** Countable characters those events carried. */
	typedChars: number;
	/** Largest of those events, in code points. */
	maxTypedChunk: number;
	/** insertText events with no key press before them (execCommand, injected text). */
	unkeyedTextEvents: number;
	unkeyedChars: number;
	deleteEvents: number;
	pasteEvents: number;
	dropEvents: number;
	cutEvents: number;
	undoKeys: number;
	compositionEvents: number;
}

/**
 * Returns a sample window's counts before any event.
 */
export function emptyCounts(): EventCounts {
	return {
		typedEvents: 0,
		typedChars: 0,
		maxTypedChunk: 0,
		unkeyedTextEvents: 0,
		unkeyedChars: 0,
		deleteEvents: 0,
		pasteEvents: 0,
		dropEvents: 0,
		cutEvents: 0,
		undoKeys: 0,
		compositionEvents: 0,
	};
}

/** The changes found in one sample, with the client time it was taken. */
export interface Sample {
	/** Client time in milliseconds since the epoch. */
	readonly t: number;
	readonly ops: readonly Op[];
	readonly ev: EventCounts;
}

/** A unit of the session's start state, as POST /sessions returns it. */
export interface StartUnit extends Unit {
	readonly runs: readonly Run[];
}
