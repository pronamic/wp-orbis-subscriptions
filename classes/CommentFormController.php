<?php
/**
 * Comment form controller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use WP_Comment;

/**
 * Comment form controller class
 *
 * Adds a button to the comment form of a subscription to cancel the
 * subscription or to withdraw the cancellation, so a cancellation always comes
 * with a comment, for example with the reason.
 *
 * @link https://github.com/pronamic/wp-orbis-archiver
 */
class CommentFormController {
	/**
	 * Construct comment form controller.
	 *
	 * @param Canceller $canceller Canceller.
	 */
	public function __construct(
		/**
		 * Canceller.
		 */
		private readonly Canceller $canceller
	) {
	}

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function setup() {
		\add_filter( 'comment_id_fields', $this->comment_id_fields( ... ), 10, 2 );
		\add_action( 'comment_post', $this->comment_post( ... ), 50, 2 );
		\add_filter( 'comment_text', $this->comment_text( ... ), 20, 2 );
	}

	/**
	 * Add a cancel or withdraw cancellation button to the comment form.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/comment_id_fields/
	 * @param string $fields  Fields.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private function comment_id_fields( $fields, $post_id ) {
		if ( 'orbis_subscription' !== \get_post_type( $post_id ) || ! \current_user_can( 'edit_post', $post_id ) ) {
			return $fields;
		}

		$row = $this->canceller->get_subscription_row( $post_id );

		if ( null === $row ) {
			return $fields;
		}

		$is_cancelled = null !== $row->cancel_date;

		$fields .= \sprintf(
			'<button name="orbis_subscriptions_cancel_state" type="submit" class="submit btn %s" value="%s" onclick="return confirm( \'%s\' );">%s</button>',
			\esc_attr( $is_cancelled ? 'btn-secondary' : 'btn-outline-danger' ),
			\esc_attr( $is_cancelled ? 'uncancelled' : 'cancelled' ),
			\esc_attr( \esc_js( $is_cancelled ? $this->get_uncancel_confirm( $row ) : $this->get_cancel_confirm( $row ) ) ),
			\esc_html( $is_cancelled ? \__( 'Withdraw cancellation', 'orbis-subscriptions' ) : \__( 'Cancel subscription', 'orbis-subscriptions' ) )
		);

		$fields .= \wp_nonce_field( 'orbis_subscriptions_cancel_comment_' . $post_id, '_orbis_subscriptions_cancel_nonce', true, false );

		return $fields;
	}

	/**
	 * Get the confirm message to cancel a subscription.
	 *
	 * @param object $row Subscription row.
	 * @return string
	 */
	private function get_cancel_confirm( $row ) {
		$cancel_date = \wp_date( 'Y-m-d' );

		$lines = [
			\__( 'Are you sure you want to cancel this subscription?', 'orbis-subscriptions' ),
			$this->canceller->get_cancelled_text( $cancel_date, $this->canceller->get_final_expiration_date( $row, $cancel_date ) ),
		];

		if ( 0 === (int) $row->post_parent ) {
			$count = \count( $this->canceller->get_child_subscriptions( (int) $row->post_id ) );

			if ( $count > 0 ) {
				$lines[] = \sprintf(
					/* translators: %d: number of child subscriptions. */
					\_n( 'The %d active child subscription is cancelled too.', 'The %d active child subscriptions are cancelled too.', $count, 'orbis-subscriptions' ),
					$count
				);
			}
		}

		return \implode( "\n\n", $lines );
	}

	/**
	 * Get the confirm message to withdraw the cancellation of a subscription.
	 *
	 * @param object $row Subscription row.
	 * @return string
	 */
	private function get_uncancel_confirm( $row ) {
		$lines = [
			\__( 'Are you sure you want to withdraw the cancellation of this subscription?', 'orbis-subscriptions' ),
		];

		if ( 0 === (int) $row->post_parent ) {
			$count = \count( $this->canceller->get_child_subscriptions( (int) $row->post_id, $row->cancel_date ) );

			if ( $count > 0 ) {
				$lines[] = \sprintf(
					/* translators: %d: number of child subscriptions. */
					\_n( 'The cancellation of %d child subscription, cancelled on the same date, is withdrawn too.', 'The cancellation of %d child subscriptions, cancelled on the same date, is withdrawn too.', $count, 'orbis-subscriptions' ),
					$count
				);
			}
		}

		return \implode( "\n\n", $lines );
	}

	/**
	 * Cancel the subscription of a comment submitted with the cancel button, or withdraw the cancellation.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/comment_post/
	 * @param int        $comment_id       Comment ID.
	 * @param int|string $comment_approved Comment approved.
	 * @return void
	 */
	private function comment_post( $comment_id, $comment_approved ) {
		$state = isset( $_POST['orbis_subscriptions_cancel_state'] ) && \is_string( $_POST['orbis_subscriptions_cancel_state'] )
			? \sanitize_text_field( \wp_unslash( $_POST['orbis_subscriptions_cancel_state'] ) )
			: '';

		$nonce = isset( $_POST['_orbis_subscriptions_cancel_nonce'] ) && \is_string( $_POST['_orbis_subscriptions_cancel_nonce'] )
			? \sanitize_text_field( \wp_unslash( $_POST['_orbis_subscriptions_cancel_nonce'] ) )
			: '';

		if ( '' === $state || '' === $nonce || 1 !== $comment_approved ) {
			return;
		}

		$comment = \get_comment( $comment_id );

		if ( ! $comment instanceof WP_Comment ) {
			return;
		}

		$post_id = (int) $comment->comment_post_ID;

		if ( false === \wp_verify_nonce( $nonce, 'orbis_subscriptions_cancel_comment_' . $post_id ) ) {
			return;
		}

		if ( 'orbis_subscription' !== \get_post_type( $post_id ) || ! \current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$row = $this->canceller->get_subscription_row( $post_id );

		if ( null === $row ) {
			return;
		}

		if ( 'cancelled' === $state && null === $row->cancel_date ) {
			$this->canceller->cancel( $post_id, \wp_date( 'Y-m-d' ), (int) $comment_id );
		}

		if ( 'uncancelled' === $state && null !== $row->cancel_date ) {
			$this->canceller->uncancel( $post_id, (int) $comment_id );
		}
	}

	/**
	 * Add an alert with the cancel event to the comment text.
	 *
	 * Log comments describe the event in their content and get no alert.
	 *
	 * @link https://developer.wordpress.org/reference/hooks/comment_text/
	 * @param string          $comment_text Comment text.
	 * @param WP_Comment|null $comment      Comment.
	 * @return string
	 */
	private function comment_text( $comment_text, $comment = null ) {
		if ( ! $comment instanceof WP_Comment ) {
			return $comment_text;
		}

		$comment_id = (int) $comment->comment_ID;

		if ( '' !== \get_comment_meta( $comment_id, '_orbis_subscription_event_auto', true ) ) {
			return $comment_text;
		}

		$event = \get_comment_meta( $comment_id, '_orbis_subscription_event', true );

		if ( 'cancelled' === $event ) {
			$cancel_date           = (string) \get_comment_meta( $comment_id, '_orbis_subscription_cancel_date', true );
			$final_expiration_date = (string) \get_comment_meta( $comment_id, '_orbis_subscription_final_expiration_date', true );

			$message = \sprintf(
				/* translators: 1: comment author, 2: cancel date. */
				\__( '%1$s cancelled this subscription as of %2$s.', 'orbis-subscriptions' ),
				$comment->comment_author,
				$this->canceller->format_date( $cancel_date )
			);

			if ( '' !== $final_expiration_date ) {
				$message .= ' ' . \sprintf(
					/* translators: %s: expiration date. */
					\__( 'It ends on %s and will not be renewed after that.', 'orbis-subscriptions' ),
					$this->canceller->format_date( $final_expiration_date )
				);
			}

			return $comment_text . \sprintf( '<div class="alert alert-warning" role="alert">%s</div>', \esc_html( $message ) );
		}

		if ( 'uncancelled' === $event ) {
			$message = \sprintf(
				/* translators: %s: comment author. */
				\__( '%s withdrew the cancellation of this subscription.', 'orbis-subscriptions' ),
				$comment->comment_author
			);

			return $comment_text . \sprintf( '<div class="alert alert-secondary" role="alert">%s</div>', \esc_html( $message ) );
		}

		return $comment_text;
	}
}
