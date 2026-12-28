<?php
/**
 * Swimlanes: materials of one Products term (course, series, product, group) and their state everywhere.
 *
 * The site is the source; platforms and SEO are read-only lanes derived from it.
 * Stored in term meta: only the composition (rules + hand-picked records). State is read on every view.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Swimlanes {

	private const META_MAIN    = '_fwpp_sl_main';
	private const META_TERMS   = '_fwpp_sl_terms';
	private const META_EXCLUDE = '_fwpp_sl_exclude';
	private const META_SKIP    = '_fwpp_sl_skip_terms';

	/** Post meta: the page a material leads to. 'default' or platform key => record id. */
	public const META_PROMOTES = '_fwpp_promotes';

	/** Place in the list, like menu_order of a page. Term meta: terms have no column for it. */
	private const META_ORDER = '_fwpp_menu_order';

	private const STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'init', array( self::class, 'attach_records' ), 20 );
		add_filter(
			'forwp_seo_inventory_exclude_taxonomies',
			static function ( $list ): array {
				return array_merge( (array) $list, array( Products::TAXONOMY ) );
			}
		);
	}

	/* ---------- Composition ---------- */

	/**
	 * In the order set by dragging; new ones go last, by name.
	 *
	 * @return WP_Term[]
	 */
	public static function all(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Products::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$order = array();
		foreach ( $terms as $term ) {
			$order[ $term->term_id ] = (int) get_term_meta( $term->term_id, self::META_ORDER, true );
		}
		// A stable sort: equal places keep the order by name.
		usort(
			$terms,
			static function ( WP_Term $a, WP_Term $b ) use ( $order ): int {
				return ( $order[ $a->term_id ] ? $order[ $a->term_id ] : PHP_INT_MAX ) <=> ( $order[ $b->term_id ] ? $order[ $b->term_id ] : PHP_INT_MAX );
			}
		);
		return $terms;
	}

	/**
	 * Save the order. The list may be filtered by type: the given ones are shuffled between their own places.
	 *
	 * @param int[] $ids Term ids in the new order.
	 */
	public static function reorder( array $ids ): void {
		$all = array_map( static fn( WP_Term $term ): int => $term->term_id, self::all() );
		$ids = array_values( array_intersect( array_unique( array_map( 'absint', $ids ) ), $all ) );
		$new = $ids;
		foreach ( $all as $i => $id ) {
			if ( in_array( $id, $ids, true ) ) {
				$all[ $i ] = array_shift( $new );
			}
		}
		foreach ( $all as $i => $id ) {
			update_term_meta( $id, self::META_ORDER, $i + 1 );
		}
	}

	public static function get( int $id ): ?WP_Term {
		$term = get_term( $id, Products::TAXONOMY );
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * @return array{main: int, terms: string[], skip: string[], exclude: int[]}
	 */
	public static function config( int $id ): array {
		$main = (int) get_term_meta( $id, self::META_MAIN, true );
		return array(
			// A product has its page on the site already.
			'main'    => $main ? $main : Products::meta( $id )['page_id'],
			'terms'   => array_values( array_filter( (array) get_term_meta( $id, self::META_TERMS, true ) ) ),
			// Terms of the same slug that were turned off.
			'skip'    => array_values( array_filter( (array) get_term_meta( $id, self::META_SKIP, true ) ) ),
			'exclude' => self::ids( get_term_meta( $id, self::META_EXCLUDE, true ) ),
		);
	}

	/**
	 * @param mixed $value Raw list.
	 * @return int[]
	 */
	public static function ids( $value ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}

	/**
	 * Term rule "taxonomy:slug" → term.
	 */
	public static function term( string $rule ): ?WP_Term {
		$parts = explode( ':', $rule, 2 );
		if ( 2 !== count( $parts ) || ! taxonomy_exists( $parts[0] ) ) {
			return null;
		}
		$term = get_term_by( 'slug', $parts[1], $parts[0] );
		return $term instanceof WP_Term ? $term : null;
	}

	/** Composition was set on the product. Without it records are found by the slug, as before. */
	public static function is_composed( int $id ): bool {
		return get_term_meta( $id, self::META_MAIN, true ) || get_term_meta( $id, self::META_TERMS, true )
			|| get_term_meta( $id, self::META_EXCLUDE, true ) || get_term_meta( $id, self::META_SKIP, true ) || self::tagged( $id );
	}

	/**
	 * Types that can carry a product tag.
	 *
	 * @return string[]
	 */
	public static function record_types(): array {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), self::skipped_types() ) );
		return post_type_exists( 'lms_module' ) ? array_merge( $types, array( 'lms_module' ) ) : $types;
	}

	/**
	 * The product is a private tag on records: no archive on the site and no clash with topic tags,
	 * where "woocommerce" means a subject, not this group.
	 */
	public static function attach_records(): void {
		foreach ( self::record_types() as $type ) {
			register_taxonomy_for_object_type( Products::TAXONOMY, $type );
		}
	}

	/**
	 * Records with the product tag.
	 *
	 * @return int[]
	 */
	public static function tagged( int $id ): array {
		$term = self::get( $id );
		return $term ? self::records_of_terms( array( $term ), self::record_types() ) : array();
	}

	/**
	 * Not materials by a term or a link. Modules come with their course, lessons stay inside modules.
	 *
	 * @return string[]
	 */
	private static function skipped_types(): array {
		return (array) apply_filters( 'fwpp_swimlane_skip_types', array( 'attachment', 'lms_lesson', 'lms_module', 'lms_quiz', 'faq', 'hook' ) );
	}

	/**
	 * Terms with the slug of the product, the identity rule of Products: found automatically.
	 *
	 * @return array<string, WP_Term> Rule "taxonomy:slug" => term.
	 */
	public static function auto_terms( int $id ): array {
		$self = self::get( $id );
		$out  = array();
		foreach ( $self ? Products::matching_terms( $self->slug ) : array() as $term ) {
			if ( $term->count ) {
				$out[ $term->taxonomy . ':' . $term->slug ] = $term;
			}
		}
		return $out;
	}

	/**
	 * Records that belong to the group: main + terms of the same slug + chosen terms + modules − hidden, and always those with the product tag.
	 *
	 * @return int[]
	 */
	public static function material_ids( int $id ): array {
		$config = self::config( $id );
		$ids    = $config['main'] ? array( $config['main'] ) : array();

		$terms = array_filter( array_map( array( self::class, 'term' ), $config['terms'] ) );
		$terms = array_merge( array_values( $terms ), array_values( array_diff_key( self::auto_terms( $id ), array_flip( $config['skip'] ) ) ) );
		$ids   = array_merge( $ids, self::records_of_terms( $terms ) );
		$fixed = array_merge( $config['main'] ? array( $config['main'] ) : array(), self::tagged( $id ) );
		// Before modules: a hidden course does not bring them.
		$ids = array_merge( array_diff( $ids, $config['exclude'] ), $fixed );
		foreach ( array_unique( $ids ) as $one ) {
			$ids = array_merge( $ids, self::module_ids( (int) $one ) );
		}
		$ids = array_merge( array_diff( $ids, $config['exclude'] ), $fixed );
		$ids = array_filter(
			array_unique( array_map( 'intval', $ids ) ),
			static function ( int $one ): bool {
				return in_array( get_post_status( $one ), self::STATUSES, true );
			}
		);

		return array_values( $ids );
	}

	/**
	 * Records that may belong to the group; a person decides.
	 *
	 * @return array<int, string> Record id => reason.
	 */
	public static function suggestions( int $id ): array {
		$config = self::config( $id );
		$have   = array_flip( array_merge( self::material_ids( $id ), $config['exclude'] ) );
		$out    = array();

		foreach ( $config['main'] ? self::linked_to( $config['main'] ) : array() as $one ) {
			if ( ! isset( $have[ $one ] ) ) {
				$out[ $one ] = __( 'links to the main material', '4wp-planner' );
			}
		}

		foreach ( $config['terms'] as $rule ) {
			$term = self::term( $rule );
			if ( ! $term ) {
				continue;
			}
			foreach ( self::records_of_terms( Products::matching_terms( $term->slug ) ) as $one ) {
				if ( ! isset( $have[ $one ] ) && ! isset( $out[ $one ] ) ) {
					/* translators: %s: term slug */
					$out[ $one ] = sprintf( __( 'has the term “%s”', '4wp-planner' ), $term->slug );
				}
			}
		}

		return $out;
	}

	/**
	 * @param WP_Term[] $terms Terms.
	 * @param string[]  $types Post types; by default all that are materials by a term.
	 * @return int[]
	 */
	private static function records_of_terms( array $terms, array $types = array() ): array {
		if ( ! $terms ) {
			return array();
		}
		$tax_query = array( 'relation' => 'OR' );
		foreach ( $terms as $term ) {
			$tax_query[] = array(
				'taxonomy' => $term->taxonomy,
				'terms'    => (int) $term->term_id,
			);
		}
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => $types ? $types : array_values( array_diff( get_post_types( array( 'public' => true ) ), self::skipped_types() ) ),
					'post_status'    => self::STATUSES,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				)
			)
		);
	}

	/**
	 * Records linking to a record: in their content or, for pages, in the theme template page-{slug}.html.
	 *
	 * @return int[]
	 */
	private static function linked_to( int $post_id ): array {
		global $wpdb;
		$path = trim( (string) wp_parse_url( (string) get_permalink( $post_id ), PHP_URL_PATH ), '/' );
		if ( '' === $path || 'publish' !== get_post_status( $post_id ) ) {
			return array();
		}

		$types = array_diff( get_post_types( array( 'public' => true ) ), self::skipped_types() );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Placeholders built from the list of types.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','future') AND post_type IN ({$in}) AND ID <> %d AND post_content LIKE %s", array_merge( array_values( $types ), array( $post_id, '%/' . $wpdb->esc_like( $path ) . '%' ) ) ) );

		foreach ( (array) glob( get_stylesheet_directory() . '/templates/page-*.html' ) as $file ) {
			if ( false === strpos( (string) file_get_contents( $file ), '/' . $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				continue;
			}
			$pages = get_posts(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'name'        => substr( basename( $file, '.html' ), 5 ),
					'fields'      => 'ids',
					'numberposts' => 5,
				)
			);
			$ids   = array_merge( $ids, $pages );
		}

		return array_values( array_diff( array_unique( array_map( 'intval', $ids ) ), array( $post_id ) ) );
	}

	/* ---------- Promoted page ---------- */

	/**
	 * Where a record leads. A platform without its own page follows 'default'.
	 *
	 * @return array<string, int> 'default' or platform key => record id
	 */
	public static function promotes( int $post_id ): array {
		$map = get_post_meta( $post_id, self::META_PROMOTES, true );
		return array_filter(
			array_map( 'absint', is_array( $map ) ? $map : array() ),
			static function ( int $one ): bool {
				return $one && null !== get_post( $one );
			}
		);
	}

	/**
	 * Without a page chosen by hand a video leads to its Source URL (4WP Social).
	 *
	 * @return array<string, int>
	 */
	private static function source( int $post_id ): array {
		$url = (string) get_post_meta( $post_id, 'source_url', true );
		$id  = '' !== $url ? url_to_postid( Swimlane_Seo::site_url( $url ) ) : 0;
		return $id && $id !== $post_id ? array( 'default' => $id ) : array();
	}

	/**
	 * @param array<string, int> $map 'default' or platform key => record id, 0 = not set.
	 */
	public static function set_promotes( int $post_id, array $map ): void {
		$map = array_intersect_key( array_filter( $map ), array( 'default' => '' ) + self::platforms() );
		$map = array_filter( $map, static fn( int $one ): bool => $one !== $post_id && null !== get_post( $one ) );
		if ( $map ) {
			update_post_meta( $post_id, self::META_PROMOTES, $map );
		} else {
			delete_post_meta( $post_id, self::META_PROMOTES );
		}
	}

	/** Title of a record; modules with their number. */
	public static function title( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		return ( 'lms_module' === $post->post_type && $post->menu_order ? sprintf( '%02d ', $post->menu_order ) : '' ) . html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
	}

	/* ---------- State ---------- */

	/**
	 * Materials with their state on the site, platforms and in SEO. Main first, then by date.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function materials( int $id ): array {
		$main = self::config( $id )['main'];
		$ids  = self::material_ids( $id );
		$out  = array();
		self::load_posts( $ids );
		foreach ( $ids as $one ) {
			$post = get_post( $one );
			if ( $post ) {
				$out[] = self::material( $post, $one === $main );
			}
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( ! $a['main'], '' === $a['date'] ? '9999' : $a['date'], $a['id'] ) <=> array( ! $b['main'], '' === $b['date'] ? '9999' : $b['date'], $b['id'] );
			}
		);

		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function material( \WP_Post $post, bool $main = false ): array {
		$type = get_post_type_object( $post->post_type );
		return array(
			'id'        => $post->ID,
			'title'     => self::title( $post->ID ),
			'order'     => (int) $post->menu_order,
			'type'      => $post->post_type,
			'label'     => $type ? (string) $type->labels->singular_name : $post->post_type,
			'plural'    => $type ? (string) $type->labels->name : $post->post_type,
			'main'      => $main,
			'status'    => $post->post_status,
			'date'      => 'publish' === $post->post_status || 'future' === $post->post_status ? (string) get_post_time( 'Y-m-d', false, $post ) : '',
			'time'      => (string) get_post_time( 'H:i:s', false, $post ),
			'url'       => (string) get_permalink( $post ),
			'edit'      => (string) get_edit_post_link( $post->ID, 'raw' ),
			'platforms' => self::platform_states( $post->ID ),
			'promotes'  => self::promotes( $post->ID ) + self::source( $post->ID ),
			'seo'       => Swimlane_Seo::state( $post->ID, $post->post_type ),
			'senders'   => Swimlane_Seo::senders( $post->ID ),
			'keywords'  => Swimlane_Seo::keywords( $post->ID ),
		);
	}

	/**
	 * Lessons of the modules on the board (LMS4WP: a module has its own term, lessons carry it).
	 * They are a part of the module, not materials: the totals of the swimlane do not count them.
	 *
	 * @param array<int, array<string, mixed>> $materials Materials.
	 * @return array<int, array<int, array<string, mixed>>> Module id => lessons in the order of the course.
	 */
	public static function lessons( array $materials ): array {
		$modules = array();
		foreach ( $materials as $m ) {
			$term = 'lms_module' === $m['type'] ? (int) get_post_meta( $m['id'], '_lms4wp_module_term', true ) : 0;
			if ( $term ) {
				$modules[ $term ] = (int) $m['id'];
			}
		}
		if ( ! $modules || ! post_type_exists( 'lms_lesson' ) || ! taxonomy_exists( 'lms_module_tax' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'      => 'lms_lesson',
				'post_status'    => self::STATUSES,
				'post__not_in'   => array_column( $materials, 'id' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Added to the swimlane by hand: already on the board.
				'posts_per_page' => -1,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => 'lms_module_tax',
						'terms'    => array_keys( $modules ),
					),
				),
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$terms = get_the_terms( $post, 'lms_module_tax' );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				if ( isset( $modules[ $term->term_id ] ) ) {
					$out[ $modules[ $term->term_id ] ][] = self::material( $post );
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * The path in time: one row per material on the day it appeared on the site,
	 * and one row per later day it reached a platform.
	 *
	 * @param array<int, array<string, mixed>> $materials Materials.
	 * @return array<int, array{date: string, time: string, origin: bool, material: array<string, mixed>, cells: array<string, array<string, string>>}>
	 */
	public static function timeline( array $materials ): array {
		$rows = array();
		foreach ( $materials as $m ) {
			$cells = array();
			$later = array();
			foreach ( $m['platforms'] as $key => $s ) {
				$moved = '' !== $s['date'] && $s['date'] !== $m['date'] && in_array( $s['state'], array( 'published', 'scheduled' ), true );
				if ( $moved ) {
					$later[ $s['date'] ][ $key ] = $s;
					// The first time it got there, when there were several.
					$cells[ $key ] = array(
						'state' => 'moved',
						'date'  => min( array_merge( array( $s['date'] ), array_column( $s['posts'], 'date' ) ) ),
					) + $s;
				} else {
					$cells[ $key ] = $s;
				}
				foreach ( $s['posts'] as $post ) {
					if ( $post['date'] === $m['date'] ) {
						$cells[ $key ] = array( 'state' => 'published' ) + $post;
					} elseif ( ! isset( $later[ $post['date'] ][ $key ] ) ) {
						$later[ $post['date'] ][ $key ] = array( 'state' => 'published' ) + $post;
					}
				}
			}
			$rows[] = array(
				'date'     => $m['date'],
				'time'     => $m['time'],
				'origin'   => true,
				'material' => $m,
				'cells'    => $cells,
			);
			foreach ( $later as $date => $posted ) {
				$rows[] = array(
					'date'     => (string) $date,
					'time'     => '99',
					'origin'   => false,
					'material' => $m,
					'cells'    => $posted,
				);
			}
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( '' === $a['date'] ? '9999' : $a['date'], self::rank( $a ) ) <=> array( '' === $b['date'] ? '9999' : $b['date'], self::rank( $b ) );
			}
		);

		return $rows;
	}

	/**
	 * Order inside a day: by time; modules are created in one go, so after the rest by their number.
	 *
	 * @param array<string, mixed> $row Timeline row.
	 * @return array{0: bool, 1: bool, 2: int, 3: string}
	 */
	private static function rank( array $row ): array {
		$module = 'lms_module' === $row['material']['type'];
		return array( ! $row['origin'], $module, $module ? $row['material']['order'] : 0, $row['time'] );
	}

	/**
	 * Modules of a course are materials of their own: each has a page on the site.
	 *
	 * @return int[]
	 */
	private static function module_ids( int $course_id ): array {
		if ( 'lms_course' !== get_post_type( $course_id ) || ! post_type_exists( 'lms_module' ) ) {
			return array();
		}
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'lms_module',
					'post_parent'    => $course_id,
					'post_status'    => self::STATUSES,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/**
	 * Publications of the calendar of 4WP Social: record => platform => list of {date, url}.
	 * Unlike the index, the calendar also knows repeated and old posts.
	 *
	 * @var array<int, array<string, array<int, array{date: string, url: string}>>>
	 */
	private static array $posts = array();

	/** @var array<string, true> */
	private static array $months = array();

	/**
	 * @param int[] $ids Records.
	 */
	private static function load_posts( array $ids ): void {
		$calendar = '\ForWP\Social\Modules\Posting\Calendar';
		$dates    = array_filter( array_map( static fn( int $one ): string => (string) get_post_time( 'Y-m', false, $one ), $ids ) );
		if ( ! $dates || ! class_exists( $calendar ) ) {
			return;
		}
		// A platform may be a month ahead of the site.
		$month = gmdate( 'Y-m', (int) strtotime( min( $dates ) . '-01 -1 month' ) );
		$last  = wp_date( 'Y-m' );
		for ( ; $month <= $last; $month = gmdate( 'Y-m', (int) strtotime( $month . '-01 +1 month' ) ) ) {
			if ( isset( self::$months[ $month ] ) ) {
				continue;
			}
			self::$months[ $month ] = true;
			foreach ( $calendar::events( $month ) as $event ) {
				if ( 'published' === ( $calendar::STAT_GROUPS[ $event['status'] ] ?? '' ) ) {
					self::$posts[ (int) $event['post_id'] ][ (string) $event['platform'] ][] = array(
						'date' => (string) $event['date'],
						'url'  => (string) ( $event['url'] ?? '' ),
					);
				}
			}
		}
	}

	/**
	 * State of one record per platform, from 4WP Social (read only).
	 *
	 * @return array<string, array{state: string, date: string, url: string, posts: array<int, array{date: string, url: string}>}>
	 */
	public static function platform_states( int $post_id ): array {
		$index    = '\ForWP\Social\Modules\Posting\Status_Index';
		$calendar = '\ForWP\Social\Modules\Posting\Calendar';
		if ( ! class_exists( $index ) || ! class_exists( $calendar ) ) {
			return array();
		}
		$out = array();
		foreach ( $index::get( $post_id ) as $platform => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$at                       = strtotime( (string) $calendar::event_time( $entry ) );
			$out[ (string) $platform ] = array(
				'state' => (string) ( $calendar::STAT_GROUPS[ $entry['status'] ?? '' ] ?? 'scheduled' ),
				'date'  => $at ? (string) wp_date( 'Y-m-d', $at ) : '',
				'url'   => (string) ( $entry['url'] ?? '' ),
				'posts' => array(),
			);
		}
		foreach ( self::$posts[ $post_id ] ?? array() as $platform => $posts ) {
			if ( 'published' !== ( $out[ $platform ]['state'] ?? '' ) ) {
				$out[ $platform ] = array( 'state' => 'published' ) + $posts[0];
			}
			$out[ $platform ]['posts'] = $posts;
		}
		return $out;
	}

	/**
	 * Platforms in the order of 4WP Social.
	 *
	 * @return array<string, string> key => label
	 */
	public static function platforms(): array {
		$registry = '\ForWP\Social\Modules\Posting\Platform_Registry';
		if ( ! class_exists( $registry ) ) {
			return array();
		}
		return array_map(
			static function ( array $row ): string {
				return (string) ( $row['label'] ?? $row['key'] );
			},
			$registry::all( false )
		);
	}

	/**
	 * Published / planned counters per platform.
	 *
	 * @param array<int, array<string, mixed>> $materials Materials.
	 * @return array<string, array{published: int, total: int}>
	 */
	public static function coverage( array $materials ): array {
		$out = array();
		foreach ( array_keys( self::platforms() ) as $key ) {
			$total     = 0;
			$published = 0;
			foreach ( $materials as $m ) {
				if ( isset( $m['platforms'][ $key ] ) ) {
					++$total;
					$published += 'published' === $m['platforms'][ $key ]['state'] ? 1 : 0;
				}
			}
			if ( $total ) {
				$out[ $key ] = array(
					'published' => $published,
					'total'     => $total,
				);
			}
		}
		return $out;
	}

	/* ---------- REST: order, record and term picker ---------- */

	public static function register_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/swimlanes/order',
			array(
				'methods'             => 'POST',
				'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
					self::reorder( (array) $request['ids'] );
					return new WP_REST_Response( array( 'saved' => true ) );
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_categories' );
				},
				'args'                => array(
					'ids' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/swimlanes/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_search' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'q'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'kind' => array(
						'type'    => 'string',
						'enum'    => array( 'record', 'course', 'term' ),
						'default' => 'record',
					),
				),
			)
		);
	}

	public static function rest_search( WP_REST_Request $request ): WP_REST_Response {
		$q   = trim( sanitize_text_field( (string) $request['q'] ) );
		$out = array();
		if ( mb_strlen( $q ) < 2 ) {
			return new WP_REST_Response( $out );
		}

		if ( 'term' === $request['kind'] ) {
			$terms = get_terms(
				array(
					'taxonomy'   => array_values( array_diff( get_taxonomies( array( 'public' => true ) ), array( 'post_format', 'nav_menu' ) ) ),
					'search'     => $q,
					'hide_empty' => true,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 20,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$out[] = array(
					'value' => $term->taxonomy . ':' . $term->slug,
					'label' => self::term_label( $term ),
				);
			}
			return new WP_REST_Response( $out );
		}

		$posts = get_posts(
			array(
				'post_type'      => 'course' === $request['kind'] ? 'lms_course' : array_values( array_diff( get_post_types( array( 'public' => true ) ), self::skipped_types() ) ),
				'post_status'    => self::STATUSES,
				's'              => $q,
				'search_columns' => array( 'post_title', 'post_name' ),
				'posts_per_page' => 20,
				'perm'           => 'readable',
			)
		);
		foreach ( $posts as $post ) {
			$out[] = array(
				'value' => (string) $post->ID,
				'label' => self::record_label( $post ),
			);
		}
		return new WP_REST_Response( $out );
	}

	public static function term_label( WP_Term $term ): string {
		$tax = get_taxonomy( $term->taxonomy );
		return html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) . ' · ' . ( $tax ? $tax->labels->singular_name : $term->taxonomy ) . ' (' . (int) $term->count . ')';
	}

	public static function record_label( WP_Post $post ): string {
		$type = get_post_type_object( $post->post_type );
		return self::title( $post->ID ) . ' · ' . ( $type ? $type->labels->singular_name : $post->post_type );
	}

	/* ---------- Saving ---------- */

	public static function url( int $id = 0 ): string {
		$args = array( 'page' => 'fwpp-swimlanes' );
		if ( $id ) {
			$args['swimlane'] = $id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Composition of a product. Records are only tagged or hidden, never deleted.
	 *
	 * @param string[] $rules Term rules.
	 * @param int[]    $add   Records to tag.
	 * @param int[]    $hide  Records to hide.
	 * @param string[] $skip  Automatic terms turned off.
	 */
	public static function save( int $id, int $main, array $rules, array $add, array $hide, array $skip = array() ): void {
		$config = self::config( $id );
		if ( $config['main'] && $config['main'] !== $main ) {
			// The former main material stays in the group.
			$add[] = $config['main'];
		}
		foreach ( $add as $one ) {
			if ( in_array( get_post_type( $one ), self::record_types(), true ) ) {
				wp_set_object_terms( $one, array( $id ), Products::TAXONOMY, true );
			}
		}
		foreach ( $hide as $one ) {
			wp_remove_object_terms( $one, array( $id ), Products::TAXONOMY );
		}
		update_term_meta( $id, self::META_MAIN, $main );
		update_term_meta( $id, self::META_TERMS, array_values( array_unique( array_filter( $rules, static fn( string $rule ): bool => null !== self::term( $rule ) ) ) ) );
		update_term_meta( $id, self::META_SKIP, array_values( array_unique( $skip ) ) );
		update_term_meta( $id, self::META_EXCLUDE, self::ids( array_merge( array_diff( $config['exclude'], $add ), $hide ) ) );
	}
}
