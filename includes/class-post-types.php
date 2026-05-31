<?php
/**
 * Custom post types.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Post_Types {

	public const PROJECT = 'fwpp_project';
	public const PLAN    = 'fwpp_plan';
	public const ITEM    = 'fwpp_item';

	public static function register(): void {
		register_post_type(
			self::PROJECT,
			array(
				'labels'       => array(
					'name'          => __( 'Projects', '4wp-planner' ),
					'singular_name' => __( 'Project', '4wp-planner' ),
				),
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			self::PLAN,
			array(
				'labels'       => array(
					'name'          => __( 'Plans', '4wp-planner' ),
					'singular_name' => __( 'Plan', '4wp-planner' ),
				),
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			self::ITEM,
			array(
				'labels'       => array(
					'name'          => __( 'Plan items', '4wp-planner' ),
					'singular_name' => __( 'Plan item', '4wp-planner' ),
				),
				'public'       => false,
				'show_ui'      => false,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}
}
