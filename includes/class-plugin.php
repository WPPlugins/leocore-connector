<?php
/**
 * Plugin bootstrap.
 *
 * @package LeoCore\Connector
 */

namespace LeoCore\Connector;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		Install::maybe_upgrade();

		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_filter( 'rest_pre_serve_request', array( Rest::class, 'serve' ), 10, 4 );
		add_action( 'before_delete_post', array( Catalogue::class, 'log_deleted' ), 10, 2 );
		add_action( 'added_post_meta', array( Media::class, 'on_image_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( Media::class, 'on_image_meta' ), 10, 4 );

		add_action( Runs::HOOK, array( Runs::class, 'process' ) );
		add_action( 'leocore_connector_housekeeping', array( Install::class, 'housekeeping' ) );
		add_action( 'delete_user', array( Pairing::class, 'revoke_user' ) );
		add_action( 'wpmu_delete_user', array( Pairing::class, 'revoke_user' ) );

		if ( is_admin() ) {
			Admin::init();
		}
	}
}
