<?php
/**
 * Plugin bootstrap.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot(): void {
		require_once FWPP_PATH . 'includes/class-post-types.php';
		require_once FWPP_PATH . 'includes/class-metrics.php';
		require_once FWPP_PATH . 'includes/class-products.php';
		require_once FWPP_PATH . 'includes/class-entities.php';
		require_once FWPP_PATH . 'includes/class-social-calendar.php';
		require_once FWPP_PATH . 'includes/class-abilities.php';
		require_once FWPP_PATH . 'includes/class-plan-meta.php';
		require_once FWPP_PATH . 'includes/class-social-metrics.php';
		require_once FWPP_PATH . 'includes/class-item-meta.php';
		require_once FWPP_PATH . 'includes/class-series-stats.php';
		require_once FWPP_PATH . 'includes/class-rest-api.php';
		require_once FWPP_PATH . 'includes/class-insights.php';
		require_once FWPP_PATH . 'includes/class-gaps.php';
		require_once FWPP_PATH . 'includes/class-publish-plan.php';
		require_once FWPP_PATH . 'includes/class-playbook.php';
		require_once FWPP_PATH . 'includes/class-swimlane-seo.php';
		require_once FWPP_PATH . 'includes/class-swimlanes.php';
		require_once FWPP_PATH . 'includes/class-campaign.php';
		require_once FWPP_PATH . 'includes/class-campaign-dates.php';
		require_once FWPP_PATH . 'includes/class-campaign-create.php';
		require_once FWPP_PATH . 'includes/class-campaign-screen.php';
		require_once FWPP_PATH . 'includes/class-swimlanes-screen.php';
		require_once FWPP_PATH . 'includes/class-swimlane-import.php';
		require_once FWPP_PATH . 'includes/class-swimlane-fields.php';
		require_once FWPP_PATH . 'includes/class-admin.php';

		add_action( 'init', array( Post_Types::class, 'register' ) );

		Metrics::boot();
		Social_Metrics::boot();
		Products::boot();
		Abilities::boot();
		Rest_API::boot();
		Gaps::boot();
		Publish_Plan::boot();
		Playbook::boot();
		Swimlanes::boot();
		Swimlane_Import::boot();
		Campaign_Dates::boot();
		Campaign_Create::boot();
		Swimlane_Fields::boot();
		Admin::boot();
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		add_action( 'admin_init', array( self::class, 'remove_calendars' ) );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'fwpp_arch_v2' ) ) {
			return;
		}

		$projects = get_posts(
			array(
				'post_type'      => Post_Types::PROJECT,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $projects ) ) {
			update_option( 'fwpp_arch_v2', 1, false );
			return;
		}

		$project_id = (int) $projects[0];
		$has_plan   = get_posts(
			array(
				'post_type'      => Post_Types::PLAN,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $has_plan ) ) {
			$week_start = gmdate( 'Y-m-d', strtotime( 'monday this week' ) );
			$plan_id    = wp_insert_post(
				array(
					'post_type'    => Post_Types::PLAN,
					'post_status'  => 'publish',
					'post_title'   => 'Week ' . gmdate( 'W, Y' ),
					'post_content' => 'Auto-created during architecture upgrade.',
				),
				true
			);
			if ( ! is_wp_error( $plan_id ) && $plan_id ) {
				Plan_Meta::update(
					(int) $plan_id,
					array(
						'project_id' => $project_id,
						'period'     => 'weekly',
						'start_date' => $week_start,
						'status'     => 'active',
					)
				);
				foreach ( get_posts( array( 'post_type' => Post_Types::ITEM, 'posts_per_page' => 500, 'fields' => 'ids' ) ) as $item_id ) {
					if ( ! get_post_meta( $item_id, '_fwpp_plan_id', true ) ) {
						update_post_meta( $item_id, '_fwpp_plan_id', (int) $plan_id );
					}
				}
			}
		}

		update_option( 'fwpp_arch_v2', 1, false );
	}

	/**
	 * Calendars (Google sync, ICS feeds) were removed in 0.11.0: drop their stored settings once.
	 */
	public static function remove_calendars(): void {
		if ( get_option( 'fwpp_calendars_removed' ) ) {
			return;
		}
		foreach ( array( 'fwpp_calendars', 'fwpp_google_settings', 'fwpp_google_tokens' ) as $option ) {
			delete_option( $option );
		}
		delete_post_meta_by_key( '_fwpp_google_event_id' );
		delete_post_meta_by_key( '_fwpp_google_calendar_id' );
		flush_rewrite_rules( false );
		update_option( 'fwpp_calendars_removed', 1, false );
	}

	public function activate(): void {
		require_once FWPP_PATH . 'includes/class-post-types.php';
		require_once FWPP_PATH . 'includes/class-metrics.php';
		require_once FWPP_PATH . 'includes/class-products.php';
		require_once FWPP_PATH . 'includes/class-entities.php';
		require_once FWPP_PATH . 'includes/class-social-calendar.php';
		require_once FWPP_PATH . 'includes/class-plan-meta.php';
		require_once FWPP_PATH . 'includes/class-item-meta.php';
		require_once FWPP_PATH . 'includes/class-series-stats.php';
		Post_Types::register();
		$this->maybe_seed_demo();
	}

	private function maybe_seed_demo(): void {
		if ( get_option( 'fwpp_seeded' ) ) {
			return;
		}

		$project_id = wp_insert_post(
			array(
				'post_type'    => Post_Types::PROJECT,
				'post_status'  => 'publish',
				'post_title'   => '4wp.dev',
				'post_content' => 'Plugins, articles, releases, and marketing for 4wp.dev.',
			),
			true
		);

		if ( is_wp_error( $project_id ) || ! $project_id ) {
			return;
		}

		$week_start = gmdate( 'Y-m-d', strtotime( 'monday this week' ) );

		$plan_id = wp_insert_post(
			array(
				'post_type'    => Post_Types::PLAN,
				'post_status'  => 'publish',
				'post_title'   => 'Week ' . gmdate( 'W, Y' ),
				'post_content' => 'Current weekly plan for 4wp.dev.',
			),
			true
		);

		if ( ! is_wp_error( $plan_id ) && $plan_id ) {
			Plan_Meta::update(
				(int) $plan_id,
				array(
					'project_id' => (int) $project_id,
					'period'     => 'weekly',
					'start_date' => $week_start,
					'status'     => 'active',
				)
			);
		}

		$tomorrow = gmdate( 'Y-m-d', strtotime( '+1 day' ) );

		$items = array(
			array(
				'title'  => 'Style Switcher — Playground demo check',
				'type'   => 'plugin-release',
				'status' => 'in-progress',
				'date'   => gmdate( 'Y-m-d' ),
			),
			array(
				'title'  => 'Article: FSE style variations overview',
				'type'   => 'article',
				'status' => 'planned',
				'date'   => $tomorrow,
			),
			array(
				'title'     => 'LinkedIn: announce Style Switcher 0.2.2',
				'type'      => 'social-post',
				'status'    => 'idea',
				'date'      => $tomorrow,
				'platforms' => array( 'linkedin' ),
			),
		);

		foreach ( $items as $item ) {
			$id = wp_insert_post(
				array(
					'post_type'   => Post_Types::ITEM,
					'post_status' => 'publish',
					'post_title'  => $item['title'],
				),
				true
			);

			if ( is_wp_error( $id ) || ! $id ) {
				continue;
			}

			Item_Meta::update(
				$id,
				array(
					'project_id' => (int) $project_id,
					'plan_id'    => is_wp_error( $plan_id ) ? 0 : (int) $plan_id,
					'type'       => $item['type'],
					'status'     => $item['status'],
					'due_date'   => $item['date'],
					'platforms'  => $item['platforms'] ?? array(),
				)
			);
		}

		update_option( 'fwpp_seeded', 1, false );
	}
}
