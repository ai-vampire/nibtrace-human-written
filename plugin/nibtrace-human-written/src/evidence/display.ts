/**
 * The words and numbers the Writing record shows for facts and tiers. Shares are the whole
 * percentages the tiers compare (src/evidence/tiers.ts), so a share shown can never contradict
 * a tier. Times use the browser's language and time zone.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

import type { Counts, Criteria, Tier } from './tiers';

/**
 * The share of a part in a whole, in whole percent rounded down, as the tiers compare it.
 *
 * @param part  Part.
 * @param whole Whole; a share of nothing is 0.
 */
export function percent( part: number, whole: number ): number {
	return whole > 0 ? Math.floor( ( part * 100 ) / whole ) : 0;
}

/**
 * Countable characters of the counted text.
 *
 * @param counts Countable characters per origin.
 */
export function countable( counts: Counts ): number {
	return (
		counts.typed + counts.pasted + counts.unattributed + counts.unrecorded
	);
}

/**
 * A share with its characters, for example "62% (1,234 characters)".
 *
 * @param part  Characters of one origin.
 * @param whole All countable characters.
 */
export function share( part: number, whole: number ): string {
	return sprintf(
		/* translators: 1: whole percent, 2: number of characters. */
		_n(
			'%1$d%% (%2$s character)',
			'%1$d%% (%2$s characters)',
			part,
			'nibtrace-human-written'
		),
		percent( part, whole ),
		part.toLocaleString()
	);
}

/**
 * A duration in hours and minutes.
 *
 * @param ms Milliseconds.
 */
export function formatDuration( ms: number ): string {
	const minutes = Math.floor( ms / 60_000 );
	if ( minutes < 1 ) {
		return __( 'less than a minute', 'nibtrace-human-written' );
	}
	const hours = Math.floor( minutes / 60 );
	const rest = minutes % 60;
	const minutesText = sprintf(
		/* translators: %d: number of minutes. */
		_n( '%d minute', '%d minutes', rest, 'nibtrace-human-written' ),
		rest
	);
	if ( hours === 0 ) {
		return minutesText;
	}
	const hoursText = sprintf(
		/* translators: %d: number of hours. */
		_n( '%d hour', '%d hours', hours, 'nibtrace-human-written' ),
		hours
	);
	return rest === 0
		? hoursText
		: sprintf(
				/* translators: 1: hours, for example "2 hours"; 2: minutes, for example "5 minutes". */
				__( '%1$s and %2$s', 'nibtrace-human-written' ),
				hoursText,
				minutesText
			);
}

/**
 * A date and time in the browser's language and time zone.
 *
 * @param iso ISO 8601 time.
 */
export function formatTime( iso: string ): string {
	return new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( new Date( iso ) );
}

/**
 * What the tier is, in a sentence that says why.
 *
 * @param tier            Tier, or null when not judged.
 * @param criteria        Criteria in force, or null while none are published.
 * @param changedSessions Sessions with at least one recorded change.
 */
export function tierText(
	tier: Tier | null,
	criteria: Criteria | null,
	changedSessions: number
): string {
	if ( criteria === null ) {
		return __(
			'Not judged yet: the thresholds that decide tiers are still being measured.',
			'nibtrace-human-written'
		);
	}
	if ( tier === null || changedSessions < 1 ) {
		return __(
			'Not judged: nothing has been recorded in this post yet.',
			'nibtrace-human-written'
		);
	}
	switch ( tier ) {
		case 'recorded':
			return sprintf(
				/* translators: 1: whole percent; 2: number of characters. */
				__(
					'Recorded. Mostly human-written needs at least %1$d%% of the text typed in the editor and at least %2$s countable characters.',
					'nibtrace-human-written'
				),
				criteria.mostlyPercent,
				criteria.minCountable.toLocaleString()
			);
		case 'mostly_human_written':
			return sprintf(
				/* translators: %d: whole percent. */
				__(
					'Mostly human-written: at least %d%% of the text was typed in the editor.',
					'nibtrace-human-written'
				),
				criteria.mostlyPercent
			);
		case 'human_written':
			return sprintf(
				/* translators: %d: whole percent. */
				__(
					'Human-written: at least %d%% of the text was typed in the editor, and the record shows signs of composing.',
					'nibtrace-human-written'
				),
				criteria.humanPercent
			);
	}
}
