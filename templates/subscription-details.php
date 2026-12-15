<?php
/**
 * Subscriptions details
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb, $post;

$orbis_id        = get_post_meta( $post->ID, '_orbis_subscription_id', true );
$customer_id     = get_post_meta( $post->ID, '_orbis_subscription_customer_id', true );
$product_id      = get_post_meta( $post->ID, '_orbis_subscription_product_id', true );
$name            = get_post_meta( $post->ID, '_orbis_subscription_name', true );
$activation_date = get_post_meta( $post->ID, '_orbis_subscription_activation_date', true );
$expiration_date = get_post_meta( $post->ID, '_orbis_subscription_expiration_date', true );
$cancel_date     = get_post_meta( $post->ID, '_orbis_subscription_cancel_date', true );

$customer_fields = 'NULL AS customer_post_id';
$customer_join   = '';

if ( class_exists( \Pronamic\Orbis\Contacts\ContactsTable::class ) ) {
	$contacts_table = \Pronamic\Orbis\Contacts\ContactsTable::get_table_name();

	$customer_fields = 'customer.post_id AS customer_post_id';
	$customer_join   = "LEFT JOIN $contacts_table AS customer ON subscription.customer_id = customer.id";
}

$query = $wpdb->prepare(
	<<<SQL
	SELECT
		subscription.*,
		product.time_per_year,
		product.interval,
		$customer_fields
	FROM
		$wpdb->orbis_subscriptions AS subscription
			INNER JOIN
		$wpdb->orbis_products AS product
				ON subscription.product_id = product.id
		$customer_join
	WHERE
		subscription.post_id = %d
	LIMIT
		1
	;
	SQL,
	$post->ID
);

$subscription = $wpdb->get_row( $query );

$orbis_id        = $subscription->id;
$customer_id     = $subscription->customer_id;
$product_id      = $subscription->product_id;
$name            = $subscription->name;
$activation_date = $subscription->activation_date;
$expiration_date = $subscription->expiration_date;
$cancel_date     = $subscription->cancel_date;

$customer_post_id = $subscription->customer_post_id;

$invoice_reference        = get_post_meta( $post->ID, '_orbis_invoice_reference', true );
$invoice_line_description = get_post_meta( $post->ID, '_orbis_invoice_line_description', true );

// Dates.
$utc = new \DateTimeZone( 'UTC' );

$activation_date = null;

if ( ! empty( $subscription->activation_date ) ) {
	$activation_date = new \DateTimeImmutable( $subscription->activation_date, $utc );
}

$expiration_date = null;

if ( ! empty( $subscription->expiration_date ) ) {
	$expiration_date = new \DateTimeImmutable( $subscription->expiration_date, $utc );
}

$cancel_date = null;

if ( ! empty( $subscription->cancel_date ) ) {
	$cancel_date = new \DateTimeImmutable( $subscription->cancel_date, $utc );
}

$billed_to = null;

if ( ! empty( $subscription->billed_to ) ) {
	$billed_to = new \DateTimeImmutable( $subscription->billed_to, $utc );
}

/**
 * Child subscriptions, for example the licences of a Google Workspace subscription.
 *
 * @link https://github.com/pronamic/orbis.pronamic.nl/issues/83
 */
$child_subscriptions = $wpdb->get_results(
	$wpdb->prepare(
		<<<SQL
		SELECT
			subscription.post_id,
			subscription.name,
			subscription.activation_date,
			subscription.cancel_date,
			subscription.expiration_date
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
		ORDER BY
			subscription.activation_date,
			subscription.name
		;
		SQL,
		$post->ID
	)
);

$active_child_subscriptions = \array_filter(
	$child_subscriptions,
	fn( $child ) => null === $child->cancel_date || $child->expiration_date >= \gmdate( 'Y-m-d' )
);

?>
<div class="card mb-3">
	<div class="card-header"><?php esc_html_e( 'Subscription Details', 'orbis-subscriptions' ); ?></div>
	<div class="card-body">

		<div class="content">
			<dl>
				<?php if ( null !== $customer_post_id ) : ?>

					<dt><?php esc_html_e( 'Customer', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<a href="<?php echo esc_url( get_permalink( $customer_post_id ) ); ?>"><?php echo esc_html( get_the_title( $customer_post_id ) ); ?></a>
					</dd>

				<?php endif; ?>

				<?php if ( $post->post_parent > 0 ) : ?>

					<dt><?php esc_html_e( 'Parent Subscription', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<a href="<?php echo esc_url( get_permalink( $post->post_parent ) ); ?>"><?php echo esc_html( get_the_title( $post->post_parent ) ); ?></a>
					</dd>

				<?php endif; ?>

				<dt><?php esc_html_e( 'Status', 'orbis-subscriptions' ); ?></dt>
				<dd>
					<?php require __DIR__ . '/subscription-badges.php'; ?>
				</dd>

				<?php if ( null !== $activation_date ) : ?>

					<dt><?php esc_html_e( 'Activation date', 'orbis-subscriptions' ); ?></dt>
					<dd><?php echo \esc_html( \wp_date( 'D j M Y', $activation_date->getTimestamp() ) ); ?></dd>

				<?php endif; ?>

				<?php if ( null !== $expiration_date ) : ?>

					<dt><?php esc_html_e( 'Expiration or renewal date', 'orbis-subscriptions' ); ?></dt>
					<dd><?php echo \esc_html( \wp_date( 'D j M Y', $expiration_date->getTimestamp() ) ); ?></dd>

				<?php endif; ?>

				<?php if ( ! empty( $cancel_date ) ) : ?>

					<dt><?php esc_html_e( 'Cancel date', 'orbis-subscriptions' ); ?></dt>
					<dd><?php echo \esc_html( \wp_date( 'D j M Y', $cancel_date->getTimestamp() ) ); ?></dd>

				<?php endif; ?>

				<?php if ( ! empty( $billed_to ) ) : ?>

					<dt><?php esc_html_e( 'Billed to', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<?php

						echo \esc_html( \wp_date( 'D j M Y', $billed_to->getTimestamp() ) );

						$anchor_1 = new DateTime( '+1 month' );
						$anchor_2 = new DateTime( '+1 year' );

						if ( $billed_to <= $anchor_1 ) : 
							?>

							<div class="alert alert-primary mt-2" role="alert">
								<?php esc_html_e( '📣 Please note: this subscription may be billed again soon.', 'orbis-subscriptions' ); ?>
							</div>

						<?php endif; ?>

						<?php if ( $billed_to > $anchor_2 ) : ?>

							<div class="alert alert-danger mt-2" role="alert">
								<?php esc_html_e( '🚨 Please note: this subscription is billed further in advance than usual.', 'orbis-subscriptions' ); ?>
							</div>

						<?php endif; ?>
					</dd>

				<?php endif; ?>

				<dt><?php esc_html_e( 'Price', 'orbis-subscriptions' ); ?></dt>
				<dd><?php orbis_subscription_the_price(); ?></dd>

				<?php if ( has_term( null, 'orbis_payment_method' ) ) : ?>

					<dt><?php esc_html_e( 'Payment Method', 'orbis-subscriptions' ); ?></dt>
					<dd><?php the_terms( null, 'orbis_payment_method' ); ?></dd>

				<?php endif; ?>

				<?php if ( ! empty( $invoice_reference ) ) : ?>

					<dt><?php esc_html_e( 'Invoice reference', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<?php echo nl2br( esc_html( $invoice_reference ) ); ?></a>
					</dd>

				<?php endif; ?>

				<?php if ( ! empty( $invoice_line_description ) ) : ?>

					<dt><?php esc_html_e( 'Invoice Line Description', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<?php echo nl2br( esc_html( $invoice_line_description ) ); ?></a>
					</dd>

				<?php endif; ?>

				<?php

				$agreement_id = get_post_meta( get_the_ID(), '_orbis_subscription_agreement_id', true );

				if ( ! empty( $agreement_id ) ) :
					$agreement = get_post( $agreement_id );
					?>

					<dt><?php esc_html_e( 'Agreement', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<a href="<?php echo esc_url( get_permalink( $agreement ) ); ?>"><?php echo get_the_title( $agreement ); ?></a>
					</dd>

				<?php endif; ?>

				<?php if ( \count( $child_subscriptions ) > 0 ) : ?>

					<dt><?php esc_html_e( 'Child Subscriptions', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<?php

						echo esc_html(
							\sprintf(
								/* translators: %d: Number of active child subscriptions. */
								\_n( '%d active', '%d active', \count( $active_child_subscriptions ), 'orbis-subscriptions' ),
								\count( $active_child_subscriptions )
							)
						);

						?>

						<ul class="list-unstyled mb-0">
							<?php foreach ( $child_subscriptions as $child_subscription ) : ?>

								<li>
									<?php if ( null === $child_subscription->cancel_date ) : ?>
										<a href="<?php echo esc_url( get_permalink( $child_subscription->post_id ) ); ?>"><?php echo esc_html( $child_subscription->name ); ?></a>
									<?php else : ?>
										<del><a href="<?php echo esc_url( get_permalink( $child_subscription->post_id ) ); ?>"><?php echo esc_html( $child_subscription->name ); ?></a></del>
									<?php endif; ?>
								</li>

							<?php endforeach; ?>
						</ul>
					</dd>

				<?php endif; ?>

				<?php if ( null !== $subscription->time_per_year ) : ?>

					<dt><?php esc_html_e( 'Available time per year', 'orbis-subscriptions' ); ?></dt>
					<dd>
						<?php echo esc_html( orbis_time( $subscription->time_per_year ) ); ?>
					</dd>

				<?php endif; ?>
			</dl>
		</div>
	</div>

</div>
