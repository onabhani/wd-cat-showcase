<?php
/**
 * Shared helpers.
 *
 * @package Hdqah\WDCS
 */

declare( strict_types=1 );

namespace Hdqah\WDCS\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Generate a deterministic-ish unique block id for Woodmart's product block.
 *
 * Woodmart uses `blockId` for scoped CSS / behavior; collisions break styling
 * on pages with multiple instances. Editor-side we persist a UUID in attributes;
 * server-side this is the fallback when the attribute is empty.
 */
function unique_block_id( string $prefix = 'wdcs' ): string {
	return $prefix . '-' . wp_generate_uuid4();
}

/**
 * Get a product_cat term safely. Returns null when missing or wrong taxonomy.
 */
function get_product_category( int $term_id ): ?\WP_Term {
	if ( $term_id <= 0 ) {
		return null;
	}

	$term = get_term( $term_id, 'product_cat' );

	if ( ! $term || is_wp_error( $term ) ) {
		return null;
	}

	return $term;
}

/**
 * Pick product IDs to feed Woodmart's grid for the showcase.
 *
 * The set is chosen in PHP (not via Woodmart's orderby) so we get reliable
 * behaviour: the parent/default view rotates RANDOMLY on every load, while a
 * picked sub-category shows the BEST sellers. Children are included, so e.g.
 * "Cat Food" also pulls from "Dry/Wet Cat Food". In-stock + catalog-visible only.
 *
 * @param int    $category_id product_cat term id.
 * @param string $mode        'random' (default) or 'best'.
 * @param int    $count       how many ids.
 * @return int[]
 */
function product_ids_for_category( int $category_id, string $mode = 'random', int $count = 4 ): array {
	if ( $category_id <= 0 || $count <= 0 ) {
		return array();
	}

	$args = array(
		'post_type'           => 'product',
		'post_status'         => 'publish',
		'posts_per_page'      => $count,
		'fields'              => 'ids',
		'ignore_sticky_posts' => true,
		'no_found_rows'       => true,
		'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'relation' => 'AND',
			array(
				'taxonomy'         => 'product_cat',
				'field'            => 'term_id',
				'terms'            => $category_id,
				'include_children' => true,
			),
			array(
				'taxonomy' => 'product_visibility',
				'field'    => 'name',
				'terms'    => array( 'exclude-from-catalog' ),
				'operator' => 'NOT IN',
			),
		),
		'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			array(
				'key'   => '_stock_status',
				'value' => 'instock',
			),
		),
	);

	if ( 'best' === $mode ) {
		$args['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$args['orderby']  = 'meta_value_num';
		$args['order']    = 'DESC';
	} else {
		$args['orderby'] = 'rand';
	}

	/**
	 * Filter the WP_Query args used to pick showcase product ids.
	 *
	 * @param array  $args        Query args.
	 * @param int    $category_id Category term id.
	 * @param string $mode        'random' | 'best'.
	 */
	$args = apply_filters( 'wdcs_product_ids_query_args', $args, $category_id, $mode );

	$q = new \WP_Query( $args );

	return array_map( 'intval', $q->posts );
}
