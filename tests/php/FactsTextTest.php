<?php
/**
 * Tests for the words the evidence page and the reader badge share.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Evidence\Criteria;
use Nibtrace\Evidence\FactsText;
use Nibtrace\Evidence\Tiers;

/**
 * @covers \Nibtrace\Evidence\FactsText
 */
final class FactsTextTest extends TestCase {

	public function test_shares_are_whole_percent_rounded_down_with_their_characters(): void {
		$this->assertSame( '66% (2 characters)', FactsText::share( 2, 3 ) );
		$this->assertSame( '0% (1 character)', FactsText::share( 1, 0 ), 'Nothing countable is no share.' );
		$this->assertSame( '100% (1,234 characters)', FactsText::share( 1234, 1234 ) );
		$this->assertSame( '1 character', FactsText::characters( 1 ) );
		$this->assertSame( '5,000 characters', FactsText::characters( 5000 ) );
	}

	public function test_durations_are_said_in_hours_and_minutes(): void {
		$this->assertSame( 'less than a minute', FactsText::duration( 59999 ) );
		$this->assertSame( '1 minute', FactsText::duration( 60000 ) );
		$this->assertSame( '1 hour', FactsText::duration( 3600000 ) );
		$this->assertSame( '2 hours and 5 minutes', FactsText::duration( ( 2 * 60 + 5 ) * 60000 ) );
	}

	public function test_the_tier_is_said_with_its_reason(): void {
		$criteria = new Criteria( 1, 1000, 80, 95 );

		$this->assertStringStartsWith( 'Not judged yet:', FactsText::tier( null, null, 3 ) );
		$this->assertStringStartsWith( 'Not judged: nothing has been recorded', FactsText::tier( null, $criteria, 0 ) );
		$this->assertSame( 'Mostly human-written: at least 80% of the text was typed in the editor.', FactsText::tier( Tiers::MOSTLY_HUMAN_WRITTEN, $criteria, 2 ) );
		$this->assertStringStartsWith( 'Human-written: at least 95%', FactsText::tier( Tiers::HUMAN_WRITTEN, $criteria, 2 ) );
		$this->assertSame( 'Recorded. Mostly human-written needs at least 80% of the text typed in the editor and at least 1,000 countable characters.', FactsText::tier( Tiers::RECORDED, $criteria, 2 ) );
	}

	public function test_times_follow_the_site_formats_and_time_zone(): void {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		update_option( 'timezone_string', 'Europe/Istanbul' );

		$this->assertSame( '2026-11-16 13:00', FactsText::time( '2026-11-16 10:00:00 UTC' ) );
		$this->assertSame( 'not a time', FactsText::time( 'not a time' ), 'A time that cannot be read is shown as it is.' );
	}

	public function test_every_fact_has_its_label(): void {
		$this->assertSame(
			array( 'typed', 'pasted', 'unattributed', 'unrecorded', 'excluded', 'time', 'sessions', 'people' ),
			array_keys( FactsText::labels() )
		);
	}
}
