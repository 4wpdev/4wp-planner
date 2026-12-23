<?php
/**
 * Dates of planned materials: one change goes to the record in WordPress and to its files in publish-hub.
 *
 * Works only in development, where the hub is a folder on disk. The author commits the files.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Campaign_Dates {

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/campaign/date',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_move' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'swimlane' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'material' => array(
						'type'     => 'string',
						'required' => true,
					),
					'date'     => array(
						'type'     => 'string',
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
						'required' => true,
					),
				),
			)
		);
	}

	public static function can_edit(): bool {
		return defined( 'FWPP_GAPS_FILE' )
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			&& current_user_can( 'manage_categories' );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_move( WP_REST_Request $request ) {
		$term = Swimlanes::get( (int) $request['swimlane'] );
		$data = $term ? Campaign::get( $term ) : null;
		$id   = (string) $request['material'];
		$date = (string) $request['date'];
		if ( ! $data || ! isset( $data['materials'][ $id ] ) ) {
			return self::error( __( 'This material is not in the plan.', '4wp-planner' ), 404 );
		}
		if ( ! wp_checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ), $date ) || $date < current_time( 'Y-m-d' ) ) {
			return self::error( __( 'Choose today or a later day.', '4wp-planner' ) );
		}

		$material = $data['materials'][ $id ];
		$record   = Campaign::record( (string) $material['slug'] );
		$post     = $record['id'] ? get_post( $record['id'] ) : null;
		if ( 'published' === $record['state'] ) {
			return self::error( __( 'It is already published.', '4wp-planner' ) );
		}
		if ( $post && ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( __( 'You cannot edit this record.', '4wp-planner' ), 403 );
		}
		$when = $post ? $date . ' ' . substr( $post->post_date, 11 ) : '';
		if ( 'scheduled' === $record['state'] && $when <= current_time( 'mysql' ) ) {
			return self::error( __( 'This time has passed: WordPress would publish the record at once.', '4wp-planner' ) );
		}

		// All new texts first: nothing is written when one of the files is not as expected.
		$files = self::files( $term->slug, $id, (string) ( $material['folder'] ?? '' ), $date );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		if ( $post ) {
			$saved = wp_update_post(
				array(
					'ID'            => $post->ID,
					'post_date'     => $when,
					'post_date_gmt' => get_gmt_from_date( $when ),
					'edit_date'     => true,
				),
				true
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		foreach ( $files as $file => $text ) {
			if ( false === file_put_contents( $file, $text, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				/* translators: %s: file name */
				return self::error( sprintf( __( 'Could not write %s.', '4wp-planner' ), basename( $file ) ), 500 );
			}
		}

		return new WP_REST_Response(
			array(
				'date'  => $date,
				'files' => count( $files ),
			)
		);
	}

	/**
	 * New texts of campaign.json, of meta.json and of the article.
	 *
	 * @return array<string, string>|WP_Error Path => text.
	 */
	private static function files( string $slug, string $id, string $folder, string $date ) {
		$hub    = self::hub();
		$plan   = $hub . '/Campaigns/' . $slug . '/campaign.json';
		$dir    = '' !== $folder ? (string) realpath( $hub . '/' . $folder ) : '';
		$inside = '' !== $dir && str_starts_with( $dir, $hub . '/' );
		$meta   = $inside ? self::read( $dir . '/meta.json' ) : '';
		$name   = basename( (string) ( json_decode( $meta, true )['original']['file'] ?? '' ) );
		$text   = '' !== $name ? self::read( $dir . '/' . $name ) : '';

		$campaign = json_decode( self::read( $plan ) );
		if ( ! is_object( $campaign ) ) {
			return self::error( __( 'campaign.json is not readable.', '4wp-planner' ), 500 );
		}
		foreach ( $campaign->materials as $one ) {
			if ( $one->id === $id ) {
				$one->date = $date;
			}
		}
		foreach ( $campaign->clusters as $cluster ) {
			if ( ( $cluster->page->material ?? '' ) === $id ) {
				$cluster->date = $date;
			}
			foreach ( $cluster->queries as $query ) {
				if ( ( $query->material ?? '' ) === $id ) {
					$query->date = $date;
				}
			}
		}
		$new_meta = (string) preg_replace( '/("planned_at"\s*:\s*)(?:"[^"]*"|null)/', '${1}"' . $date . '"', $meta, 1, $in_meta );
		$new_text = (string) preg_replace( '/^Date:.*$/m', 'Date: ' . $date, $text, 1, $in_text );
		if ( ! $in_meta || ! $in_text ) {
			/* translators: %s: folder */
			return self::error( sprintf( __( 'No date to change in %s: check meta.json and the article.', '4wp-planner' ), $folder ), 500 );
		}

		$files = array(
			$plan               => self::encode( $campaign ),
			$dir . '/meta.json' => $new_meta,
			$dir . '/' . $name  => $new_text,
		);
		foreach ( array_keys( $files ) as $file ) {
			if ( ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
				/* translators: %s: file name */
				return self::error( sprintf( __( 'Could not write %s.', '4wp-planner' ), basename( $file ) ), 500 );
			}
		}
		return $files;
	}

	/** Folder of publish-hub on disk. */
	public static function hub(): string {
		return (string) realpath( dirname( (string) FWPP_GAPS_FILE, 3 ) );
	}

	/**
	 * JSON as it is kept in the hub: two spaces.
	 *
	 * @param mixed $data Data.
	 */
	public static function encode( $data ): string {
		$json = (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return preg_replace_callback( '/^ +/m', static fn( array $m ): string => str_repeat( ' ', intdiv( strlen( $m[0] ), 2 ) ), $json ) . "\n";
	}

	public static function read( string $file ): string {
		return is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public static function error( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'fwpp_campaign_date', $message, array( 'status' => $status ) );
	}
}
