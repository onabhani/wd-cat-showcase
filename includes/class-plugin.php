<?php
/**
 * Plugin bootstrap.
 *
 * @package Hdqah\WDCS
 */

declare( strict_types=1 );

namespace Hdqah\WDCS;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register_hooks();
		}
		return self::$instance;
	}

	private function __construct() {}

	private function register_hooks(): void {
		add_action( 'init', [ $this, 'load_textdomain' ] );
		add_action( 'init', [ $this, 'register_block' ] );
		add_action( 'rest_api_init', [ REST_Controller::class, 'register_routes' ] );
		add_action( 'admin_notices', [ Dependencies::class, 'maybe_render_admin_notice' ] );
	}

	/**
	 * Load translations. Source strings are English; a bundled
	 * wd-cat-showcase-<locale>.mo (e.g. -ar) provides other languages for the
	 * front-end strings ("View all", subcategory aria-label, …).
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'wd-cat-showcase', false, dirname( plugin_basename( WDCS_FILE ) ) . '/languages' );
	}

	public function register_block(): void {
		register_block_type(
			WDCS_DIR,
			[
				'render_callback' => [ Renderer::class, 'render' ],
			]
		);
	}
}
