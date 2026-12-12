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
 * The editor's product source / order-by / stock settings are applied by
 * product_ids_for_category() below.
 */

/**
 * Normalise the editor's product selection attributes to known values.
 *
 * @param array<string,mixed> $raw Block attributes or REST params.
 * @return array{productSource:string,orderby:string,order:string,hideOutOfStock:bool}
 */
function selection_options( array $raw ): array {
	$sources  = array( 'bestselling', 'recent_product', 'featured_product', 'sale_products' );
	$orderbys = array( 'popularity', 'date', 'price', 'rating', 'menu_order', 'rand' );

	$source  = (string) ( $raw['productSource'] ?? 'bestselling' );
	$orderby = (string) ( $raw['orderby'] ?? 'popularity' );
	$order   = strtoupper( (string) ( $raw['order'] ?? 'DESC' ) );
	$instock = $raw['hideOutOfStock'] ?? true;

	return array(
		'productSource'  => in_array( $source, $sources, true ) ? $source : 'bestselling',
		'orderby'        => in_array( $orderby, $orderbys, true ) ? $orderby : 'popularity',
		'order'          => 'ASC' === $order ? 'ASC' : 'DESC',
		'hideOutOfStock' => ! in_array( $instock, array( false, 0, '0', 'false' ), true ),
	);
}

/**
 * Pick product ids for a category.
 *
 * With the default selection (bestselling / popularity / in stock only) the
 * mode decides the order: 'random' for the parent view, 'best' for a
 * sub-category. A non-default product source or order-by from the editor
 * overrides that.
 *
 * @param int                 $category_id Category term id.
 * @param string              $mode        'random' | 'best'.
 * @param int                 $count       Number of products.
 * @param array<string,mixed> $options     Raw block attributes (see selection_options()).
 * @return int[]
 */
function product_ids_for_category( int $category_id, string $mode = 'random', int $count = 4, array $options = array() ): array {
	$options = selection_options( $options );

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
				'key'     => '_stock_status',
				'value'   => array( 'instock', 'onbackorder' ),
				'compare' => 'IN',
			),
		),
	);

	if ( ! $options['hideOutOfStock'] ) {
		unset( $args['meta_query'] );
	}

	if ( 'featured_product' === $options['productSource'] ) {
		$args['tax_query'][] = array(
			'taxonomy' => 'product_visibility',
			'field'    => 'name',
			'terms'    => array( 'featured' ),
		);
	} elseif ( 'sale_products' === $options['productSource'] ) {
		$on_sale = function_exists( 'wc_get_product_ids_on_sale' ) ? array_map( 'intval', wc_get_product_ids_on_sale() ) : array();
		if ( empty( $on_sale ) ) {
			return array();
		}
		$args['post__in'] = $on_sale;
	}

	$orderby = 'recent_product' === $options['productSource'] ? 'date' : $options['orderby'];
	$order   = 'recent_product' === $options['productSource'] ? 'DESC' : $options['order'];

	if ( 'popularity' !== $orderby ) {
		$args['order'] = $order;
		switch ( $orderby ) {
			case 'price':
				$args['meta_key'] = '_price'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$args['orderby']  = 'meta_value_num';
				break;
			case 'rating':
				$args['meta_key'] = '_wc_average_rating'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$args['orderby']  = 'meta_value_num';
				break;
			case 'menu_order':
				$args['orderby'] = 'menu_order title';
				break;
			default: // date, rand.
				$args['orderby'] = $orderby;
		}
	} elseif ( 'best' === $mode ) {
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
