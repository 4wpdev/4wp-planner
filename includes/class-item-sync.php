<?php
/**
 * Hooks item CRUD to Google Calendar sync.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Item_Sync {

	public static function boot(): void {
		add_action( 'before_delete_post', array( self::class, 'before_delete_item' ) );
	}

	public static function after_save( int $post_id ): void {
		if ( ! Google_Sync::is_connected() ) {
			return;
		}

		Google_Sync::sync_item( $post_id );
	}

	public static function before_delete_item( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || Post_Types::ITEM !== $post->post_type ) {
			return;
		}

		Google_Sync::unsync_item( $post_id );
	}
}
