<?php
/**
 * How the facts of a record are said to people outside the editor.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * The words the evidence page and the reader badge share for shares, durations, times and the
 * tier (PLAN.md sections 2 and 5), as the Writing record sidebar says them
 * (src/evidence/display.ts), in the site's language and time zone. Every value is plain text;
 * whoever prints it escapes it.
 */
final class FactsText {

	/**
	 * The label of each fact.
	 *
	 * @return array{typed: string, pasted: string, unattributed: string, unrecorded: string, excluded: string, time: string, sessions: string, people: string}
	 */
	public static function labels(): array {
		return array(
			'typed'        => __( 'Typed in the editor', 'nibtrace-human-written' ),
			'pasted'       => __( 'Pasted', 'nibtrace-human-written' ),
			'unattributed' => __( 'Added by tools or of unknown origin', 'nibtrace-human-written' ),
			'unrecorded'   => __( 'Not recorded', 'nibtrace-human-written' ),
			'excluded'     => __( 'In quotes, code and embeds, not counted', 'nibtrace-human-written' ),
			'time'         => __( 'Time spent writing', 'nibtrace-human-written' ),
			'sessions'     => __( 'Writing sessions', 'nibtrace-human-written' ),
			'people'       => __( 'People in the record', 'nibtrace-human-written' ),
		);
	}

	/**
	 * A share with its characters, in whole percent rounded down as the tiers compare it.
	 *
	 * @param int $part  Characters of one origin.
	 * @param int $whole All countable characters.
	 */
	public static function share( int $part, int $whole ): string {
		return sprintf(
			/* translators: 1: whole percent, 2: number of characters. */
			_n( '%1$d%% (%2$s character)', '%1$d%% (%2$s characters)', $part, 'nibtrace-human-written' ),
			$whole > 0 ? intdiv( $part * 100, $whole ) : 0,
			number_format_i18n( $part )
		);
	}

	/**
	 * A number of characters, for text that is reported apart from the shares.
	 *
	 * @param int $characters Characters.
	 */
	public static function characters( int $characters ): string {
		/* translators: %s: number of characters. */
		return sprintf( _n( '%s character', '%s characters', $characters, 'nibtrace-human-written' ), number_format_i18n( $characters ) );
	}

	/**
	 * A duration in hours and minutes; formatDuration() in src/evidence/display.ts.
	 *
	 * @param int $ms Milliseconds.
	 */
	public static function duration( int $ms ): string {
		$minutes = intdiv( $ms, 60000 );
		if ( $minutes < 1 ) {
			return __( 'less than a minute', 'nibtrace-human-written' );
		}
		$hours = intdiv( $minutes, 60 );
		$rest  = $minutes % 60;
		/* translators: %d: number of minutes. */
		$minutes_text = sprintf( _n( '%d minute', '%d minutes', $rest, 'nibtrace-human-written' ), $rest );
		if ( 0 === $hours ) {
			return $minutes_text;
		}
		/* translators: %d: number of hours. */
		$hours_text = sprintf( _n( '%d hour', '%d hours', $hours, 'nibtrace-human-written' ), $hours );

		/* translators: 1: hours, for example "2 hours"; 2: minutes, for example "5 minutes". */
		return 0 === $rest ? $hours_text : sprintf( __( '%1$s and %2$s', 'nibtrace-human-written' ), $hours_text, $minutes_text );
	}

	/**
	 * What the tier is, in a sentence that says why; tierText() in src/evidence/display.ts.
	 *
	 * @param string|null   $tier             Tier, or null when not judged.
	 * @param Criteria|null $criteria         Criteria in force.
	 * @param int           $changed_sessions Sessions with at least one recorded change.
	 */
	public static function tier( ?string $tier, ?Criteria $criteria, int $changed_sessions ): string {
		if ( null === $criteria ) {
			return __( 'Not judged yet: the thresholds that decide tiers are still being measured.', 'nibtrace-human-written' );
		}
		if ( null === $tier || $changed_sessions < 1 ) {
			return __( 'Not judged: nothing has been recorded in this post yet.', 'nibtrace-human-written' );
		}

		return match ( $tier ) {
			/* translators: %d: whole percent. */
			Tiers::MOSTLY_HUMAN_WRITTEN => sprintf( __( 'Mostly human-written: at least %d%% of the text was typed in the editor.', 'nibtrace-human-written' ), $criteria->mostly_percent ),
			/* translators: %d: whole percent. */
			Tiers::HUMAN_WRITTEN        => sprintf( __( 'Human-written: at least %d%% of the text was typed in the editor, and the record shows signs of composing.', 'nibtrace-human-written' ), $criteria->human_percent ),
			/* translators: 1: whole percent; 2: number of characters. */
			default                     => sprintf( __( 'Recorded. Mostly human-written needs at least %1$d%% of the text typed in the editor and at least %2$s countable characters.', 'nibtrace-human-written' ), $criteria->mostly_percent, number_format_i18n( $criteria->min_countable ) ),
		};
	}

	/**
	 * A time in the site's date and time formats and time zone.
	 *
	 * @param string $time A time strtotime() reads, such as ISO 8601 or a UTC database time.
	 */
	public static function time( string $time ): string {
		$timestamp = strtotime( $time );
		$date      = get_option( 'date_format' );
		$clock     = get_option( 'time_format' );
		$format    = ( is_string( $date ) && '' !== $date ? $date : 'Y-m-d' ) . ' ' . ( is_string( $clock ) && '' !== $clock ? $clock : 'H:i' );
		$formatted = false === $timestamp ? false : wp_date( $format, $timestamp );

		return false === $formatted ? $time : $formatted;
	}
}
