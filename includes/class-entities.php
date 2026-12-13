<?php
/**
 * Project entities: what an "entities" project tracks.
 *
 * Source:
 * - products          → Products terms of the type "product" (with page / WP.org / GitHub)
 * - products:{type}   → Products terms of another type (course, series, group)
 * - taxonomy:{name}   → terms of any taxonomy (e.g. video-series)
 * - post_type:{name}  → records of any CPT (e.g. video, plugin page)
 * A project may combine several sources of any kind, stored comma-separated.
 *
 * Each entity has a slug. Records with a term of the same slug (any taxonomy) belong to it.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Entities {

	public const TYPES = array(
		'goal'     => 'Goal (metrics, plans)',
		'entities' => 'Entities (products, CPT, taxonomy)',
	);

	/**
	 * Source options for the project form.
	 *
	 * @return array<string, string> value => label
	 */
	public static function sources(): array {
		$out = array( 'products' => 'Products (Planner)' );
		foreach ( Products::types() as $type => $label ) {
			if ( 'product' !== $type ) {
				$out[ 'products:' . $type ] = $label . ' (Planner)';
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( in_array( $tax->name, array( 'post_format', 'nav_menu' ), true ) ) {
				continue;
			}
			$out[ 'taxonomy:' . $tax->name ] = 'Taxonomy: ' . $tax->labels->name;
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$out[ 'post_type:' . $type->name ] = 'Post type: ' . $type->labels->name;
		}
		return $out;
	}

	/**
	 * Valid sources of a stored value. Several are comma-separated: "post_type:video,taxonomy:video-series".
	 *
	 * @param string|array<int, string> $source Stored value or list.
	 * @return array<int, string>
	 */
	public static function parse_sources( $source ): array {
		$list  = is_array( $source ) ? $source : explode( ',', (string) $source );
		$valid = self::sources();
		$out   = array();
		foreach ( $list as $one ) {
			$one = trim( (string) $one );
			if ( array_key_exists( $one, $valid ) && ! in_array( $one, $out, true ) ) {
				$out[] = $one;
			}
		}
		return $out ? $out : array( 'products' );
	}

	/**
	 * @param string|array<int, string> $source Value or list.
	 */
	public static function sanitize_source( $source ): string {
		return implode( ',', self::parse_sources( $source ) );
	}

	/**
	 * Entities of one or several sources (duplicates dropped).
	 *
	 * @param string|array<int, string> $source Stored value or list.
	 * @return array<int, array<string, mixed>>
	 */
	public static function list( $source ): array {
		$out  = array();
		$seen = array();
		foreach ( self::parse_sources( $source ) as $one ) {
			foreach ( self::list_one( $one ) as $entity ) {
				$key = $entity['kind'] . ':' . $entity['id'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$out[]        = $entity;
			}
		}
		return $out;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function list_one( string $source ): array {
		if ( 'products' === $source || 0 === strpos( $source, 'products:' ) ) {
			$type = 'products' === $source ? 'product' : substr( $source, 9 );
			return array_map(
				static function ( array $p ): array {
					return array(
						'kind'     => 'product',
						'id'       => $p['id'],
						'name'     => $p['name'],
						'slug'     => $p['slug'],
						'page_url' => $p['page_url'],
						'wporg'    => $p['wporg'],
						'github'   => $p['github'],
					);
				},
				array_values(
					array_filter(
						Products::all(),
						static function ( array $p ) use ( $type ): bool {
							return $type === $p['type'];
						}
					)
				)
			);
		}

		if ( 0 === strpos( $source, 'taxonomy:' ) ) {
			$taxonomy = substr( $source, 9 );
			$terms    = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'number'     => 200,
				)
			);
			if ( ! is_array( $terms ) ) {
				return array();
			}
			return array_map(
				static function ( \WP_Term $t ): array {
					return array(
						'kind'     => 'term',
						'id'       => (int) $t->term_id,
						'taxonomy' => $t->taxonomy,
						'name'     => $t->name,
						'slug'     => $t->slug,
						'page_url' => (string) get_term_link( $t ),
					);
				},
				array_values( $terms )
			);
		}

		if ( 0 === strpos( $source, 'post_type:' ) ) {
			$post_type = substr( $source, 10 );
			$ids       = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => array( 'publish', 'future' ),
					'posts_per_page' => 200,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			return array_map(
				static function ( $id ): array {
					$post = get_post( (int) $id );
					return array(
						'kind'     => 'record',
						'id'       => (int) $id,
						'name'     => html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' ),
						'slug'     => $post ? $post->post_name : '',
						'page_url' => (string) get_permalink( (int) $id ),
					);
				},
				$ids
			);
		}

		return array();
	}

	/**
	 * Reports for all entities of a source in a period.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function reports( $source, string $start, string $end ): array {
		$entities = self::list( $source );
		$items    = self::items_index();
		$until    = max( $end, wp_date( 'Y-m-d', strtotime( '+14 days' ) ) );
		$out      = array();

		foreach ( $entities as $entity ) {
			$ids = self::records( $entity );
			$materials = Series_Stats::materials( $ids, $start, $end );

			$by_type = array();
			$social  = array(
				'published' => 0,
				'scheduled' => 0,
				'waiting'   => 0,
				'failed'    => 0,
			);
			foreach ( $materials as $m ) {
				$type = (string) $m['type'];
				if ( ! isset( $by_type[ $type ] ) ) {
					$obj              = get_post_type_object( $type );
					$by_type[ $type ] = array(
						'label'     => $obj ? $obj->labels->name : $type,
						'published' => 0,
						'updated'   => 0,
						'scheduled' => 0,
					);
				}
				if ( isset( $by_type[ $type ][ $m['action'] ] ) ) {
					++$by_type[ $type ][ $m['action'] ];
				}
				foreach ( $m['social'] as $event ) {
					if ( isset( $social[ $event['status'] ] ) ) {
						++$social[ $event['status'] ];
					}
				}
			}

			$tasks = array();
			foreach ( $items as $item ) {
				$match = ( 'product' === $entity['kind'] && $item['product_id'] === (int) $entity['id'] )
					|| ( 'record' === $entity['kind'] && 'post' === $item['source_type'] && $item['source_post'] === (int) $entity['id'] )
					|| ( 'term' === $entity['kind'] && 'taxonomy' === $item['source_type'] && $item['source_term'] === (int) $entity['id'] );
				if ( ! $match ) {
					continue;
				}
				if ( '' === $item['due_date'] || ( $item['due_date'] >= $start && $item['due_date'] <= $until ) ) {
					$tasks[] = $item;
				}
			}

			$entity['linked']    = array_values(
				array_unique(
					array_map(
						static function ( \WP_Term $t ): string {
							return $t->taxonomy;
						},
						Products::matching_terms( (string) $entity['slug'] )
					)
				)
			);
			$entity['total']     = count( $ids );
			$entity['by_type']   = $by_type;
			$entity['social']    = $social;
			$entity['materials'] = $materials;
			$entity['tasks']     = $tasks;
			$out[]               = $entity;
		}

		return $out;
	}

	/**
	 * Records of one entity.
	 *
	 * @param array<string, mixed> $entity Entity of list().
	 * @return int[]
	 */
	public static function records( array $entity ): array {
		if ( 'product' === $entity['kind'] ) {
			$term = get_term( (int) $entity['id'], Products::TAXONOMY );
			return $term instanceof \WP_Term ? Products::records( $term ) : array();
		}
		$ids = Products::material_ids( (string) $entity['slug'] );
		if ( 'record' === $entity['kind'] ) {
			$ids[] = (int) $entity['id'];
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Light index of all items (for task matching).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function items_index(): array {
		$posts = get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$meta     = Item_Meta::get( (int) $post->ID );
			$products = wp_get_object_terms( $post->ID, Products::TAXONOMY, array( 'fields' => 'ids' ) );
			$out[]    = array(
				'id'          => (int) $post->ID,
				'title'       => $post->post_title,
				'type_label'  => Item_Meta::TYPES[ $meta['type'] ] ?? 'Task',
				'status'      => $meta['status'] ?: 'idea',
				'due_date'    => $meta['due_date'],
				'product_id'  => is_array( $products ) && $products ? (int) $products[0] : 0,
				'source_type' => $meta['source_type'],
				'source_post' => (int) $meta['source_post'],
				'source_term' => (int) $meta['source_term'],
			);
		}
		return $out;
	}
}
