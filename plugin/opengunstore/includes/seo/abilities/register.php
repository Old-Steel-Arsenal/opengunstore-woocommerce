<?php
/**
 * SEO WP Abilities registration — data-plane for MCP/AI agents.
 *
 * Registers the 'osa-seo' ability category and all twelve SEO abilities
 * on the correct Abilities API hooks. Each ability delegates to
 * \FflCore\SEO\Service so this file is a pure thin adapter: no business
 * logic, no queries at registration time — only closures.
 *
 * Bootstrap (Task 8) must call:
 *   add_action( 'wp_abilities_api_categories_init', 'FflCore\\SEO\\Abilities\\ffl_seo_register_category' );
 *   add_action( 'wp_abilities_api_init',            'FflCore\\SEO\\Abilities\\ffl_seo_register_abilities' );
 *
 * @package FflCore\SEO\Abilities
 */

declare( strict_types=1 );

namespace FflCore\SEO\Abilities;

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// Category registration (must run on wp_abilities_api_categories_init)
// ---------------------------------------------------------------------------

/**
 * Registers the 'osa-seo' ability category.
 *
 * Hooked on wp_abilities_api_categories_init (Task 8).
 */
function ffl_seo_register_category(): void {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	\wp_register_ability_category(
		'osa-seo',
		array(
			'label'       => __( 'SEO', 'opengunstore' ),
			'description' => __( 'SEO management abilities — read and write meta, analyse posts, manage product listings, and audit the site.', 'opengunstore' ),
		)
	);
}

// ---------------------------------------------------------------------------
// Ability registration (must run on wp_abilities_api_init)
// ---------------------------------------------------------------------------

/**
 * Registers all osa-seo abilities.
 *
 * Hooked on wp_abilities_api_init (Task 8).
 */
function ffl_seo_register_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	// -------------------------------------------------------------------------
	// READ-ONLY abilities
	// -------------------------------------------------------------------------

	// osa-seo/get-meta -------------------------------------------------------
	\wp_register_ability(
		'osa-seo/get-meta',
		array(
			'label'               => __( 'Get SEO Meta', 'opengunstore' ),
			'description'         => __( 'Returns stored and resolved SEO meta for a post or term.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id'   => array(
						'type'        => 'integer',
						'description' => __( 'Post or term ID.', 'opengunstore' ),
					),
					'kind' => array(
						'type'        => 'string',
						'enum'        => array( 'post', 'term' ),
						'default'     => 'post',
						'description' => __( 'Whether id refers to a post or a term.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::get_meta( $input['kind'] ?? 'post', (int) $input['id'] );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/analyze --------------------------------------------------------
	\wp_register_ability(
		'osa-seo/analyze',
		array(
			'label'               => __( 'Analyse Post SEO', 'opengunstore' ),
			'description'         => __( 'Runs the SEO analyser for a post and returns a score with per-check results.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id' => array(
						'type'        => 'integer',
						'description' => __( 'Post ID to analyse.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::analyze_post( (int) $input['id'] );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/get-settings ---------------------------------------------------
	\wp_register_ability(
		'osa-seo/get-settings',
		array(
			'label'               => __( 'Get SEO Settings', 'opengunstore' ),
			'description'         => __( 'Returns the current global SEO settings.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'    => 'object',
				// No `properties` key: an empty PHP array JSON-encodes as [] and a
				// stdClass fatals core's rest_validate_object_value_from_schema()
				// on any keyed input. `properties` is optional in JSON Schema, and
				// the MCP adapter strips an empty one anyway.
				// Top-level default: WP_Ability::normalize_input() substitutes it
				// when no input is sent (REST GET cannot express {}), so a bare
				// call reaches the callback as array() instead of failing with 400.
				'default' => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::get_settings();
			},
			// ?array: the MCP adapter (AbilityArgumentNormalizer) turns `{}` into
			// null for schemas with a top-level default and calls
			// check_permissions(null) WITHOUT normalize_input(); a strict
			// `array` here would TypeError and deny the call.
			'permission_callback' => static function ( ?array $input = null ): bool {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/list-products --------------------------------------------------
	\wp_register_ability(
		'osa-seo/list-products',
		array(
			'label'               => __( 'List Products (SEO)', 'opengunstore' ),
			'description'         => __( 'Returns a paginated list of WooCommerce products with their SEO scores and meta status. Supports filtering by category, era, low score, and missing meta.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'limit'        => array(
						'type'        => 'integer',
						'description' => __( 'Maximum number of products to return (default 20, max 100).', 'opengunstore' ),
					),
					'page'         => array(
						'type'        => 'integer',
						'description' => __( '1-based page number (default 1).', 'opengunstore' ),
					),
					'category'     => array(
						'type'        => 'string',
						'description' => __( 'product_cat slug to filter by.', 'opengunstore' ),
					),
					'era'          => array(
						'type'        => 'string',
						'description' => __( 'pa_era attribute slug to filter by.', 'opengunstore' ),
					),
					'low_score'    => array(
						'type'        => 'boolean',
						'description' => __( 'When true, return only products whose CACHED SEO score is < 70. Not an audit signal: scores are written lazily when a product is analyzed and never recomputed on read, so a stale score can flag a product that has since been fixed, and a product that was never analyzed has no score at all and is skipped rather than reported. The filter is also applied after paging, so a page can come back short. Use it to find candidates, not to measure coverage.', 'opengunstore' ),
					),
					'missing_meta' => array(
						'type'        => 'boolean',
						'description' => __( 'When true, return only products without an SEO description set.', 'opengunstore' ),
					),
				),
				// All properties optional: a bare call (REST GET without input)
				// gets array() — see get-settings.
				'default'    => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::list_products( $input );
			},
			// ?array: see get-settings.
			'permission_callback' => static function ( ?array $input = null ): bool {
				return current_user_can( 'edit_products' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/get-product ----------------------------------------------------
	\wp_register_ability(
		'osa-seo/get-product',
		array(
			'label'               => __( 'Get Product (SEO)', 'opengunstore' ),
			'description'         => __( 'Returns a rich snapshot of a WooCommerce product including SEO data, attributes, and analysis score.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id' => array(
						'type'        => 'integer',
						'description' => __( 'Product (post) ID.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::get_product( (int) $input['id'] );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/suggest-meta ---------------------------------------------------
	\wp_register_ability(
		'osa-seo/suggest-meta',
		array(
			'label'               => __( 'Suggest SEO Meta', 'opengunstore' ),
			'description'         => __( 'Returns a read-only context payload (title, content excerpt, current meta, brand voice note) for an AI agent to generate SEO suggestions. Does not write anything.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id' => array(
						'type'        => 'integer',
						'description' => __( 'Post/product ID.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::suggest_meta( (int) $input['id'] );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/audit-site -----------------------------------------------------
	\wp_register_ability(
		'osa-seo/audit-site',
		array(
			'label'               => __( 'Audit Site SEO', 'opengunstore' ),
			'description'         => __( 'Scans a batch of posts or products for SEO issues and returns an aggregated report sorted by severity.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'post_type' => array(
						'type'        => 'string',
						'description' => __( 'Post type to audit (default: product).', 'opengunstore' ),
					),
					'limit'     => array(
						'type'        => 'integer',
						'description' => __( 'Number of posts to scan (default 50).', 'opengunstore' ),
					),
				),
				// All properties optional: a bare call gets array() — see get-settings.
				'default'    => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::audit_site( $input );
			},
			// ?array: see get-settings.
			'permission_callback' => static function ( ?array $input = null ): bool {
				return current_user_can( 'edit_products' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// -------------------------------------------------------------------------
	// WRITE abilities
	// -------------------------------------------------------------------------

	// osa-seo/set-meta -------------------------------------------------------
	\wp_register_ability(
		'osa-seo/set-meta',
		array(
			'label'               => __( 'Set SEO Meta', 'opengunstore' ),
			'description'         => __( 'Sanitises and persists SEO meta fields for a post, recording a change-log row for every field that actually changed.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id'     => array(
						'type'        => 'integer',
						'description' => __( 'Target post ID.', 'opengunstore' ),
					),
					'fields' => array(
						'type'        => 'object',
						'description' => __( 'Map of SEO meta field names to new values.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id', 'fields' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::set_meta( (int) $input['id'], (array) $input['fields'], 'ability' );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/bulk-set-meta --------------------------------------------------
	\wp_register_ability(
		'osa-seo/bulk-set-meta',
		array(
			'label'               => __( 'Bulk Set SEO Meta', 'opengunstore' ),
			'description'         => __( 'Applies SEO meta field updates to multiple posts in one call. Returns per-item success/failure.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'items' => array(
						'type'        => 'array',
						'description' => __( 'Array of {id, fields} objects to update.', 'opengunstore' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'     => array( 'type' => 'integer' ),
								'fields' => array( 'type' => 'object' ),
							),
							'required'   => array( 'id', 'fields' ),
						),
					),
				),
				'required'   => array( 'items' ),
			),
			'execute_callback'    => static function ( array $input ): mixed {
				$results = array();
				foreach ( (array) $input['items'] as $it ) {
					if ( ! current_user_can( 'edit_post', (int) $it['id'] ) ) {
						$results[] = array(
							'id'    => (int) $it['id'],
							'ok'    => false,
							'error' => 'forbidden',
						);
						continue;
					}
					$results[] = array(
						'id' => (int) $it['id'],
						'ok' => (bool) \FflCore\SEO\Service::set_meta( (int) $it['id'], (array) $it['fields'], 'ability' ),
					);
				}
				return $results;
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_posts' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/update-settings ------------------------------------------------
	\wp_register_ability(
		'osa-seo/update-settings',
		array(
			'label'               => __( 'Update SEO Settings', 'opengunstore' ),
			'description'         => __( 'Merges a patch into global SEO settings and logs each changed key.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'patch' => array(
						'type'        => 'object',
						'description' => __( 'Top-level settings keys to update.', 'opengunstore' ),
					),
				),
				'required'   => array( 'patch' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::update_settings( (array) $input['patch'], 'ability' );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/update-product -------------------------------------------------
	\wp_register_ability(
		'osa-seo/update-product',
		array(
			'label'               => __( 'Update Product (SEO)', 'opengunstore' ),
			'description'         => __( 'Sanitises and writes a subset of product fields (WooCommerce content + SEO meta), logging each changed field.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id'     => array(
						'type'        => 'integer',
						'description' => __( 'Product ID.', 'opengunstore' ),
					),
					'fields' => array(
						'type'        => 'object',
						'description' => __( 'Map of product field names to new values.', 'opengunstore' ),
					),
				),
				'required'   => array( 'id', 'fields' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::update_product( (int) $input['id'], (array) $input['fields'], 'ability' );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_post', (int) $input['id'] );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// osa-seo/bulk-optimize-products -----------------------------------------
	\wp_register_ability(
		'osa-seo/bulk-optimize-products',
		array(
			'label'               => __( 'Bulk Optimise Products', 'opengunstore' ),
			'description'         => __( 'Applies field updates to a list of products in one call. Returns per-item success/failure and error messages.', 'opengunstore' ),
			'category'            => 'osa-seo',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'items' => array(
						'type'        => 'array',
						'description' => __( 'Array of {id, fields} product update descriptors.', 'opengunstore' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'     => array( 'type' => 'integer' ),
								'fields' => array( 'type' => 'object' ),
							),
							'required'   => array( 'id', 'fields' ),
						),
					),
				),
				'required'   => array( 'items' ),
			),
			'execute_callback'    => static function ( array $input ): mixed {
				return \FflCore\SEO\Service::bulk_optimize_products( (array) $input['items'], 'ability' );
			},
			'permission_callback' => static function ( array $input ): bool {
				return current_user_can( 'edit_products' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);
}
