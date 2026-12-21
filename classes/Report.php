<?php
/**
 * Report
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

/**
 * Report class
 *
 * Reports how the number of subscriptions and their annual recurring revenue
 * changed in a period. For every group, and for the totals:
 *
 *     start + new - cancelled - ended = end
 *
 * The annual revenue is based on the current product price, because the price
 * at the time of the activation or cancellation is not stored.
 */
class Report {
	/**
	 * Get report.
	 *
	 * A subscription stops on its cancel date, or on its end date if it was not
	 * cancelled. A stop date before the activation date is moved to the activation
	 * date, otherwise the subscription would be counted as new but never as stopped.
	 *
	 * Parent subscriptions are left out because they are not billed, their child
	 * subscriptions are, see `admin/page-billing.php`. Subscriptions of products
	 * that do not renew are only counted in `excluded`.
	 *
	 * @param string      $start_date     First day of the period in `Y-m-d` format.
	 * @param string      $end_date       Last day of the period (inclusive) in `Y-m-d` format.
	 * @param string      $group_by       Group by `none`, `customer` or `product`.
	 * @param int|null    $customer_id    Limit to this customer.
	 * @param int|null    $product_id     Limit to this product.
	 * @param string|null $contacts_table Contacts table name, required to group by customer.
	 * @return array{totals: array, excluded: array, groups: array[]}|null Report, or null if the query failed.
	 */
	public function get_report( $start_date, $end_date, $group_by = 'none', $customer_id = null, $product_id = null, $contacts_table = null ) {
		global $wpdb;

		$group_fields = 'NULL AS group_id, NULL AS group_post_id, NULL AS group_name';
		$group_join   = '';

		if ( 'customer' === $group_by ) {
			$group_fields = 'subscription.customer_id AS group_id, customer.post_id AS group_post_id, customer.name AS group_name';
			$group_join   = "LEFT JOIN $contacts_table AS customer ON subscription.customer_id = customer.id";
		}

		if ( 'product' === $group_by ) {
			$group_fields = 'subscription.product_id AS group_id, product.post_id AS group_post_id, product.name AS group_name';
		}

		$where = "post.post_status = 'publish'";

		if ( null !== $customer_id ) {
			$where .= $wpdb->prepare( ' AND subscription.customer_id = %d', $customer_id );
		}

		if ( null !== $product_id ) {
			$where .= $wpdb->prepare( ' AND subscription.product_id = %d', $product_id );
		}

		$conditions = [
			'start'     => $wpdb->prepare( 'item.activation_date < %s AND ( item.stop_date IS NULL OR item.stop_date >= %s )', $start_date, $start_date ),
			'new'       => $wpdb->prepare( 'item.activation_date BETWEEN %s AND %s', $start_date, $end_date ),
			'cancelled' => $wpdb->prepare( 'item.is_cancelled AND item.stop_date BETWEEN %s AND %s', $start_date, $end_date ),
			'ended'     => $wpdb->prepare( 'NOT item.is_cancelled AND item.stop_date BETWEEN %s AND %s', $start_date, $end_date ),
			'end'       => $wpdb->prepare( 'item.activation_date <= %s AND ( item.stop_date IS NULL OR item.stop_date > %s )', $end_date, $end_date ),
		];

		$fields = [];

		foreach ( $conditions as $key => $condition ) {
			$fields[] = "SUM( CASE WHEN $condition THEN 1 ELSE 0 END ) AS {$key}_count";
			$fields[] = "SUM( CASE WHEN $condition THEN item.annual_revenue ELSE 0 END ) AS {$key}_revenue";
		}

		$fields = \implode( ', ', $fields );

		$query = <<<SQL
			SELECT
				item.is_recurring,
				item.group_id,
				MAX( item.group_post_id ) AS group_post_id,
				MAX( item.group_name ) AS group_name,
				$fields
			FROM
				(
					SELECT
						$group_fields,
						COALESCE( product.auto_renew, 0 ) AS is_recurring,
						subscription.activation_date,
						subscription.cancel_date IS NOT NULL AS is_cancelled,
						GREATEST( COALESCE( subscription.cancel_date, subscription.end_date ), subscription.activation_date ) AS stop_date,
						ROUND( product.price, 2 ) * CASE product.interval
							WHEN 'M' THEN 12
							WHEN 'Q' THEN 4
							WHEN 'Y' THEN 1
							WHEN '2Y' THEN 1 / 2
							WHEN '3Y' THEN 1 / 3
						END AS annual_revenue
					FROM
						$wpdb->orbis_subscriptions AS subscription
							INNER JOIN
						$wpdb->posts AS post
								ON subscription.post_id = post.ID
							LEFT JOIN
						$wpdb->orbis_products AS product
								ON subscription.product_id = product.id
						$group_join
					WHERE
						$where
							AND
						NOT EXISTS (
							SELECT
								1
							FROM
								$wpdb->posts AS child_post
							WHERE
								child_post.post_parent = subscription.post_id
									AND
								child_post.post_type = 'orbis_subscription'
						)
				) AS item
			GROUP BY
				item.is_recurring, item.group_id
			;
			SQL;

		$rows = $wpdb->get_results( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The conditions are prepared above.

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$totals = \array_fill_keys(
			\array_keys( $conditions ),
			[
				'count'          => 0,
				'annual_revenue' => 0.0,
			]
		);

		$excluded = [
			'new'       => 0,
			'cancelled' => 0,
		];

		$groups = [];

		foreach ( $rows as $row ) {
			if ( ! $row->is_recurring ) {
				$excluded['new']       += (int) $row->new_count;
				$excluded['cancelled'] += (int) $row->cancelled_count;

				continue;
			}

			$metrics = [];

			foreach ( \array_keys( $conditions ) as $key ) {
				$metrics[ $key ] = [
					'count'          => (int) $row->{$key . '_count'},
					'annual_revenue' => (float) $row->{$key . '_revenue'},
				];

				$totals[ $key ]['count']          += $metrics[ $key ]['count'];
				$totals[ $key ]['annual_revenue'] += $metrics[ $key ]['annual_revenue'];
			}

			if ( 'none' === $group_by || 0 === $metrics['new']['count'] + $metrics['cancelled']['count'] + $metrics['ended']['count'] ) {
				continue;
			}

			$groups[] = [
				'id'      => null === $row->group_id ? null : (int) $row->group_id,
				'post_id' => null === $row->group_post_id ? null : (int) $row->group_post_id,
				'name'    => $row->group_name,
			] + $this->finish_metrics( $metrics );
		}

		return [
			'totals'   => $this->finish_metrics( $totals ),
			'excluded' => $excluded,
			'groups'   => $groups,
		];
	}

	/**
	 * Add the net change to the metrics and round the revenue.
	 *
	 * @param array<string, array{count: int, annual_revenue: float}> $metrics Metrics.
	 * @return array<string, array{count: int, annual_revenue: float}>
	 */
	private function finish_metrics( $metrics ) {
		$metrics['net'] = [
			'count'          => $metrics['end']['count'] - $metrics['start']['count'],
			'annual_revenue' => $metrics['end']['annual_revenue'] - $metrics['start']['annual_revenue'],
		];

		return \array_map(
			fn( $metric ) => [
				'count'          => $metric['count'],
				// Adding zero turns a negative zero into zero.
				'annual_revenue' => \round( $metric['annual_revenue'], 2 ) + 0.0,
			],
			$metrics
		);
	}
}
