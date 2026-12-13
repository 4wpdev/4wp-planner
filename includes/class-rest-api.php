<?php
/**
 * REST API.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Rest_API {

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'init', array( self::class, 'register_ics_endpoints' ) );
	}

	public static function register_ics_endpoints(): void {
		add_rewrite_rule( '^fwpp-calendar\.ics/?$', 'index.php?fwpp_ics=1&fwpp_project=0', 'top' );
		add_rewrite_rule( '^fwpp-calendar-([0-9]+)\.ics/?$', 'index.php?fwpp_ics=1&fwpp_project=$matches[1]', 'top' );
		add_filter(
			'query_vars',
			static function ( array $vars ): array {
				$vars[] = 'fwpp_ics';
				$vars[] = 'fwpp_project';
				return $vars;
			}
		);
		add_action(
			'template_redirect',
			static function (): void {
				if ( ! get_query_var( 'fwpp_ics' ) ) {
					return;
				}
				if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
					status_header( 403 );
					exit;
				}
				$project_id = (int) get_query_var( 'fwpp_project' );
				header( 'Content-Type: text/calendar; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="4wp-planner' . ( $project_id ? '-' . $project_id : '' ) . '.ics"' );
				echo Calendars::ics_feed( $project_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				exit;
			}
		);
	}

	public static function register_routes(): void {
		self::register_project_routes();
		self::register_plan_routes();
		self::register_item_routes();
		self::register_calendar_routes();
		self::register_google_routes();

		register_rest_route(
			'fwpp/v1',
			'/insights',
			array(
				'methods'             => 'GET',
				'callback'            => static function (): \WP_REST_Response {
					return new \WP_REST_Response( Insights::get_all(), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/meta',
			array(
				'methods'             => 'GET',
				'callback'            => static function (): \WP_REST_Response {
					return new \WP_REST_Response(
						array(
							'item_types'     => Item_Meta::TYPES,
							'item_statuses'  => Item_Meta::STATUSES,
							'platforms'      => Item_Meta::PLATFORMS,
							'plan_periods'   => Plan_Meta::PERIODS,
							'plan_statuses'  => Plan_Meta::STATUSES,
							'goal_metrics'   => Plan_Meta::goal_metrics(),
							'project_types'  => Entities::TYPES,
							'entity_sources' => Entities::sources(),
							'calendar_providers' => Calendars::PROVIDERS,
						),
						200
					);
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	private static function register_project_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/projects',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_projects' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_project' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/projects/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( self::class, 'update_project' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_project' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);
	}

	private static function register_plan_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/plans',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_plans' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_plan' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/plans/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( self::class, 'update_plan' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_plan' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/projects/(?P<id>\d+)/social-calendar',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					$data = Social_Calendar::render( (int) $request['id'], sanitize_text_field( (string) $request->get_param( 'month' ) ) );
					return $data ? new \WP_REST_Response( $data, 200 ) : new \WP_REST_Response( array( 'message' => '4WP Social calendar is not available.' ), 404 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/projects/(?P<id>\d+)/entities',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					$start = sanitize_text_field( (string) $request->get_param( 'start' ) );
					$end   = sanitize_text_field( (string) $request->get_param( 'end' ) );
					if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ) {
						$end   = wp_date( 'Y-m-d' );
						$start = wp_date( 'Y-m-d', strtotime( '-29 days' ) );
					}
					$source = (string) get_post_meta( (int) $request['id'], '_fwpp_entity_source', true ) ?: 'products';
					return new \WP_REST_Response(
						array(
							'source'   => $source,
							'start'    => $start,
							'end'      => $end,
							'entities' => Entities::reports( $source, $start, $end ),
						),
						200
					);
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/products',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function (): \WP_REST_Response {
						return new \WP_REST_Response( Products::all(), 200 );
					},
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function ( \WP_REST_Request $request ) {
						$product = Products::create( $request->get_params() );
						return is_wp_error( $product ) ? $product : new \WP_REST_Response( $product, 201 );
					},
					// Same capability as the product form in the admin.
					'permission_callback' => static function (): bool {
						return current_user_can( 'manage_categories' );
					},
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/products/(?P<id>\d+)/report',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					$start = sanitize_text_field( (string) $request->get_param( 'start' ) );
					$end   = sanitize_text_field( (string) $request->get_param( 'end' ) );
					if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ) {
						$end   = wp_date( 'Y-m-d' );
						$start = wp_date( 'Y-m-d', strtotime( '-29 days' ) );
					}
					$report = Products::report( (int) $request['id'], $start, $end );
					return $report ? new \WP_REST_Response( $report, 200 ) : new \WP_REST_Response( array( 'message' => 'Not found.' ), 404 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/posts',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					return new \WP_REST_Response( Series_Stats::posts_of_type( sanitize_key( (string) $request->get_param( 'post_type' ) ) ), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/sources',
			array(
				'methods'             => 'GET',
				'callback'            => static function (): \WP_REST_Response {
					return new \WP_REST_Response( Series_Stats::sources(), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/plans/(?P<id>\d+)/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_plan_report' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	public static function get_plan_report( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post || Post_Types::PLAN !== $post->post_type ) {
			return new \WP_REST_Response( array( 'message' => 'Not found.' ), 404 );
		}
		return new \WP_REST_Response( Plan_Meta::report( $id ), 200 );
	}

	private static function register_item_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/items',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_items' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_item' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/items/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT, PATCH',
					'callback'            => array( self::class, 'update_item' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_item' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);
	}

	private static function register_calendar_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/calendars',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function (): \WP_REST_Response {
						return new \WP_REST_Response( Calendars::format_for_api(), 200 );
					},
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'save_calendar' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/calendars/(?P<id>[a-zA-Z0-9_]+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( self::class, 'delete_calendar' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	private static function register_google_routes(): void {
		register_rest_route(
			'fwpp/v1',
			'/google/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function (): \WP_REST_Response {
						return new \WP_REST_Response( Google_Sync::get_settings(), 200 );
					},
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
						Google_Sync::save_settings(
							sanitize_text_field( (string) $request->get_param( 'client_id' ) ),
							(string) $request->get_param( 'client_secret' )
						);
						return new \WP_REST_Response( Google_Sync::get_settings(), 200 );
					},
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/google/auth-url',
			array(
				'methods'             => 'GET',
				'callback'            => static function (): \WP_REST_Response {
					if ( ! Google_Sync::is_configured() ) {
						return new \WP_REST_Response( array( 'message' => 'Enter Client ID and Secret first.' ), 400 );
					}
					return new \WP_REST_Response( array( 'url' => Google_Sync::get_auth_url() ), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/google/disconnect',
			array(
				'methods'             => 'POST',
				'callback'            => static function (): \WP_REST_Response {
					Google_Sync::disconnect();
					return new \WP_REST_Response( array( 'disconnected' => true ), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/google/calendar-list',
			array(
				'methods'             => 'GET',
				'callback'            => static function (): \WP_REST_Response {
					if ( ! Google_Sync::is_connected() ) {
						return new \WP_REST_Response( array( 'message' => 'Not connected.' ), 400 );
					}
					return new \WP_REST_Response( Google_Sync::list_calendars(), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			'fwpp/v1',
			'/google/sync-all',
			array(
				'methods'             => 'POST',
				'callback'            => static function (): \WP_REST_Response {
					return new \WP_REST_Response( Google_Sync::sync_all(), 200 );
				},
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	public static function can_manage(): bool {
		return current_user_can( 'edit_posts' );
	}

	public static function get_projects(): \WP_REST_Response {
		$posts = get_posts(
			array(
				'post_type'      => Post_Types::PROJECT,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		return new \WP_REST_Response( array_map( array( self::class, 'format_project' ), $posts ), 200 );
	}

	public static function create_project( \WP_REST_Request $request ): \WP_REST_Response {
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new \WP_REST_Response( array( 'message' => 'Title required.' ), 400 );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => Post_Types::PROJECT,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( array( 'message' => $id->get_error_message() ), 500 );
		}

		self::save_project_meta( (int) $id, $request );

		return new \WP_REST_Response( self::format_project( get_post( $id ) ), 201 );
	}

	public static function update_project( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post || Post_Types::PROJECT !== $post->post_type ) {
			return new \WP_REST_Response( array( 'message' => 'Not found.' ), 404 );
		}

		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => sanitize_text_field( (string) $request->get_param( 'title' ) ) ?: $post->post_title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			)
		);

		self::save_project_meta( $id, $request );

		return new \WP_REST_Response( self::format_project( get_post( $id ) ), 200 );
	}

	private static function save_project_meta( int $id, \WP_REST_Request $request ): void {
		$type = $request->get_param( 'project_type' );
		if ( null !== $type ) {
			$type = sanitize_key( (string) $type );
			update_post_meta( $id, '_fwpp_project_type', array_key_exists( $type, Entities::TYPES ) ? $type : 'goal' );
		}
		$source = $request->get_param( 'entity_source' );
		if ( null !== $source ) {
			$source = is_array( $source ) ? array_map( 'sanitize_text_field', array_map( 'strval', $source ) ) : sanitize_text_field( (string) $source );
			update_post_meta( $id, '_fwpp_entity_source', Entities::sanitize_source( $source ) );
		}
	}

	public static function delete_project( \WP_REST_Request $request ): \WP_REST_Response {
		wp_delete_post( (int) $request['id'], true );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	public static function get_plans( \WP_REST_Request $request ): \WP_REST_Response {
		$args = array(
			'post_type'      => Post_Types::PLAN,
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'meta_value',
			'meta_key'       => '_fwpp_start_date',
			'order'          => 'DESC',
		);

		$project_id = (int) $request->get_param( 'project_id' );
		if ( $project_id > 0 ) {
			$args['meta_query'] = array(
				array(
					'key'   => '_fwpp_project_id',
					'value' => $project_id,
				),
			);
		}

		$posts = get_posts( $args );

		return new \WP_REST_Response(
			array_map(
				static function ( \WP_Post $post ): array {
					return Plan_Meta::format_plan( $post );
				},
				$posts
			),
			200
		);
	}

	public static function create_plan( \WP_REST_Request $request ): \WP_REST_Response {
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new \WP_REST_Response( array( 'message' => 'Title required.' ), 400 );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => Post_Types::PLAN,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( array( 'message' => $id->get_error_message() ), 500 );
		}

		Plan_Meta::update(
			(int) $id,
			array(
				'project_id' => (int) $request->get_param( 'project_id' ),
				'period'     => (string) ( $request->get_param( 'period' ) ?: 'weekly' ),
				'start_date' => (string) ( $request->get_param( 'start_date' ) ?: gmdate( 'Y-m-d' ) ),
				'end_date'   => (string) $request->get_param( 'end_date' ),
				'status'     => (string) ( $request->get_param( 'status' ) ?: 'active' ),
				'metric'     => $request->get_param( 'metric' ),
				'target'     => $request->get_param( 'target' ),
				'fact'       => $request->get_param( 'fact' ),
				'highlights' => $request->get_param( 'highlights' ),
			)
		);

		return new \WP_REST_Response( Plan_Meta::format_plan( get_post( $id ) ), 201 );
	}

	public static function update_plan( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post || Post_Types::PLAN !== $post->post_type ) {
			return new \WP_REST_Response( array( 'message' => 'Not found.' ), 404 );
		}

		$title = $request->get_param( 'title' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => null !== $title ? sanitize_text_field( (string) $title ) : $post->post_title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			)
		);

		Plan_Meta::update(
			$id,
			array(
				'project_id' => $request->get_param( 'project_id' ),
				'period'     => $request->get_param( 'period' ),
				'start_date' => $request->get_param( 'start_date' ),
				'end_date'   => $request->get_param( 'end_date' ),
				'status'     => $request->get_param( 'status' ),
				'metric'     => $request->get_param( 'metric' ),
				'target'     => $request->get_param( 'target' ),
				'fact'       => $request->get_param( 'fact' ),
				'highlights' => $request->get_param( 'highlights' ),
			)
		);

		return new \WP_REST_Response( Plan_Meta::format_plan( get_post( $id ) ), 200 );
	}

	public static function delete_plan( \WP_REST_Request $request ): \WP_REST_Response {
		wp_delete_post( (int) $request['id'], true );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	public static function get_items( \WP_REST_Request $request ): \WP_REST_Response {
		$args = array(
			'post_type'      => Post_Types::ITEM,
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'orderby'        => 'meta_value',
			'meta_key'       => '_fwpp_due_date',
			'order'          => 'ASC',
		);

		$meta_query = array();
		$project_id = (int) $request->get_param( 'project_id' );
		$plan_id    = (int) $request->get_param( 'plan_id' );

		if ( $project_id > 0 ) {
			$meta_query[] = array(
				'key'   => '_fwpp_project_id',
				'value' => $project_id,
			);
		}
		if ( $plan_id > 0 ) {
			$meta_query[] = array(
				'key'   => '_fwpp_plan_id',
				'value' => $plan_id,
			);
		}
		if ( ! empty( $meta_query ) ) {
			$args['meta_query'] = $meta_query;
		}

		$posts = get_posts( $args );

		return new \WP_REST_Response(
			array_map(
				static function ( \WP_Post $post ): array {
					return Item_Meta::format_item( $post );
				},
				$posts
			),
			200
		);
	}

	public static function create_item( \WP_REST_Request $request ): \WP_REST_Response {
		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new \WP_REST_Response( array( 'message' => 'Title required.' ), 400 );
		}

		$id = wp_insert_post(
			array(
				'post_type'    => Post_Types::ITEM,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return new \WP_REST_Response( array( 'message' => $id->get_error_message() ), 500 );
		}

		Item_Meta::update(
			(int) $id,
			array(
				'project_id' => (int) $request->get_param( 'project_id' ),
				'plan_id'    => (int) $request->get_param( 'plan_id' ),
				'type'       => (string) ( $request->get_param( 'type' ) ?: 'strategy-task' ),
				'status'     => (string) ( $request->get_param( 'status' ) ?: 'idea' ),
				'due_date'   => (string) $request->get_param( 'due_date' ),
				'platforms'  => (array) $request->get_param( 'platforms' ),
				'links'      => (array) $request->get_param( 'links' ),
				'source_type'     => $request->get_param( 'source_type' ),
				'source_taxonomy' => $request->get_param( 'source_taxonomy' ),
				'source_term'     => $request->get_param( 'source_term' ),
				'source_parent'   => $request->get_param( 'source_parent' ),
				'source_post'     => $request->get_param( 'source_post' ),
				'product_id'      => $request->get_param( 'product_id' ),
			)
		);

		Item_Sync::after_save( (int) $id );

		return new \WP_REST_Response( Item_Meta::format_item( get_post( $id ) ), 201 );
	}

	public static function update_item( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post || Post_Types::ITEM !== $post->post_type ) {
			return new \WP_REST_Response( array( 'message' => 'Not found.' ), 404 );
		}

		$title = $request->get_param( 'title' );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_title'   => null !== $title ? sanitize_text_field( (string) $title ) : $post->post_title,
				'post_content' => wp_kses_post( (string) $request->get_param( 'notes' ) ),
			)
		);

		Item_Meta::update(
			$id,
			array(
				'project_id' => $request->get_param( 'project_id' ),
				'plan_id'    => $request->get_param( 'plan_id' ),
				'type'       => $request->get_param( 'type' ),
				'status'     => $request->get_param( 'status' ),
				'due_date'   => $request->get_param( 'due_date' ),
				'platforms'  => $request->get_param( 'platforms' ),
				'links'      => $request->get_param( 'links' ),
				'source_type'     => $request->get_param( 'source_type' ),
				'source_taxonomy' => $request->get_param( 'source_taxonomy' ),
				'source_term'     => $request->get_param( 'source_term' ),
				'source_parent'   => $request->get_param( 'source_parent' ),
				'source_post'     => $request->get_param( 'source_post' ),
				'product_id'      => $request->get_param( 'product_id' ),
			)
		);

		Item_Sync::after_save( $id );

		return new \WP_REST_Response( Item_Meta::format_item( get_post( $id ) ), 200 );
	}

	public static function delete_item( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (int) $request['id'];
		Google_Sync::unsync_item( $id );
		wp_delete_post( $id, true );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	public static function save_calendar( \WP_REST_Request $request ): \WP_REST_Response {
		$calendar = Calendars::save(
			array(
				'id'                 => $request->get_param( 'id' ),
				'label'              => $request->get_param( 'label' ),
				'provider'           => $request->get_param( 'provider' ),
				'project_id'         => $request->get_param( 'project_id' ),
				'ics_enabled'        => $request->get_param( 'ics_enabled' ),
				'sync_enabled'       => $request->get_param( 'sync_enabled' ),
				'google_calendar_id' => $request->get_param( 'google_calendar_id' ) ?: 'primary',
			)
		);

		$formatted = Calendars::format_for_api();
		foreach ( $formatted as $row ) {
			if ( $row['id'] === $calendar['id'] ) {
				return new \WP_REST_Response( $row, 201 );
			}
		}

		return new \WP_REST_Response( $calendar, 201 );
	}

	public static function delete_calendar( \WP_REST_Request $request ): \WP_REST_Response {
		Calendars::delete( sanitize_key( (string) $request['id'] ) );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function format_project( \WP_Post $post ): array {
		$item_count = count(
			get_posts(
				array(
					'post_type'      => Post_Types::ITEM,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'   => '_fwpp_project_id',
							'value' => $post->ID,
						),
					),
				)
			)
		);

		$plan_count = count(
			get_posts(
				array(
					'post_type'      => Post_Types::PLAN,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'   => '_fwpp_project_id',
							'value' => $post->ID,
						),
					),
				)
			)
		);

		return array(
			'id'         => (int) $post->ID,
			'title'      => $post->post_title,
			'notes'      => $post->post_content,
			'item_count' => $item_count,
			'plan_count' => $plan_count,
			'ics_url'    => Calendars::ics_url( (int) $post->ID ),
			'project_type'  => (string) get_post_meta( $post->ID, '_fwpp_project_type', true ) ?: 'goal',
			'entity_source' => (string) get_post_meta( $post->ID, '_fwpp_entity_source', true ) ?: 'products',
		);
	}
}
