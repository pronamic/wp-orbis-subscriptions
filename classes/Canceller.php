<?php
/**
 * Canceller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Canceller class
 *
 * Cancels subscriptions and withdraws cancellations, for the comment form and
 * the abilities. Cancelling a parent subscription also cancels its active child
 * subscriptions. Each change is logged on a comment with the
 * `_orbis_subscription_event` comment meta.
 */
class Canceller {
	/**
	 * Get the subscription data needed to change a subscription.
	 *
	 * @param int $post_id Post ID of the subscription.
	 * @return object|null
	 */
	public function get_subscription_row( $post_id ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				<<<SQL
				SELECT
					subscription.id,
					subscription.post_id,
					subscription.customer_id,
					subscription.product_id,
					subscription.name,
					subscription.activation_date,
					subscription.expiration_date,
					subscription.cancel_date,
					subscription.end_date,
					subscription.billed_to,
					post.post_parent,
					post.post_title,
					product.interval AS product_interval,
					product.auto_renew AS product_auto_renew,
					(
						SELECT
							COUNT( child_post.ID )
						FROM
							$wpdb->posts AS child_post
						WHERE
							child_post.post_parent = post.ID
								AND
							child_post.post_type = 'orbis_subscription'
					) AS child_count
				FROM
					$wpdb->orbis_subscriptions AS subscription
						INNER JOIN
					$wpdb->posts AS post
							ON subscription.post_id = post.ID
						LEFT JOIN
					$wpdb->orbis_products AS product
							ON subscription.product_id = product.id
				WHERE
					subscription.post_id = %d
						AND
					post.post_type = 'orbis_subscription'
						AND
					post.post_status = 'publish'
				LIMIT
					1
				;
				SQL,
				$post_id
			)
		);
	}

	/**
	 * Get the child subscriptions that are cancelled together with the parent subscription.
	 *
	 * Without a cancel date these are the active child subscriptions: not cancelled
	 * and not ended. With a cancel date these are the child subscriptions that were
	 * cancelled on the same date as the parent, to withdraw their cancellation.
	 *
	 * @param int         $parent_post_id Post ID of the parent subscription.
	 * @param string|null $cancel_date    Cancel date in `Y-m-d` format, or null for the active child subscriptions.
	 * @return object[]
	 */
	public function get_child_subscriptions( $parent_post_id, $cancel_date = null ) {
		global $wpdb;

		$condition = ( null === $cancel_date )
			? $wpdb->prepare( 'subscription.cancel_date IS NULL AND ( subscription.end_date IS NULL OR subscription.end_date > %s )', \wp_date( 'Y-m-d' ) )
			: $wpdb->prepare( 'subscription.cancel_date = %s', $cancel_date );

		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				<<<SQL
				SELECT
					subscription.post_id
				FROM
					$wpdb->orbis_subscriptions AS subscription
						INNER JOIN
					$wpdb->posts AS post
							ON subscription.post_id = post.ID
				WHERE
					post.post_parent = %d
						AND
					post.post_type = 'orbis_subscription'
						AND
					post.post_status = 'publish'
						AND
					$condition
				ORDER BY
					subscription.activation_date,
					subscription.name
				;
				SQL,
				$parent_post_id
			)
		);

		return \array_values( \array_filter( \array_map( fn( $post_id ) => $this->get_subscription_row( (int) $post_id ), $post_ids ) ) );
	}

	/**
	 * Get the last expiration date of a subscription that is cancelled on the specified date.
	 *
	 * A subscription that is cancelled less than 1 month before the expiration date
	 * is renewed once more, see `RenewController::renew_subscriptions()` and
	 * `ParentController::update_children_expiration_date()`.
	 *
	 * @param object $row         Subscription row from `get_subscription_row()`.
	 * @param string $cancel_date Cancel date in `Y-m-d` format.
	 * @return string|null Expiration date in `Y-m-d` format, or null if unknown.
	 */
	public function get_final_expiration_date( $row, $cancel_date ) {
		if ( empty( $row->expiration_date ) ) {
			return null;
		}

		$expiration_date = DateTimeImmutable::createFromFormat( '!Y-m-d', $row->expiration_date, new DateTimeZone( 'UTC' ) );

		if ( false === $expiration_date ) {
			return null;
		}

		$renews = ! empty( $row->product_auto_renew )
			&& ( empty( $row->end_date ) || $row->end_date > $row->expiration_date )
			&& $cancel_date > $this->sub_month( $expiration_date )->format( 'Y-m-d' );

		if ( ! $renews ) {
			return $row->expiration_date;
		}

		if ( empty( $row->product_interval ) ) {
			return null;
		}

		return BillingPeriod::from_start( $expiration_date, $row->product_interval )->get_end()->format( 'Y-m-d' );
	}

	/**
	 * Subtract one month from a date the way MySQL `DATE_SUB( …, INTERVAL 1 MONTH )` does.
	 *
	 * MySQL clamps the day to the last day of the month, for example
	 * 2027-03-31 becomes 2027-02-28, where PHP would overflow to 2027-03-03.
	 *
	 * @param DateTimeImmutable $date Date.
	 * @return DateTimeImmutable
	 */
	private function sub_month( DateTimeImmutable $date ) {
		$first = $date->modify( 'first day of -1 month' );

		return $first->setDate(
			(int) $first->format( 'Y' ),
			(int) $first->format( 'n' ),
			\min( (int) $date->format( 'j' ), (int) $first->format( 't' ) )
		);
	}

	/**
	 * Cancel a subscription and its active child subscriptions.
	 *
	 * @param int                   $post_id      Post ID of the subscription.
	 * @param string                $cancel_date  Cancel date in `Y-m-d` format.
	 * @param int|null              $comment_id   ID of the comment to log the cancellation on, a new comment is added if null.
	 * @param array<string, string> $comment_meta Extra meta for new log comments.
	 * @param string                $note         Extra text for new log comments, for example the reason.
	 * @return array{final_expiration_date: string|null, comment_id: int|null, children: int[]}|false Result, or false if the subscription could not be cancelled.
	 */
	public function cancel( $post_id, $cancel_date, $comment_id = null, $comment_meta = [], $note = '' ) {
		$row = $this->get_subscription_row( $post_id );

		if ( null === $row || false === $this->update_cancel_date( $post_id, $cancel_date ) ) {
			return false;
		}

		$children = ( 0 === (int) $row->post_parent ) ? $this->get_child_subscriptions( $post_id ) : [];

		$final_expiration_date = $this->get_final_expiration_date( $row, $cancel_date );

		$comment_id = $this->log_event(
			$post_id,
			'cancelled',
			$cancel_date,
			$final_expiration_date,
			$comment_id,
			$comment_meta,
			$this->get_cancelled_text( $cancel_date, $final_expiration_date ),
			$note
		);

		$child_post_ids = [];

		foreach ( $children as $child ) {
			if ( false === $this->update_cancel_date( (int) $child->post_id, $cancel_date ) ) {
				continue;
			}

			$child_final_expiration_date = $this->get_final_expiration_date( $child, $cancel_date );

			$text = \sprintf(
				/* translators: %s: parent subscription title. */
				\__( 'Cancelled together with the parent subscription "%s".', 'orbis-subscriptions' ),
				$row->post_title
			);

			$this->log_event(
				(int) $child->post_id,
				'cancelled',
				$cancel_date,
				$child_final_expiration_date,
				null,
				$comment_meta,
				$text . "\n" . $this->get_cancelled_text( $cancel_date, $child_final_expiration_date ),
				$note
			);

			$child_post_ids[] = (int) $child->post_id;
		}

		return [
			'final_expiration_date' => $final_expiration_date,
			'comment_id'            => $comment_id,
			'children'              => $child_post_ids,
		];
	}

	/**
	 * Withdraw the cancellation of a subscription and of the child subscriptions that were cancelled together with it.
	 *
	 * @param int                   $post_id      Post ID of the subscription.
	 * @param int|null              $comment_id   ID of the comment to log the withdrawal on, a new comment is added if null.
	 * @param array<string, string> $comment_meta Extra meta for new log comments.
	 * @param string                $note         Extra text for new log comments, for example the reason.
	 * @return array{comment_id: int|null, children: int[]}|false Result, or false if the cancellation could not be withdrawn.
	 */
	public function uncancel( $post_id, $comment_id = null, $comment_meta = [], $note = '' ) {
		$row = $this->get_subscription_row( $post_id );

		if ( null === $row || null === $row->cancel_date || false === $this->update_cancel_date( $post_id, null ) ) {
			return false;
		}

		$children = ( 0 === (int) $row->post_parent ) ? $this->get_child_subscriptions( $post_id, $row->cancel_date ) : [];

		$comment_id = $this->log_event(
			$post_id,
			'uncancelled',
			null,
			null,
			$comment_id,
			$comment_meta,
			\__( 'Subscription cancellation withdrawn.', 'orbis-subscriptions' ),
			$note
		);

		$child_post_ids = [];

		foreach ( $children as $child ) {
			if ( false === $this->update_cancel_date( (int) $child->post_id, null ) ) {
				continue;
			}

			$text = \sprintf(
				/* translators: %s: parent subscription title. */
				\__( 'Cancellation withdrawn together with the parent subscription "%s".', 'orbis-subscriptions' ),
				$row->post_title
			);

			$this->log_event( (int) $child->post_id, 'uncancelled', null, null, null, $comment_meta, $text, $note );

			$child_post_ids[] = (int) $child->post_id;
		}

		return [
			'comment_id' => $comment_id,
			'children'   => $child_post_ids,
		];
	}

	/**
	 * Get the ID of the latest comment that logs the specified event on a subscription.
	 *
	 * @param int    $post_id Post ID of the subscription.
	 * @param string $event   Event, `cancelled` or `uncancelled`.
	 * @return int|null Comment ID, or null if there is no such comment.
	 */
	public function get_event_comment_id( $post_id, $event ) {
		$comment_ids = \get_comments(
			[
				'post_id'    => $post_id,
				'status'     => 'approve',
				'meta_key'   => '_orbis_subscription_event',
				'meta_value' => $event,
				'orderby'    => [ 'comment_date_gmt', 'comment_ID' ],
				'order'      => 'DESC',
				'number'     => 1,
				'fields'     => 'ids',
			]
		);

		return ( \count( $comment_ids ) > 0 ) ? (int) $comment_ids[0] : null;
	}

	/**
	 * Get the text that describes a cancellation.
	 *
	 * @param string      $cancel_date           Cancel date in `Y-m-d` format.
	 * @param string|null $final_expiration_date Final expiration date in `Y-m-d` format.
	 * @return string
	 */
	public function get_cancelled_text( $cancel_date, $final_expiration_date ) {
		if ( null === $final_expiration_date ) {
			return \sprintf(
				/* translators: %s: cancel date. */
				\__( 'Subscription cancelled as of %s.', 'orbis-subscriptions' ),
				$this->format_date( $cancel_date )
			);
		}

		return \sprintf(
			/* translators: 1: cancel date, 2: expiration date. */
			\__( 'Subscription cancelled as of %1$s, it ends on %2$s and will not be renewed after that.', 'orbis-subscriptions' ),
			$this->format_date( $cancel_date ),
			$this->format_date( $final_expiration_date )
		);
	}

	/**
	 * Format a date in `Y-m-d` format for display.
	 *
	 * @param string $date Date in `Y-m-d` format.
	 * @return string
	 */
	public function format_date( $date ) {
		$utc = new DateTimeZone( 'UTC' );

		$value = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $utc );

		if ( false === $value ) {
			return $date;
		}

		return (string) \wp_date( 'D j M Y', $value->getTimestamp(), $utc );
	}

	/**
	 * Update the cancel date of a subscription.
	 *
	 * @param int         $post_id     Post ID of the subscription.
	 * @param string|null $cancel_date Cancel date in `Y-m-d` format, or null to withdraw the cancellation.
	 * @return int|false Number of updated rows, or false on error.
	 */
	private function update_cancel_date( $post_id, $cancel_date ) {
		global $wpdb;

		return $wpdb->update(
			$wpdb->orbis_subscriptions,
			[
				'cancel_date' => $cancel_date,
			],
			[
				'post_id' => $post_id,
			],
			[
				'cancel_date' => '%s',
			],
			[
				'post_id' => '%d',
			]
		);
	}

	/**
	 * Log a cancel event on an existing comment or a new comment.
	 *
	 * Comments added by the comment form get the event meta, and show an alert
	 * with the event. New log comments describe the event in their content.
	 *
	 * @param int                   $post_id               Post ID of the subscription.
	 * @param string                $event                 Event, `cancelled` or `uncancelled`.
	 * @param string|null           $cancel_date           Cancel date in `Y-m-d` format.
	 * @param string|null           $final_expiration_date Final expiration date in `Y-m-d` format.
	 * @param int|null              $comment_id            Comment ID, a new comment is added if null.
	 * @param array<string, string> $comment_meta          Extra meta for a new comment.
	 * @param string                $text                  Text of a new comment.
	 * @param string                $note                  Extra text for a new comment.
	 * @return int|null Comment ID, or null if no comment could be added.
	 */
	private function log_event( $post_id, $event, $cancel_date, $final_expiration_date, $comment_id, $comment_meta, $text, $note ) {
		$event_meta = \array_filter(
			[
				'_orbis_subscription_event'       => $event,
				'_orbis_subscription_cancel_date' => $cancel_date,
				'_orbis_subscription_final_expiration_date' => $final_expiration_date,
			]
		);

		if ( null !== $comment_id ) {
			foreach ( $event_meta as $key => $value ) {
				\add_comment_meta( $comment_id, $key, $value, true );
			}

			return $comment_id;
		}

		if ( '' !== $note ) {
			$text .= "\n\n" . $note;
		}

		return $this->add_log_comment(
			$post_id,
			$text,
			$event_meta + [ '_orbis_subscription_event_auto' => '1' ] + $comment_meta
		);
	}

	/**
	 * Add a comment that documents a change.
	 *
	 * Uses `wp_insert_comment()`, because `wp_new_comment()` rejects identical
	 * comments as duplicates. Log comments are added even when comments are closed.
	 *
	 * @param int                   $post_id      Post ID.
	 * @param string                $content      Content.
	 * @param array<string, string> $comment_meta Comment meta.
	 * @return int|null Comment ID, or null if the comment could not be added.
	 */
	public function add_log_comment( $post_id, $content, $comment_meta ) {
		$user = \wp_get_current_user();

		$comment_id = \wp_insert_comment(
			\wp_slash(
				[
					'comment_post_ID'      => $post_id,
					'comment_content'      => $content,
					'comment_type'         => 'comment',
					'comment_approved'     => 1,
					'user_id'              => $user->ID,
					'comment_author'       => $user->display_name,
					'comment_author_email' => $user->user_email,
					'comment_author_url'   => $user->user_url,
					'comment_meta'         => $comment_meta,
				]
			)
		);

		return ( false === $comment_id ) ? null : $comment_id;
	}
}
