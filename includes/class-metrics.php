<?php
/**
 * Metrics taxonomy: editable list of goal/activity metrics (3T5F).
 *
 * Term slug = metric key stored on plans (`_fwpp_metric`).
 * Term meta: kind (outcome|activity), unit, aggregation (sum|last|avg), source (manual|core|plugin).
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Metrics {

	public const TAXONOMY = 'fwpp_metric';

	public const KINDS = array(
		'outcome'  => 'Outcome (goal)',
		'activity' => 'Activity',
	);

	public const AGGREGATIONS = array(
		'sum'  => 'Sum',
		'last' => 'Last value',
		'avg'  => 'Average',
	);

	public const SOURCES = array(
		'manual' => 'Manual',
		'core'   => 'WP core',
		'plugin' => 'Plugin',
	);

	/**
	 * Seed values (first run only). Editable afterwards.
	 */
	private const SEED = array(
		'visitors'         => array( 'Visitors', 'users', 'sum' ),
		'sessions'         => array( 'Sessions', 'sessions', 'sum' ),
		'pageviews'        => array( 'Pageviews', 'views', 'sum' ),
		'video_views'      => array( 'Video views', 'views', 'sum' ),
		'subscribers'      => array( 'New subscribers', 'users', 'sum' ),
		'plugin_downloads' => array( 'Plugin downloads', 'downloads', 'sum' ),
		'active_installs'  => array( 'Active installs', 'sites', 'last' ),
	);

	public static function boot(): void {
		add_action( 'init', array( self::class, 'register' ), 11 );
		add_action( 'init', array( self::class, 'maybe_seed' ), 12 );
		add_action( self::TAXONOMY . '_add_form_fields', array( self::class, 'add_fields' ) );
		add_action( self::TAXONOMY . '_edit_form_fields', array( self::class, 'edit_fields' ) );
		add_action( 'created_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_action( 'edited_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_' . self::TAXONOMY . '_custom_column', array( self::class, 'column' ), 10, 3 );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ) );
	}

	public static function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			Post_Types::PLAN,
			array(
				'labels'            => array(
					'name'          => __( 'Metrics', '4wp-planner' ),
					'singular_name' => __( 'Metric', '4wp-planner' ),
					'add_new_item'  => __( 'Add metric', '4wp-planner' ),
					'edit_item'     => __( 'Edit metric', '4wp-planner' ),
					'search_items'  => __( 'Search metrics', '4wp-planner' ),
					'not_found'     => __( 'No metrics.', '4wp-planner' ),
				),
				'public'            => false,
				'show_ui'           => true,
				'show_in_menu'      => false,
				'show_in_nav_menus' => false,
				'show_tagcloud'     => false,
				'show_admin_column' => false,
				'show_in_rest'      => false,
				'hierarchical'      => false,
				'rewrite'           => false,
				'meta_box_cb'       => false,
			)
		);
	}

	public static function url(): string {
		return admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . Post_Types::PLAN );
	}

	public static function maybe_seed(): void {
		if ( get_option( 'fwpp_metrics_seeded' ) ) {
			return;
		}
		foreach ( self::SEED as $slug => $row ) {
			if ( term_exists( $slug, self::TAXONOMY ) ) {
				continue;
			}
			$term = wp_insert_term( $row[0], self::TAXONOMY, array( 'slug' => $slug ) );
			if ( is_wp_error( $term ) ) {
				continue;
			}
			update_term_meta( (int) $term['term_id'], '_fwpp_kind', 'outcome' );
			update_term_meta( (int) $term['term_id'], '_fwpp_unit', $row[1] );
			update_term_meta( (int) $term['term_id'], '_fwpp_aggregation', $row[2] );
			update_term_meta( (int) $term['term_id'], '_fwpp_source', 'manual' );
		}
		update_option( 'fwpp_metrics_seeded', 1, false );
	}

	/**
	 * Registry rows from terms.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function all(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$out   = array();
		if ( is_wp_error( $terms ) ) {
			return $out;
		}
		foreach ( $terms as $term ) {
			$out[ $term->slug ] = array(
				'label'       => $term->name,
				'kind'        => self::meta( $term->term_id, '_fwpp_kind', 'outcome', self::KINDS ),
				'source'      => self::meta( $term->term_id, '_fwpp_source', 'manual', self::SOURCES ),
				'provider'    => 'manual',
				'unit'        => (string) get_term_meta( $term->term_id, '_fwpp_unit', true ),
				'aggregation' => self::meta( $term->term_id, '_fwpp_aggregation', 'sum', self::AGGREGATIONS ),
				'description' => $term->description,
			);
		}
		return $out;
	}

	/**
	 * @param array<string, string> $allowed Allowed values.
	 */
	private static function meta( int $term_id, string $key, string $default, array $allowed ): string {
		$value = (string) get_term_meta( $term_id, $key, true );
		return array_key_exists( $value, $allowed ) ? $value : $default;
	}

	/**
	 * @param array<string, string> $options Options.
	 */
	private static function select( string $name, array $options, string $selected ): string {
		$html = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function add_fields(): void {
		wp_nonce_field( 'fwpp_metric_save', 'fwpp_metric_nonce' );
		echo '<div class="form-field"><label for="fwpp_kind">' . esc_html__( 'Type', '4wp-planner' ) . '</label>' . self::select( 'fwpp_kind', self::KINDS, 'outcome' ) . // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'<p>' . esc_html__( 'Outcome metrics can be a plan goal (T1). Activity metrics explain the result (F5).', '4wp-planner' ) . '</p></div>';
		echo '<div class="form-field"><label for="fwpp_unit">' . esc_html__( 'Unit', '4wp-planner' ) . '</label><input type="text" name="fwpp_unit" id="fwpp_unit" placeholder="users, views, sites…"></div>';
		echo '<div class="form-field"><label for="fwpp_aggregation">' . esc_html__( 'Aggregation', '4wp-planner' ) . '</label>' . self::select( 'fwpp_aggregation', self::AGGREGATIONS, 'sum' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="form-field"><label for="fwpp_source">' . esc_html__( 'Source', '4wp-planner' ) . '</label>' . self::select( 'fwpp_source', self::SOURCES, 'manual' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function edit_fields( \WP_Term $term ): void {
		wp_nonce_field( 'fwpp_metric_save', 'fwpp_metric_nonce' );
		$rows = array(
			array( 'fwpp_kind', __( 'Type', '4wp-planner' ), self::select( 'fwpp_kind', self::KINDS, self::meta( $term->term_id, '_fwpp_kind', 'outcome', self::KINDS ) ) ),
			array( 'fwpp_unit', __( 'Unit', '4wp-planner' ), '<input type="text" name="fwpp_unit" id="fwpp_unit" value="' . esc_attr( (string) get_term_meta( $term->term_id, '_fwpp_unit', true ) ) . '">' ),
			array( 'fwpp_aggregation', __( 'Aggregation', '4wp-planner' ), self::select( 'fwpp_aggregation', self::AGGREGATIONS, self::meta( $term->term_id, '_fwpp_aggregation', 'sum', self::AGGREGATIONS ) ) ),
			array( 'fwpp_source', __( 'Source', '4wp-planner' ), self::select( 'fwpp_source', self::SOURCES, self::meta( $term->term_id, '_fwpp_source', 'manual', self::SOURCES ) ) ),
		);
		foreach ( $rows as $row ) {
			echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( $row[0] ) . '">' . esc_html( $row[1] ) . '</label></th><td>' . $row[2] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public static function save( int $term_id ): void {
		if ( ! isset( $_POST['fwpp_metric_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['fwpp_metric_nonce'] ) ), 'fwpp_metric_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$map = array(
			'fwpp_kind'        => array( '_fwpp_kind', self::KINDS, 'outcome' ),
			'fwpp_aggregation' => array( '_fwpp_aggregation', self::AGGREGATIONS, 'sum' ),
			'fwpp_source'      => array( '_fwpp_source', self::SOURCES, 'manual' ),
		);
		foreach ( $map as $field => $conf ) {
			$value = isset( $_POST[ $field ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $field ] ) ) : $conf[2];
			update_term_meta( $term_id, $conf[0], array_key_exists( $value, $conf[1] ) ? $value : $conf[2] );
		}
		$unit = isset( $_POST['fwpp_unit'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['fwpp_unit'] ) ) : '';
		update_term_meta( $term_id, '_fwpp_unit', $unit );
	}

	/**
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		unset( $columns['posts'] );
		$columns['fwpp_kind']        = __( 'Type', '4wp-planner' );
		$columns['fwpp_unit']        = __( 'Unit', '4wp-planner' );
		$columns['fwpp_aggregation'] = __( 'Aggregation', '4wp-planner' );
		$columns['fwpp_source']      = __( 'Source', '4wp-planner' );
		return $columns;
	}

	/**
	 * @param string $content Content.
	 * @param string $column  Column.
	 * @param int    $term_id Term id.
	 */
	public static function column( $content, $column, $term_id ): string {
		switch ( $column ) {
			case 'fwpp_kind':
				return esc_html( self::KINDS[ self::meta( (int) $term_id, '_fwpp_kind', 'outcome', self::KINDS ) ] );
			case 'fwpp_unit':
				return esc_html( (string) get_term_meta( (int) $term_id, '_fwpp_unit', true ) );
			case 'fwpp_aggregation':
				return esc_html( self::AGGREGATIONS[ self::meta( (int) $term_id, '_fwpp_aggregation', 'sum', self::AGGREGATIONS ) ] );
			case 'fwpp_source':
				return esc_html( self::SOURCES[ self::meta( (int) $term_id, '_fwpp_source', 'manual', self::SOURCES ) ] );
		}
		return (string) $content;
	}

	public static function parent_file( $parent_file ) {
		global $current_screen;
		if ( $current_screen && self::TAXONOMY === $current_screen->taxonomy ) {
			return 'fwpp-planner';
		}
		return $parent_file;
	}

	public static function submenu_file( $submenu_file ) {
		global $current_screen;
		if ( $current_screen && self::TAXONOMY === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . Post_Types::PLAN;
		}
		return $submenu_file;
	}
}
