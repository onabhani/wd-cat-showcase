<?php
/**
 * REST endpoints.
 *
 *  - GET /wp-json/wdcs/v1/categories  (editor-only) — powers the category picker.
 *  - GET /wp-json/wdcs/v1/products    (public)      — renders the product grid
 *    for a category + mode, so the frontend can swap sub-category tabs without
 *    a page reload.
 *
 * @package Hdqah\WDCS
 */

declare( strict_types=1 );

namespace Hdqah\WDCS;

defined( 'ABSPATH' ) || exit;

final class REST_Controller {

	private const NAMESPACE = 'wdcs/v1';
	private const ROUTE     = '/categories';

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'get_categories' ],
				'permission_callback' => [ self::class, 'permission_check' ],
				'args'                => [
					'search'   => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					],
					'per_page' => [
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 100,
					],
					'parent'   => [
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					],
				],
			]
		);

		// Public: render the showcase product grid for a category tab.
		register_rest_route(
			self::NAMESPACE,
			'/products',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'get_products_grid' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'category' => [
						'type'     => 'integer',
						'required' => true,
					],
				],
			]
		);
	}

	public static function permission_check(): bool {
		// Editor-only endpoint; same threshold as inserting a block.
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Render the product grid HTML for a category + mode (public, read-only).
	 */
	public static function get_products_grid( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Dependencies::has_woocommerce() ) {
			return new \WP_REST_Response( [ 'html' => '' ], 200 );
		}

		$category_id = absint( $request->get_param( 'category' ) );
		$mode        = in_array( $request->get_param( 'mode' ), [ 'random', 'best' ], true ) ? (string) $request->get_param( 'mode' ) : 'best';
		$count       = absint( $request->get_param( 'count' ) );
		$count       = ( $count >= 1 && $count <= 24 ) ? $count : 4;
		$block       = sanitize_html_class( (string) $request->get_param( 'block' ) );
		$spacing     = Renderer::sanitize_spacing( $request->get_param( 'spacing' ) ?? '16' );
		$selection   = array(
			'productSource'  => $request->get_param( 'source' ),
			'orderby'        => $request->get_param( 'orderby' ),
			'order'          => $request->get_param( 'order' ),
			'hideOutOfStock' => $request->get_param( 'instock' ),
		);
		$selection   = array_filter( $selection, static function ( $v ) { return null !== $v; } ); // sanitized in selection_options().

		// Resolve to the current language's term (Polylang) — the front-end may
		// post the term id it rendered, but be defensive on direct calls.
		if ( $category_id && function_exists( 'pll_get_term' ) ) {
			$translated = (int) pll_get_term( $category_id );
			if ( $translated ) {
				$category_id = $translated;
			}
		}

		if ( ! $category_id || ! term_exists( $category_id, 'product_cat' ) ) {
			return new \WP_REST_Response( [ 'html' => '' ], 200 );
		}

		if ( '' === $block ) {
			$block = 'wdcs-' . $category_id;
		}

		try {
			$html = Renderer::render_grid_html( $category_id, $mode, $block, $count ?: 4, $spacing, $selection );
		} catch ( \Throwable $e ) {
			$html = '';
		}

		return new \WP_REST_Response( [ 'html' => $html ], 200 );
	}

	public static function get_categories( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Dependencies::has_woocommerce() ) {
			return new \WP_REST_Response( [], 200 );
		}

		$args = [
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'number'     => absint( $request->get_param( 'per_page' ) ),
			'orderby'    => 'name',
			'order'      => 'ASC',
		];

		$search = (string) $request->get_param( 'search' );
		if ( '' !== $search ) {
			$args['search'] = $search;
		}

		$parent = (int) $request->get_param( 'parent' );
		if ( $parent > 0 ) {
			$args['parent'] = $parent;
		}

		$terms = get_terms( $args );

		if ( is_wp_error( $terms ) ) {
			return new \WP_REST_Response( [], 200 );
		}

		$data = array_map(
			static function ( \WP_Term $term ): array {
				return [
					'id'     => $term->term_id,
					'name'   => $term->name,
					'slug'   => $term->slug,
					'parent' => $term->parent,
					'count'  => $term->count,
				];
			},
			$terms
		);

		return new \WP_REST_Response( $data, 200 );
	}
}
