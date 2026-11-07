<?php
/**
 * Series stats: an Item bound to a taxonomy term or a parent page counts its materials.
 *
 * Sources: WP core (posts/pages) + 4WP Social calendar (read-only, optional).
 * A material in several series is counted in each — accepted small error.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Series_Stats {

	private const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Social events per month, cached for the request.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static $social_cache = array();

	/**
	 * Stats for an item in its plan period (or the current month).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function for_item( int $item_id ): ?array {
		$meta = Item_Meta::get( $item_id );
		if ( '' === $meta['source_type'] ) {
			return null;
		}

		$ids = self::material_ids( $meta );
		list( $start, $end ) = self::period( (int) $meta['plan_id'] );

		return array(
			'start'     => $start,
			'end'       => $end,
			'wp'        => self::wp_stats( $ids, $start, $end ),
			'social'    => self::social_stats( $ids, $start, $end ),
			'materials' => self::materials( $ids, $start, $end ),
		);
	}

	/**
	 * Materials with activity in the period: WP action (publish / update / scheduled) and 4WP Social events.
	 *
	 * @param int[] $ids Material ids.
	 * @return array<int, array<string, mixed>>
	 */
	public static function materials( array $ids, string $start, string $end ): array {
		$social = array();
		foreach ( self::social_events( $ids, $start, $end ) as $event ) {
			$social[ (int) $event['post_id'] ][] = array(
				'platform' => (string) ( $event['platform'] ?? '' ),
				'status'   => self::social_group( (string) ( $event['status'] ?? '' ) ),
				'date'     => (string) ( $event['date'] ?? '' ),
			);
		}

		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$date     = substr( $post->post_date, 0, 10 );
			$modified = substr( $post->post_modified, 0, 10 );
			$action   = '';
			$when     = '';
			if ( 'publish' === $post->post_status && $date >= $start && $date <= $end ) {
				$action = 'published';
				$when   = $date;
			} elseif ( 'future' === $post->post_status && $date >= $start && $date <= $end ) {
				$action = 'scheduled';
				$when   = $date;
			} elseif ( 'publish' === $post->post_status && $modified >= $start && $modified <= $end ) {
				$action = 'updated';
				$when   = $modified;
			}
			if ( '' === $action && empty( $social[ $id ] ) ) {
				continue;
			}
			if ( '' === $when ) {
				$when = (string) $social[ $id ][0]['date'];
			}
			$out[] = array(
				'id'       => (int) $id,
				'title'    => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'type'     => $post->post_type,
				'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
				'action'   => $action,
				'date'     => $when,
				'social'   => $social[ $id ] ?? array(),
			);
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return strcmp( $a['date'], $b['date'] );
			}
		);

		return array_slice( $out, 0, 100 );
	}

	private static function social_group( string $status ): string {
		$calendar = '\ForWP\Social\Modules\Posting\Calendar';
		if ( class_exists( $calendar ) && defined( $calendar . '::STAT_GROUPS' ) ) {
			$groups = constant( $calendar . '::STAT_GROUPS' );
			return (string) ( $groups[ $status ] ?? $status );
		}
		return $status;
	}

	/**
	 * @param array<string, mixed> $meta Item meta.
	 * @return int[]
	 */
	public static function material_ids( array $meta ): array {
		if ( 'taxonomy' === $meta['source_type'] && $meta['source_term'] > 0 && taxonomy_exists( $meta['source_taxonomy'] ) ) {
			return array_map(
				'intval',
				get_posts(
					array(
						'post_type'      => 'any',
						'post_status'    => self::STATUSES,
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
						'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
							array(
								'taxonomy'         => $meta['source_taxonomy'],
								'field'            => 'term_id',
								'terms'            => (int) $meta['source_term'],
								'include_children' => true,
							),
						),
					)
				)
			);
		}

		if ( 'post' === $meta['source_type'] && $meta['source_post'] > 0 ) {
			return get_post( (int) $meta['source_post'] ) ? array( (int) $meta['source_post'] ) : array();
		}

		if ( 'parent' === $meta['source_type'] && $meta['source_parent'] > 0 ) {
			$all     = array();
			$parents = array( (int) $meta['source_parent'] );
			for ( $depth = 0; $depth < 5 && $parents; $depth++ ) {
				$children = array_map(
					'intval',
					get_posts(
						array(
							'post_type'       => 'any',
							'post_status'     => self::STATUSES,
							'posts_per_page'  => -1,
							'fields'          => 'ids',
							'no_found_rows'   => true,
							'post_parent__in' => $parents,
						)
					)
				);
				$children = array_diff( $children, $all );
				$all      = array_merge( $all, $children );
				$parents  = $children;
			}
			return array_values( array_unique( $all ) );
		}

		return array();
	}

	/**
	 * @return array{0: string, 1: string} Y-m-d.
	 */
	private static function period( int $plan_id ): array {
		if ( $plan_id > 0 ) {
			$plan = Plan_Meta::get( $plan_id );
			if ( '' !== $plan['start_date'] && '' !== $plan['end_date'] ) {
				return array( $plan['start_date'], $plan['end_date'] );
			}
		}
		return array( wp_date( 'Y-m-01' ), wp_date( 'Y-m-t' ) );
	}

	/**
	 * @param int[] $ids Material ids.
	 * @return array{total: int, published: int, updated: int, scheduled: int, drafts: int}
	 */
	private static function wp_stats( array $ids, string $start, string $end ): array {
		$stats = array(
			'total'     => 0,
			'published' => 0,
			'updated'   => 0,
			'scheduled' => 0,
			'drafts'    => 0,
		);

		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$date     = substr( $post->post_date, 0, 10 );
			$modified = substr( $post->post_modified, 0, 10 );
			$in       = static function ( string $d ) use ( $start, $end ): bool {
				return $d >= $start && $d <= $end;
			};

			if ( 'publish' === $post->post_status ) {
				++$stats['total'];
				if ( $in( $date ) ) {
					++$stats['published'];
				} elseif ( $in( $modified ) ) {
					++$stats['updated'];
				}
			} elseif ( 'future' === $post->post_status && $in( $date ) ) {
				++$stats['scheduled'];
			} elseif ( in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
				++$stats['drafts'];
			}
		}

		return $stats;
	}

	/**
	 * 4WP Social stats of the series in the period. Null when 4WP Social is not active.
	 *
	 * @param int[] $ids Material ids.
	 * @return array{published: int, scheduled: int, waiting: int, failed: int}|null
	 */
	private static function social_stats( array $ids, string $start, string $end ): ?array {
		$calendar = '\ForWP\Social\Modules\Posting\Calendar';
		if ( ! class_exists( $calendar ) || ! method_exists( $calendar, 'stats' ) ) {
			return null;
		}
		return call_user_func( array( $calendar, 'stats' ), self::social_events( $ids, $start, $end ) );
	}

	/**
	 * 4WP Social events of given posts in the period (empty when 4WP Social is not active).
	 *
	 * @param int[] $ids Material ids.
	 * @return array<int, array<string, mixed>>
	 */
	private static function social_events( array $ids, string $start, string $end ): array {
		$calendar = '\ForWP\Social\Modules\Posting\Calendar';
		if ( ! $ids || ! class_exists( $calendar ) || ! method_exists( $calendar, 'events' ) ) {
			return array();
		}

		$lookup = array_flip( $ids );
		$events = array();
		$month  = substr( $start, 0, 7 );
		$last   = substr( $end, 0, 7 );

		for ( $i = 0; $i < 24 && $month <= $last; $i++ ) {
			if ( ! isset( self::$social_cache[ $month ] ) ) {
				self::$social_cache[ $month ] = (array) call_user_func( array( $calendar, 'events' ), $month );
			}
			foreach ( self::$social_cache[ $month ] as $event ) {
				$date = (string) ( $event['date'] ?? '' );
				if ( isset( $lookup[ (int) ( $event['post_id'] ?? 0 ) ] ) && $date >= $start && $date <= $end ) {
					$events[] = $event;
				}
			}
			$month = gmdate( 'Y-m', strtotime( $month . '-01 +1 month' ) );
		}

		return $events;
	}

	/**
	 * Sources for the item form: taxonomies with terms, parent pages.
	 *
	 * @return array<string, mixed>
	 */
	public static function series_taxonomies(): array {
		// Same list and filter as 4WP Social calendar (day series). Order = priority.
		$list = apply_filters( 'forwp_social_series_taxonomies', array( 'video-series', 'category' ) );
		return array_values( array_filter( (array) $list, 'taxonomy_exists' ) );
	}

	public static function sources(): array {
		$taxonomies = array();
		$default    = (int) get_option( 'default_category' );
		foreach ( self::series_taxonomies() as $tax_name ) {
			$tax = get_taxonomy( $tax_name );
			if ( ! $tax ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $tax->name,
					'hide_empty' => true,
					'number'     => 300,
				)
			);
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$terms = array_filter(
				$terms,
				static function ( \WP_Term $t ) use ( $default, $tax_name ): bool {
					return ! ( 'category' === $tax_name && (int) $t->term_id === $default );
				}
			);
			$taxonomies[] = array(
				'name'  => $tax->name,
				'label' => $tax->labels->name,
				'terms' => array_values( array_map(
					static function ( \WP_Term $t ): array {
						return array(
							'id'    => (int) $t->term_id,
							'name'  => $t->name,
							'count' => (int) $t->count,
						);
					},
					$terms
				) ),
			);
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$parent_ids = $wpdb->get_col(
			"SELECT DISTINCT post_parent FROM {$wpdb->posts} WHERE post_parent > 0 AND post_status IN ('publish','future','draft','pending','private') AND post_type NOT IN ('revision','attachment','nav_menu_item')"
		);
		$parents = array();
		foreach ( array_map( 'intval', (array) $parent_ids ) as $pid ) {
			$p = get_post( $pid );
			if ( $p && ! in_array( $p->post_type, array( 'revision', 'attachment' ), true ) ) {
				$parents[] = array(
					'id'    => $pid,
					'title' => $p->post_title . ' (' . $p->post_type . ')',
				);
			}
		}
		usort(
			$parents,
			static function ( array $a, array $b ): int {
				return strcasecmp( $a['title'], $b['title'] );
			}
		);

		$post_types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$post_types[] = array(
				'name'  => $type->name,
				'label' => $type->labels->name,
			);
		}

		return array(
			'taxonomies' => $taxonomies,
			'parents'    => $parents,
			'post_types' => $post_types,
		);
	}

	/**
	 * Posts of a type for the item form (bind an item to one record: plugin page, CPT entry…).
	 *
	 * @return array<int, array{id: int, title: string}>
	 */
	public static function posts_of_type( string $post_type ): array {
		if ( ! post_type_exists( $post_type ) ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return array_map(
			static function ( $id ): array {
				return array(
					'id'    => (int) $id,
					'title' => html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' ),
				);
			},
			$ids
		);
	}

	/**
	 * F5 Funnel for a plan: series items of the plan with totals.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function funnel_for_plan( int $plan_id ): ?array {
		$items = get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => '_fwpp_plan_id',
						'value' => $plan_id,
					),
				),
			)
		);

		$rows   = array();
		$totals = array(
			'wp'     => array(),
			'social' => array(),
		);
		foreach ( $items as $item_id ) {
			$stats = self::for_item( (int) $item_id );
			if ( null === $stats ) {
				continue;
			}
			$rows[] = array(
				'item_id' => (int) $item_id,
				'title'   => get_the_title( (int) $item_id ),
				'wp'      => $stats['wp'],
				'social'  => $stats['social'],
				'count'   => count( $stats['materials'] ),
			);
			foreach ( array( 'wp', 'social' ) as $group ) {
				foreach ( (array) $stats[ $group ] as $k => $v ) {
					$totals[ $group ][ $k ] = ( $totals[ $group ][ $k ] ?? 0 ) + (int) $v;
				}
			}
		}

		return $rows ? array(
			'rows'   => $rows,
			'totals' => $totals,
		) : null;
	}
}
