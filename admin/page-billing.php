<?php
/**
 * Page billing
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Pronamic\Orbis\Subscriptions\BillingPeriod;
use Pronamic\WordPress\Money\Money;

global $wpdb;

$where_condition = '1 = 1';

$days = array_key_exists( 'orbis_days', $_GET ) ? \sanitize_text_field( \wp_unslash( $_GET['orbis_days'] ) ) : 14;

$where_condition .= ' AND ( ';
$where_condition .= $wpdb->prepare( ' ( subscription.billed_to IS NULL OR subscription.billed_to < DATE_ADD( CURDATE(), INTERVAL %d DAY ) )', $days );
$where_condition .= ' AND ( subscription.cancel_date IS NULL OR subscription.cancel_date > DATE_SUB( subscription.expiration_date, INTERVAL 14 DAY ) )';
$where_condition .= ' AND ( subscription.end_date IS NULL OR subscription.end_date > subscription.expiration_date )';
$where_condition .= ' ) ';

/**
 * Parent subscriptions are not billed, their child subscriptions (licences) are.
 *
 * @link https://github.com/pronamic/orbis.pronamic.nl/issues/83
 */
$where_condition .= " AND NOT EXISTS ( SELECT 1 FROM $wpdb->posts AS child_post WHERE child_post.post_parent = subscription.post_id AND child_post.post_type = 'orbis_subscription' ) ";

if ( array_key_exists( 'billing_until', $_GET ) ) {
	$billing_until_string = \sanitize_text_field( \wp_unslash( $_GET['billing_until'] ) );

	$billing_until_date = DateTimeImmutable::createFromFormat( 'Y-m-d', $billing_until_string );

	if ( $billing_until_date instanceof DateTimeImmutable ) {
		$where_condition .= $wpdb->prepare( ' AND IFNULL( subscription.billed_to, subscription.activation_date ) <= %s ', $billing_until_date->format( 'Y-m-d' ) );
	}
}

$customer_fields = 'subscription.customer_id, NULL AS customer_name, NULL AS customer_post_id,';
$customer_join   = '';

if ( class_exists( \Pronamic\Orbis\Contacts\ContactsTable::class ) ) {
	$contacts_table = \Pronamic\Orbis\Contacts\ContactsTable::get_table_name();

	$customer_fields = 'subscription.customer_id, customer.name AS customer_name, customer.post_id AS customer_post_id,';
	$customer_join   = "LEFT JOIN $contacts_table AS customer ON subscription.customer_id = customer.id";
}

$query = <<<SQL
	SELECT
		$customer_fields
		billing_group.id AS billing_group_id,
		billing_group.name AS billing_group_name,
		product.name AS subscription_name,
		product.price,
		product.twinfield_article,
		product.interval,
		product.post_id AS product_post_id,
		subscription.id,
		subscription.product_id,
		subscription.post_id,
		subscription.name,
		subscription.activation_date,
		subscription.expiration_date,
		subscription.cancel_date,
		subscription.billed_to,
		parent.post_id AS parent_post_id,
		parent.name AS parent_name,
		parent.expiration_date AS parent_expiration_date
	FROM
		$wpdb->orbis_subscriptions AS subscription
		$customer_join
			INNER JOIN
		$wpdb->posts AS post
				ON subscription.post_id = post.ID
			LEFT JOIN
		$wpdb->orbis_subscriptions AS parent
				ON ( post.post_parent > 0 AND parent.post_id = post.post_parent )
			LEFT JOIN
		$wpdb->orbis_products AS product
				ON subscription.product_id = product.id
			LEFT JOIN
		wp_orbis_billing_groups AS billing_group
				ON subscription.billing_group_id = billing_group.id
	WHERE
		product.auto_renew
			AND
		$where_condition
	GROUP BY
		subscription.id
	ORDER BY
		DAYOFYEAR( subscription.activation_date )
	;
	SQL;

$subscriptions = $wpdb->get_results( $query );

$customers = [];

foreach ( $subscriptions as $subscription ) {
	$subscription->billing_period = BillingPeriod::from_start(
		new DateTimeImmutable( empty( $subscription->billed_to ) ? $subscription->activation_date : $subscription->billed_to ),
		$subscription->interval,
		null === $subscription->parent_expiration_date ? null : new DateTimeImmutable( $subscription->parent_expiration_date )
	);

	$customer_id      = $subscription->customer_id;
	$billing_group_id = $subscription->billing_group_id;

	$group_key = $customer_id . '_' . ( $billing_group_id ?? '' );

	if ( ! isset( $customers[ $group_key ] ) ) {
		$customer = new stdClass();

		$customer->id                 = $subscription->customer_id;
		$customer->name               = $subscription->customer_name;
		$customer->post_id            = $subscription->customer_post_id;
		$customer->billing_group_id   = $subscription->billing_group_id;
		$customer->billing_group_name = $subscription->billing_group_name;
		$customer->subscriptions      = [];

		$customers[ $group_key ] = $customer;
	}

	$customers[ $group_key ]->subscriptions[] = $subscription;
}

?>
<div class="wrap">
	<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

	<?php foreach ( $customers as $customer ) : ?>

		<div class="panel panel-default">
			<div class="panel-heading">
				<h2 class="panel-title">
					<a href="<?php echo esc_url( get_permalink( $customer->post_id ) ); ?>"><?php echo esc_html( $customer->name ); ?></a>
					<?php if ( null !== $customer->billing_group_id ) : ?>
						— <?php echo esc_html( $customer->billing_group_name ); ?>
					<?php endif; ?>
				</h2>
			</div>

			<div class="panel-body">
				<p>
					<?php

					$ids = wp_list_pluck( $customer->subscriptions, 'id' );

					$query_args = [
						'orbis_contact_post_id'  => $customer->post_id,
						'orbis_subscription_ids' => implode( ',', $ids ),
					];

					if ( null !== $customer->billing_group_id ) {
						$query_args['orbis_billing_group_id'] = $customer->billing_group_id;
					}

					$url = add_query_arg(
						$query_args,
						home_url( 'moneybird/sales-invoices/new' )
					);

					printf(
						'<a href="%s">%s</a>',
						esc_url( $url ),
						esc_html( $url )
					);

					?>
				</p>
			</div>

			<!-- Table -->
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'ID', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Subscription', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Interval', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Price', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Name', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Parent Subscription', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Start Date', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'End Date', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Quantity', 'orbis-subscriptions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Cancel Date', 'orbis-subscriptions' ); ?></th>
					</tr>
				</thead>

				<tfoot>
					<tr>
						<td></td>
						<td></td>
						<td></td>
						<td>
							<?php

							$total = 0;
							foreach ( $customer->subscriptions as $i => $result ) {
								$total += $result->price * round( $result->billing_period->get_factor(), 2 );
							}

							$total_price = new Money( $total, 'EUR' );

							echo esc_html( $total_price->format_i18n() );

							?>
						</td>
						<td colspan="6">

						</td>
					</tr>
				</tfoot>

				<tbody>

					<?php foreach ( $customer->subscriptions as $i => $result ) : ?>

						<?php

						$date_start = $result->billing_period->get_start();
						$date_end   = $result->billing_period->get_end();

						?>
						<tr>
							<td>
								<?php echo esc_html( $result->id ); ?>
							</td>
							<td>
								<a href="<?php echo esc_url( get_permalink( $result->post_id ) ); ?>">
									<?php echo esc_html( $result->subscription_name ); ?>
								</a>
							</td>
							<td>
								<?php echo esc_html( $result->interval ); ?>
							</td>
							<td>
								<?php
								$price = new Money( $result->price, 'EUR' );
								echo esc_html( $price->format_i18n() );
								?>
							</td>
							<td>
								<?php echo esc_html( $result->name ); ?>
							</td>
							<td>
								<?php if ( null !== $result->parent_post_id ) : ?>
									<a href="<?php echo esc_url( get_permalink( $result->parent_post_id ) ); ?>">
										<?php echo esc_html( $result->parent_name ); ?>
									</a>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( date_i18n( 'D j M Y', $date_start->getTimestamp() ) ); ?>
							</td>
							<td>
								<?php echo esc_html( date_i18n( 'D j M Y', $date_end->getTimestamp() ) ); ?>
							</td>
							<td>
								<?php echo esc_html( number_format_i18n( $result->billing_period->get_factor(), 2 ) ); ?>
							</td>
							<td>
								<?php echo esc_html( $result->cancel_date ); ?>
							</td>
						</tr>

					<?php endforeach; ?>

				</tbody>
			</table>

			<div class="panel-footer">

			</div>
		</div>

	<?php endforeach; ?>
</div>
