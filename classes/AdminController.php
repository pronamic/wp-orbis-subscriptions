<?php
/**
 * Admin controller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

/**
 * Title: Orbis Subscriptions admin class
 * Description:
 * Copyright: Copyright (c) 2005 - 2014
 * Company: Pronamic
 *
 * @author Remco Tolsma
 * @version 1.0.0
 */
class AdminController {
	/**
	 * Constructs and initialize an Orbis Subscriptions admin object
	 */
	public function __construct(
		/**
		 * Plugin
		 */
		private $plugin
	) {
		// Actions
		add_action( 'admin_menu', $this->admin_menu( ... ) );


		add_action( 'admin_enqueue_scripts', $this->admin_enqueue_scripts( ... ) );
	}

	/**
	 * Admin enqueue scripts.
	 *
	 * The contact picker script is registered by the Orbis Contacts plugin.
	 *
	 * @param string $hook_suffix Hook suffix.
	 * @return void
	 */
	public function admin_enqueue_scripts( $hook_suffix ) {
		if ( ! \in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}

		$screen = \get_current_screen();

		if ( null === $screen || 'orbis_subscription' !== $screen->post_type ) {
			return;
		}

		if ( \wp_script_is( 'orbis-contact-select2', 'registered' ) ) {
			\wp_enqueue_script( 'orbis-contact-select2' );
		}
	}

	/**
	 * Admin menu
	 */
	public function admin_menu() {
		\add_submenu_page(
			'edit.php?post_type=orbis_subscription',
			__( 'Orbis Subscriptions Statistics', 'orbis-subscriptions' ),
			__( 'Statistics', 'orbis-subscriptions' ),
			'manage_options',
			'orbis_subscriptions_statistics',
			$this->page_statistics( ... )
		);

		\add_submenu_page(
			'edit.php?post_type=orbis_subscription',
			\__( 'Orbis Subscriptions Billing', 'orbis-subscriptions' ),
			\__( 'Billing', 'orbis-subscriptions' ),
			'manage_options',
			'orbis_subscriptions_billing',
			$this->page_billing( ... )
		);
	}

	/**
	 * Page statistics.
	 *
	 * @return void
	 */
	public function page_statistics() {
		include __DIR__ . '/../admin/page-statistics.php';
	}

	/**
	 * Page billing.
	 *
	 * @return void
	 */
	public function page_billing() {
		include __DIR__ . '/../admin/page-billing.php';
	}
}
