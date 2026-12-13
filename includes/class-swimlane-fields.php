<?php
/**
 * Where a swimlane is moderated: the product edit screen and the box on a record. Nowhere else.
 *
 * Product screen: main material, groups by term, the list of materials.
 * Record: product tags and the promoted page.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Swimlane_Fields {

	private const NONCE = 'fwpp_record_save';

	public static function boot(): void {
		add_action( Products::TAXONOMY . '_edit_form_fields', array( self::class, 'product_fields' ), 20 );
		add_action( Products::TAXONOMY . '_pre_edit_form', array( self::class, 'open_top' ) );
		add_action( Products::TAXONOMY . '_edit_form', array( self::class, 'open_bottom' ) );
		add_action( 'created_' . Products::TAXONOMY, array( self::class, 'save_product' ) );
		add_action( 'edited_' . Products::TAXONOMY, array( self::class, 'save_product' ) );
		add_action( 'add_meta_boxes', array( self::class, 'add_box' ) );
		add_action( 'save_post', array( self::class, 'save_record' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/** The product screens (list with the add form, edit) need the search pickers. */
	public static function enqueue( string $hook ): void {
		$screen = get_current_screen();
		if ( in_array( $hook, array( 'term.php', 'edit-tags.php' ), true ) && $screen && Products::TAXONOMY === $screen->taxonomy ) {
			Swimlanes_Screen::enqueue();
		}
	}

	/* ---------- Add form ---------- */

	/** Composition right in the "Add product" form; saved by save_product() like on the edit screen. */
	public static function add_fields(): void {
		echo '<input type="hidden" name="fwpp_sl_form" value="1">';
		$fields = array(
			array( 'fwpp_sl_course', 'course', false, __( 'Course', '4wp-planner' ), __( 'Title of the course…', '4wp-planner' ), __( 'Its modules are added automatically.', '4wp-planner' ) ),
			array( 'fwpp_sl_main', 'record', false, __( 'Main material', '4wp-planner' ), __( 'Course, page, plugin… (optional)', '4wp-planner' ), '' ),
			array( 'fwpp_sl_add', 'record', true, __( 'Pages, videos, articles', '4wp-planner' ), __( 'Start typing a title…', '4wp-planner' ), '' ),
			array( 'fwpp_sl_terms', 'term', true, __( 'Taxonomies', '4wp-planner' ), __( 'Video series, category, tag…', '4wp-planner' ), __( 'All records of these terms are included, new ones too. Terms with the same slug as this product are added automatically.', '4wp-planner' ) ),
		);
		foreach ( $fields as list( $name, $kind, $many, $label, $placeholder, $help ) ) {
			if ( 'course' === $kind && ! post_type_exists( 'lms_course' ) ) {
				continue;
			}
			$field_id = str_replace( '_', '-', $name );
			echo '<div class="form-field"><label for="' . esc_attr( $field_id ) . '">' . esc_html( $label ) . '</label>';
			self::picker( $name, $kind, array(), $many, $placeholder, $field_id );
			echo ( '' !== $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</div>';
		}
	}

	/* ---------- Product edit screen ---------- */

	public static function open_top( WP_Term $term ): void {
		self::open_button( $term, 'button button-primary' );
	}

	public static function open_bottom( WP_Term $term ): void {
		self::open_button( $term, 'button' );
	}

	/** In a new tab: the form may have unsaved changes. */
	private static function open_button( WP_Term $term, string $css ): void {
		echo '<p><a class="' . esc_attr( $css ) . '" href="' . esc_url( Swimlanes::url( $term->term_id ) ) . '" target="_blank">' . esc_html__( 'Open the swimlane', '4wp-planner' ) . '</a></p>';
	}

	/**
	 * Courses among the materials.
	 *
	 * @param int[] $ids Record ids.
	 * @return array<int, string> id => label
	 */
	private static function courses( array $ids ): array {
		$out = array();
		foreach ( $ids as $one ) {
			if ( 'lms_course' === get_post_type( $one ) ) {
				$out[ $one ] = Swimlanes::record_label( get_post( $one ) );
			}
		}
		return $out;
	}

	public static function product_fields( WP_Term $term ): void {
		$id     = $term->term_id;
		$config = Swimlanes::config( $id );
		$main   = $config['main'] ? get_post( $config['main'] ) : null;
		$rules  = array();
		foreach ( $config['terms'] as $rule ) {
			$one            = Swimlanes::term( $rule );
			$rules[ $rule ] = $one ? Swimlanes::term_label( $one ) : $rule;
		}

		$ids = Swimlanes::material_ids( $id );

		if ( post_type_exists( 'lms_course' ) ) {
			$courses = self::courses( $ids );
			echo '<tr class="form-field"><th scope="row"><label for="fwpp-sl-course">' . esc_html__( 'Course', '4wp-planner' ) . '</label></th><td>';
			self::picker( 'fwpp_sl_course', 'course', $courses, count( $courses ) > 1, __( 'Title of the course…', '4wp-planner' ), 'fwpp-sl-course' );
			foreach ( array_keys( $courses ) as $one ) {
				echo '<input type="hidden" name="fwpp_sl_course_shown[]" value="' . (int) $one . '">';
			}
			echo '<p class="description">' . esc_html__( 'Its modules are added automatically.', '4wp-planner' ) . '</p></td></tr>';
		}

		echo '<tr class="form-field"><th scope="row"><label for="fwpp-sl-main">' . esc_html__( 'Main material', '4wp-planner' ) . '</label></th><td><input type="hidden" name="fwpp_sl_form" value="1">';
		self::picker( 'fwpp_sl_main', 'record', $main ? array( $main->ID => Swimlanes::record_label( $main ) ) : array(), false, __( 'Course, page, plugin… (optional)', '4wp-planner' ), 'fwpp-sl-main' );
		echo '</td></tr><tr class="form-field"><th scope="row"><label for="fwpp-sl-terms">' . esc_html__( 'Groups by term', '4wp-planner' ) . '</label></th><td>';
		$auto = array_diff_key( Swimlanes::auto_terms( $id ), $rules );
		if ( $auto ) {
			/* translators: %s: product slug */
			echo '<p>' . esc_html( sprintf( __( 'Found automatically by the slug “%s”:', '4wp-planner' ), $term->slug ) ) . '</p><ul class="fwpp-sl-auto">';
			foreach ( $auto as $rule => $one ) {
				echo '<li><label><input type="checkbox" name="fwpp_sl_auto[]" value="' . esc_attr( $rule ) . '"' . checked( in_array( $rule, $config['skip'], true ), false, false ) . '> ' . esc_html( Swimlanes::term_label( $one ) ) . '</label><input type="hidden" name="fwpp_sl_auto_shown[]" value="' . esc_attr( $rule ) . '"></li>';
			}
			echo '</ul>';
		}
		self::picker( 'fwpp_sl_terms', 'term', $rules, true, __( 'Video series, category, tag…', '4wp-planner' ), 'fwpp-sl-terms' );
		echo '<p class="description">' . esc_html__( 'All records of these terms are included, new ones too.', '4wp-planner' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Materials', '4wp-planner' ) . '</th><td>';
		$tagged = Swimlanes::tagged( $id );
		$hidden = array_diff( $config['exclude'], $ids );
		$list   = array_merge( $ids, $hidden );
		usort(
			$list,
			static function ( int $a, int $b ) use ( $config ): int {
				$key = static fn( int $one ): array => array( $one !== $config['main'], (string) get_post_type( $one ), (int) get_post_field( 'menu_order', $one ), $one );
				return $key( $a ) <=> $key( $b );
			}
		);
		echo '<ul class="fwpp-sl-members">';
		foreach ( $list as $one ) {
			$post = get_post( $one );
			if ( ! $post ) {
				continue;
			}
			if ( in_array( $one, $hidden, true ) ) {
				$why = __( 'hidden', '4wp-planner' );
			} elseif ( $one === $config['main'] ) {
				$why = __( 'main material', '4wp-planner' );
			} elseif ( in_array( $one, $tagged, true ) ) {
				$why = __( 'product tag', '4wp-planner' );
			} else {
				$why = 'lms_module' === $post->post_type ? __( 'module of the course', '4wp-planner' ) : __( 'group by term', '4wp-planner' );
			}
			self::member( $post, $why, ! in_array( $one, $hidden, true ), $one === $config['main'] );
		}
		echo '</ul><p class="description">' . esc_html__( 'Clear a box to hide a material. It stays in this list and can be returned. The record itself is not deleted.', '4wp-planner' ) . '</p>';

		echo '<h4>' . esc_html__( 'Add materials', '4wp-planner' ) . '</h4>';
		self::picker( 'fwpp_sl_add', 'record', array(), true, __( 'Title of a course, video, article, page…', '4wp-planner' ), 'fwpp-sl-add' );
		$suggestions = Swimlanes::suggestions( $id );
		if ( $suggestions ) {
			echo '<h4>' . esc_html__( 'May belong here', '4wp-planner' ) . '</h4><ul class="fwpp-sl-members">';
			foreach ( $suggestions as $one => $reason ) {
				$post = get_post( $one );
				if ( $post ) {
					self::member( $post, $reason, false, false, 'fwpp_sl_add[]' );
				}
			}
			echo '</ul>';
		}
		echo '</td></tr>';
	}

	private static function member( WP_Post $post, string $why, bool $on, bool $fixed, string $name = 'fwpp_sl_on[]' ): void {
		echo '<li><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="' . (int) $post->ID . '"' . checked( $on, true, false ) . disabled( $fixed, true, false ) . '> ' . esc_html( Swimlanes::record_label( $post ) ) . '</label> <small>' . esc_html( $why ) . '</small>';
		if ( ! $fixed && 'fwpp_sl_on[]' === $name ) {
			echo '<input type="hidden" name="fwpp_sl_shown[]" value="' . (int) $post->ID . '">';
		}
		echo '</li>';
	}

	public static function save_product( int $id ): void {
		if ( empty( $_POST['fwpp_sl_form'] ) || ! isset( $_POST['fwpp_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['fwpp_product_nonce'] ) ), 'fwpp_product_save' ) || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		$list = static function ( string $key ): array {
			return isset( $_POST[ $key ] ) ? Swimlanes::ids( wp_unslash( $_POST[ $key ] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above, absint in ids().
		};
		$texts = static function ( string $key ): array {
			return isset( $_POST[ $key ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ $key ] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above.
		};
		$config = Swimlanes::config( $id );

		// Only the boxes that were on the form: a record tagged meanwhile elsewhere is left alone.
		$shown = $list( 'fwpp_sl_shown' );
		$on    = $list( 'fwpp_sl_on' );
		$main  = $list( 'fwpp_sl_main' )[0] ?? 0;

		// A course taken out of its field leaves the group, also when it was the main material.
		$was     = $list( 'fwpp_sl_course_shown' );
		$courses = $list( 'fwpp_sl_course' );
		$gone    = array_diff( $was, $courses );
		$main    = in_array( $main, $gone, true ) ? 0 : $main;

		// What was just added wins over its cleared box in the list of hidden ones.
		$add  = array_merge( $list( 'fwpp_sl_add' ), array_diff( $courses, $was ) );
		$hide = array_merge( array_diff( $shown, $on, $add ), $gone );

		$auto = $texts( 'fwpp_sl_auto_shown' );
		$skip = array_merge( array_diff( $config['skip'], $auto ), array_diff( $auto, $texts( 'fwpp_sl_auto' ) ) );

		Swimlanes::save( $id, $main, $texts( 'fwpp_sl_terms' ), array_merge( $add, array_intersect( $shown, $on, $config['exclude'] ) ), $hide, $skip );
	}

	/**
	 * Search field with chosen values as chips (assets/swimlanes.js).
	 *
	 * @param array<int|string, string> $chosen value => label.
	 */
	private static function picker( string $name, string $kind, array $chosen, bool $many, string $placeholder, string $field_id ): void {
		echo '<div class="fwpp-sl-picker" data-name="' . esc_attr( $name ) . '" data-kind="' . esc_attr( $kind ) . '" data-many="' . ( $many ? '1' : '0' ) . '"><div class="fwpp-sl-picked">';
		foreach ( $chosen as $value => $label ) {
			echo '<span class="fwpp-sl-pick">' . esc_html( $label ) . '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '"><button type="button" aria-label="' . esc_attr__( 'Remove', '4wp-planner' ) . '">×</button></span>';
		}
		echo '</div><input type="search" class="regular-text" id="' . esc_attr( $field_id ) . '" autocomplete="off" placeholder="' . esc_attr( $placeholder ) . '" aria-label="' . esc_attr( $placeholder ) . '"><ul class="fwpp-sl-results" hidden></ul></div>';
	}

	/* ---------- Box on a record ---------- */

	public static function add_box( string $post_type ): void {
		if ( in_array( $post_type, Swimlanes::record_types(), true ) ) {
			add_meta_box( 'fwpp-record', __( '4WP Planner', '4wp-planner' ), array( self::class, 'box' ), $post_type, 'side' );
		}
	}

	public static function box( WP_Post $post ): void {
		wp_nonce_field( self::NONCE, 'fwpp_record_nonce' );
		$can_tag = current_user_can( 'manage_categories' );
		$options = array();

		echo '<p><strong>' . esc_html__( 'Product tags', '4wp-planner' ) . '</strong></p>';
		foreach ( Swimlanes::all() as $term ) {
			$tagged = has_term( $term->term_id, Products::TAXONOMY, $post );
			$ids    = Swimlanes::material_ids( $term->term_id );
			$member = in_array( $post->ID, $ids, true );
			echo '<label style="display:block;margin:6px 0"><input type="checkbox" name="fwpp_record_products[]" value="' . (int) $term->term_id . '"' . checked( $tagged, true, false ) . disabled( $can_tag, false, false ) . '> ' . esc_html( $term->name ) . ( $member && ! $tagged ? ' <span class="description">(' . esc_html__( 'already there by course or series', '4wp-planner' ) . ')</span>' : '' ) . '</label>';
			if ( $member ) {
				foreach ( array_diff( $ids, array( $post->ID ) ) as $one ) {
					$options[ $one ] = Swimlanes::title( $one );
				}
			}
		}

		$promotes = Swimlanes::promotes( $post->ID );
		foreach ( $promotes as $one ) {
			$options[ $one ] = $options[ $one ] ?? Swimlanes::title( $one );
		}
		natcasesort( $options );

		echo '<p><label for="fwpp-promotes"><strong>' . esc_html__( 'Promoted page', '4wp-planner' ) . '</strong></label><br>';
		if ( ! $options ) {
			echo '<span class="description">' . esc_html__( 'Add a product tag and save: the materials of the product will be offered here.', '4wp-planner' ) . '</span></p>';
			return;
		}
		self::page_select( 'default', $options, $promotes['default'] ?? 0, __( '— None —', '4wp-planner' ), 'fwpp-promotes' );
		echo '<br><span class="description">' . esc_html__( 'The page this material leads to. Texts on platforms are not changed.', '4wp-planner' ) . '</span></p>';

		$platforms = array_intersect_key( Swimlanes::platforms(), Swimlanes::platform_states( $post->ID ) + $promotes );
		if ( $platforms ) {
			echo '<details' . ( count( $promotes ) > ( isset( $promotes['default'] ) ? 1 : 0 ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Another page per platform', '4wp-planner' ) . '</summary>';
			foreach ( $platforms as $key => $label ) {
				echo '<p><label>' . esc_html( $label ) . '<br>';
				self::page_select( $key, $options, $promotes[ $key ] ?? 0, __( 'Same as above', '4wp-planner' ) );
				echo '</label></p>';
			}
			echo '</details>';
		}
	}

	/**
	 * @param array<int, string> $options Record id => title.
	 */
	private static function page_select( string $key, array $options, int $current, string $none, string $field_id = '' ): void {
		echo '<select style="width:100%" name="fwpp_promotes[' . esc_attr( $key ) . ']"' . ( '' !== $field_id ? ' id="' . esc_attr( $field_id ) . '"' : '' ) . '><option value="0">' . esc_html( $none ) . '</option>';
		foreach ( $options as $id => $title ) {
			echo '<option value="' . (int) $id . '"' . selected( $id, $current, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select>';
	}

	public static function save_record( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['fwpp_record_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['fwpp_record_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		// Only the record of the form: saving it may save other records on the way.
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || absint( $_POST['post_ID'] ?? 0 ) !== $post_id || ! current_user_can( 'edit_post', $post_id ) || ! in_array( $post->post_type, Swimlanes::record_types(), true ) ) {
			return;
		}
		if ( current_user_can( 'manage_categories' ) ) {
			$products = isset( $_POST['fwpp_record_products'] ) ? Swimlanes::ids( wp_unslash( $_POST['fwpp_record_products'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint in ids().
			wp_set_object_terms( $post_id, array_values( array_filter( $products, static fn( int $id ): bool => null !== Swimlanes::get( $id ) ) ), Products::TAXONOMY );
		}
		if ( isset( $_POST['fwpp_promotes'] ) ) {
			Swimlanes::set_promotes( $post_id, array_map( 'absint', (array) wp_unslash( $_POST['fwpp_promotes'] ) ) );
		}
	}
}
