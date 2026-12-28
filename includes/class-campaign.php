<?php
/**
 * Campaign — search plan of a swimlane, read from publish-hub Campaigns/<swimlane slug>/campaign.json.
 *
 * The file holds only the plan: queries, clusters, materials, dates. Statuses and positions are live.
 * A swimlane without the file has no campaign and its screen does not change.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Campaign {

	private const CACHE_KEY = 'fwpp_campaign_';
	private const CACHE_TTL = 10 * MINUTE_IN_SECONDS;

	/** @var array<string, WP_Post|null> */
	private static array $posts = array();

	/**
	 * @return array<string, mixed>|null Null when the swimlane has no campaign.
	 */
	public static function get( WP_Term $term ): ?array {
		$path = 'Campaigns/' . $term->slug . '/campaign.json';
		$data = defined( 'FWPP_GAPS_FILE' ) ? self::read_local( $path ) : self::read_hub( $path, $term->slug );

		if ( ! is_array( $data ) || empty( $data['clusters'] ) || ! is_array( $data['clusters'] ) ) {
			return null;
		}
		$data['materials'] = array_column( (array) ( $data['materials'] ?? array() ), null, 'id' );
		self::load( $data );

		return $data;
	}

	/** Development: the hub on disk, next to FWPP_GAPS_FILE (scripts/audit/gaps.json). */
	private static function read_local( string $path ): ?array {
		$file = dirname( (string) FWPP_GAPS_FILE, 3 ) . '/' . $path;
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $data ) ? $data : null;
	}

	/** GitHub through 4WP Drive. "No file" is cached too: most swimlanes have no campaign. */
	private static function read_hub( string $path, string $slug ): ?array {
		$cached = get_transient( self::CACHE_KEY . $slug );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}
		if ( ! class_exists( '\ForWP\Drive\Api\GitHub_Client' ) ) {
			return null;
		}
		$raw  = ( new \ForWP\Drive\Api\GitHub_Client() )->get_file_contents( $path );
		$data = is_wp_error( $raw ) ? null : json_decode( (string) $raw, true );
		$data = is_array( $data ) ? $data : array();
		set_transient( self::CACHE_KEY . $slug, $data, self::CACHE_TTL );

		return $data ? $data : null;
	}

	/**
	 * Find all records of the campaign with one query.
	 *
	 * @param array<string, mixed> $data Campaign.
	 */
	private static function load( array $data ): void {
		$slugs = array_column( $data['materials'], 'slug' );
		foreach ( $data['clusters'] as $cluster ) {
			$slugs[] = (string) ( $cluster['page']['slug'] ?? '' );
			foreach ( (array) ( $cluster['queries'] ?? array() ) as $query ) {
				$slugs = array_merge( $slugs, array_column( (array) ( $query['records'] ?? array() ), 'slug' ) );
			}
		}
		$slugs = array_values( array_unique( array_filter( $slugs ) ) );
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( ! $slugs ) {
			return;
		}

		$found = get_posts(
			array(
				'post_name__in'    => $slugs,
				'post_type'        => $types,
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page'   => -1,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
			)
		);
		// One slug on several types (a page and a course): the page wins, then the published one.
		usort(
			$found,
			static function ( WP_Post $a, WP_Post $b ): int {
				return array( 'page' !== $a->post_type, 'publish' !== $a->post_status, $a->ID ) <=> array( 'page' !== $b->post_type, 'publish' !== $b->post_status, $b->ID );
			}
		);
		foreach ( $found as $post ) {
			self::$posts[ $post->post_name ] = self::$posts[ $post->post_name ] ?? $post;
		}
	}

	/**
	 * Live state of one record.
	 *
	 * @return array{id: int, state: string, url: string, edit: string, title: string, type: string}
	 */
	public static function record( string $slug ): array {
		$post = self::$posts[ $slug ] ?? null;
		if ( ! $post ) {
			return array(
				'id'    => 0,
				'state' => 'missing',
				'url'   => '',
				'edit'  => '',
				'title' => '',
				'type'  => '',
			);
		}
		$states = array(
			'publish' => 'published',
			'private' => 'published',
			'future'  => 'scheduled',
		);
		$type   = get_post_type_object( $post->post_type );
		return array(
			'id'    => (int) $post->ID,
			'state' => $states[ $post->post_status ] ?? 'progress',
			'url'   => (string) get_permalink( $post ),
			'edit'  => (string) get_edit_post_link( $post, 'raw' ),
			'title' => Swimlanes::title( (int) $post->ID ),
			'type'  => $type ? (string) $type->labels->singular_name : $post->post_type,
		);
	}

	/**
	 * Materials of the plan that are not on the site yet, with their dates.
	 *
	 * @param array<string, mixed> $data Campaign.
	 * @return array<int, string> Record id => Y-m-d.
	 */
	public static function planned( array $data ): array {
		$dates = array();
		foreach ( $data['materials'] as $material ) {
			$record = self::record( (string) $material['slug'] );
			if ( in_array( $record['state'], array( 'progress', 'scheduled' ), true ) ) {
				$dates[ $record['id'] ] = (string) $material['date'];
			}
		}
		return $dates;
	}

	/**
	 * Platforms a planned material will go to: its own list, otherwise the list of its type.
	 * Only a plan for the board: nothing is written to 4WP Social and nothing is sent.
	 *
	 * @param array<string, mixed> $data Campaign.
	 * @param int                  $id   Record.
	 * @param string               $type Post type.
	 * @param string               $date Y-m-d.
	 * @return array<string, array{state: string, date: string, url: string, posts: array<int, mixed>}>
	 */
	public static function planned_platforms( array $data, int $id, string $type, string $date ): array {
		$list = (array) ( $data['platforms'][ $type ] ?? array() );
		foreach ( $data['materials'] as $material ) {
			if ( isset( $material['platforms'] ) && self::record( (string) $material['slug'] )['id'] === $id ) {
				$list = (array) $material['platforms'];
				break;
			}
		}
		return array_fill_keys(
			array_map( 'strval', $list ),
			array(
				'state' => 'scheduled',
				'date'  => $date,
				'url'   => '',
				'posts' => array(),
			)
		);
	}

	/**
	 * Records that answer a query: a new material of the plan or existing pages.
	 *
	 * @param array<string, mixed> $data Campaign.
	 * @param array<string, mixed> $row  Query of a cluster or its page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function answers( array $data, array $row ): array {
		$out = array();
		if ( isset( $row['material'] ) ) {
			$material = $data['materials'][ $row['material'] ] ?? null;
			if ( $material ) {
				$out[] = array(
					'label' => $row['material'],
					'name'  => (string) $material['title'],
					'new'   => true,
				) + self::record( (string) $material['slug'] );
			}
			return $out;
		}
		foreach ( (array) ( $row['records'] ?? array( $row ) ) as $one ) {
			$record = self::record( (string) ( $one['slug'] ?? '' ) );
			$out[]  = array(
				'label' => (string) ( $one['title'] ?? $record['title'] ),
				'name'  => $record['title'],
				'new'   => false,
			) + $record;
		}
		return $out;
	}

	/**
	 * Answered queries of a cluster, its main query included.
	 *
	 * @param array<string, mixed> $data    Campaign.
	 * @param array<string, mixed> $cluster Cluster.
	 * @return array{0: int, 1: int} Published, total.
	 */
	public static function progress( array $data, array $cluster ): array {
		$rows = array_merge( array( $cluster['page'] ), $cluster['queries'] );
		$done = 0;
		foreach ( $rows as $row ) {
			$done += in_array( 'published', array_column( self::answers( $data, $row ), 'state' ), true ) ? 1 : 0;
		}
		return array( $done, count( $rows ) );
	}

	/**
	 * Weeks of the plan, Monday => Friday.
	 *
	 * @param array<string, mixed> $data Campaign.
	 * @return array<string, string>
	 */
	public static function weeks( array $data ): array {
		$dates = array_column( $data['materials'], 'date' );
		foreach ( $data['clusters'] as $cluster ) {
			$dates = array_merge( $dates, array( (string) $cluster['date'] ), array_column( $cluster['queries'], 'date' ) );
		}
		$dates = array_filter( $dates );
		$weeks = array();
		if ( ! $dates ) {
			return $weeks;
		}
		// Weeks without materials too; when the plan can be edited, one free week at the end.
		$last = self::monday( max( $dates ) );
		if ( Campaign_Dates::can_edit() ) {
			$last = gmdate( 'Y-m-d', strtotime( $last . ' +7 days UTC' ) );
		}
		for ( $monday = self::monday( min( $dates ) ); $monday <= $last; $monday = gmdate( 'Y-m-d', strtotime( $monday . ' +7 days UTC' ) ) ) {
			$weeks[ $monday ] = gmdate( 'Y-m-d', strtotime( $monday . ' +4 days UTC' ) );
		}
		return $weeks;
	}

	public static function monday( string $date ): string {
		return gmdate( 'Y-m-d', strtotime( $date . ' UTC' ) - ( (int) gmdate( 'N', strtotime( $date . ' UTC' ) ) - 1 ) * DAY_IN_SECONDS );
	}
}
