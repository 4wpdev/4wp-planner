<?php
/**
 * Gaps — read-only view of publish-hub scripts/audit/gaps.json.
 *
 * Reads the file through the 4WP Drive GitHub client (soft dependency). Planning only: no writes.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Gaps {

	private const CACHE_KEY = 'fwpp_gaps_json';
	private const CACHE_TTL = 10 * MINUTE_IN_SECONDS;

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/gaps/sync',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_sync' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
			)
		);
		register_rest_route(
			'fwpp/v1',
			'/gaps',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_get' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Sync is available only in local/development with a local gaps.json.
	 */
	public static function can_sync(): bool {
		return defined( 'FWPP_GAPS_FILE' )
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			&& ! Playbook::missing_dependencies();
	}

	/**
	 * Development: write platforms.json from 4WP Social → Platforms, then run gaps.py.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_sync() {
		if ( ! self::can_sync() ) {
			return new WP_Error( 'fwpp_gaps_sync_off', __( 'Sync works only in development with FWPP_GAPS_FILE.', '4wp-planner' ), array( 'status' => 403 ) );
		}

		$dir  = dirname( (string) FWPP_GAPS_FILE );
		$path = $dir . '/platforms.json';
		$old  = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$old  = is_array( $old ) ? $old : array();

		$rows = array_values( \ForWP\Social\Modules\Posting\Platform_Registry::all( false ) );
		usort( $rows, static fn( array $a, array $b ): int => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );

		$platforms = array();
		foreach ( $rows as $i => $row ) {
			$key               = (string) $row['key'];
			$platforms[ $key ] = array(
				'name'      => (string) ( $row['label'] ?? $key ),
				'connector' => '' !== (string) ( $row['connector'] ?? '' ) ? (string) $row['connector'] : null,
				'mode'      => (string) ( $row['mode'] ?? '' ),
				'connected' => (bool) ( $old['platforms'][ $key ]['connected'] ?? false ),
				'enabled'   => ! empty( $row['enabled'] ),
				'priority'  => $i + 1,
				'types'     => array_values( (array) ( $row['types'] ?? array() ) ),
			);
		}

		$out  = array(
			'schema'      => 1,
			'source'      => $old['source'] ?? null,
			'snapshot_at' => gmdate( 'Y-m-d\TH:i:s+00:00' ),
			'platforms'   => $platforms,
		);
		$json = wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === file_put_contents( $path, str_replace( '    ', '  ', (string) $json ) . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'fwpp_gaps_sync_write', __( 'Could not write platforms.json.', '4wp-planner' ), array( 'status' => 500 ) );
		}

		$python = self::python();
		if ( '' === $python || ! function_exists( 'exec' ) ) {
			return new WP_Error( 'fwpp_gaps_sync_python', __( 'platforms.json written, but python3 is not available to rebuild gaps.json.', '4wp-planner' ), array( 'status' => 500 ) );
		}

		$lines = array();
		$code  = 0;
		exec( escapeshellarg( $python ) . ' ' . escapeshellarg( $dir . '/gaps.py' ) . ' 2>&1', $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		if ( 0 !== $code ) {
			return new WP_Error( 'fwpp_gaps_sync_run', 'gaps.py: ' . implode( ' ', $lines ), array( 'status' => 500 ) );
		}

		$data = self::get( true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['icons']      = self::icons( array_keys( (array) ( $data['summary'] ?? array() ) ) );
		$data['type_icons'] = self::type_icons( array_unique( array_map( 'strval', wp_list_pluck( (array) $data['items'], 'type' ) ) ) );
		$data['can_sync']   = true;
		$data['sync_log']   = implode( "\n", $lines );

		return rest_ensure_response( $data );
	}

	/** Path to python3 for the publish-hub scripts ('' when none). */
	public static function python(): string {
		foreach ( array( '/usr/local/bin/python3', '/opt/homebrew/bin/python3', '/usr/bin/python3' ) as $bin ) {
			if ( is_executable( $bin ) ) {
				return $bin;
			}
		}
		return '';
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_get( WP_REST_Request $request ) {
		$data = self::get( (bool) $request->get_param( 'refresh' ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data['icons']      = self::icons( array_keys( (array) ( $data['summary'] ?? array() ) ) );
		$data['type_icons'] = self::type_icons( array_unique( array_map( 'strval', wp_list_pluck( (array) $data['items'], 'type' ) ) ) );
		$data['can_sync']   = self::can_sync();

		return rest_ensure_response( $data );
	}

	/**
	 * Dashicon of the CPT behind each package.type (same rule as the Overview calendar).
	 *
	 * @param string[] $types package.type values from gaps.json.
	 * @return array<string, array{icon: string, label: string}>
	 */
	public static function type_icons( array $types ): array {
		$out = array();
		foreach ( $types as $type ) {
			$candidates = array( $type, str_replace( '-', '_', $type ) );
			if ( 'video' === $type && class_exists( '\ForWP\Social\Modules\Video\Video_Types' ) ) {
				array_unshift( $candidates, \ForWP\Social\Modules\Video\Video_Types::post_type() );
			}
			$candidates = (array) apply_filters( 'fwpp_gaps_type_post_types', $candidates, $type );

			$icon  = 'dashicons-editor-help';
			$label = $type;
			foreach ( $candidates as $pt ) {
				$object = get_post_type_object( (string) $pt );
				if ( $object ) {
					$icon  = is_string( $object->menu_icon ) && 0 === strpos( $object->menu_icon, 'dashicons-' ) ? $object->menu_icon : ( 'page' === $object->name ? 'dashicons-admin-page' : 'dashicons-admin-post' );
					$label = (string) $object->labels->singular_name;
					break;
				}
			}
			$out[ $type ] = array(
				'icon'  => $icon,
				'label' => $label,
			);
		}

		return $out;
	}

	/**
	 * Platform icons from 4WP Social (read-only use of its renderer). Empty when it is not active.
	 *
	 * @param string[] $keys Platform keys.
	 * @return array<string, string> key => icon markup.
	 */
	public static function icons( array $keys ): array {
		$class = '\ForWP\Social\Modules\Posting\Platform_Icons';
		if ( ! class_exists( $class ) ) {
			return array();
		}

		$out = array();
		foreach ( $keys as $key ) {
			$out[ (string) $key ] = (string) $class::render( (string) $key );
		}

		return $out;
	}

	/**
	 * Repo path of gaps.json (relative to the repo configured in 4WP Drive).
	 */
	public static function path(): string {
		return (string) apply_filters( 'fwpp_gaps_path', 'scripts/audit/gaps.json' );
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( bool $refresh = false ) {
		$local = self::read_local();
		if ( null !== $local ) {
			return $local;
		}

		if ( ! $refresh ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		if ( ! class_exists( '\ForWP\Drive\Api\GitHub_Client' ) ) {
			return new WP_Error( 'fwpp_gaps_no_drive', __( '4WP Drive is not active: gaps.json cannot be read from GitHub.', '4wp-planner' ), array( 'status' => 424 ) );
		}

		$client = new \ForWP\Drive\Api\GitHub_Client();
		$raw    = $client->get_file_contents( self::path() );
		if ( is_wp_error( $raw ) ) {
			return new WP_Error( 'fwpp_gaps_read', $raw->get_error_message(), array( 'status' => 502 ) );
		}

		$data = json_decode( (string) $raw, true );
		if ( ! is_array( $data ) || ! isset( $data['items'] ) ) {
			return new WP_Error( 'fwpp_gaps_json', __( 'gaps.json is not valid.', '4wp-planner' ), array( 'status' => 502 ) );
		}

		$data['source'] = self::path();
		set_transient( self::CACHE_KEY, $data, self::CACHE_TTL );

		return $data;
	}

	/**
	 * Development: read gaps.json straight from disk when FWPP_GAPS_FILE points to it. Not cached.
	 *
	 * @return array<string, mixed>|WP_Error|null Null when no local file is configured.
	 */
	private static function read_local() {
		$file = defined( 'FWPP_GAPS_FILE' ) ? (string) FWPP_GAPS_FILE : '';
		$file = (string) apply_filters( 'fwpp_gaps_local_file', $file );
		if ( '' === $file || ! is_readable( $file ) ) {
			return null;
		}

		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) || ! isset( $data['items'] ) ) {
			return new WP_Error( 'fwpp_gaps_json', __( 'gaps.json is not valid.', '4wp-planner' ), array( 'status' => 502 ) );
		}

		$data['source'] = $file;

		return $data;
	}
}
