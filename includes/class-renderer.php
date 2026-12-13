<?php
/**
 * Server-side render callback for the showcase block.
 *
 * Responsibility: build the section wrapper, header, child-category nav,
 * then delegate the product grid to Woodmart's `wd/products` block via
 * `do_blocks()`. The plugin must NEVER emit product card markup.
 *
 * @package Hdqah\WDCS
 */

declare( strict_types=1 );

namespace Hdqah\WDCS;

use function Hdqah\WDCS\Helpers\get_product_category;
use function Hdqah\WDCS\Helpers\unique_block_id;
use function Hdqah\WDCS\Helpers\product_ids_for_category;
use function Hdqah\WDCS\Helpers\selection_options;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/**
	 * Block render callback.
	 *
	 * @param array<string,mixed> $attributes Block attributes (already typed by block.json).
	 */
	public static function render( array $attributes ): string {
		if ( ! Dependencies::has_woocommerce() ) {
			return '';
		}

		$category_id = absint( $attributes['categoryId'] ?? 0 );

		// Multilingual: resolve the selected category to the current language
		// (Polylang) so a translated page renders that language's category,
		// sub-category tabs, term links and products — not the one stored at
		// edit time. Falls back to the stored term when there's no translation.
		if ( $category_id && function_exists( 'pll_get_term' ) ) {
			$translated_id = (int) pll_get_term( $category_id );
			if ( $translated_id ) {
				$category_id              = $translated_id;
				$attributes['categoryId'] = $translated_id; // so render_products_grid() uses it too
			}
		}

		$term = get_product_category( $category_id );

		// Without a valid category there's nothing meaningful to render.
		if ( ! $term ) {
			return self::render_editor_placeholder();
		}

		$label                  = (string) ( $attributes['label'] ?? '' );
		$title                  = (string) ( $attributes['title'] ?? '' );
		$show_view_all          = (bool) ( $attributes['showViewAll'] ?? true );
		$view_all_text          = (string) ( $attributes['viewAllText'] ?? '' );
		$view_all_url           = (string) ( $attributes['viewAllUrl'] ?? '' );
		$show_children          = (bool) ( $attributes['showChildren'] ?? true );
		$show_parent_first      = (bool) ( $attributes['showParentAsFirstTab'] ?? true );
		$parent_tab_label       = (string) ( $attributes['parentTabLabel'] ?? '' );
		// blockId and spacing come from post content, so an author can set any
		// string. They end up in an HTML id and in the wd/products attributes
		// Woodmart prints into scoped CSS: keep them to safe characters.
		$block_id               = sanitize_html_class( (string) ( $attributes['blockId'] ?? '' ) );
		$count                  = min( 24, max( 1, absint( $attributes['itemsPerPage'] ?? 4 ) ) );
		$spacing                = self::sanitize_spacing( $attributes['spacing'] ?? '16' );

		if ( '' === $block_id ) {
			$block_id = unique_block_id();
		}

		// Fallbacks driven by the selected term.
		if ( '' === $title ) {
			$title = $term->name;
		}
		if ( '' === $view_all_url ) {
			$view_all_url = (string) get_term_link( $term );
		}

		$wrapper_attrs = get_block_wrapper_attributes(
			[
				'class'      => 'wdcs',
				'id'         => $block_id,
				'data-count' => (string) $count,
				'data-spacing' => $spacing,
				'data-select'  => (string) wp_json_encode( selection_options( $attributes ) ),
			]
		);

		ob_start();
		?>
		<section <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes returns escaped output. ?>>
			<?php echo self::render_header( $label, $title, $show_view_all, $view_all_text, $view_all_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- header markup is escaped internally. ?>

			<?php if ( $show_children ) : ?>
				<?php echo self::render_children( $term, $show_parent_first, $parent_tab_label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- children markup is escaped internally. ?>
			<?php endif; ?>

			<div class="wdcs__products">
				<?php echo self::render_grid_html( $category_id, 'random', $block_id, $count, $spacing, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- delegated to do_blocks(). ?>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_header(
		string $label,
		string $title,
		bool $show_view_all,
		string $view_all_text,
		string $view_all_url
	): string {
		ob_start();
		?>
		<div class="wdcs__header">
			<div class="wdcs__heading">
				<?php if ( '' !== $label ) : ?>
					<span class="wdcs__label"><?php echo esc_html( $label ); ?></span>
				<?php endif; ?>
				<h2 class="wdcs__title"><?php echo esc_html( $title ); ?></h2>
			</div>

			<?php if ( $show_view_all && '' !== $view_all_url ) : ?>
				<a class="wdcs__view-all" href="<?php echo esc_url( $view_all_url ); ?>">
					<?php echo esc_html( '' !== $view_all_text ? $view_all_text : __( 'View all', 'wd-cat-showcase' ) ); ?>
				</a>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_children(
		\WP_Term $parent,
		bool $show_parent_first,
		string $parent_tab_label
	): string {
		$children = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'parent'     => $parent->term_id,
				// Show configured sub-categories even when empty, so tabs visibility
				// matches merchant taxonomy structure in the block settings.
				'hide_empty' => false,
			]
		);

		if ( is_wp_error( $children ) ) {
			return '';
		}

		if ( empty( $children ) && ! $show_parent_first ) {
			return '';
		}

		ob_start();
		?>
		<nav class="wdcs__children" aria-label="<?php esc_attr_e( 'Product subcategories', 'wd-cat-showcase' ); ?>">
			<?php if ( $show_parent_first ) : ?>
				<?php $first_label = '' !== $parent_tab_label ? $parent_tab_label : $parent->name; ?>
				<a class="wdcs__child wdcs__child--parent wdcs__child--active"
					data-category="<?php echo (int) $parent->term_id; ?>"
					data-mode="random"
					href="<?php echo esc_url( (string) get_term_link( $parent ) ); ?>">
					<?php echo esc_html( $first_label ); ?>
				</a>
			<?php endif; ?>

			<?php foreach ( $children as $child ) : ?>
				<a class="wdcs__child"
					data-category="<?php echo (int) $child->term_id; ?>"
					data-mode="best"
					href="<?php echo esc_url( (string) get_term_link( $child ) ); ?>">
					<?php echo esc_html( $child->name ); ?>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Normalise the grid spacing attribute to a whole number of pixels (0-100).
	 * Anything else falls back to the default 16.
	 *
	 * @param mixed $spacing Raw attribute value.
	 */
	public static function sanitize_spacing( $spacing ): string {
		if ( ! is_scalar( $spacing ) || ! preg_match( '/^\d{1,3}$/', trim( (string) $spacing ) ) ) {
			return '16';
		}

		return (string) min( 100, (int) trim( (string) $spacing ) );
	}

	/**
	 * Build a wd/products block (fed by explicit product ids), run it through
	 * do_blocks(), return the HTML. This is the SOLE source of product card
	 * markup — we never emit our own.
	 *
	 * @param int    $category_id product_cat term id (children included).
	 * @param string $mode        'random' (parent/default view) or 'best' (sub-category).
	 * @param string $block_id    Showcase block id (for Woodmart scoping).
	 * @param int    $count       Number of products.
	 * @param string $spacing     Grid spacing px.
	 * @param array  $selection   productSource / orderby / order / hideOutOfStock.
	 */
	public static function render_grid_html( int $category_id, string $mode, string $block_id, int $count, string $spacing = '16', array $selection = array() ): string {
		if ( ! Dependencies::has_woodmart_products_block() ) {
			// Don't break the page for visitors; show a hint to admins only.
			if ( current_user_can( 'edit_posts' ) ) {
				return sprintf(
					'<p class="wdcs__admin-notice">%s</p>',
					esc_html__( 'Woodmart product block is not available. Activate the Woodmart theme to render products.', 'wd-cat-showcase' )
				);
			}
			return '';
		}

		$mode     = ( 'best' === $mode ) ? 'best' : 'random';
		$block_id = sanitize_html_class( $block_id );
		$spacing  = self::sanitize_spacing( $spacing );
		$count    = min( 24, max( 1, $count ) );

		if ( '' === $block_id ) {
			$block_id = unique_block_id();
		}
		$ids  = product_ids_for_category( $category_id, $mode, $count, $selection );

		if ( empty( $ids ) ) {
			return sprintf(
				'<p class="wdcs__empty">%s</p>',
				esc_html__( 'No products found in this category.', 'wd-cat-showcase' )
			);
		}

		$wd_attrs = [
			'blockId'         => 'wd-' . $block_id,
			'blockVersion'    => '2',
			'post_type'       => 'ids',
			'include'         => implode( ',', $ids ),
			'items_per_page'  => (string) count( $ids ),
			'spacing'         => $spacing,
			'wrapper_classes' => ' wd-wd-wdcs-',
		];

		/**
		 * Filter the attributes passed to the underlying wd/products block.
		 *
		 * @param array<string,mixed> $wd_attrs Attributes for `wd/products`.
		 * @param array<string,mixed> $context  ['categoryId'=>int,'mode'=>string].
		 */
		$wd_attrs = apply_filters( 'wdcs_woodmart_products_attrs', $wd_attrs, [ 'categoryId' => $category_id, 'mode' => $mode ] );

		$block_comment = sprintf(
			'<!-- wp:wd/products %s /-->',
			wp_json_encode( $wd_attrs )
		);

		return (string) do_blocks( $block_comment );
	}

	/**
	 * Empty-state shown in the editor / preview when no category is picked.
	 * On the frontend (no edit_posts cap), returns an empty string.
	 */
	private static function render_editor_placeholder(): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		return sprintf(
			'<div class="wdcs wdcs--placeholder"><p>%s</p></div>',
			esc_html__( 'Select a product category in the block sidebar to render the showcase.', 'wd-cat-showcase' )
		);
	}
}
