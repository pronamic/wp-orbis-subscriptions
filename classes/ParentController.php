<?php
/**
 * Parent controller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use WP_Post;

/**
 * Parent controller class
 *
 * Subscriptions can be placed under a parent subscription (`post_parent`), for
 * example one parent "Google Workspace Business Starter - example.com" with a
 * child subscription per licence. The parent determines the renewal date, the
 * children follow its expiration date and are billed pro rata up to it.
 *
 * @link https://github.com/pronamic/orbis.pronamic.nl/issues/83
 * @link https://github.com/pronamic/orbis.pronamic.nl/issues/96
 */
class ParentController {
	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function setup() {
		\add_filter( 'page_attributes_dropdown_pages_args', $this->page_attributes_dropdown_pages_args( ... ), 10, 2 );
		\add_filter( 'quick_edit_dropdown_pages_args', $this->quick_edit_dropdown_pages_args( ... ) );

		\add_action( 'load-edit.php', $this->load_edit( ... ) );

		\add_action( 'save_post', $this->save_post( ... ), 30, 2 );
	}

	/**
	 * Limit the parent dropdown in the "Attributes" meta box.
	 *
	 * Only top-level subscriptions of the same customer can be selected, so there
	 * is one level of parent and child subscriptions, and the dropdown does not
	 * list all subscriptions.
	 *
	 * @param array   $args Dropdown arguments.
	 * @param WP_Post $post Post.
	 * @return array
	 */
	private function page_attributes_dropdown_pages_args( $args, $post ) {
		if ( 'orbis_subscription' !== $post->post_type ) {
			return $args;
		}

		$args['parent'] = 0;

		$customer_id = \get_post_meta( $post->ID, '_orbis_subscription_customer_id', true );

		if ( '' === $customer_id ) {
			$args['include'] = [ $post->post_parent ];

			return $args;
		}

		$args['meta_key']   = '_orbis_subscription_customer_id';
		$args['meta_value'] = $customer_id;

		return $args;
	}

	/**
	 * Limit the parent dropdown in quick edit and bulk edit to the existing parent subscriptions.
	 *
	 * @param array $args Dropdown arguments.
	 * @return array
	 */
	private function quick_edit_dropdown_pages_args( $args ) {
		global $wpdb;

		if ( 'orbis_subscription' !== ( $args['post_type'] ?? '' ) ) {
			return $args;
		}

		$parent_ids = $wpdb->get_col(
			<<<SQL
			SELECT DISTINCT
				post_parent
			FROM
				$wpdb->posts
			WHERE
				post_type = 'orbis_subscription'
					AND
				post_parent > 0
			;
			SQL
		);

		$args['include'] = ( 0 === \count( $parent_ids ) ) ? [ 0 ] : $parent_ids;

		return $args;
	}

	/**
	 * List subscriptions flat in wp-admin.
	 *
	 * WordPress loads all posts of a hierarchical post type to show them as a
	 * tree when no order is requested. With thousands of subscriptions that is
	 * slow, so default to the order by date.
	 *
	 * @return void
	 */
	private function load_edit() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( 'orbis_subscription' !== \sanitize_key( $_GET['post_type'] ?? '' ) ) {
			return;
		}

		if ( ! \array_key_exists( 'orderby', $_GET ) ) {
			$_GET['orderby'] = 'date';
			$_GET['order']   = 'desc';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Save post.
	 *
	 * Runs after `orbis_save_subscription_sync` (`save_post` priority 20), which
	 * writes the expiration date of the post meta to the subscriptions table.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @return void
	 */
	private function save_post( $post_id, $post ) {
		global $wpdb;

		if ( 'orbis_subscription' !== $post->post_type || \wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}

		if ( $post->post_parent > 0 ) {
			$expiration_date = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT expiration_date FROM $wpdb->orbis_subscriptions WHERE post_id = %d;",
					$post->post_parent
				)
			);

			if ( null !== $expiration_date ) {
				$wpdb->update(
					$wpdb->orbis_subscriptions,
					[
						'expiration_date' => $expiration_date,
					],
					[
						'post_id' => $post_id,
					],
					[
						'expiration_date' => '%s',
					],
					[
						'post_id' => '%d',
					]
				);
			}

			return;
		}

		$expiration_date = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT expiration_date FROM $wpdb->orbis_subscriptions WHERE post_id = %d;",
				$post_id
			)
		);

		if ( null !== $expiration_date ) {
			self::update_children_expiration_date( $post_id, $expiration_date );
		}
	}

	/**
	 * Update the expiration date of the child subscriptions of a parent subscription.
	 *
	 * Child subscriptions that are cancelled in time or have ended keep their
	 * own expiration date, so they expire.
	 *
	 * @param int    $parent_post_id  Post ID of the parent subscription.
	 * @param string $expiration_date Expiration date in `Y-m-d` format.
	 * @return int|false Number of updated child subscriptions, or false on error.
	 */
	public static function update_children_expiration_date( $parent_post_id, $expiration_date ) {
		global $wpdb;

		return $wpdb->query(
			$wpdb->prepare(
				<<<SQL
				UPDATE
					$wpdb->orbis_subscriptions AS subscription
						INNER JOIN
					$wpdb->posts AS post
							ON subscription.post_id = post.ID
				SET
					subscription.expiration_date = %s
				WHERE
					post.post_parent = %d
						AND
					post.post_type = 'orbis_subscription'
						AND
					(
						subscription.cancel_date IS NULL
							OR
						subscription.cancel_date > DATE_SUB( subscription.expiration_date, INTERVAL 1 MONTH )
					)
						AND
					(
						subscription.end_date IS NULL
							OR
						subscription.end_date > subscription.expiration_date
					)
				;
				SQL,
				$expiration_date,
				$parent_post_id
			)
		);
	}
}
