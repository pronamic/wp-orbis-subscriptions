<?php
/**
 * Abilities controller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2024 Pronamic
 * @license   GPL-2.0-or-later
 * @package   Pronamic\Orbis\Subscriptions
 */

namespace Pronamic\Orbis\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/**
 * Abilities controller class
 *
 * @link https://developer.wordpress.org/news/2025/11/introducing-the-wordpress-abilities-api/
 */
class AbilitiesController {
	/**
	 * Construct abilities controller.
	 *
	 * @param Canceller $canceller Canceller.
	 * @param Report    $report    Report.
	 */
	public function __construct(
		/**
		 * Canceller.
		 */
		private readonly Canceller $canceller,
		/**
		 * Report.
		 */
		private readonly Report $report
	) {
	}

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function setup() {
		\add_action( 'wp_abilities_api_categories_init', $this->register_ability_categories( ... ) );
		\add_action( 'wp_abilities_api_init', $this->register_abilities( ... ) );

		\add_filter( 'orbis_mcp_server_tools', $this->mcp_server_tools( ... ) );
	}

	/**
	 * Add abilities to the Orbis MCP server tools.
	 *
	 * @link https://github.com/pronamic/orbis-mcp-server
	 * @param string[] $tools Ability names.
	 * @return string[]
	 */
	public function mcp_server_tools( $tools ) {
		$tools[] = 'orbis-subscriptions/search';
		$tools[] = 'orbis-subscriptions/report';
		$tools[] = 'orbis-subscriptions/create';
		$tools[] = 'orbis-subscriptions/set-parent';
		$tools[] = 'orbis-subscriptions/cancel';
		$tools[] = 'orbis-subscriptions/uncancel';

		return $tools;
	}

	/**
	 * Register ability categories.
	 *
	 * @return void
	 */
	public function register_ability_categories() {
		\wp_register_ability_category(
			'orbis-subscriptions',
			[
				'label'       => \__( 'Orbis Subscriptions', 'orbis-subscriptions' ),
				'description' => \__( 'Abilities for working with Orbis subscriptions.', 'orbis-subscriptions' ),
			]
		);
	}

	/**
	 * Register abilities.
	 *
	 * @return void
	 */
	public function register_abilities() {
		$nullable_string = [
			'type' => [ 'string', 'null' ],
		];

		$nullable_integer = [
			'type' => [ 'integer', 'null' ],
		];

		$ai_schema = [
			'type'                 => 'object',
			'required'             => [ 'provider_id', 'model_id' ],
			'properties'           => [
				'provider_id'   => [
					'type'        => 'string',
					'description' => \__( 'ID of the AI provider, for example "anthropic", "openai" or "google".', 'orbis-subscriptions' ),
					'minLength'   => 1,
				],
				'provider_name' => [
					'type'        => 'string',
					'description' => \__( 'Name of the AI provider, for example "Anthropic", "OpenAI" or "Google".', 'orbis-subscriptions' ),
				],
				'model_id'      => [
					'type'        => 'string',
					'description' => \__( 'ID of the AI model, for example "claude-opus-4-1", "gpt-5" or "gemini-2.5-pro".', 'orbis-subscriptions' ),
					'minLength'   => 1,
				],
				'model_name'    => [
					'type'        => 'string',
					'description' => \__( 'Name of the AI model, for example "Claude Opus 4.1", "GPT-5" or "Gemini 2.5 Pro".', 'orbis-subscriptions' ),
				],
			],
			'additionalProperties' => false,
		];

		$explanation_schema = [
			'type'        => 'string',
			'description' => \__( 'Optional explanation of the change, for example the source of the data. It is added to the comment that documents the change on the subscription.', 'orbis-subscriptions' ),
		];

		$date_pattern = '^\\d{4}-\\d{2}-\\d{2}$';

		$subscription_schema = [
			'type'       => 'object',
			'properties' => [
				'id'              => [ 'type' => 'integer' ],
				'post_id'         => [ 'type' => 'integer' ],
				'title'           => [ 'type' => 'string' ],
				'name'            => [ 'type' => 'string' ],
				'url'             => [ 'type' => 'string' ],
				'customer'        => [
					'type'       => [ 'object', 'null' ],
					'properties' => [
						'id'      => [ 'type' => 'integer' ],
						'post_id' => [ 'type' => 'integer' ],
						'name'    => [ 'type' => 'string' ],
						'type'    => [ 'type' => 'string' ],
					],
				],
				'product'         => [
					'type'       => [ 'object', 'null' ],
					'properties' => [
						'id'       => [ 'type' => 'integer' ],
						'post_id'  => $nullable_integer,
						'name'     => [ 'type' => 'string' ],
						'price'    => [ 'type' => [ 'number', 'null' ] ],
						'interval' => $nullable_string,
					],
				],
				'parent'          => [
					'type'       => [ 'object', 'null' ],
					'properties' => [
						'id'      => [ 'type' => 'integer' ],
						'post_id' => [ 'type' => 'integer' ],
						'name'    => [ 'type' => 'string' ],
					],
				],
				'activation_date' => $nullable_string,
				'expiration_date' => $nullable_string,
				'cancel_date'     => $nullable_string,
				'end_date'        => $nullable_string,
				'billed_to'       => $nullable_string,
				'comment_count'   => [ 'type' => 'integer' ],
				'comments'        => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'id'      => [ 'type' => 'integer' ],
							'type'    => [ 'type' => 'string' ],
							'author'  => [ 'type' => 'string' ],
							'date'    => [ 'type' => 'string' ],
							'content' => [ 'type' => 'string' ],
							'url'     => [ 'type' => 'string' ],
						],
					],
				],
			],
		];

		\wp_register_ability(
			'orbis-subscriptions/search',
			[
				'label'               => \__( 'Search subscriptions', 'orbis-subscriptions' ),
				'description'         => \__( 'Searches Orbis subscriptions by name, customer or product and returns the matching subscriptions with their customer, product, dates, comment count and latest comments. Use orbis/search-comments for the full comment history of a subscription. Use orbis-subscriptions/report to count new and cancelled subscriptions in a period and for the revenue involved.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'default'              => [],
					'properties'           => [
						'search'         => [
							'type'        => 'string',
							'description' => \__( 'Search term, matched against the subscription name, the subscription title, the customer name and the product name.', 'orbis-subscriptions' ),
						],
						'customer_id'    => [
							'type'        => 'integer',
							'description' => \__( 'Limit the results to subscriptions of this customer, an Orbis contact ID (person or organization).', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'product_id'     => [
							'type'        => 'integer',
							'description' => \__( 'Limit the results to subscriptions of this Orbis product ID.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'parent_post_id' => [
							'type'        => 'integer',
							'description' => \__( 'Limit the results to the child subscriptions of this parent subscription, the post ID of the parent subscription.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'status'         => [
							'type'        => 'string',
							'description' => \__( 'Limit the results to active subscriptions (not cancelled or not yet expired), cancelled subscriptions, or any subscription.', 'orbis-subscriptions' ),
							'enum'        => [ 'any', 'active', 'cancelled' ],
							'default'     => 'any',
						],
						'activated_from' => [
							'type'        => 'string',
							'description' => \__( 'Limit the results to subscriptions activated on or after this date, in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'activated_to'   => [
							'type'        => 'string',
							'description' => \__( 'Limit the results to subscriptions activated on or before this date, in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'cancelled_from' => [
							'type'        => 'string',
							'description' => \__( 'Limit the results to subscriptions cancelled on or after this date, in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'cancelled_to'   => [
							'type'        => 'string',
							'description' => \__( 'Limit the results to subscriptions cancelled on or before this date, in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'comments'       => [
							'type'        => 'integer',
							'description' => \__( 'Number of latest comments to include per subscription. Use orbis/search-comments for the full comment history.', 'orbis-subscriptions' ),
							'minimum'     => 0,
							'maximum'     => 10,
							'default'     => 3,
						],
						'per_page'       => [
							'type'        => 'integer',
							'description' => \__( 'Maximum number of subscriptions to return.', 'orbis-subscriptions' ),
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 20,
						],
						'page'           => [
							'type'        => 'integer',
							'description' => \__( 'Page of results to return.', 'orbis-subscriptions' ),
							'minimum'     => 1,
							'default'     => 1,
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'total'         => [ 'type' => 'integer' ],
						'page'          => [ 'type' => 'integer' ],
						'per_page'      => [ 'type' => 'integer' ],
						'subscriptions' => [
							'type'  => 'array',
							'items' => $subscription_schema,
						],
					],
				],
				'execute_callback'    => $this->search_subscriptions( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);

		$metric_schema = [
			'type'       => 'object',
			'properties' => [
				'count'          => [ 'type' => 'integer' ],
				'annual_revenue' => [ 'type' => 'number' ],
			],
		];

		$metrics_properties = [
			'start'     => $metric_schema,
			'new'       => $metric_schema,
			'cancelled' => $metric_schema,
			'ended'     => $metric_schema,
			'end'       => $metric_schema,
			'net'       => $metric_schema,
		];

		\wp_register_ability(
			'orbis-subscriptions/report',
			[
				'label'               => \__( 'Report subscriptions', 'orbis-subscriptions' ),
				'description'         => \__( 'Reports how many Orbis subscriptions were added and cancelled in a period and the annual revenue involved, in total and optionally grouped by customer or product. Use it for questions such as how many subscriptions were cancelled last year, which customers or products lost the most revenue, and whether the subscriptions grew or shrank. new counts subscriptions activated in the period, cancelled counts subscriptions by the date the customer cancelled, even if they are still active up to their expiration date, and ended counts subscriptions that reached a fixed end date without being cancelled. start and end are the subscriptions that were activated and not cancelled or ended before and after the period, net is end minus start, so start + new - cancelled - ended = end. annual_revenue is the recurring revenue per year at the current product price, not the invoiced amount: price changes and discounts are not taken into account, tell the user this. A customer that switches to another product counts as both cancelled and new. Parent subscriptions are left out because only their child subscriptions are billed. Subscriptions of products that do not renew are left out too, excluded shows how many. Always mention the period in the answer, because last year can mean the previous calendar year or the past 12 months. Use orbis-subscriptions/search with the activated and cancelled date filters to list the subscriptions behind the numbers.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'required'             => [ 'start_date', 'end_date' ],
					'properties'           => [
						'start_date'  => [
							'type'        => 'string',
							'description' => \__( 'First day of the period in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'end_date'    => [
							'type'        => 'string',
							'description' => \__( 'Last day of the period (inclusive) in Y-m-d format.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'group_by'    => [
							'type'        => 'string',
							'description' => \__( 'Group the numbers by customer or product. Groups without changes in the period are left out, but they are included in the totals.', 'orbis-subscriptions' ),
							'enum'        => [ 'none', 'customer', 'product' ],
							'default'     => 'none',
						],
						'customer_id' => [
							'type'        => 'integer',
							'description' => \__( 'Limit the report to subscriptions of this customer, an Orbis contact ID (person or organization).', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'product_id'  => [
							'type'        => 'integer',
							'description' => \__( 'Limit the report to subscriptions of this Orbis product ID.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'orderby'     => [
							'type'        => 'string',
							'description' => \__( 'Annual revenue to sort the groups by, highest first: cancelled, new, or net for the largest change up or down.', 'orbis-subscriptions' ),
							'enum'        => [ 'cancelled', 'new', 'net' ],
							'default'     => 'cancelled',
						],
						'per_page'    => [
							'type'        => 'integer',
							'description' => \__( 'Maximum number of groups to return.', 'orbis-subscriptions' ),
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 50,
						],
						'page'        => [
							'type'        => 'integer',
							'description' => \__( 'Page of groups to return.', 'orbis-subscriptions' ),
							'minimum'     => 1,
							'default'     => 1,
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'start_date'   => [ 'type' => 'string' ],
						'end_date'     => [ 'type' => 'string' ],
						'currency'     => [ 'type' => 'string' ],
						'totals'       => [
							'type'       => 'object',
							'properties' => $metrics_properties,
						],
						'excluded'     => [
							'type'        => 'object',
							'description' => \__( 'Number of new and cancelled subscriptions of products that do not renew, these are not part of the other numbers.', 'orbis-subscriptions' ),
							'properties'  => [
								'new'       => [ 'type' => 'integer' ],
								'cancelled' => [ 'type' => 'integer' ],
							],
						],
						'total_groups' => [ 'type' => 'integer' ],
						'page'         => [ 'type' => 'integer' ],
						'per_page'     => [ 'type' => 'integer' ],
						'groups'       => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'id'      => $nullable_integer,
									'post_id' => $nullable_integer,
									'name'    => $nullable_string,
									...$metrics_properties,
								],
							],
						],
					],
				],
				'execute_callback'    => $this->report_subscriptions( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);

		\wp_register_ability(
			'orbis-subscriptions/create',
			[
				'label'               => \__( 'Create subscription', 'orbis-subscriptions' ),
				'description'         => \__( 'Creates an Orbis subscription for a customer and product, for example a parent subscription "Google Workspace Business Starter - example.com" for the licences of a domain. The title is "{product} - {name}". A comment on the subscription documents the creation. Only create a subscription when the user asked for it. AI assistants must always pass their AI provider and model in the ai input. Use orbis-subscriptions/set-parent to place subscriptions under a parent subscription.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'required'             => [ 'customer_id', 'product_id', 'name', 'expiration_date', 'ai' ],
					'properties'           => [
						'customer_id'     => [
							'type'        => 'integer',
							'description' => \__( 'Orbis contact ID of the customer (person or organization), the customer.id in the orbis-subscriptions/search output.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'product_id'      => [
							'type'        => 'integer',
							'description' => \__( 'Orbis product ID, the product.id in the orbis-subscriptions/search output or the id in the orbis-products/search-products output.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'name'            => [
							'type'        => 'string',
							'description' => \__( 'Name of the subscription, for example a domain name or an email address.', 'orbis-subscriptions' ),
							'minLength'   => 1,
						],
						'activation_date' => [
							'type'        => 'string',
							'description' => \__( 'Activation date in Y-m-d format. Defaults to today.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'expiration_date' => [
							'type'        => 'string',
							'description' => \__( 'Expiration or renewal date in Y-m-d format. For a parent subscription this is the renewal date at the supplier, for example at Google.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'explanation'     => $explanation_schema,
						'ai'              => [
							...$ai_schema,
							'description' => \__( 'The AI provider and model that created this subscription. AI assistants must always provide this, with the exact provider and model they run on.', 'orbis-subscriptions' ),
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'subscription' => $subscription_schema,
					],
				],
				'execute_callback'    => $this->create_subscription( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ) && \current_user_can( 'publish_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					],
				],
			]
		);

		\wp_register_ability(
			'orbis-subscriptions/set-parent',
			[
				'label'               => \__( 'Set parent subscription', 'orbis-subscriptions' ),
				'description'         => \__( 'Places one or more subscriptions under a parent subscription, or removes them from their parent with parent_post_id 0. For example the licences of a Google Workspace domain under one parent subscription. Child subscriptions take over the expiration date of the parent and are billed pro rata up to it, so they align with the renewal date of the parent. The parent and the children must have the same customer and product, and the parent cannot have a parent itself. All subscriptions are validated before any change is made, so either all or none are changed. A comment on each subscription documents the change. AI assistants must always pass their AI provider and model in the ai input.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'required'             => [ 'parent_post_id', 'post_ids', 'ai' ],
					'properties'           => [
						'parent_post_id' => [
							'type'        => 'integer',
							'description' => \__( 'Post ID of the parent subscription, the post_id in the orbis-subscriptions/search output. Use 0 to remove the subscriptions from their parent.', 'orbis-subscriptions' ),
							'minimum'     => 0,
						],
						'post_ids'       => [
							'type'        => 'array',
							'description' => \__( 'Post IDs of the subscriptions to place under the parent subscription.', 'orbis-subscriptions' ),
							'items'       => [
								'type'    => 'integer',
								'minimum' => 1,
							],
							'minItems'    => 1,
							'maxItems'    => 100,
						],
						'explanation'    => $explanation_schema,
						'ai'             => [
							...$ai_schema,
							'description' => \__( 'The AI provider and model that made this change. AI assistants must always provide this, with the exact provider and model they run on.', 'orbis-subscriptions' ),
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'parent'        => [
							...$subscription_schema,
							'type' => [ 'object', 'null' ],
						],
						'subscriptions' => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'subscription'        => $subscription_schema,
									'previous_parent_post_id' => $nullable_integer,
									'expiration_date_before' => $nullable_string,
									'next_billing_period' => [
										'type'       => [ 'object', 'null' ],
										'properties' => [
											'start_date' => [ 'type' => 'string' ],
											'end_date'   => [ 'type' => 'string' ],
											'quantity'   => [ 'type' => 'number' ],
										],
									],
								],
							],
						],
					],
				],
				'execute_callback'    => $this->set_parent( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					],
				],
			]
		);

		$cancel_output_schema = [
			'type'       => 'object',
			'properties' => [
				'changed'      => [
					'type'        => 'boolean',
					'description' => \__( 'Whether the subscription changed. False when the subscription already had the requested state.', 'orbis-subscriptions' ),
				],
				'subscription' => $subscription_schema,
				'children'     => [
					'type'        => 'array',
					'description' => \__( 'Child subscriptions that were changed together with the parent subscription.', 'orbis-subscriptions' ),
					'items'       => $subscription_schema,
				],
				'_links'       => [
					'type'        => 'object',
					'description' => \__( 'HAL links. comment is the web page (text/html) of the comment that documents the change on the subscription, show this link to the user.', 'orbis-subscriptions' ),
					'properties'  => [
						'comment' => [
							'type'       => 'object',
							'properties' => [
								'href'  => [ 'type' => 'string' ],
								'type'  => [ 'type' => 'string' ],
								'title' => [ 'type' => 'string' ],
							],
						],
					],
				],
			],
		];

		\wp_register_ability(
			'orbis-subscriptions/cancel',
			[
				'label'               => \__( 'Cancel subscription', 'orbis-subscriptions' ),
				'description'         => \__( 'Cancels an Orbis subscription after the customer cancelled it. It must always be possible to trace the cancellation back to the customer, so record its source: print the cancellation email of the customer, or the submission of the cancellation form, to PDF, upload it with orbis/upload-media or orbis/create-upload-link with post_id set to the post ID of the subscription, and pass its id in attachment_ids. Pass the person who cancelled in requested_by, the date of the email or form submission in cancel_date, and in the explanation how the cancellation was received, the reason and any other context, for example the website that moves to another agency or an agreement about the last invoice. The more context, the better. The subscription is not deleted: it stays active up to the expiration date and is not renewed after that. A subscription that is cancelled less than 1 month before the expiration date is renewed once more, final_expiration_date in the output is the date the subscription ends, tell the user this date. Always show the user the link to the comment that documents the cancellation, _links.comment.href in the output, so they can check it in Orbis. Cancelling a parent subscription also cancels its active child subscriptions. Cancelling a subscription that is already cancelled changes nothing. A comment on each subscription documents the cancellation with the source and the explanation. Only cancel a subscription when the user asked for it. AI assistants must always pass their AI provider and model in the ai input. Use orbis-subscriptions/uncancel to withdraw a cancellation.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'required'             => [ 'post_id', 'explanation', 'ai' ],
					'properties'           => [
						'post_id'        => [
							'type'        => 'integer',
							'description' => \__( 'Post ID of the subscription, the post_id in the orbis-subscriptions/search output.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'requested_by'   => [
							'type'        => 'string',
							'description' => \__( 'Person at the customer who cancelled the subscription, with name and email address, for example "Jan Jansen <jan@example.com>".', 'orbis-subscriptions' ),
						],
						'attachment_ids' => [
							'type'        => 'array',
							'description' => \__( 'Attachment IDs of the cancellation of the customer in the media library, for example the cancellation email or the submission of the cancellation form printed to PDF. Upload the file first with orbis/upload-media or orbis/create-upload-link. Files that are not attached to a post yet are attached to the subscription.', 'orbis-subscriptions' ),
							'items'       => [
								'type'    => 'integer',
								'minimum' => 1,
							],
							'maxItems'    => 10,
						],
						'cancel_date'    => [
							'type'        => 'string',
							'description' => \__( 'Date the customer cancelled the subscription in Y-m-d format, for example the date of the email of the customer. Defaults to today, cannot be in the future.', 'orbis-subscriptions' ),
							'pattern'     => $date_pattern,
						],
						'explanation'    => [
							...$explanation_schema,
							'description' => \__( 'How the cancellation was received, for example "Cancelled by email of 12 December 2026", the reason and any other context. It is added to the comment that documents the cancellation.', 'orbis-subscriptions' ),
							'minLength'   => 1,
						],
						'ai'             => [
							...$ai_schema,
							'description' => \__( 'The AI provider and model that made this change. AI assistants must always provide this, with the exact provider and model they run on.', 'orbis-subscriptions' ),
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					...$cancel_output_schema,
					'properties' => [
						...$cancel_output_schema['properties'],
						'final_expiration_date' => [
							'type'        => [ 'string', 'null' ],
							'description' => \__( 'Date the subscription ends, in Y-m-d format. Null when unknown.', 'orbis-subscriptions' ),
						],
						'attachments'           => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'id'    => [ 'type' => 'integer' ],
									'title' => [ 'type' => 'string' ],
									'url'   => [ 'type' => 'string' ],
								],
							],
						],
					],
				],
				'execute_callback'    => $this->cancel_subscription( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);

		\wp_register_ability(
			'orbis-subscriptions/uncancel',
			[
				'label'               => \__( 'Withdraw subscription cancellation', 'orbis-subscriptions' ),
				'description'         => \__( 'Withdraws the cancellation of an Orbis subscription, so it is renewed again. For a parent subscription the cancellation of the child subscriptions that were cancelled on the same date is withdrawn too. Withdrawing the cancellation of a subscription that is not cancelled changes nothing. A comment on each subscription documents the change. Always show the user the link to the comment that documents the withdrawal, _links.comment.href in the output, so they can check it in Orbis. AI assistants must always pass their AI provider and model in the ai input.', 'orbis-subscriptions' ),
				'category'            => 'orbis-subscriptions',
				'input_schema'        => [
					'type'                 => 'object',
					'required'             => [ 'post_id', 'ai' ],
					'properties'           => [
						'post_id'     => [
							'type'        => 'integer',
							'description' => \__( 'Post ID of the subscription, the post_id in the orbis-subscriptions/search output.', 'orbis-subscriptions' ),
							'minimum'     => 1,
						],
						'explanation' => $explanation_schema,
						'ai'          => [
							...$ai_schema,
							'description' => \__( 'The AI provider and model that made this change. AI assistants must always provide this, with the exact provider and model they run on.', 'orbis-subscriptions' ),
						],
					],
					'additionalProperties' => false,
				],
				'output_schema'       => $cancel_output_schema,
				'execute_callback'    => $this->uncancel_subscription( ... ),
				'permission_callback' => fn() => \current_user_can( 'edit_posts' ),
				'meta'                => [
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);
	}

	/**
	 * Search subscriptions.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function search_subscriptions( $input = [] ) {
		global $wpdb;

		$input = \wp_parse_args(
			(array) $input,
			[
				'search'         => '',
				'customer_id'    => null,
				'product_id'     => null,
				'parent_post_id' => null,
				'status'         => 'any',
				'comments'       => 3,
				'per_page'       => 20,
				'page'           => 1,
			]
		);

		[ $fields, $join, $has_customers, $has_products ] = $this->get_select_parts();

		$conditions = [
			"post.post_status = 'publish'",
		];

		$search = \trim( (string) $input['search'] );

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';

			$search_conditions = [
				$wpdb->prepare( 'subscription.name LIKE %s', $like ),
				$wpdb->prepare( 'post.post_title LIKE %s', $like ),
			];

			if ( $has_customers ) {
				$search_conditions[] = $wpdb->prepare( 'customer.name LIKE %s', $like );
			}

			if ( $has_products ) {
				$search_conditions[] = $wpdb->prepare( 'product.name LIKE %s', $like );
			}

			$conditions[] = '( ' . \implode( ' OR ', $search_conditions ) . ' )';
		}

		if ( null !== $input['customer_id'] ) {
			$conditions[] = $wpdb->prepare( 'subscription.customer_id = %d', $input['customer_id'] );
		}

		if ( null !== $input['product_id'] ) {
			$conditions[] = $wpdb->prepare( 'subscription.product_id = %d', $input['product_id'] );
		}

		if ( null !== $input['parent_post_id'] ) {
			$conditions[] = $wpdb->prepare( 'post.post_parent = %d', $input['parent_post_id'] );
		}

		$date_conditions = [
			'activated_from' => 'subscription.activation_date >= %s',
			'activated_to'   => 'subscription.activation_date <= %s',
			'cancelled_from' => 'subscription.cancel_date >= %s',
			'cancelled_to'   => 'subscription.cancel_date <= %s',
		];

		foreach ( $date_conditions as $name => $condition ) {
			if ( ! isset( $input[ $name ] ) ) {
				continue;
			}

			$date = $this->parse_date( $input[ $name ], $name );

			if ( $date instanceof WP_Error ) {
				return $date;
			}

			$conditions[] = $wpdb->prepare( $condition, $date->format( 'Y-m-d' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The conditions are defined above.
		}

		switch ( $input['status'] ) {
			case 'active':
				$conditions[] = '( subscription.cancel_date IS NULL OR subscription.expiration_date >= CURRENT_DATE() )';

				break;
			case 'cancelled':
				$conditions[] = 'subscription.cancel_date IS NOT NULL';

				break;
		}

		$where = \implode( ' AND ', $conditions );

		$per_page = \max( 1, \min( 100, (int) $input['per_page'] ) );
		$page     = \max( 1, (int) $input['page'] );
		$offset   = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( "SELECT COUNT( subscription.id ) FROM $join WHERE $where;" );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT $fields FROM $join WHERE $where ORDER BY subscription.id DESC LIMIT %d OFFSET %d;",
				$per_page,
				$offset
			)
		);

		$post_ids = \array_map( fn( $row ) => (int) $row->post_id, $results );

		\_prime_post_caches( $post_ids, false, false );

		$comments_per_subscription = \max( 0, \min( 10, (int) $input['comments'] ) );

		if ( $comments_per_subscription > 0 ) {
			$comments = $this->get_latest_comments( $post_ids, $comments_per_subscription );

			foreach ( $results as $row ) {
				$row->comments = $comments[ (int) $row->post_id ] ?? [];
			}
		}

		return [
			'total'         => $total,
			'page'          => $page,
			'per_page'      => $per_page,
			'subscriptions' => \array_map( $this->format_subscription( ... ), $results ),
		];
	}

	/**
	 * Report subscriptions.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function report_subscriptions( $input = [] ) {
		global $wpdb;

		$input = \wp_parse_args(
			(array) $input,
			[
				'start_date'  => '',
				'end_date'    => '',
				'group_by'    => 'none',
				'customer_id' => null,
				'product_id'  => null,
				'orderby'     => 'cancelled',
				'per_page'    => 50,
				'page'        => 1,
			]
		);

		$start_date = $this->parse_date( $input['start_date'], 'start_date' );

		if ( $start_date instanceof WP_Error ) {
			return $start_date;
		}

		$end_date = $this->parse_date( $input['end_date'], 'end_date' );

		if ( $end_date instanceof WP_Error ) {
			return $end_date;
		}

		if ( $end_date < $start_date ) {
			return new WP_Error(
				'orbis_subscriptions_invalid_period',
				\__( 'The end date cannot be before the start date.', 'orbis-subscriptions' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! isset( $wpdb->orbis_products ) ) {
			return new WP_Error( 'orbis_subscriptions_products_unavailable', \__( 'The report requires the Orbis Products plugin.', 'orbis-subscriptions' ) );
		}

		$contacts_table = null;

		if ( 'customer' === $input['group_by'] ) {
			if ( ! \class_exists( \Pronamic\Orbis\Contacts\ContactsTable::class ) ) {
				return new WP_Error( 'orbis_subscriptions_contacts_unavailable', \__( 'Grouping by customer requires the Orbis Contacts plugin.', 'orbis-subscriptions' ) );
			}

			$contacts_table = \Pronamic\Orbis\Contacts\ContactsTable::get_table_name();
		}

		$report = $this->report->get_report(
			$start_date->format( 'Y-m-d' ),
			$end_date->format( 'Y-m-d' ),
			$input['group_by'],
			null === $input['customer_id'] ? null : (int) $input['customer_id'],
			null === $input['product_id'] ? null : (int) $input['product_id'],
			$contacts_table
		);

		if ( null === $report ) {
			return new WP_Error( 'orbis_subscriptions_report_failed', \__( 'The report could not be retrieved from the database.', 'orbis-subscriptions' ) );
		}

		$groups  = $report['groups'];
		$orderby = $input['orderby'];

		\usort(
			$groups,
			fn( $a, $b ) => [ \abs( $b[ $orderby ]['annual_revenue'] ), $b[ $orderby ]['count'], $a['id'] ] <=> [ \abs( $a[ $orderby ]['annual_revenue'] ), $a[ $orderby ]['count'], $b['id'] ]
		);

		$per_page = \max( 1, \min( 100, (int) $input['per_page'] ) );
		$page     = \max( 1, (int) $input['page'] );

		return [
			'start_date'   => $start_date->format( 'Y-m-d' ),
			'end_date'     => $end_date->format( 'Y-m-d' ),
			'currency'     => 'EUR',
			'totals'       => $report['totals'],
			'excluded'     => $report['excluded'],
			'total_groups' => \count( $groups ),
			'page'         => $page,
			'per_page'     => $per_page,
			'groups'       => \array_slice( $groups, ( $page - 1 ) * $per_page, $per_page ),
		];
	}

	/**
	 * Get the fields and joins to select subscriptions with their customer, product and parent.
	 *
	 * @return array{0: string, 1: string, 2: bool, 3: bool} Fields, joins, whether customers and whether products are available.
	 */
	private function get_select_parts() {
		global $wpdb;

		$has_customers = \class_exists( \Pronamic\Orbis\Contacts\ContactsTable::class );
		$has_products  = isset( $wpdb->orbis_products );

		$fields = <<<'SQL'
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
			post.post_title,
			post.comment_count,
			parent.id AS parent_id,
			parent.post_id AS parent_post_id,
			parent.name AS parent_name
			SQL;

		$join = <<<SQL
			$wpdb->orbis_subscriptions AS subscription
				INNER JOIN
			$wpdb->posts AS post
					ON subscription.post_id = post.ID
				LEFT JOIN
			$wpdb->orbis_subscriptions AS parent
					ON ( post.post_parent > 0 AND parent.post_id = post.post_parent )
			SQL;

		if ( $has_customers ) {
			$contacts_table = \Pronamic\Orbis\Contacts\ContactsTable::get_table_name();

			$fields .= <<<'SQL'
				,
				customer.post_id AS customer_post_id,
				customer.name AS customer_name,
				customer_post.post_type AS customer_type
				SQL;

			$join .= "\n" . <<<SQL
					LEFT JOIN
				$contacts_table AS customer
						ON subscription.customer_id = customer.id
					LEFT JOIN
				$wpdb->posts AS customer_post
						ON customer.post_id = customer_post.ID
				SQL;
		}

		if ( $has_products ) {
			$fields .= <<<'SQL'
				,
				product.post_id AS product_post_id,
				product.name AS product_name,
				product.price AS product_price,
				product.interval AS product_interval
				SQL;

			$join .= "\n" . <<<SQL
					LEFT JOIN
				$wpdb->orbis_products AS product
						ON subscription.product_id = product.id
				SQL;
		}

		return [ $fields, $join, $has_customers, $has_products ];
	}

	/**
	 * Get a published subscription in the ability output format.
	 *
	 * @param int $post_id Post ID of the subscription.
	 * @return array|null
	 */
	private function get_subscription( $post_id ) {
		global $wpdb;

		[ $fields, $join ] = $this->get_select_parts();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT $fields FROM $join WHERE post.post_status = 'publish' AND subscription.post_id = %d LIMIT 1;",
				$post_id
			)
		);

		return ( null === $row ) ? null : $this->format_subscription( $row );
	}

	/**
	 * Create subscription.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function create_subscription( $input = [] ) {
		global $wpdb;

		$input = (array) $input;

		$comment_meta = $this->get_ability_meta( 'orbis-subscriptions/create', $input );

		if ( $comment_meta instanceof WP_Error ) {
			return $comment_meta;
		}

		$customer_id = (int) ( $input['customer_id'] ?? 0 );

		if ( \class_exists( \Pronamic\Orbis\Contacts\ContactsTable::class ) ) {
			$contacts_table = \Pronamic\Orbis\Contacts\ContactsTable::get_table_name();

			$customer_exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $contacts_table WHERE id = %d;", $customer_id ) );

			if ( null === $customer_exists ) {
				return new WP_Error(
					'orbis_subscriptions_customer_not_found',
					/* translators: %d: Orbis contact ID. */
					\sprintf( \__( 'Customer with Orbis contact ID %d not found.', 'orbis-subscriptions' ), $customer_id ),
					[ 'status' => 400 ]
				);
			}
		}

		$product_id = (int) ( $input['product_id'] ?? 0 );

		$product = $wpdb->get_row( $wpdb->prepare( "SELECT id, name FROM $wpdb->orbis_products WHERE id = %d;", $product_id ) );

		if ( null === $product ) {
			return new WP_Error(
				'orbis_subscriptions_product_not_found',
				/* translators: %d: Orbis product ID. */
				\sprintf( \__( 'Product with Orbis product ID %d not found.', 'orbis-subscriptions' ), $product_id ),
				[ 'status' => 400 ]
			);
		}

		$name = \sanitize_text_field( (string) ( $input['name'] ?? '' ) );

		if ( '' === $name ) {
			return new WP_Error( 'orbis_subscriptions_missing_name', \__( 'The name is required.', 'orbis-subscriptions' ), [ 'status' => 400 ] );
		}

		$activation_date = $this->parse_date( $input['activation_date'] ?? \wp_date( 'Y-m-d' ), 'activation_date' );

		if ( $activation_date instanceof WP_Error ) {
			return $activation_date;
		}

		$expiration_date = $this->parse_date( $input['expiration_date'] ?? '', 'expiration_date' );

		if ( $expiration_date instanceof WP_Error ) {
			return $expiration_date;
		}

		if ( $expiration_date < $activation_date ) {
			return new WP_Error(
				'orbis_subscriptions_invalid_dates',
				\__( 'The expiration date cannot be before the activation date.', 'orbis-subscriptions' ),
				[ 'status' => 400 ]
			);
		}

		$post_title = $product->name . ' - ' . $name;

		/**
		 * The meta input is saved before the `save_post` action, so the
		 * subscription is synced to the subscriptions table by
		 * `orbis_save_subscription_sync`.
		 */
		$post_id = \wp_insert_post(
			\wp_slash(
				[
					'post_type'   => 'orbis_subscription',
					'post_status' => 'publish',
					'post_title'  => $post_title,
					'post_name'   => \sanitize_title_with_dashes( $post_title ),
					'post_author' => \get_current_user_id(),
					'meta_input'  => [
						'_orbis_subscription_customer_id' => (string) $customer_id,
						'_orbis_subscription_product_id'  => (string) $product->id,
						'_orbis_subscription_name'        => $name,
						'_orbis_subscription_activation_date' => $activation_date->format( 'Y-m-d' ),
						'_orbis_subscription_expiration_date' => $expiration_date->format( 'Y-m-d' ),
					],
				]
			),
			true
		);

		if ( $post_id instanceof WP_Error ) {
			return $post_id;
		}

		$subscription = $this->get_subscription( $post_id );

		if ( null === $subscription ) {
			return new WP_Error(
				'orbis_subscriptions_create_failed',
				/* translators: %d: post ID. */
				\sprintf( \__( 'The subscription post %d was created, but not saved in the subscriptions table.', 'orbis-subscriptions' ), $post_id )
			);
		}

		$this->canceller->add_log_comment(
			$post_id,
			$this->get_log_text(
				\sprintf(
					/* translators: 1: activation date, 2: expiration date. */
					\__( 'Subscription created with activation date %1$s and expiration date %2$s.', 'orbis-subscriptions' ),
					$activation_date->format( 'Y-m-d' ),
					$expiration_date->format( 'Y-m-d' )
				),
				$input
			),
			$comment_meta
		);

		return [
			'subscription' => $this->get_subscription( $post_id ),
		];
	}

	/**
	 * Set parent subscription.
	 *
	 * The parent is set directly in the posts table instead of with `wp_update_post()`,
	 * because `save_post` would write the expiration date of the post meta, which the
	 * renewer does not update, back to the subscriptions table.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function set_parent( $input = [] ) {
		global $wpdb;

		$input = (array) $input;

		$comment_meta = $this->get_ability_meta( 'orbis-subscriptions/set-parent', $input );

		if ( $comment_meta instanceof WP_Error ) {
			return $comment_meta;
		}

		$parent_post_id = (int) ( $input['parent_post_id'] ?? 0 );

		$post_ids = \array_values( \array_unique( \array_filter( \array_map( 'intval', (array) ( $input['post_ids'] ?? [] ) ) ) ) );

		if ( 0 === \count( $post_ids ) ) {
			return new WP_Error( 'orbis_subscriptions_no_subscriptions', \__( 'No subscriptions to change.', 'orbis-subscriptions' ), [ 'status' => 400 ] );
		}

		$parent = null;

		if ( $parent_post_id > 0 ) {
			$parent = $this->canceller->get_subscription_row( $parent_post_id );

			if ( null === $parent ) {
				return new WP_Error(
					'orbis_subscriptions_parent_not_found',
					/* translators: %d: post ID. */
					\sprintf( \__( 'Parent subscription with post ID %d not found.', 'orbis-subscriptions' ), $parent_post_id ),
					[ 'status' => 400 ]
				);
			}

			if ( (int) $parent->post_parent > 0 ) {
				return new WP_Error(
					'orbis_subscriptions_parent_has_parent',
					/* translators: %s: subscription title. */
					\sprintf( \__( 'The subscription "%s" has a parent subscription itself and cannot be a parent subscription.', 'orbis-subscriptions' ), $parent->post_title ),
					[ 'status' => 400 ]
				);
			}

			if ( \in_array( $parent_post_id, $post_ids, true ) ) {
				return new WP_Error( 'orbis_subscriptions_parent_is_child', \__( 'A subscription cannot be its own parent subscription.', 'orbis-subscriptions' ), [ 'status' => 400 ] );
			}

			if ( ! \current_user_can( 'edit_post', $parent_post_id ) ) {
				return new WP_Error( 'orbis_subscriptions_cannot_edit', \__( 'You are not allowed to edit the parent subscription.', 'orbis-subscriptions' ), [ 'status' => 403 ] );
			}
		}

		$rows = [];

		foreach ( $post_ids as $post_id ) {
			$row = $this->canceller->get_subscription_row( $post_id );

			if ( null === $row ) {
				return new WP_Error(
					'orbis_subscriptions_subscription_not_found',
					/* translators: %d: post ID. */
					\sprintf( \__( 'Subscription with post ID %d not found. No subscriptions were changed.', 'orbis-subscriptions' ), $post_id ),
					[ 'status' => 400 ]
				);
			}

			if ( ! \current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error(
					'orbis_subscriptions_cannot_edit',
					/* translators: %s: subscription title. */
					\sprintf( \__( 'You are not allowed to edit the subscription "%s". No subscriptions were changed.', 'orbis-subscriptions' ), $row->post_title ),
					[ 'status' => 403 ]
				);
			}

			if ( null !== $parent ) {
				if ( (int) $row->customer_id !== (int) $parent->customer_id || (int) $row->product_id !== (int) $parent->product_id ) {
					return new WP_Error(
						'orbis_subscriptions_parent_mismatch',
						/* translators: 1: subscription title, 2: parent subscription title. */
						\sprintf( \__( 'The subscription "%1$s" does not have the same customer and product as the parent subscription "%2$s". No subscriptions were changed.', 'orbis-subscriptions' ), $row->post_title, $parent->post_title ),
						[ 'status' => 400 ]
					);
				}

				if ( (int) $row->child_count > 0 ) {
					return new WP_Error(
						'orbis_subscriptions_has_children',
						/* translators: %s: subscription title. */
						\sprintf( \__( 'The subscription "%s" has child subscriptions itself and cannot be placed under a parent subscription. No subscriptions were changed.', 'orbis-subscriptions' ), $row->post_title ),
						[ 'status' => 400 ]
					);
				}
			}

			$rows[] = $row;
		}

		foreach ( $rows as $row ) {
			if ( (int) $row->post_parent === $parent_post_id ) {
				continue;
			}

			$result = $wpdb->update(
				$wpdb->posts,
				[
					'post_parent' => $parent_post_id,
				],
				[
					'ID' => $row->post_id,
				],
				[
					'post_parent' => '%d',
				],
				[
					'ID' => '%d',
				]
			);

			if ( false === $result ) {
				return new WP_Error(
					'orbis_subscriptions_set_parent_failed',
					/* translators: %s: subscription title. */
					\sprintf( \__( 'The parent of the subscription "%s" could not be changed.', 'orbis-subscriptions' ), $row->post_title )
				);
			}

			\clean_post_cache( (int) $row->post_id );
		}

		if ( null !== $parent ) {
			ParentController::update_children_expiration_date( $parent_post_id, $parent->expiration_date );
		}

		$results = [];

		$previous_parents = [];

		foreach ( $rows as $row ) {
			$after = $this->canceller->get_subscription_row( $row->post_id );

			$previous_parent_post_id = (int) $row->post_parent;

			$next_billing_period = null;

			if ( null !== $parent && null === $after->cancel_date && null !== $after->product_interval ) {
				$billing_period = BillingPeriod::from_start(
					new DateTimeImmutable( $after->billed_to ?? $after->activation_date ),
					$after->product_interval,
					new DateTimeImmutable( $parent->expiration_date )
				);

				$next_billing_period = [
					'start_date' => $billing_period->get_start()->format( 'Y-m-d' ),
					'end_date'   => $billing_period->get_inclusive_end()->format( 'Y-m-d' ),
					'quantity'   => \round( $billing_period->get_factor(), 2 ),
				];
			}

			$lines = [];

			if ( $previous_parent_post_id !== $parent_post_id ) {
				if ( null !== $parent ) {
					$lines[] = \sprintf(
						/* translators: 1: parent subscription title, 2: parent subscription post ID. */
						\__( 'Placed under the parent subscription "%1$s" (post ID %2$d).', 'orbis-subscriptions' ),
						$parent->post_title,
						$parent_post_id
					);
				}

				if ( $previous_parent_post_id > 0 ) {
					$lines[] = \sprintf(
						/* translators: 1: previous parent subscription title, 2: previous parent subscription post ID. */
						\__( 'Removed from the parent subscription "%1$s" (post ID %2$d).', 'orbis-subscriptions' ),
						\get_post_field( 'post_title', $previous_parent_post_id ),
						$previous_parent_post_id
					);

					$previous_parents[ $previous_parent_post_id ][] = $row;
				}
			}

			if ( $row->expiration_date !== $after->expiration_date ) {
				$lines[] = \sprintf(
					/* translators: 1: old expiration date, 2: new expiration date. */
					\__( 'Expiration date changed from %1$s to %2$s, the expiration date of the parent subscription.', 'orbis-subscriptions' ),
					$row->expiration_date,
					$after->expiration_date
				);
			} elseif ( null !== $parent && $after->expiration_date !== $parent->expiration_date ) {
				$lines[] = \sprintf(
					/* translators: %s: expiration date. */
					\__( 'Expiration date %s unchanged, because the subscription is cancelled or ended.', 'orbis-subscriptions' ),
					$after->expiration_date
				);
			}

			if ( null !== $next_billing_period ) {
				$lines[] = \sprintf(
					/* translators: 1: start date, 2: end date (inclusive), 3: quantity. */
					\__( 'Next invoice: %1$s to %2$s, quantity %3$s (pro rata up to the expiration date of the parent subscription).', 'orbis-subscriptions' ),
					$next_billing_period['start_date'],
					$next_billing_period['end_date'],
					\number_format_i18n( $next_billing_period['quantity'], 2 )
				);
			}

			if ( \count( $lines ) > 0 ) {
				$this->canceller->add_log_comment( (int) $row->post_id, $this->get_log_text( \implode( "\n", $lines ), $input ), $comment_meta );
			}

			$results[] = [
				'subscription'            => $this->get_subscription( (int) $row->post_id ),
				'previous_parent_post_id' => ( 0 === $previous_parent_post_id ) ? null : $previous_parent_post_id,
				'expiration_date_before'  => $row->expiration_date,
				'next_billing_period'     => $next_billing_period,
			];
		}

		$parent_comments = $previous_parents;

		if ( null !== $parent ) {
			$parent_comments[ $parent_post_id ] = \array_filter( $rows, fn( $row ) => (int) $row->post_parent !== $parent_post_id );
		}

		foreach ( $parent_comments as $comment_post_id => $comment_rows ) {
			if ( 0 === \count( $comment_rows ) ) {
				continue;
			}

			$names = \implode( ', ', \array_map( fn( $row ) => $row->name, $comment_rows ) );

			$text = ( $comment_post_id === $parent_post_id )
				/* translators: %s: comma-separated list of subscription names. */
				? \sprintf( \__( 'Child subscriptions added: %s.', 'orbis-subscriptions' ), $names )
				/* translators: %s: comma-separated list of subscription names. */
				: \sprintf( \__( 'Child subscriptions removed: %s.', 'orbis-subscriptions' ), $names );

			$this->canceller->add_log_comment( (int) $comment_post_id, $this->get_log_text( $text, $input ), $comment_meta );
		}

		return [
			'parent'        => ( null === $parent ) ? null : $this->get_subscription( $parent_post_id ),
			'subscriptions' => $results,
		];
	}

	/**
	 * Get the subscription to cancel or to withdraw the cancellation of.
	 *
	 * @param mixed $post_id Post ID.
	 * @return object|WP_Error
	 */
	private function get_cancelable_subscription( $post_id ) {
		$post_id = (int) $post_id;

		$row = ( $post_id > 0 ) ? $this->canceller->get_subscription_row( $post_id ) : null;

		if ( null === $row ) {
			return new WP_Error(
				'orbis_subscriptions_subscription_not_found',
				/* translators: %d: post ID. */
				\sprintf( \__( 'Subscription with post ID %d not found.', 'orbis-subscriptions' ), $post_id ),
				[ 'status' => 404 ]
			);
		}

		if ( ! \current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'orbis_subscriptions_cannot_edit',
				/* translators: %s: subscription title. */
				\sprintf( \__( 'You are not allowed to edit the subscription "%s".', 'orbis-subscriptions' ), $row->post_title ),
				[ 'status' => 403 ]
			);
		}

		return $row;
	}

	/**
	 * Cancel subscription.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function cancel_subscription( $input = [] ) {
		$input = (array) $input;

		$comment_meta = $this->get_ability_meta( 'orbis-subscriptions/cancel', $input );

		if ( $comment_meta instanceof WP_Error ) {
			return $comment_meta;
		}

		$row = $this->get_cancelable_subscription( $input['post_id'] ?? 0 );

		if ( $row instanceof WP_Error ) {
			return $row;
		}

		$cancel_date = $this->parse_date( $input['cancel_date'] ?? \wp_date( 'Y-m-d' ), 'cancel_date' );

		if ( $cancel_date instanceof WP_Error ) {
			return $cancel_date;
		}

		$cancel_date = $cancel_date->format( 'Y-m-d' );

		if ( $cancel_date > \wp_date( 'Y-m-d' ) ) {
			return new WP_Error( 'orbis_subscriptions_future_cancel_date', \__( 'The cancel date cannot be in the future.', 'orbis-subscriptions' ), [ 'status' => 400 ] );
		}

		if ( null !== $row->cancel_date ) {
			return [
				'changed'               => false,
				'subscription'          => $this->get_subscription( (int) $row->post_id ),
				'children'              => [],
				'final_expiration_date' => $this->canceller->get_final_expiration_date( $row, $row->cancel_date ),
				'attachments'           => [],
				'_links'                => $this->get_comment_links(
					$this->canceller->get_event_comment_id( (int) $row->post_id, 'cancelled' ),
					\__( 'Comment that documents the cancellation', 'orbis-subscriptions' )
				),
			];
		}

		$explanation = \is_string( $input['explanation'] ?? null ) ? \trim( \sanitize_textarea_field( $input['explanation'] ) ) : '';

		if ( '' === $explanation ) {
			return new WP_Error(
				'orbis_subscriptions_missing_explanation',
				\__( 'The explanation is required: describe how the cancellation was received, the reason and any other context.', 'orbis-subscriptions' ),
				[ 'status' => 400 ]
			);
		}

		$attachments = $this->get_attachments( $input['attachment_ids'] ?? [] );

		if ( $attachments instanceof WP_Error ) {
			return $attachments;
		}

		$requested_by = \is_string( $input['requested_by'] ?? null ) ? \trim( \sanitize_text_field( $input['requested_by'] ) ) : '';

		$lines = [];

		if ( '' !== $requested_by ) {
			/* translators: %s: person at the customer who cancelled the subscription. */
			$lines[] = \sprintf( \__( 'Cancelled by: %s', 'orbis-subscriptions' ), $requested_by );

			$comment_meta['_orbis_subscription_requested_by'] = $requested_by;
		}

		foreach ( $attachments as $attachment ) {
			/* translators: 1: attachment title, 2: attachment URL. */
			$lines[] = \sprintf( \__( 'Cancellation of the customer: %1$s %2$s', 'orbis-subscriptions' ), $attachment['title'], $attachment['url'] );
		}

		if ( \count( $attachments ) > 0 ) {
			$comment_meta['_orbis_subscription_attachment_ids'] = \implode( ',', \array_column( $attachments, 'id' ) );
		}

		$note = \trim( \implode( "\n", $lines ) . "\n\n" . $explanation );

		$result = $this->canceller->cancel( (int) $row->post_id, $cancel_date, null, $comment_meta, $note );

		if ( false === $result ) {
			return new WP_Error(
				'orbis_subscriptions_cancel_failed',
				/* translators: %s: subscription title. */
				\sprintf( \__( 'The subscription "%s" could not be cancelled.', 'orbis-subscriptions' ), $row->post_title )
			);
		}

		foreach ( $attachments as $attachment ) {
			if ( 0 === (int) \get_post_field( 'post_parent', $attachment['id'] ) && \current_user_can( 'edit_post', $attachment['id'] ) ) {
				\wp_update_post(
					[
						'ID'          => $attachment['id'],
						'post_parent' => (int) $row->post_id,
					]
				);
			}
		}

		return [
			'changed'               => true,
			'subscription'          => $this->get_subscription( (int) $row->post_id ),
			'children'              => \array_values( \array_filter( \array_map( $this->get_subscription( ... ), $result['children'] ) ) ),
			'final_expiration_date' => $result['final_expiration_date'],
			'attachments'           => $attachments,
			'_links'                => $this->get_comment_links(
				$result['comment_id'],
				\__( 'Comment that documents the cancellation', 'orbis-subscriptions' )
			),
		];
	}

	/**
	 * Get the attachments that document a cancellation.
	 *
	 * @param mixed $attachment_ids Attachment IDs.
	 * @return array<int, array{id: int, title: string, url: string}>|WP_Error
	 */
	private function get_attachments( $attachment_ids ) {
		$attachments = [];

		foreach ( \array_unique( \array_map( 'intval', (array) $attachment_ids ) ) as $attachment_id ) {
			$attachment = \get_post( $attachment_id );

			if ( null === $attachment || 'attachment' !== $attachment->post_type || ! \current_user_can( 'read_post', $attachment_id ) ) {
				return new WP_Error(
					'orbis_subscriptions_attachment_not_found',
					/* translators: %d: attachment ID. */
					\sprintf( \__( 'Attachment with ID %d not found. Upload the file first with orbis/upload-media or orbis/create-upload-link.', 'orbis-subscriptions' ), $attachment_id ),
					[ 'status' => 400 ]
				);
			}

			$attachments[] = [
				'id'    => $attachment_id,
				'title' => \get_the_title( $attachment ),
				'url'   => (string) \wp_get_attachment_url( $attachment_id ),
			];
		}

		return $attachments;
	}

	/**
	 * Withdraw the cancellation of a subscription.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public function uncancel_subscription( $input = [] ) {
		$input = (array) $input;

		$comment_meta = $this->get_ability_meta( 'orbis-subscriptions/uncancel', $input );

		if ( $comment_meta instanceof WP_Error ) {
			return $comment_meta;
		}

		$row = $this->get_cancelable_subscription( $input['post_id'] ?? 0 );

		if ( $row instanceof WP_Error ) {
			return $row;
		}

		if ( null === $row->cancel_date ) {
			return [
				'changed'      => false,
				'subscription' => $this->get_subscription( (int) $row->post_id ),
				'children'     => [],
				'_links'       => $this->get_comment_links(
					$this->canceller->get_event_comment_id( (int) $row->post_id, 'uncancelled' ),
					\__( 'Comment that documents the withdrawal of the cancellation', 'orbis-subscriptions' )
				),
			];
		}

		$explanation = \is_string( $input['explanation'] ?? null ) ? \trim( \sanitize_textarea_field( $input['explanation'] ) ) : '';

		$result = $this->canceller->uncancel( (int) $row->post_id, null, $comment_meta, $explanation );

		if ( false === $result ) {
			return new WP_Error(
				'orbis_subscriptions_uncancel_failed',
				/* translators: %s: subscription title. */
				\sprintf( \__( 'The cancellation of the subscription "%s" could not be withdrawn.', 'orbis-subscriptions' ), $row->post_title )
			);
		}

		return [
			'changed'      => true,
			'subscription' => $this->get_subscription( (int) $row->post_id ),
			'children'     => \array_values( \array_filter( \array_map( $this->get_subscription( ... ), $result['children'] ) ) ),
			'_links'       => $this->get_comment_links(
				$result['comment_id'],
				\__( 'Comment that documents the withdrawal of the cancellation', 'orbis-subscriptions' )
			),
		];
	}

	/**
	 * Get the HAL links to the web page of a comment that documents a change.
	 *
	 * @link https://datatracker.ietf.org/doc/html/draft-kelly-json-hal
	 * @param int|null $comment_id Comment ID.
	 * @param string   $title      Link title.
	 * @return object Links, an empty object if there is no comment.
	 */
	private function get_comment_links( $comment_id, $title ) {
		$links = [];

		if ( null !== $comment_id ) {
			$links['comment'] = [
				'href'  => \get_comment_link( $comment_id ),
				'type'  => 'text/html',
				'title' => $title,
			];
		}

		return (object) $links;
	}

	/**
	 * Parse a date in Y-m-d format.
	 *
	 * @param mixed  $value Value.
	 * @param string $name  Input name.
	 * @return DateTimeImmutable|WP_Error
	 */
	private function parse_date( $value, $name ) {
		$value = \is_string( $value ) ? $value : '';

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			return new WP_Error(
				'orbis_subscriptions_invalid_date',
				/* translators: %s: input name. */
				\sprintf( \__( 'The %s must be a date in Y-m-d format.', 'orbis-subscriptions' ), $name ),
				[ 'status' => 400 ]
			);
		}

		return $date;
	}

	/**
	 * Get ability meta, with the ability name and the AI provider and model from the input.
	 *
	 * The AI provider and model are required.
	 *
	 * @param string $ability_name Ability name.
	 * @param array  $input        Input.
	 * @return array<string, string>|WP_Error
	 */
	private function get_ability_meta( $ability_name, $input ) {
		$meta = [
			'_orbis_subscription_ability_name' => $ability_name,
		];

		$ai = \is_array( $input['ai'] ?? null ) ? $input['ai'] : [];

		$ai_meta_keys = [
			'provider_id'   => '_orbis_subscription_ai_provider_id',
			'provider_name' => '_orbis_subscription_ai_provider_name',
			'model_id'      => '_orbis_subscription_ai_model_id',
			'model_name'    => '_orbis_subscription_ai_model_name',
		];

		foreach ( $ai_meta_keys as $key => $meta_key ) {
			$value = \is_string( $ai[ $key ] ?? null ) ? \sanitize_text_field( $ai[ $key ] ) : '';

			if ( '' !== $value ) {
				$meta[ $meta_key ] = $value;
			}
		}

		if ( ! \array_key_exists( '_orbis_subscription_ai_provider_id', $meta ) || ! \array_key_exists( '_orbis_subscription_ai_model_id', $meta ) ) {
			return new WP_Error(
				'orbis_subscriptions_missing_ai',
				\__( 'The AI provider and model are required: pass the provider_id and model_id of the exact AI provider and model you run on in the ai input.', 'orbis-subscriptions' ),
				[ 'status' => 400 ]
			);
		}

		return $meta;
	}

	/**
	 * Get the text of a log comment, with the optional explanation from the input.
	 *
	 * @param string $text  Text.
	 * @param array  $input Input.
	 * @return string
	 */
	private function get_log_text( $text, $input ) {
		$explanation = \is_string( $input['explanation'] ?? null ) ? \trim( \sanitize_textarea_field( $input['explanation'] ) ) : '';

		if ( '' === $explanation ) {
			return $text;
		}

		return $text . "\n\n" . $explanation;
	}

	/**
	 * Get the latest approved comments of the specified posts in a single query.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @param int   $number   Maximum number of comments per post.
	 * @return array<int, object[]> Comment rows grouped by post ID, newest first.
	 */
	private function get_latest_comments( $post_ids, $number ) {
		global $wpdb;

		if ( 0 === \count( $post_ids ) ) {
			return [];
		}

		$placeholders = \implode( ', ', \array_fill( 0, \count( $post_ids ), '%d' ) );

		$query = <<<SQL
			SELECT
				comment_ID,
				comment_post_ID,
				comment_type,
				comment_author,
				comment_date,
				comment_content
			FROM
				(
					SELECT
						comment_ID,
						comment_post_ID,
						comment_type,
						comment_author,
						comment_date,
						comment_content,
						ROW_NUMBER() OVER ( PARTITION BY comment_post_ID ORDER BY comment_date_gmt DESC, comment_ID DESC ) AS comment_rank
					FROM
						$wpdb->comments
					WHERE
						comment_post_ID IN ( $placeholders )
							AND
						comment_approved = '1'
				) AS ranked
			WHERE
				comment_rank <= %d
			ORDER BY
				comment_post_ID,
				comment_rank
			;
			SQL;

		$rows = $wpdb->get_results( $wpdb->prepare( $query, ...[ ...$post_ids, $number ] ) );

		$comments = [];

		foreach ( $rows as $row ) {
			$comments[ (int) $row->comment_post_ID ][] = $row;
		}

		return $comments;
	}

	/**
	 * Format subscription row for ability output.
	 *
	 * @param object $row Database row.
	 * @return array
	 */
	private function format_subscription( $row ) {
		$customer = null;

		if ( null !== $row->customer_id && isset( $row->customer_name ) ) {
			$customer = [
				'id'      => (int) $row->customer_id,
				'post_id' => (int) $row->customer_post_id,
				'name'    => $row->customer_name,
				'type'    => (string) $row->customer_type,
			];
		}

		$product = null;

		if ( null !== $row->product_id && isset( $row->product_name ) ) {
			$product = [
				'id'       => (int) $row->product_id,
				'post_id'  => null === $row->product_post_id ? null : (int) $row->product_post_id,
				'name'     => $row->product_name,
				'price'    => null === $row->product_price ? null : (float) $row->product_price,
				'interval' => $row->product_interval,
			];
		}

		$parent = null;

		if ( null !== $row->parent_id ) {
			$parent = [
				'id'      => (int) $row->parent_id,
				'post_id' => (int) $row->parent_post_id,
				'name'    => $row->parent_name,
			];
		}

		$url = (string) \get_permalink( (int) $row->post_id );

		$subscription = [
			'id'              => (int) $row->id,
			'post_id'         => (int) $row->post_id,
			'title'           => $row->post_title,
			'name'            => $row->name,
			'url'             => $url,
			'customer'        => $customer,
			'product'         => $product,
			'parent'          => $parent,
			'activation_date' => $row->activation_date,
			'expiration_date' => $row->expiration_date,
			'cancel_date'     => $row->cancel_date,
			'end_date'        => $row->end_date,
			'billed_to'       => $row->billed_to,
			'comment_count'   => (int) $row->comment_count,
		];

		if ( isset( $row->comments ) ) {
			$subscription['comments'] = \array_map(
				fn( $comment ) => [
					'id'      => (int) $comment->comment_ID,
					'type'    => $comment->comment_type,
					'author'  => $comment->comment_author,
					'date'    => $comment->comment_date,
					'content' => \wp_html_excerpt( \wp_strip_all_tags( $comment->comment_content ), 300, '…' ),
					'url'     => $url . '#comment-' . $comment->comment_ID,
				],
				$row->comments
			);
		}

		return $subscription;
	}
}
