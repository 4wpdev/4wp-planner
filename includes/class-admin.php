<?php
/**
 * Admin UI — menu follows domain architecture, not views.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_filter( 'parent_file', array( self::class, 'settings_parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'settings_submenu_file' ) );
		add_action( 'all_admin_notices', array( self::class, 'settings_tabs_notice' ), 1 );
	}

	public static function register_menu(): void {
		add_menu_page(
			__( '4WP Planner', '4wp-planner' ),
			__( '4WP Planner', '4wp-planner' ),
			'edit_posts',
			'fwpp-planner',
			array( self::class, 'render_dashboard' ),
			'dashicons-clipboard',
			3
		);

		$pages = array(
			'fwpp-planner'      => array( __( 'Planner Overview', '4wp-planner' ), 'render_dashboard' ),
			'fwpp-swimlanes'    => array( __( 'Swimlanes', '4wp-planner' ), 'render_swimlanes' ),
			'fwpp-gaps'         => array( __( 'Content Gaps', '4wp-planner' ), 'render_gaps' ),
			'fwpp-publish-plan' => array( __( 'Content Publish Plan', '4wp-planner' ), 'render_publish_plan' ),
			'fwpp-items'        => array( __( 'Planner Kanban', '4wp-planner' ), 'render_items' ),
			'fwpp-calendars'    => array( __( 'Planner Calendars', '4wp-planner' ), 'render_calendars' ),
			'fwpp-projects'     => array( __( 'Planner Settings', '4wp-planner' ), 'render_projects' ),
			'fwpp-plans'        => array( __( 'Plans', '4wp-planner' ), 'render_plans' ),
			'fwpp-playbook'     => array( __( 'Playbook', '4wp-planner' ), 'render_playbook' ),
			'fwpp-insights'     => array( __( 'Insights', '4wp-planner' ), 'render_insights' ),
		);

		foreach ( $pages as $slug => $config ) {
			add_submenu_page( 'fwpp-planner', $config[0], $config[0], 'edit_posts', $slug, array( self::class, $config[1] ) );
		}

		// Kept reachable by URL, hidden from the menu: Settings tabs + legacy Insights.
		// Removed on admin_head, after WP's page access check (removing in admin_menu denies access).
		add_action(
			'admin_head',
			static function (): void {
				foreach ( array( 'fwpp-plans', 'fwpp-playbook', 'fwpp-insights' ) as $slug ) {
					remove_submenu_page( 'fwpp-planner', $slug );
				}
			}
		);
	}

	/**
	 * Settings tabs: rarely changed configuration.
	 *
	 * @return array<string, array{0: string, 1: string}> key => [label, url]
	 */
	private static function settings_tabs(): array {
		return array(
			'fwpp-projects'           => array( __( 'Projects', '4wp-planner' ), admin_url( 'admin.php?page=fwpp-projects' ) ),
			'fwpp-plans'              => array( __( 'Plans', '4wp-planner' ), admin_url( 'admin.php?page=fwpp-plans' ) ),
			Metrics::TAXONOMY         => array( __( 'Metrics', '4wp-planner' ), admin_url( 'edit-tags.php?taxonomy=' . Metrics::TAXONOMY . '&post_type=' . Post_Types::PLAN ) ),
			Products::TAXONOMY        => array( __( 'Products', '4wp-planner' ), admin_url( 'edit-tags.php?taxonomy=' . Products::TAXONOMY . '&post_type=' . Post_Types::ITEM ) ),
			'fwpp-playbook'           => array( __( 'Playbook', '4wp-planner' ), admin_url( 'admin.php?page=fwpp-playbook' ) ),
		);
	}

	/** Current Settings tab key, or '' when not on a Settings screen. */
	private static function settings_current(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$tax  = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( (string) $_GET['taxonomy'] ) ) : '';
		// phpcs:enable
		$key  = '' !== $page ? $page : $tax;
		return isset( self::settings_tabs()[ $key ] ) ? $key : '';
	}

	public static function settings_parent_file( $parent_file ) {
		return '' !== self::settings_current() ? 'fwpp-planner' : $parent_file;
	}

	public static function settings_submenu_file( $submenu_file ) {
		return '' !== self::settings_current() ? 'fwpp-projects' : $submenu_file;
	}

	/** Tabs on taxonomy screens (Metrics, Products), which have no planner wrap. */
	public static function settings_tabs_notice(): void {
		$current = self::settings_current();
		if ( isset( $_GET['taxonomy'] ) && '' !== $current ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="fwpp-settings-head"><h1>' . esc_html__( 'Planner Settings', '4wp-planner' ) . '</h1>' . self::settings_nav( $current ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private static function settings_nav( string $current ): string {
		$html = '<nav class="nav-tab-wrapper fwpp-settings-tabs">';
		foreach ( self::settings_tabs() as $key => $tab ) {
			$html .= '<a href="' . esc_url( $tab[1] ) . '" class="nav-tab' . ( $key === $current ? ' nav-tab-active' : '' ) . '">' . esc_html( $tab[0] ) . '</a>';
		}
		return $html . '</nav>';
	}

	public static function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, 'fwpp-' ) && 'toplevel_page_fwpp-planner' !== $hook ) {
			return;
		}

		wp_enqueue_style( 'fwpp-admin', FWPP_URL . 'assets/admin.css', array(), FWPP_VERSION );

		if ( false !== strpos( $hook, '_page_fwpp-swimlanes' ) ) {
			Swimlanes_Screen::enqueue();
			return;
		}

		if ( 'toplevel_page_fwpp-planner' === $hook ) {
			Social_Calendar::enqueue();
		}

		$deps = array();
		if ( false !== strpos( $hook, '_page_fwpp-plans' ) || 'toplevel_page_fwpp-planner' === $hook ) {
			// FullCalendar 6 (MIT) bundled locally; CSS is injected by the global build.
			wp_enqueue_script(
				'fullcalendar',
				FWPP_URL . 'assets/vendor/fullcalendar/index.global.min.js',
				array(),
				'6.1.15',
				true
			);
			$deps[] = 'fullcalendar';
		}

		wp_enqueue_script( 'fwpp-admin', FWPP_URL . 'assets/admin.js', $deps, FWPP_VERSION, true );

		if ( false !== strpos( $hook, '_page_fwpp-playbook' ) ) {
			wp_enqueue_script( 'fwpp-playbook', FWPP_URL . 'assets/playbook.js', array(), FWPP_VERSION, true );
		}
		if ( false !== strpos( $hook, '_page_fwpp-publish-plan' ) ) {
			wp_enqueue_script( 'fwpp-publish-plan', FWPP_URL . 'assets/publish-plan.js', array( 'fwpp-admin' ), FWPP_VERSION, true );
		}
		if ( false !== strpos( $hook, '_page_fwpp-gaps' ) ) {
			wp_enqueue_script( 'fwpp-gaps', FWPP_URL . 'assets/gaps.js', array( 'fwpp-admin' ), FWPP_VERSION, true );
		}

		wp_localize_script(
			'fwpp-admin',
			'fwppPlanner',
			array(
				'root'  => esc_url_raw( rest_url( 'fwpp/v1/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'page'  => isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : 'fwpp-planner', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'i18n'  => array(
					'saved'          => __( 'Saved.', '4wp-planner' ),
					'deleted'        => __( 'Deleted.', '4wp-planner' ),
					'error'          => __( 'Something went wrong.', '4wp-planner' ),
					'confirmDel'     => __( 'Delete?', '4wp-planner' ),
					'newItem'        => __( 'New item', '4wp-planner' ),
					'newProject'     => __( 'New project', '4wp-planner' ),
					'newPlan'        => __( 'New plan', '4wp-planner' ),
					'newCalendar'    => __( 'Connect calendar', '4wp-planner' ),
					'addGoogle'      => __( 'Add to Google Calendar', '4wp-planner' ),
					'viewList'       => __( 'List', '4wp-planner' ),
					'viewWeek'       => __( 'Week', '4wp-planner' ),
					'viewMonth'      => __( 'Month', '4wp-planner' ),
				),
			)
		);
	}

	public static function render_dashboard(): void {
		self::wrap_start( __( 'Planner Overview', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Internal planner — Gaps, Publish Plan, Kanban, Calendars, Settings.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-dashboard" class="fwpp-panel">' . self::skeleton( 'stats' ) . '</div>';
		echo '<div class="fwpp-panel"><div id="fwpp-current-goal">' . self::skeleton( 'rows', 3 ) . '</div></div>';
		self::wrap_end();
	}

	public static function render_projects(): void {
		self::wrap_start( __( 'Projects', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Workspaces: 4wp.dev, clients, internal initiatives.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-projects" class="fwpp-panel">' . self::skeleton( 'rows', 4 ) . '</div>';
		self::wrap_end();
	}

	public static function render_plans(): void {
		self::wrap_start( __( 'Plans', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Weekly, monthly, or quarterly planning windows. Week and month are views — not separate modules.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-plans-toolbar" class="fwpp-toolbar">' . self::skeleton( 'bar' ) . '</div>';
		echo '<div id="fwpp-plans-content" class="fwpp-panel">' . self::skeleton( 'rows', 6 ) . '</div>';
		self::wrap_end();
	}

	public static function render_items(): void {
		self::wrap_start( __( 'Planner Kanban', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Articles, releases, social posts, strategy tasks.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-items-toolbar" class="fwpp-toolbar">' . self::skeleton( 'bar' ) . '</div>';
		echo '<div id="fwpp-items-board" class="fwpp-panel">' . self::skeleton( 'cards' ) . '</div>';
		self::wrap_end();
	}

	public static function render_insights(): void {
		self::wrap_start( __( 'Insights', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Internal gap analysis — overdue, missing dates, release without announce.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-insights" class="fwpp-panel">' . self::skeleton( 'rows', 4 ) . '</div>';
		self::wrap_end();
	}

	public static function render_swimlanes(): void {
		Swimlanes_Screen::render();
	}

	public static function render_gaps(): void {
		self::wrap_start( __( 'Content Gaps', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Publishing audit: material × platform, from publish-hub gaps.json. Read-only.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-gaps" class="fwpp-panel">' . self::skeleton( 'rows', 6 ) . '</div>';
		self::wrap_end();
	}

	public static function render_publish_plan(): void {
		self::wrap_start( __( 'Content Publish Plan', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'Plan of the day from publish-hub plan.json (plan.py).', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-publish-plan" class="fwpp-panel">' . self::skeleton( 'rows', 6 ) . '</div>';
		self::wrap_end();
	}

	public static function render_playbook(): void {
		self::wrap_start( __( 'Playbook', '4wp-planner' ) );
		Playbook::render();
		self::wrap_end();
	}

	public static function render_calendars(): void {
		self::wrap_start( __( 'Planner Calendars', '4wp-planner' ) );
		echo '<p class="description">' . esc_html__( 'External calendar integrations. Google OAuth sync comes later; ICS export and add-to-calendar links work now.', '4wp-planner' ) . '</p>';
		echo '<div id="fwpp-calendars" class="fwpp-panel">' . self::skeleton( 'rows', 3 ) . '</div>';
		self::wrap_end();
	}

	/**
	 * Placeholder shown until admin.js replaces the container content (innerHTML) with data.
	 *
	 * @param string $type stats | rows | cards | bar.
	 * @param int    $rows Number of rows for "rows".
	 */
	private static function skeleton( string $type, int $rows = 3 ): string {
		$block = static function ( string $class ): string {
			return '<span class="fwpp-skeleton__block ' . esc_attr( $class ) . '"></span>';
		};
		switch ( $type ) {
			case 'stats':
				$inner = str_repeat( $block( 'fwpp-skeleton__stat' ), 4 );
				break;
			case 'cards':
				$inner = str_repeat( $block( 'fwpp-skeleton__card' ), 4 );
				break;
			case 'bar':
				$inner = $block( 'fwpp-skeleton__button' ) . $block( 'fwpp-skeleton__button' );
				break;
			default:
				$inner = str_repeat( $block( 'fwpp-skeleton__row' ), max( 1, $rows ) );
		}
		return '<div class="fwpp-skeleton fwpp-skeleton--' . esc_attr( $type ) . '" aria-busy="true" aria-label="' . esc_attr__( 'Loading…', '4wp-planner' ) . '">' . $inner . '</div>';
	}

	private static function wrap_start( string $title ): void {
		$current = self::settings_current();
		if ( '' !== $current ) {
			echo '<div class="wrap fwpp-wrap"><h1>' . esc_html__( 'Planner Settings', '4wp-planner' ) . '</h1>' . self::settings_nav( $current ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}
		echo '<div class="wrap fwpp-wrap"><h1>' . esc_html( $title ) . '</h1>';
	}

	private static function wrap_end(): void {
		echo '</div>';
	}
}
