<?php
/**
 * Group import of a swimlane: every hub material that belongs to it goes to the site and is published by its date.
 *
 * A future date = WordPress schedules the post, a past date = it goes live now, no date = nothing happens.
 * The board stays view only: this is a separate screen with a list to check before the run.
 * Second table "Update published": live records of the swimlane take the current text and media of their hub package.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use ForWP\Drive\Api\GitHub_Client;
use ForWP\Drive\Database\Document_Repository;
use ForWP\Drive\Documents\Document_Status;
use ForWP\Drive\Import\Import_Runner;
use ForWP\Drive\Import\Post_Date_Parser;
use ForWP\Drive\Import\Reimporter;
use ForWP\Drive\Package\Package_Manifest;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Swimlane_Import {

	private const VIEW = 'import';

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'lms4wp_import_finished', array( self::class, 'restore_events' ), 20, 0 );
	}

	public static function available(): bool {
		return class_exists( Import_Runner::class ) && class_exists( Package_Manifest::class );
	}

	public static function can(): bool {
		return current_user_can( 'publish_posts' ) && current_user_can( 'edit_others_posts' ) && current_user_can( 'upload_files' );
	}

	public static function url( int $id ): string {
		return add_query_arg( 'view', self::VIEW, Swimlanes::url( $id ) );
	}

	public static function is_view(): bool {
		return isset( $_GET['view'] ) && self::VIEW === $_GET['view']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
	}

	/* ---------- What belongs to the swimlane ---------- */

	/**
	 * Materials to import or publish, by date; the ones without a date go last.
	 *
	 * Keys: "course:<post>" (its lessons are listed in 'lessons'), "doc:<document>" (not on the site yet), "post:<post>" (a draft).
	 *
	 * @param WP_Term $term    Swimlane.
	 * @param bool    $lessons Read the lessons of courses from the hub (slower).
	 * @return array<string, array{title: string, type: string, date: string, status: string, post: int, doc: int, lessons: array<int, array<string, mixed>>, error: string}>
	 */
	public static function items( WP_Term $term, bool $lessons = true ): array {
		$ids      = Swimlanes::material_ids( $term->term_id );
		$campaign = Campaign::get( $term );
		$plan     = $campaign ? Campaign::planned( $campaign ) : array();
		$out      = array();

		foreach ( $ids as $id ) {
			$post   = get_post( $id );
			$status = $post ? $post->post_status : '';
			if ( 'lms_course' === ( $post->post_type ?? '' ) && $lessons ) {
				$list = apply_filters( 'lms4wp_hub_lessons', array(), $id );
				if ( $list ) {
					$dates                 = is_wp_error( $list ) ? array() : array_filter( array_column( $list, 'date' ) );
					$out[ 'course:' . $id ] = self::row(
						array(
							'title'   => Swimlanes::title( $id ),
							'type'    => $post->post_type,
							'date'    => $dates ? min( $dates ) : '',
							'status'  => $status,
							'post'    => $id,
							'lessons' => is_wp_error( $list ) ? array() : $list,
							'error'   => is_wp_error( $list ) ? $list->get_error_message() : '',
						)
					);
				}
			}
			if ( in_array( $status, array( 'draft', 'pending', 'future' ), true ) ) {
				$out[ 'post:' . $id ] = self::row(
					array(
						'title'  => Swimlanes::title( $id ),
						'type'   => $post->post_type,
						'date'   => 'future' === $status ? $post->post_date : self::planned_date( $id, (string) ( $plan[ $id ] ?? '' ) ),
						'status' => $status,
						'post'   => $id,
					)
				);
			}
		}

		foreach ( self::documents( $ids, $campaign ) as $doc => $meta ) {
			$out[ 'doc:' . $doc ] = self::row(
				array(
					'title' => (string) ( $meta['title'] ?? '' ),
					'type'  => self::hub_type( $meta ),
					'date'  => self::has_day( (string) ( $meta['date'] ?? '' ) ) ? Post_Date_Parser::to_post_date( (string) $meta['date'] ) : '',
					'doc'   => $doc,
				)
			);
		}

		uasort(
			$out,
			static function ( array $a, array $b ): int {
				return array( '' === $a['date'], $a['date'], $a['title'] ) <=> array( '' === $b['date'], $b['date'], $b['title'] );
			}
		);
		return $out;
	}

	/**
	 * @param array<string, mixed> $row Fields.
	 * @return array<string, mixed>
	 */
	private static function row( array $row ): array {
		return $row + array(
			'title'   => '',
			'type'    => 'post',
			'date'    => '',
			'status'  => '',
			'post'    => 0,
			'doc'     => 0,
			'lessons' => array(),
			'error'   => '',
		);
	}

	/**
	 * Hub packages not imported yet that lead to this swimlane: their Source URL is one of its pages (or another
	 * found package: video → article → module), or the campaign lists them.
	 *
	 * @param int[]                     $ids      Records of the swimlane.
	 * @param array<string, mixed>|null $campaign Campaign.
	 * @return array<int, array<string, mixed>> Document id => scan metadata.
	 */
	private static function documents( array $ids, ?array $campaign ): array {
		$repo  = new Document_Repository();
		$known = array_fill_keys( array_filter( array_map( static fn( int $id ): string => (string) get_post_field( 'post_name', $id ), $ids ) ), true );
		$plan  = $campaign ? array_fill_keys( array_filter( array_column( $campaign['materials'], 'slug' ) ), true ) : array();
		$left  = array();
		foreach ( $repo->list_by_statuses( array( Document_Status::READY ), 2000 ) as $row ) {
			$meta = $repo->decode_metadata( $row );
			if ( Package_Manifest::is_package( $meta ) && ! Package_Manifest::is_blocked_file( $meta, (string) ( $meta['github_path'] ?? $row->file_name ) ) ) {
				$left[ (int) $row->id ] = $meta;
			}
		}

		$found = array();
		do {
			$new = array_filter(
				$left,
				static function ( array $meta ) use ( $known, $plan ): bool {
					return isset( $plan[ (string) ( $meta['slug'] ?? '' ) ] ) || isset( $known[ self::target( $meta ) ] );
				}
			);
			$left   = array_diff_key( $left, $new );
			$found += $new;
			foreach ( $new as $meta ) {
				$known[ (string) ( $meta['slug'] ?? '' ) ] = true;
			}
			unset( $known[''] );
		} while ( $new );

		return $found;
	}

	/**
	 * Slug of the page a package leads to: the last part of its Source URL.
	 *
	 * @param array<string, mixed> $meta Scan metadata.
	 */
	private static function target( array $meta ): string {
		$url = strtok( trim( (string) ( $meta['meta']['source_url'] ?? '' ) ), " \t" );
		return $url ? basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) : '';
	}

	/**
	 * Post type of a package: "original.post_type" of meta.json, read from the hub.
	 *
	 * @param array<string, mixed> $meta Scan metadata.
	 */
	private static function hub_type( array $meta ): string {
		$raw  = ( new GitHub_Client() )->get_file_contents( trim( (string) ( $meta['package_folder_id'] ?? '' ), '/' ) . '/meta.json' );
		$data = is_wp_error( $raw ) ? array() : json_decode( (string) $raw, true );
		$type = sanitize_key( (string) ( $data['original']['post_type'] ?? '' ) );
		return '' !== $type && post_type_exists( $type ) ? $type : 'post';
	}

	/** A real day, not "TBD" or an empty value. */
	private static function has_day( string $date ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', trim( $date ) );
	}

	/** Date of a draft: "planned_at" of its package, then the day of the campaign. The date of a draft itself says nothing. */
	private static function planned_date( int $id, string $day ): string {
		$package = apply_filters( 'forwp_drive_package', null, $id );
		$planned = is_array( $package ) ? (string) ( $package['original']['planned_at'] ?? '' ) : '';
		$date    = self::has_day( $planned ) ? $planned : $day;
		if ( ! self::has_day( $date ) ) {
			return '';
		}
		$own = (string) get_post_field( 'post_date', $id );
		// A day without time: the time the import has set for the same day.
		return 10 === strlen( $date ) && str_starts_with( $own, $date ) ? $own : Post_Date_Parser::to_post_date( $date );
	}

	public static function is_past( string $date ): bool {
		return '' !== $date && $date <= current_time( 'mysql' );
	}

	/* ---------- Run ---------- */

	public static function register_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/swimlanes/(?P<id>\d+)/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_run' ),
				'permission_callback' => array( self::class, 'can' ),
				'args'                => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^(course|doc|post|update):\d+$',
					),
				),
			)
		);
	}

	/**
	 * One material per request: an import downloads files and may take a while.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_run( WP_REST_Request $request ) {
		$term = Swimlanes::get( (int) $request['id'] );
		$key  = (string) $request['key'];
		if ( ! $term || ! self::available() ) {
			return new WP_Error( 'fwpp_import_unavailable', __( 'Swimlane or 4WP Drive is not available.', '4wp-planner' ), array( 'status' => 404 ) );
		}
		if ( str_starts_with( $key, 'update:' ) ) {
			$id = (int) substr( $key, 7 );
			if ( ! isset( self::updates( $term )[ $id ] ) ) {
				return new WP_Error( 'fwpp_import_gone', __( 'Nothing to update: it is not a published record of this swimlane with a hub package, or you cannot edit it.', '4wp-planner' ), array( 'status' => 409 ) );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Video files.
			}
			$result = self::run_update( $id );
			if ( is_wp_error( $result ) ) {
				$result->add_data( array( 'status' => 500 ) );
				return $result;
			}
			return new WP_REST_Response( $result );
		}
		// The list is built again: only a material of this swimlane, with the date it has now.
		$item = self::items( $term, str_starts_with( $key, 'course:' ) )[ $key ] ?? null;
		if ( ! $item ) {
			return new WP_Error( 'fwpp_import_gone', __( 'Nothing to do: it is already on the site or no longer in this swimlane.', '4wp-planner' ), array( 'status' => 409 ) );
		}
		if ( '' === $item['date'] ) {
			return new WP_Error( 'fwpp_import_no_date', __( 'No date: not published.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Video files.
		}

		$result = str_starts_with( $key, 'course:' ) ? self::run_course( $item ) : self::run_material( $item, $term );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 500 ) );
			return $result;
		}
		self::restore_events();
		return new WP_REST_Response( $result );
	}

	/**
	 * Put back lost publication events of scheduled posts. WordPress keeps all events in one option, so two processes
	 * at the same time (an import and WP cron) can drop each other's event, and the post would stay "scheduled" for good.
	 */
	public static function restore_events(): void {
		$ids = get_posts(
			array(
				'post_status'      => 'future',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'post_type'        => array_values( get_post_types() ),
			)
		);
		foreach ( $ids as $id ) {
			$time = (int) get_post_timestamp( $id );
			if ( $time > time() && ! wp_next_scheduled( 'publish_future_post', array( $id ) ) ) {
				wp_schedule_single_event( $time, 'publish_future_post', array( $id ) );
			}
		}
	}

	/**
	 * Lessons are imported by LMS4WP in the background and take their own dates.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return array{status: string, message: string, edit: string}|WP_Error
	 */
	private static function run_course( array $item ) {
		$result = ( new Reimporter() )->run( (int) $item['post'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'status'  => 'queued',
			'message' => trim( __( 'Lessons are being imported in the background, a few minutes.', '4wp-planner' ) . ' ' . $result['warning'] ),
			'edit'    => (string) get_edit_post_link( (int) $item['post'], 'raw' ),
		);
	}

	/**
	 * @param array<string, mixed> $item Row.
	 * @param WP_Term              $term Swimlane.
	 * @return array{status: string, message: string, edit: string}|WP_Error
	 */
	private static function run_material( array $item, WP_Term $term ) {
		$id      = (int) $item['post'];
		$warning = '';
		if ( ! $id ) {
			$result = ( new Import_Runner() )->import(
				(int) $item['doc'],
				array(
					'mode'      => 'create',
					'post_type' => $item['type'],
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$id      = (int) $result['post_id'];
			$warning = (string) ( $result['warning'] ?? '' );
			// Stays in the swimlane even without a term or a link of its own.
			wp_set_object_terms( $id, array( $term->term_id ), Products::TAXONOMY, true );
			if ( get_post_type( $id ) !== $item['type'] ) {
				/* translators: 1: expected type, 2: imported type */
				return new WP_Error( 'fwpp_import_type', sprintf( __( 'Imported as a draft, not published: expected type %1$s, got %2$s. Allow this type in 4WP Drive.', '4wp-planner' ), $item['type'], (string) get_post_type( $id ) ) );
			}
		}

		if ( 'future' !== $item['status'] ) {
			$type = get_post_type_object( (string) get_post_type( $id ) );
			if ( ! $type || ! current_user_can( $type->cap->publish_posts ) || ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'fwpp_import_cap', __( 'Imported as a draft: you cannot publish this type.', '4wp-planner' ) );
			}
			$saved = wp_update_post(
				array(
					'ID'            => $id,
					'post_status'   => 'publish',
					'post_date'     => $item['date'],
					'post_date_gmt' => get_gmt_from_date( $item['date'] ),
					'edit_date'     => true,
				),
				true
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		return array(
			'status'  => (string) get_post_status( $id ),
			'message' => trim( self::state( (string) get_post_status( $id ), $item['date'] ) . ' ' . $warning ),
			'edit'    => (string) get_edit_post_link( $id, 'raw' ),
		);
	}

	/* ---------- Update published ---------- */

	/**
	 * Published records of the swimlane that have their own hub package. A course, its modules and lessons are not here:
	 * the course is imported as a whole, with the dates of its lessons.
	 *
	 * @param WP_Term $term Swimlane.
	 * @return array<int, array{title: string, type: string, imported: string, warning: string}>
	 */
	public static function updates( WP_Term $term ): array {
		$out = array();
		foreach ( Swimlanes::material_ids( $term->term_id ) as $id ) {
			$id   = (int) $id;
			$type = (string) get_post_type( $id );
			if ( 'publish' !== get_post_status( $id ) || str_starts_with( $type, 'lms_' ) || '' === Reimporter::package_path( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$package    = apply_filters( 'forwp_drive_package', null, $id );
			$package    = is_array( $package ) ? $package : array();
			$out[ $id ] = array(
				'title'    => Swimlanes::title( $id ),
				'type'     => $type,
				'imported' => (string) ( $package['original']['imported_at'] ?? '' ),
				'warning'  => self::overdue( $package ),
			);
		}
		uasort( $out, static fn( array $a, array $b ): int => strcasecmp( $a['title'], $b['title'] ) );
		return $out;
	}

	/**
	 * Networks whose planned date has passed without a published link: after an import they may post at once.
	 *
	 * @param array<string, mixed> $package meta.json.
	 */
	private static function overdue( array $package ): string {
		$late = array();
		foreach ( (array) ( $package['platforms'] ?? array() ) as $name => $platform ) {
			$date = is_array( $platform ) ? (string) ( $platform['scheduled_for'] ?? '' ) : '';
			if ( self::has_day( $date ) && 'posted' !== ( $platform['status'] ?? '' ) && empty( $platform['url'] ) && (int) strtotime( $date ) <= time() ) {
				$late[] = (string) $name;
			}
		}
		/* translators: %s: networks */
		return $late ? sprintf( __( 'The date has passed, may go out at once: %s', '4wp-planner' ), implode( ', ', $late ) ) : '';
	}

	/**
	 * Current hub text and media for a live record. Its date, status and slug stay: a future "Date" in the hub file
	 * would otherwise take the record off the site until that day.
	 *
	 * @param int $id Record.
	 * @return array{status: string, message: string, edit: string}|WP_Error
	 */
	private static function run_update( int $id ) {
		$keep = static function ( $postarr, $metadata = array(), $post_id = 0 ) use ( $id ) {
			if ( is_array( $postarr ) && $id === (int) ( $post_id ? $post_id : ( $postarr['ID'] ?? 0 ) ) ) {
				unset( $postarr['post_date'], $postarr['post_date_gmt'], $postarr['edit_date'], $postarr['post_status'] );
			}
			return $postarr;
		};
		add_filter( 'forwp_drive_import_update_postarr', $keep, 999, 3 );
		$result = ( new Reimporter() )->run( $id );
		remove_filter( 'forwp_drive_import_update_postarr', $keep, 999 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'status'  => (string) get_post_status( $id ),
			'message' => trim( __( 'Updated from the hub', '4wp-planner' ) . '. ' . $result['warning'] ),
			'edit'    => (string) get_edit_post_link( $id, 'raw' ),
		);
	}

	private static function render_updates( WP_Term $term ): void {
		$rows = self::updates( $term );
		if ( ! $rows ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Update published', '4wp-planner' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Live records of this swimlane. Text, SEO and media are replaced with the hub version; edits made on the site stay only in revisions. Date, status and address do not change.', '4wp-planner' ) . '</p>';
		echo '<table class="wp-list-table widefat striped fwpp-imp" data-update="1"><thead><tr><td class="check-column"><input type="checkbox" class="fwpp-imp-all" aria-label="' . esc_attr__( 'Select all', '4wp-planner' ) . '"></td>';
		foreach ( array( __( 'Material', '4wp-planner' ), __( 'Type', '4wp-planner' ), __( 'Last import', '4wp-planner' ), __( 'What happens', '4wp-planner' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $id => $row ) {
			$object = get_post_type_object( $row['type'] );
			$time   = '' !== $row['imported'] ? (int) strtotime( $row['imported'] ) : 0;
			/* translators: %s: title */
			$label = sprintf( __( 'Select %s', '4wp-planner' ), $row['title'] );
			echo '<tr data-key="update:' . (int) $id . '"><th scope="row" class="check-column"><input type="checkbox" class="fwpp-imp-one" aria-label="' . esc_attr( $label ) . '"></th>';
			echo '<td><strong>' . esc_html( $row['title'] ) . '</strong></td><td>' . esc_html( $object ? (string) $object->labels->singular_name : $row['type'] ) . '</td>';
			echo '<td>' . esc_html( $time ? wp_date( 'd.m.Y H:i', $time ) : '—' ) . '</td><td class="fwpp-imp-state">' . esc_html( trim( __( 'Text, SEO and media will be replaced.', '4wp-planner' ) . ' ' . $row['warning'] ) ) . '</td></tr>';
		}
		echo '</tbody></table><p><button type="button" class="button button-primary fwpp-imp-run"></button> <span class="fwpp-imp-total" role="status"></span></p>';
	}

	/* ---------- Screen ---------- */

	private static function state( string $status, string $date ): string {
		$when = '' !== $date ? wp_date( 'd.m.Y H:i', (int) strtotime( get_gmt_from_date( $date ) . ' UTC' ) ) : '';
		if ( 'future' === $status ) {
			/* translators: %s: date and time */
			return sprintf( __( 'Scheduled: %s', '4wp-planner' ), $when );
		}
		return 'publish' === $status ? __( 'Published', '4wp-planner' ) : __( 'Draft', '4wp-planner' );
	}

	private static function plan( string $status, string $date ): string {
		if ( 'future' === $status ) {
			return __( 'Already scheduled', '4wp-planner' );
		}
		if ( '' === $date ) {
			return __( 'No date: stays as it is', '4wp-planner' );
		}
		return self::is_past( $date ) ? __( 'Goes live now: the date has passed', '4wp-planner' ) : __( 'Will be scheduled', '4wp-planner' );
	}

	public static function enqueue(): void {
		$js = 'assets/swimlane-import.js';
		wp_enqueue_script( 'fwpp-swimlane-import', FWPP_URL . $js, array( 'wp-api-fetch', 'wp-a11y' ), FWPP_VERSION . '.' . filemtime( FWPP_PATH . $js ), true );
		wp_localize_script(
			'fwpp-swimlane-import',
			'fwppImport',
			array(
				'path'    => '/fwpp/v1/swimlanes/' . absint( $_GET['swimlane'] ?? 0 ) . '/import', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'sync'    => '/forwp-drive/v1/sync/run',
				'working' => __( 'Working…', '4wp-planner' ),
				'reading' => __( 'Reading the hub…', '4wp-planner' ),
				'failed'  => __( 'Request failed', '4wp-planner' ),
				/* translators: 1: scheduled, 2: live now */
				'button'  => __( 'Import and publish by date: %1$d scheduled, %2$d live now', '4wp-planner' ),
				/* translators: 1: number of records */
				'update'  => __( 'Update selected: %1$d', '4wp-planner' ),
				'nothing' => __( 'Nothing selected', '4wp-planner' ),
				/* translators: 1: done, 2: failed */
				'done'    => __( 'Done: %1$d, failed: %2$d', '4wp-planner' ),
			)
		);
	}

	public static function render( WP_Term $term ): void {
		echo '<p class="fwpp-sl-back"><a href="' . esc_url( Swimlanes::url( $term->term_id ) ) . '">← ' . esc_html( $term->name ) . '</a></p>';
		echo '<h1>' . esc_html__( 'Import from hub', '4wp-planner' ) . '</h1>';
		if ( ! self::available() || ! self::can() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( '4WP Drive is not active, or you cannot publish.', '4wp-planner' ) . '</p></div>';
			return;
		}
		/* translators: 1: time zone, 2: current time */
		echo '<p class="description">' . esc_html( sprintf( __( 'Hub materials of this swimlane and its drafts. Each one is published by its own date: a future date is scheduled, a past one goes live at once, no date stays untouched. Site time: %1$s, now %2$s.', '4wp-planner' ), wp_timezone_string(), wp_date( 'd.m.Y H:i' ) ) ) . '</p>';
		echo '<p><button type="button" class="button fwpp-imp-sync">' . esc_html__( 'Refresh from hub', '4wp-planner' ) . '</button></p>';

		self::restore_events();
		$items = self::items( $term );
		if ( ! $items ) {
			echo '<div class="fwpp-panel"><p>' . esc_html__( 'Nothing to import: everything of this swimlane is on the site.', '4wp-planner' ) . '</p></div>';
			self::render_updates( $term );
			return;
		}

		echo '<table class="wp-list-table widefat striped fwpp-imp"><thead><tr><td class="check-column"><input type="checkbox" class="fwpp-imp-all" checked aria-label="' . esc_attr__( 'Select all', '4wp-planner' ) . '"></td>';
		foreach ( array( __( 'Material', '4wp-planner' ), __( 'Type', '4wp-planner' ), __( 'Date', '4wp-planner' ), __( 'What happens', '4wp-planner' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $items as $key => $item ) {
			$parts = $item['lessons'] ? $item['lessons'] : array( $item );
			$count = array( 0, 0 );
			foreach ( $parts as $one ) {
				if ( '' !== $one['date'] && 'future' !== $one['status'] ) {
					++$count[ self::is_past( $one['date'] ) ? 1 : 0 ];
				}
			}
			$object = get_post_type_object( $item['type'] );
			$active = array_sum( $count ) && '' === $item['error'];
			echo '<tr data-key="' . esc_attr( $key ) . '" data-later="' . (int) $count[0] . '" data-now="' . (int) $count[1] . '"><th scope="row" class="check-column">';
			if ( $active ) {
				/* translators: %s: title */
				echo '<input type="checkbox" class="fwpp-imp-one" checked aria-label="' . esc_attr( sprintf( __( 'Select %s', '4wp-planner' ), $item['title'] ) ) . '">';
			}
			echo '</th><td><strong>' . esc_html( $item['title'] ) . '</strong></td><td>' . esc_html( $object ? (string) $object->labels->singular_name : $item['type'] ) . '</td>';
			if ( $item['lessons'] ) {
				/* translators: %d: number of lessons */
				echo '<td></td><td class="fwpp-imp-state">' . esc_html( sprintf( _n( '%d lesson from the hub; the course and its modules are updated too', '%d lessons from the hub; the course and its modules are updated too', count( $item['lessons'] ), '4wp-planner' ), count( $item['lessons'] ) ) ) . '</td></tr>';
				foreach ( $item['lessons'] as $lesson ) {
					echo '<tr class="fwpp-imp-lesson"><th class="check-column"></th><td>— ' . esc_html( $lesson['title'] ) . '</td><td>' . esc_html__( 'Lesson', '4wp-planner' ) . '</td><td>' . esc_html( self::when( $lesson['date'] ) ) . '</td><td>' . esc_html( self::plan( $lesson['status'], $lesson['date'] ) ) . '</td></tr>';
				}
				continue;
			}
			echo '<td>' . esc_html( self::when( $item['date'] ) ) . '</td><td class="fwpp-imp-state">' . esc_html( '' !== $item['error'] ? $item['error'] : self::plan( $item['status'], $item['date'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button button-primary fwpp-imp-run"></button> <span class="fwpp-imp-total" role="status"></span></p>';
		self::render_updates( $term );
	}

	private static function when( string $date ): string {
		return '' !== $date ? wp_date( 'd.m.Y H:i', (int) strtotime( get_gmt_from_date( $date ) . ' UTC' ) ) : '—';
	}
}
