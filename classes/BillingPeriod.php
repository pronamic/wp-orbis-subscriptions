<?php
/**
 * Billing period
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Billing period class
 *
 * A billing period runs from a start date to an end date (exclusive). The factor
 * is the share of a full product interval that is billed, for example `0.5` for
 * half a year on a yearly product.
 *
 * When an anchor date is given, for example the expiration date of a parent
 * subscription, the period ends at the first interval boundary of the anchor
 * after the start date. This aligns licences that are added in the middle of
 * a period with the renewal date of the parent subscription (pro rata).
 */
final class BillingPeriod {
	/**
	 * Start date.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $start;

	/**
	 * End date (exclusive).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $end;

	/**
	 * Start date of the full interval this period is part of.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $interval_start;

	/**
	 * End date (exclusive) of the full interval this period is part of.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $interval_end;

	/**
	 * Construct billing period.
	 *
	 * @param DateTimeImmutable $start          Start date.
	 * @param DateTimeImmutable $end            End date (exclusive).
	 * @param DateTimeImmutable $interval_start Start date of the full interval.
	 * @param DateTimeImmutable $interval_end   End date (exclusive) of the full interval.
	 */
	private function __construct( DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $interval_start, DateTimeImmutable $interval_end ) {
		$this->start          = $start;
		$this->end            = $end;
		$this->interval_start = $interval_start;
		$this->interval_end   = $interval_end;
	}

	/**
	 * Create a billing period from a start date.
	 *
	 * @param DateTimeInterface      $start    Start date.
	 * @param string                 $interval Product interval: `M`, `Q`, `Y`, `2Y` or `3Y`.
	 * @param DateTimeInterface|null $anchor   Optional anchor date to align the end date with, for example the expiration date of the parent subscription.
	 * @return self
	 */
	public static function from_start( DateTimeInterface $start, string $interval, ?DateTimeInterface $anchor = null ): self {
		$months = self::get_interval_months( $interval );

		$start = self::normalize( $start );

		if ( null === $anchor ) {
			$end = self::add_months( $start, $months );

			return new self( $start, $end, $start, $end );
		}

		$anchor = self::normalize( $anchor );

		/**
		 * Find the interval boundary `anchor + k * interval` so that
		 * `boundary - interval <= start < boundary`.
		 */
		$k = 0;

		while ( self::add_months( $anchor, $k * $months ) <= $start ) {
			++$k;
		}

		while ( self::add_months( $anchor, ( $k - 1 ) * $months ) > $start ) {
			--$k;
		}

		$interval_start = self::add_months( $anchor, ( $k - 1 ) * $months );
		$interval_end   = self::add_months( $anchor, $k * $months );

		return new self( $start, $interval_end, $interval_start, $interval_end );
	}

	/**
	 * Limit this billing period to a last day (inclusive).
	 *
	 * @param DateTimeInterface $until Last billable day (inclusive).
	 * @return self
	 */
	public function limit( DateTimeInterface $until ): self {
		$end = self::normalize( $until )->modify( '+1 day' );

		if ( $end >= $this->end ) {
			return $this;
		}

		return new self( $this->start, \max( $this->start, $end ), $this->interval_start, $this->interval_end );
	}

	/**
	 * Get start date.
	 *
	 * @return DateTimeImmutable
	 */
	public function get_start(): DateTimeImmutable {
		return $this->start;
	}

	/**
	 * Get end date (exclusive).
	 *
	 * In Orbis a yearly period runs from, for example, 2005-01-01 to 2006-01-01 (exclusive).
	 *
	 * @return DateTimeImmutable
	 */
	public function get_end(): DateTimeImmutable {
		return $this->end;
	}

	/**
	 * Get end date (inclusive).
	 *
	 * In Moneybird and accounting a yearly period runs from, for example, 2005-01-01 to 2005-12-31 (inclusive).
	 *
	 * @link https://taaladvies.net/tot-of-tot-en-met/
	 * @return DateTimeImmutable
	 */
	public function get_inclusive_end(): DateTimeImmutable {
		return $this->end->modify( '-1 day' );
	}

	/**
	 * Get factor, the billed share of a full interval.
	 *
	 * @return float
	 */
	public function get_factor(): float {
		$total_days = $this->get_interval_days();

		if ( 0 === $total_days ) {
			return 0.0;
		}

		$billable_days = $this->get_days();

		if ( $billable_days === $total_days ) {
			return 1.0;
		}

		return $billable_days / $total_days;
	}

	/**
	 * Get the number of billed days in this period.
	 *
	 * @return int
	 */
	public function get_days(): int {
		return (int) $this->start->diff( $this->end )->days;
	}

	/**
	 * Get the number of days in the full interval this period is part of.
	 *
	 * @return int
	 */
	public function get_interval_days(): int {
		return (int) $this->interval_start->diff( $this->interval_end )->days;
	}

	/**
	 * Get the number of months in a product interval.
	 *
	 * @param string $interval Product interval.
	 * @return int
	 * @throws InvalidArgumentException When the interval is not supported.
	 */
	private static function get_interval_months( string $interval ): int {
		return match ( $interval ) {
			'M' => 1,
			'Q' => 3,
			'Y' => 12,
			'2Y' => 24,
			'3Y' => 36,
			default => throw new InvalidArgumentException( 'Unsupported product interval: ' . \esc_html( $interval ) ),
		};
	}

	/**
	 * Normalize a date to midnight UTC, so day differences are not affected by daylight saving time.
	 *
	 * @param DateTimeInterface $date Date.
	 * @return DateTimeImmutable
	 */
	private static function normalize( DateTimeInterface $date ): DateTimeImmutable {
		return new DateTimeImmutable( $date->format( 'Y-m-d' ), new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Add months to a date.
	 *
	 * The day is clamped to the last day of the target month, so 31 January
	 * plus one month is 28 (or 29) February instead of 3 March.
	 *
	 * @param DateTimeImmutable $date   Date.
	 * @param int               $months Number of months, may be negative.
	 * @return DateTimeImmutable
	 */
	private static function add_months( DateTimeImmutable $date, int $months ): DateTimeImmutable {
		$first = $date->modify( 'first day of this month' )->modify( \sprintf( '%+d months', $months ) );

		$day = \min( (int) $date->format( 'j' ), (int) $first->format( 't' ) );

		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day );
	}
}
