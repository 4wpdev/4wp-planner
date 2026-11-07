<?php
/**
 * Plan item meta helpers.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Item_Meta {

	public const TYPES = array(
		'series'         => 'Series',
		'article'        => 'Article',
		'plugin-release' => 'Plugin release',
		'plugin-update'  => 'Plugin update',
		'social-post'    => 'Social post',
		'video'          => 'Video',
		'other'          => 'Other',
		'strategy-task'  => 'Strategy task',
	);

	public const STATUSES = array(
		'idea'         => 'Idea',
		'planned'      => 'Planned',
		'in-progress'  => 'In progress',
		'ready'        => 'Ready',
		'published'    => 'Published',
		'done'         => 'Done',
	);

	public const PLATFORMS = array(
		'linkedin' => 'LinkedIn',
		'x'        => 'X',
		'medium'   => 'Medium',
		'wp-org'   => 'WordPress.org',
		'website'  => 'Website',
	);

	/**
	 * @return array<string, mixed>
	 */
	public static function get( int $post_id ): array {
		$platforms = get_post_meta( $post_id, '_fwpp_platforms', true );
		$links     = get_post_meta( $post_id, '_fwpp_links', true );

		return array(
			'project_id' => (int) get_post_meta( $post_id, '_fwpp_project_id', true ),
			'plan_id'    => (int) get_post_meta( $post_id, '_fwpp_plan_id', true ),
			'type'       => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_type', true ) ),
			'status'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_status', true ) ),
			'due_date'   => (string) get_post_meta( $post_id, '_fwpp_due_date', true ),
			'platforms'  => is_array( $platforms ) ? array_values( $platforms ) : array(),
			'links'      => is_array( $links ) ? $links : array(),
			'source_type'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_source_type', true ) ),
			'source_taxonomy' => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_source_taxonomy', true ) ),
			'source_term'     => (int) get_post_meta( $post_id, '_fwpp_source_term', true ),
			'source_parent'   => (int) get_post_meta( $post_id, '_fwpp_source_parent', true ),
			'source_post'     => (int) get_post_meta( $post_id, '_fwpp_source_post', true ),
		);
	}

	/**
	 * @param array<string, mixed> $data Meta payload.
	 */
	public static function update( int $post_id, array $data ): void {
		if ( array_key_exists( 'project_id', $data ) && null !== $data['project_id'] ) {
			update_post_meta( $post_id, '_fwpp_project_id', max( 0, (int) $data['project_id'] ) );
		}

		if ( array_key_exists( 'plan_id', $data ) && null !== $data['plan_id'] ) {
			update_post_meta( $post_id, '_fwpp_plan_id', max( 0, (int) $data['plan_id'] ) );
		}

		if ( array_key_exists( 'type', $data ) && null !== $data['type'] && '' !== (string) $data['type'] ) {
			$type = sanitize_key( (string) $data['type'] );
			update_post_meta( $post_id, '_fwpp_type', array_key_exists( $type, self::TYPES ) ? $type : 'strategy-task' );
		}

		if ( array_key_exists( 'status', $data ) && null !== $data['status'] && '' !== (string) $data['status'] ) {
			$status = sanitize_key( (string) $data['status'] );
			update_post_meta( $post_id, '_fwpp_status', array_key_exists( $status, self::STATUSES ) ? $status : 'idea' );
		}

		if ( array_key_exists( 'due_date', $data ) && null !== $data['due_date'] ) {
			$date = sanitize_text_field( (string) $data['due_date'] );
			update_post_meta( $post_id, '_fwpp_due_date', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '' );
		}

		if ( array_key_exists( 'platforms', $data ) && is_array( $data['platforms'] ) ) {
			$platforms = array();
			foreach ( $data['platforms'] as $platform ) {
				$key = sanitize_key( (string) $platform );
				if ( array_key_exists( $key, self::PLATFORMS ) ) {
					$platforms[] = $key;
				}
			}
			update_post_meta( $post_id, '_fwpp_platforms', array_values( array_unique( $platforms ) ) );
		}

		if ( array_key_exists( 'product_id', $data ) && null !== $data['product_id'] ) {
			$product = max( 0, (int) $data['product_id'] );
			wp_set_object_terms( $post_id, $product > 0 ? array( $product ) : array(), Products::TAXONOMY );
		}

		if ( array_key_exists( 'source_type', $data ) && null !== $data['source_type'] ) {
			$type = sanitize_key( (string) $data['source_type'] );
			$type = in_array( $type, array( 'taxonomy', 'parent', 'post' ), true ) ? $type : '';
			update_post_meta( $post_id, '_fwpp_source_type', $type );
			update_post_meta( $post_id, '_fwpp_source_taxonomy', 'taxonomy' === $type ? sanitize_key( (string) ( $data['source_taxonomy'] ?? '' ) ) : '' );
			update_post_meta( $post_id, '_fwpp_source_term', 'taxonomy' === $type ? max( 0, (int) ( $data['source_term'] ?? 0 ) ) : 0 );
			update_post_meta( $post_id, '_fwpp_source_parent', 'parent' === $type ? max( 0, (int) ( $data['source_parent'] ?? 0 ) ) : 0 );
			update_post_meta( $post_id, '_fwpp_source_post', 'post' === $type ? max( 0, (int) ( $data['source_post'] ?? 0 ) ) : 0 );
		}

		if ( array_key_exists( 'links', $data ) && is_array( $data['links'] ) ) {
			$links = array();
			foreach ( $data['links'] as $link ) {
				if ( ! is_array( $link ) ) {
					continue;
				}
				$label = sanitize_text_field( (string) ( $link['label'] ?? '' ) );
				$url   = esc_url_raw( (string) ( $link['url'] ?? '' ) );
				if ( '' !== $url ) {
					$links[] = array(
						'label' => $label ?: $url,
						'url'   => $url,
					);
				}
			}
			update_post_meta( $post_id, '_fwpp_links', $links );
		}
	}

	/**
	 * Series status follows its plan: planned before start, in-progress during, done when the plan is closed.
	 *
	 * @param array<string, mixed> $meta Item meta.
	 */
	public static function auto_status( array $meta ): string {
		if ( $meta['plan_id'] <= 0 ) {
			return 'in-progress';
		}
		$plan  = Plan_Meta::get( (int) $meta['plan_id'] );
		$today = wp_date( 'Y-m-d' );
		if ( 'closed' === $plan['status'] || ( '' !== $plan['end_date'] && $plan['end_date'] < $today ) ) {
			return 'done';
		}
		if ( '' !== $plan['start_date'] && $plan['start_date'] > $today ) {
			return 'planned';
		}
		return 'in-progress';
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function format_item( \WP_Post $post ): array {
		$meta    = self::get( (int) $post->ID );
		$is_series = in_array( $meta['source_type'], array( 'taxonomy', 'parent' ), true );
		if ( $is_series ) {
			$meta['status'] = self::auto_status( $meta );
		}
		$source_post = $meta['source_post'] > 0 ? get_post( $meta['source_post'] ) : null;
		$products    = wp_get_object_terms( $post->ID, Products::TAXONOMY );
		$product     = ( is_array( $products ) && $products ) ? $products[0] : null;
		$project = $meta['project_id'] > 0 ? get_post( $meta['project_id'] ) : null;
		$plan    = $meta['plan_id'] > 0 ? get_post( $meta['plan_id'] ) : null;

		return array(
			'id'          => (int) $post->ID,
			'title'       => $post->post_title,
			'notes'       => $post->post_content,
			'project_id'  => $meta['project_id'],
			'project'     => $project instanceof \WP_Post ? $project->post_title : '',
			'plan_id'     => $meta['plan_id'],
			'plan'        => $plan instanceof \WP_Post ? $plan->post_title : '',
			'type'        => $meta['type'] ?: 'strategy-task',
			'type_label'  => self::TYPES[ $meta['type'] ] ?? 'Strategy task',
			'status'      => $meta['status'] ?: 'idea',
			'status_label'=> self::STATUSES[ $meta['status'] ] ?? 'Idea',
			'due_date'    => $meta['due_date'],
			'platforms'   => $meta['platforms'],
			'links'       => $meta['links'],
			'google_url'    => Calendars::google_add_url( $post->post_title, $meta['due_date'], $post->post_content ),
			'google_synced' => '' !== (string) get_post_meta( $post->ID, '_fwpp_google_event_id', true ),
			'edit_url'      => get_edit_post_link( $post->ID, 'raw' ),
			'source_type'     => $meta['source_type'],
			'source_taxonomy' => $meta['source_taxonomy'],
			'source_term'     => $meta['source_term'],
			'source_parent'   => $meta['source_parent'],
			'source_post'     => $meta['source_post'],
			'product_id'      => $product instanceof \WP_Term ? (int) $product->term_id : 0,
			'product'         => $product instanceof \WP_Term ? $product->name : '',
			'source_post_title' => $source_post instanceof \WP_Post ? html_entity_decode( get_the_title( $source_post ), ENT_QUOTES, 'UTF-8' ) : '',
			'source_post_type'  => $source_post instanceof \WP_Post ? $source_post->post_type : '',
			'source_post_url'   => $source_post instanceof \WP_Post ? (string) get_edit_post_link( $source_post->ID, 'raw' ) : '',
			'series'          => Series_Stats::for_item( (int) $post->ID ),
			'auto_status'     => $is_series,
		);
	}
}
