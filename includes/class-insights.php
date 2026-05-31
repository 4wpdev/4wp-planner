<?php
/**
 * Internal insights (gap analysis rules).
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Insights {

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_all(): array {
		$insights = array();

		$insights = array_merge( $insights, self::overdue_items() );
		$insights = array_merge( $insights, self::no_due_date() );
		$insights = array_merge( $insights, self::releases_without_announce() );
		$insights = array_merge( $insights, self::week_overload() );

		return $insights;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function overdue_items(): array {
		$today = gmdate( 'Y-m-d' );
		$out   = array();

		foreach ( self::get_items() as $item ) {
			$meta = Item_Meta::get( (int) $item->ID );
			if ( '' === $meta['due_date'] || $meta['due_date'] >= $today ) {
				continue;
			}
			if ( in_array( $meta['status'], array( 'published', 'done' ), true ) ) {
				continue;
			}

			$out[] = array(
				'level'   => 'warning',
				'message' => sprintf(
					/* translators: %s: item title */
					__( 'Overdue: %s', '4wp-planner' ),
					$item->post_title
				),
				'item_id' => (int) $item->ID,
			);
		}

		return $out;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function no_due_date(): array {
		$out = array();

		foreach ( self::get_items() as $item ) {
			$meta = Item_Meta::get( (int) $item->ID );
			if ( '' !== $meta['due_date'] ) {
				continue;
			}
			if ( in_array( $meta['status'], array( 'published', 'done' ), true ) ) {
				continue;
			}

			$out[] = array(
				'level'   => 'info',
				'message' => sprintf(
					/* translators: %s: item title */
					__( 'No due date: %s', '4wp-planner' ),
					$item->post_title
				),
				'item_id' => (int) $item->ID,
			);
		}

		return array_slice( $out, 0, 10 );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function releases_without_announce(): array {
		$releases = array();
		$socials  = array();

		foreach ( self::get_items() as $item ) {
			$meta = Item_Meta::get( (int) $item->ID );
			if ( 'plugin-release' === $meta['type'] && ! in_array( $meta['status'], array( 'published', 'done' ), true ) ) {
				$releases[ $meta['project_id'] ][] = $item;
			}
			if ( 'social-post' === $meta['type'] && in_array( 'linkedin', $meta['platforms'], true ) ) {
				$socials[ $meta['project_id'] ] = true;
			}
		}

		$out = array();
		foreach ( $releases as $project_id => $items ) {
			if ( ! empty( $socials[ $project_id ] ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$out[] = array(
					'level'   => 'info',
					'message' => sprintf(
						/* translators: %s: release title */
						__( 'Release without LinkedIn announce: %s', '4wp-planner' ),
						$item->post_title
					),
					'item_id' => (int) $item->ID,
				);
			}
		}

		return $out;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function week_overload(): array {
		$start = gmdate( 'Y-m-d' );
		$end   = gmdate( 'Y-m-d', strtotime( '+7 days' ) );
		$count = 0;

		foreach ( self::get_items() as $item ) {
			$meta = Item_Meta::get( (int) $item->ID );
			if ( '' === $meta['due_date'] || $meta['due_date'] < $start || $meta['due_date'] > $end ) {
				continue;
			}
			if ( in_array( $meta['status'], array( 'published', 'done' ), true ) ) {
				continue;
			}
			++$count;
		}

		if ( $count <= 8 ) {
			return array();
		}

		return array(
			array(
				'level'   => 'warning',
				'message' => sprintf(
					/* translators: %d: number of items */
					__( 'Heavy week ahead: %d active items in the next 7 days.', '4wp-planner' ),
					$count
				),
				'item_id' => 0,
			),
		);
	}

	/**
	 * @return \WP_Post[]
	 */
	private static function get_items(): array {
		return get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}
}
