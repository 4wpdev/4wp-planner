<?php
/**
 * A new material from the plan: a folder in publish-hub, a line in campaign.json and a draft in WordPress.
 *
 * The article is only a stub: its text is written in the hub. Works where dates can be edited (Campaign_Dates::can_edit).
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Campaign_Create {

	private const CONFIG  = '\ForWP\Drive\Parse\Template_Config';
	private const PARSER  = '\ForWP\Drive\Parse\Template_Parser';
	private const CONTENT = '\ForWP\Drive\Import\Markdown_Content';
	private const CREATOR = '\ForWP\Drive\Import\Post_Creator';

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$text = array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
		);
		register_rest_route(
			'fwpp/v1',
			'/campaign/material',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_create' ),
				'permission_callback' => array( self::class, 'can_create' ),
				'args'                => array(
					'swimlane' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'lane'     => $text,
					'title'    => $text,
					'keyword'  => $text,
					'type'     => $text,
					'date'     => $text,
				),
			)
		);
	}

	/** Drafts are made by the import of 4WP Drive, the same way as from the hub. */
	public static function can_create(): bool {
		return Campaign_Dates::can_edit() && class_exists( self::CONFIG ) && class_exists( self::PARSER ) && class_exists( self::CONTENT ) && class_exists( self::CREATOR ) && self::types();
	}

	/**
	 * Types of records that this site has, the import can make and the current user may create.
	 *
	 * @return array<string, string> Post type => name.
	 */
	public static function types(): array {
		$out = array();
		foreach ( array_column( ( self::CONFIG )::get_importable_post_types(), 'slug' ) as $slug ) {
			$type = get_post_type_object( (string) $slug );
			if ( $type && 'attachment' !== $type->name && $type->public && current_user_can( $type->cap->create_posts ) ) {
				$out[ $type->name ] = (string) $type->labels->singular_name;
			}
		}
		return $out;
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_create( WP_REST_Request $request ) {
		$term    = Swimlanes::get( (int) $request['swimlane'] );
		$data    = $term ? Campaign::get( $term ) : null;
		$title   = trim( (string) $request['title'] );
		$keyword = mb_strtolower( trim( (string) $request['keyword'] ) );
		$date    = (string) $request['date'];
		$lane    = $data ? array_search( (string) $request['lane'], array_column( $data['clusters'], 'query' ), true ) : false;
		if ( false === $lane ) {
			return Campaign_Dates::error( __( 'This query is not in the plan.', '4wp-planner' ), 404 );
		}
		if ( '' === $title || '' === $keyword ) {
			return Campaign_Dates::error( __( 'Title and focus keyword are required.', '4wp-planner' ) );
		}
		if ( ! isset( self::types()[ (string) $request['type'] ] ) ) {
			return Campaign_Dates::error( __( 'This type cannot be created here.', '4wp-planner' ) );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! wp_checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ), $date ) || $date < current_time( 'Y-m-d' ) ) {
			return Campaign_Dates::error( __( 'Choose today or a later day.', '4wp-planner' ) );
		}
		$taken = array_merge( array_column( $data['clusters'], 'query' ), array_column( $data['materials'], 'keyword' ) );
		foreach ( $data['clusters'] as $cluster ) {
			$taken = array_merge( $taken, array_column( $cluster['queries'], 'query' ) );
		}
		if ( in_array( $keyword, array_map( 'mb_strtolower', $taken ), true ) ) {
			return Campaign_Dates::error( __( 'This focus keyword is already in the plan.', '4wp-planner' ), 409 );
		}

		$slug  = sanitize_title( $keyword );
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( ! preg_match( '/^[a-z0-9_-]+$/', $slug ) ) {
			return Campaign_Dates::error( __( 'The focus keyword must be in Latin letters: the address of the page is made from it.', '4wp-planner' ) );
		}
		$same = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => $types,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( $same ) {
			/* translators: %s: slug */
			return Campaign_Dates::error( sprintf( __( 'A record with the address %s already exists.', '4wp-planner' ), $slug ), 409 );
		}

		$row = array(
			'title'   => $title,
			'slug'    => $slug,
			'keyword' => $keyword,
			'type'    => (string) $request['type'],
			'date'    => $date,
		);
		return self::create( $term->slug, $data, (int) $lane, $row );
	}

	/**
	 * Files, then the draft, then the plan. A failed step removes what the steps before it made.
	 *
	 * @param array<string, mixed>  $data Campaign.
	 * @param array<string, string> $row  Title, slug, keyword, type, date.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function create( string $swimlane, array $data, int $lane, array $row ) {
		$hub  = Campaign_Dates::hub();
		$plan = $hub . '/Campaigns/' . $swimlane . '/campaign.json';
		$json = json_decode( Campaign_Dates::read( $plan ) );
		$like = self::sample( $data, $lane );
		$base = $like ? (string) realpath( $hub . '/' . dirname( (string) $like['folder'] ) ) : '';
		if ( ! is_object( $json ) || ! is_writable( $plan ) || ! str_starts_with( $base, $hub . '/' ) || ! is_writable( $base ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return Campaign_Dates::error( __( 'The hub folder of this plan is not writable.', '4wp-planner' ), 500 );
		}

		$number = 0;
		foreach ( (array) glob( $base . '/[0-9]*', GLOB_ONLYDIR ) as $dir ) {
			$number = max( $number, (int) basename( (string) $dir ) );
			if ( preg_replace( '/^\d+-/', '', basename( (string) $dir ) ) === $row['slug'] ) {
				/* translators: %s: folder */
				return Campaign_Dates::error( sprintf( __( 'The folder %s already exists.', '4wp-planner' ), basename( (string) $dir ) ), 409 );
			}
		}
		$ids = array_map( static fn( $id ): int => (int) preg_replace( '/\D/', '', (string) $id ), array_keys( $data['materials'] ) );
		$id  = sprintf( 'N%02d', max( $ids ) + 1 );
		$dir = $base . '/' . sprintf( '%02d', $number + 1 ) . '-' . $row['slug'];
		$md  = $dir . '/' . $row['slug'] . '.en.md';

		$sample = $hub . '/' . $like['folder'];
		$meta   = (array) json_decode( Campaign_Dates::read( $sample . '/meta.json' ), true );
		$header = self::header( Campaign_Dates::read( $sample . '/' . basename( (string) ( $meta['original']['file'] ?? '' ) ) ) );
		$text   = self::article( $data, $lane, $row, $header );
		$clean  = static function () use ( $dir, $md ): void {
			foreach ( array( $md, $dir . '/meta.json' ) as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		};
		if ( ! wp_mkdir_p( $dir ) || false === file_put_contents( $md, $text ) || false === file_put_contents( $dir . '/meta.json', Campaign_Dates::encode( self::meta( $swimlane, $data, $lane, $id, $row, $meta ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$clean();
			return Campaign_Dates::error( __( 'Could not write the files of the material.', '4wp-planner' ), 500 );
		}

		$parsed = ( new ( self::PARSER )() )->parse( ( self::CONTENT )::to_html_document( $text ) );
		$post   = ( new ( self::CREATOR )() )->create_draft( $parsed, $row['type'] );
		if ( is_wp_error( $post ) ) {
			$clean();
			return $post;
		}

		$json->materials[] = (object) array(
			'id'      => $id,
			'slug'    => $row['slug'],
			'title'   => $row['title'],
			'keyword' => $row['keyword'],
			'date'    => $row['date'],
			'folder'  => substr( $dir, strlen( $hub ) + 1 ),
		);
		$json->clusters[ $lane ]->queries[] = (object) array(
			'query'    => $row['keyword'],
			'source'   => 'manual',
			'date'     => $row['date'],
			'material' => $id,
		);
		if ( false === file_put_contents( $plan, Campaign_Dates::encode( $json ), LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_delete_post( (int) $post, true );
			$clean();
			return Campaign_Dates::error( __( 'Could not write campaign.json.', '4wp-planner' ), 500 );
		}

		return new WP_REST_Response(
			array(
				'id'     => $id,
				'post'   => (int) $post,
				'folder' => substr( $dir, strlen( $hub ) + 1 ),
			),
			201
		);
	}

	/**
	 * A material to take the author, category and links from: of the same query, otherwise the first one.
	 *
	 * @param array<string, mixed> $data Campaign.
	 * @return array<string, mixed>|null
	 */
	private static function sample( array $data, int $lane ): ?array {
		$cluster = $data['clusters'][ $lane ];
		foreach ( array_merge( array( $cluster['page'] ), $cluster['queries'] ) as $row ) {
			if ( isset( $row['material'], $data['materials'][ $row['material'] ] ) ) {
				return $data['materials'][ $row['material'] ];
			}
		}
		$first = reset( $data['materials'] );
		return $first ? $first : null;
	}

	/**
	 * Fields above the ====== line.
	 *
	 * @return array<string, string>
	 */
	private static function header( string $text ): array {
		$out = array();
		foreach ( explode( "\n", (string) preg_split( '/^={3,}\s*$/m', $text )[0] ) as $line ) {
			if ( preg_match( '/^([^:]+):\s*(.*)$/', $line, $m ) ) {
				$out[ trim( $m[1] ) ] = trim( $m[2] );
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed>  $data   Campaign.
	 * @param array<string, string> $row    Material.
	 * @param array<string, string> $header Fields of the sample.
	 */
	private static function article( array $data, int $lane, array $row, array $header ): string {
		$fields = array(
			'Title'                   => $row['title'],
			'Slug'                    => $row['slug'],
			'Date'                    => $row['date'],
			'Author'                  => $header['Author'] ?? '',
			'SEO Title (Yoast)'       => $row['title'],
			'SEO Description (Yoast)' => '',
			'Focus keyphrase'         => $row['keyword'],
			'Category'                => $header['Category'] ?? '',
			'Tags'                    => $header['Tags'] ?? '',
			'Source URL'              => $header['Source URL'] ?? '',
			'Course'                  => $header['Course'] ?? '',
		);
		$text = '';
		foreach ( $fields as $name => $value ) {
			$text .= $name . ': ' . $value . "\n";
		}
		return $text . "\n======\n\nDraft in progress.\n\n- Main query: " . $data['clusters'][ $lane ]['query'] . "\n- Queries this article answers: " . $row['keyword'] . "\n";
	}

	/**
	 * @param array<string, mixed>  $data Campaign.
	 * @param array<string, string> $row  Material.
	 * @param array<string, mixed>  $like meta.json of the sample.
	 * @return array<string, mixed>
	 */
	private static function meta( string $swimlane, array $data, int $lane, string $id, array $row, array $like ): array {
		$url = (string) ( $like['original']['url'] ?? '' );
		return array(
			'schema'    => 1,
			'package'   => array( 'id' => $row['slug'] ) + (array) ( $like['package'] ?? array() ),
			'original'  => array(
				'file'            => $row['slug'] . '.en.md',
				'role'            => 'import',
				'post_type'       => $row['type'],
				'status'          => 'draft',
				'post_id'         => null,
				'slug'            => $row['slug'],
				'url'             => '' !== $url ? trailingslashit( dirname( $url ) ) . $row['slug'] . '/' : '',
				'planned_at'      => $row['date'],
				'published_at'    => null,
				'imported_at'     => null,
				'focus_keyphrase' => $row['keyword'],
				'course'          => $like['original']['course'] ?? null,
			),
			'campaign'  => array(
				'id'       => $swimlane,
				'material' => $id,
				'query'    => $data['clusters'][ $lane ]['query'],
			),
			'platforms' => new \stdClass(),
		);
	}
}
