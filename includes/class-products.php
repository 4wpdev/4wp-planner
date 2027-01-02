<?php
/**
 * Products: taxonomy of things we run (products, courses, series, groups).
 *
 * Identity = term slug. Any public record that has a term with the same slug
 * in any of its taxonomies (tag, video-series, faq-category…) belongs to the product.
 * Exact match only. No match → 0.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Products {

	public const TAXONOMY   = 'fwpp_product';
	public const OPTION_TAG = 'fwpp_tag_post_types';

	private const NONCE     = 'fwpp_products_tags';
	private const META_TYPE = '_fwpp_type';

	/**
	 * Types of a term. Terms saved before types existed are products.
	 *
	 * @return array<string, string> key => label
	 */
	public static function types(): array {
		return array(
			'product' => __( 'Product (plugin)', '4wp-planner' ),
			'course'  => __( 'Course', '4wp-planner' ),
			'series'  => __( 'Series', '4wp-planner' ),
			'group'   => __( 'Group', '4wp-planner' ),
		);
	}

	public static function type( int $term_id ): string {
		$type = (string) get_term_meta( $term_id, self::META_TYPE, true );
		return isset( self::types()[ $type ] ) ? $type : 'product';
	}

	public static function set_type( int $term_id, string $type ): void {
		if ( isset( self::types()[ $type ] ) ) {
			update_term_meta( $term_id, self::META_TYPE, $type );
		}
	}

	private static function type_select( string $current ): string {
		$html = '<select name="fwpp_type" id="fwpp_type">';
		foreach ( self::types() as $key => $label ) {
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $key, $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function boot(): void {
		add_action( 'init', array( self::class, 'register' ), 11 );
		add_action( 'init', array( self::class, 'attach_tags' ), 20 );
		add_action( 'admin_init', array( self::class, 'save_tags_setting' ) );
		add_action( 'after-' . self::TAXONOMY . '-table', array( self::class, 'render_tags_setting' ) );
		add_action( self::TAXONOMY . '_add_form_fields', array( self::class, 'add_fields' ) );
		add_action( self::TAXONOMY . '_edit_form_fields', array( self::class, 'edit_fields' ) );
		add_action( 'created_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_action( 'edited_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_' . self::TAXONOMY . '_custom_column', array( self::class, 'column' ), 10, 3 );
		add_filter( 'get_terms_args', array( self::class, 'list_order' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_order' ) );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ) );
	}

	public static function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			Post_Types::ITEM,
			array(
				'labels'             => array(
					'name'          => __( 'Products', '4wp-planner' ),
					'singular_name' => __( 'Product', '4wp-planner' ),
					'add_new_item'  => __( 'Add product', '4wp-planner' ),
					'edit_item'     => __( 'Edit product', '4wp-planner' ),
					'search_items'  => __( 'Search products', '4wp-planner' ),
					'not_found'     => __( 'No products.', '4wp-planner' ),
				),
				'public'             => false,
				'show_ui'            => true,
				'show_in_menu'       => false,
				'show_in_nav_menus'  => false,
				'show_tagcloud'      => false,
				'show_in_rest'       => false,
				'hierarchical'       => false,
				'rewrite'            => false,
				'meta_box_cb'        => false,
				// Records get the tag in the planner box (Swimlane_Fields); free text would create stray products.
				'show_in_quick_edit' => false,
			)
		);
	}

	public static function url(): string {
		return admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . Post_Types::ITEM );
	}

	/* ---------- Classic tags for CPTs without them ---------- */

	/**
	 * @return string[]
	 */
	public static function tag_post_types(): array {
		$list = get_option( self::OPTION_TAG, array() );
		return is_array( $list ) ? array_values( array_filter( array_map( 'sanitize_key', $list ) ) ) : array();
	}

	public static function attach_tags(): void {
		foreach ( self::tag_post_types() as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				register_taxonomy_for_object_type( 'post_tag', $post_type );
			}
		}
	}

	public static function render_tags_setting(): void {
		$enabled = self::tag_post_types();
		echo '<details class="fwpp-sl-more"><summary>' . esc_html__( 'Tags for post types', '4wp-planner' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'One setting for the whole site, not for one product: turns on classic tags for post types that have none.', '4wp-planner' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( self::NONCE, 'fwpp_products_tags_nonce' );
		echo '<input type="hidden" name="fwpp_products_tags_submit" value="1">';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$native = is_object_in_taxonomy( $type->name, 'post_tag' ) && ! in_array( $type->name, $enabled, true );
			echo '<label style="display:block"><input type="checkbox" name="fwpp_tag_post_types[]" value="' . esc_attr( $type->name ) . '"' . checked( in_array( $type->name, $enabled, true ) || $native, true, false ) . disabled( $native, true, false ) . '> ' . esc_html( $type->labels->name ) . ' <code>' . esc_html( $type->name ) . '</code>' . ( $native ? ' — ' . esc_html__( 'has tags', '4wp-planner' ) : '' ) . '</label>';
		}
		submit_button( __( 'Save tag settings', '4wp-planner' ), 'secondary', 'submit', false );
		echo '</form></details>';
	}

	public static function save_tags_setting(): void {
		if ( empty( $_POST['fwpp_products_tags_submit'] ) ) {
			return;
		}
		if ( ! isset( $_POST['fwpp_products_tags_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['fwpp_products_tags_nonce'] ) ), self::NONCE ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$list = isset( $_POST['fwpp_tag_post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['fwpp_tag_post_types'] ) ) : array();
		update_option( self::OPTION_TAG, array_values( array_filter( $list, 'post_type_exists' ) ), false );
		wp_safe_redirect( self::url() );
		exit;
	}

	/* ---------- Term fields ---------- */

	/**
	 * @return array{page_url: string, page_id: int, wporg: string, github: string}
	 */
	public static function meta( int $term_id ): array {
		$url = (string) get_term_meta( $term_id, '_fwpp_page_url', true );
		return array(
			'page_url' => $url,
			'page_id'  => '' !== $url ? (int) url_to_postid( $url ) : 0,
			'wporg'    => (string) get_term_meta( $term_id, '_fwpp_wporg', true ),
			'github'   => (string) get_term_meta( $term_id, '_fwpp_github', true ),
		);
	}

	private static function fields(): array {
		return array(
			'fwpp_page_url' => array( __( 'Product page URL', '4wp-planner' ), 'https://example.com/product/…' ),
			'fwpp_wporg'    => array( __( 'WordPress.org slug', '4wp-planner' ), 'plugin-slug' ),
			'fwpp_github'   => array( __( 'GitHub repository URL', '4wp-planner' ), 'https://github.com/owner/repository' ),
		);
	}

	public static function add_fields(): void {
		wp_nonce_field( 'fwpp_product_save', 'fwpp_product_nonce' );
		echo '<div class="form-field"><label for="fwpp_type">' . esc_html__( 'Type', '4wp-planner' ) . '</label>' . self::type_select( 'product' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		Swimlane_Fields::add_fields();
		echo '<details class="fwpp-sl-more"><summary>' . esc_html__( 'Links: page, WordPress.org, GitHub', '4wp-planner' ) . '</summary>';
		foreach ( self::fields() as $name => $conf ) {
			echo '<div class="form-field"><label for="' . esc_attr( $name ) . '">' . esc_html( $conf[0] ) . '</label><input type="text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" placeholder="' . esc_attr( $conf[1] ) . '"></div>';
		}
		echo '</details>';
	}

	public static function edit_fields( \WP_Term $term ): void {
		wp_nonce_field( 'fwpp_product_save', 'fwpp_product_nonce' );
		$meta   = self::meta( $term->term_id );
		$values = array(
			'fwpp_page_url' => $meta['page_url'],
			'fwpp_wporg'    => $meta['wporg'],
			'fwpp_github'   => $meta['github'],
		);
		echo '<tr class="form-field"><th scope="row"><label for="fwpp_type">' . esc_html__( 'Type', '4wp-planner' ) . '</label></th><td>' . self::type_select( self::type( $term->term_id ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( self::fields() as $name => $conf ) {
			echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $conf[0] ) . '</label></th><td><input type="text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" value="' . esc_attr( $values[ $name ] ) . '" placeholder="' . esc_attr( $conf[1] ) . '"></td></tr>';
		}
	}

	public static function save( int $term_id ): void {
		if ( ! isset( $_POST['fwpp_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['fwpp_product_nonce'] ) ), 'fwpp_product_save' ) || ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in save_meta().
		self::save_meta(
			$term_id,
			array(
				'type'     => wp_unslash( (string) ( $_POST['fwpp_type'] ?? '' ) ),
				'page_url' => wp_unslash( (string) ( $_POST['fwpp_page_url'] ?? '' ) ),
				'wporg'    => wp_unslash( (string) ( $_POST['fwpp_wporg'] ?? '' ) ),
				'github'   => wp_unslash( (string) ( $_POST['fwpp_github'] ?? '' ) ),
			)
		);
		// phpcs:enable
	}

	/**
	 * @param array<string, mixed> $data type, page_url, wporg, github (unslashed).
	 */
	private static function save_meta( int $term_id, array $data ): void {
		self::set_type( $term_id, sanitize_key( (string) ( $data['type'] ?? '' ) ) );
		update_term_meta( $term_id, '_fwpp_page_url', esc_url_raw( (string) ( $data['page_url'] ?? '' ) ) );
		update_term_meta( $term_id, '_fwpp_wporg', sanitize_title( (string) ( $data['wporg'] ?? '' ) ) );
		update_term_meta( $term_id, '_fwpp_github', esc_url_raw( (string) ( $data['github'] ?? '' ) ) );
	}

	/**
	 * Create a product (REST, abilities). The capability is checked by the caller.
	 *
	 * @param array<string, mixed> $data name, slug, type, description, page_url, wporg, github (unslashed).
	 * @return array<string, mixed>|\WP_Error Row of all() with links to the swimlane and the edit screen.
	 */
	public static function create( array $data ) {
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		$slug = sanitize_title( (string) ( $data['slug'] ?? '' ) );
		$slug = '' !== $slug ? $slug : sanitize_title( $name );
		if ( '' === $name || '' === $slug ) {
			return new \WP_Error( 'fwpp_product_name', __( 'Product name is required.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		$type = sanitize_key( (string) ( $data['type'] ?? '' ) );
		if ( '' !== $type && ! isset( self::types()[ $type ] ) ) {
			return new \WP_Error( 'fwpp_product_type', __( 'Unknown product type.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		// The slug is the identity: never a second product as "slug-2".
		$same = get_term_by( 'slug', $slug, self::TAXONOMY );
		if ( $same instanceof \WP_Term ) {
			/* translators: 1: product name, 2: slug, 3: term id */
			return new \WP_Error( 'fwpp_product_exists', sprintf( __( 'Product “%1$s” with the slug %2$s already exists (id %3$d).', '4wp-planner' ), $same->name, $slug, $same->term_id ), array( 'status' => 409 ) );
		}

		$term = wp_insert_term(
			wp_slash( $name ),
			self::TAXONOMY,
			array(
				'slug'        => $slug,
				'description' => wp_slash( sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ) ),
			)
		);
		if ( is_wp_error( $term ) ) {
			$term->add_data( array( 'status' => 400 ) );
			return $term;
		}
		$id = (int) $term['term_id'];
		self::save_meta( $id, array( 'type' => '' !== $type ? $type : 'product' ) + $data );

		$row = current( wp_list_filter( self::all(), array( 'id' => $id ) ) );
		return array_merge(
			(array) $row,
			array(
				'swimlane_url' => Swimlanes::url( $id ),
				'edit_url'     => add_query_arg(
					array(
						'taxonomy'  => self::TAXONOMY,
						'tag_ID'    => $id,
						'post_type' => Post_Types::ITEM,
					),
					admin_url( 'term.php' )
				),
			)
		);
	}

	public static function columns( array $columns ): array {
		unset( $columns['posts'], $columns['description'] );
		$cb      = isset( $columns['cb'] ) ? array( 'cb' => $columns['cb'] ) : array();
		$columns = $cb + array( 'fwpp_sort' => '<span class="screen-reader-text">' . esc_html__( 'Order', '4wp-planner' ) . '</span>' ) + $columns;
		$columns['fwpp_type']      = __( 'Type', '4wp-planner' );
		$columns['fwpp_links']     = __( 'Links', '4wp-planner' );
		$columns['fwpp_materials'] = __( 'Linked records', '4wp-planner' );
		return $columns;
	}

	/**
	 * @param string $content Content.
	 * @param string $column  Column.
	 * @param int    $term_id Term id.
	 */
	public static function column( $content, $column, $term_id ): string {
		$term = get_term( (int) $term_id, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return (string) $content;
		}
		if ( 'fwpp_sort' === $column ) {
			if ( ! self::can_sort() ) {
				return '';
			}
			/* translators: %s: product name */
			return '<span class="fwpp-sort"><button type="button" aria-label="' . esc_attr( sprintf( __( 'Move %s: drag, or use the up and down arrow keys', '4wp-planner' ), $term->name ) ) . '"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button></span>';
		}
		if ( 'fwpp_type' === $column ) {
			return esc_html( self::types()[ self::type( $term->term_id ) ] );
		}
		if ( 'fwpp_links' === $column ) {
			$m     = self::meta( $term->term_id );
			$links = array();
			if ( $m['page_url'] ) {
				$links[] = '<a href="' . esc_url( $m['page_url'] ) . '" target="_blank">' . esc_html__( 'Page', '4wp-planner' ) . '</a>';
			}
			if ( $m['wporg'] ) {
				$links[] = '<a href="' . esc_url( 'https://wordpress.org/plugins/' . $m['wporg'] . '/' ) . '" target="_blank">WP.org</a>';
			}
			if ( $m['github'] ) {
				$links[] = '<a href="' . esc_url( $m['github'] ) . '" target="_blank">GitHub</a>';
			}
			return $links ? implode( ' · ', $links ) : '—';
		}
		if ( 'fwpp_materials' === $column ) {
			return '<a href="' . esc_url( Swimlanes::url( $term->term_id ) ) . '">' . count( self::records( $term ) ) . '</a>';
		}
		return (string) $content;
	}

	/* ---------- Order (same as the Swimlanes list) ---------- */

	/** The Products screen shows the dragged order, unless sorted by a column or searched. */
	private static function is_order_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'edit-tags' === $screen->base && self::TAXONOMY === $screen->taxonomy;
	}

	private static function can_sort(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return current_user_can( 'manage_categories' ) && empty( $_GET['orderby'] ) && empty( $_GET['s'] );
	}

	/**
	 * Term ids in the dragged order.
	 *
	 * @return int[]
	 */
	public static function ordered_ids(): array {
		return array_map( static fn( \WP_Term $term ): int => $term->term_id, Swimlanes::all() );
	}

	/**
	 * @param array    $args       get_terms() arguments.
	 * @param string[] $taxonomies Taxonomies.
	 */
	public static function list_order( $args, $taxonomies ) {
		static $busy = false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $busy || array( self::TAXONOMY ) !== array_values( (array) $taxonomies ) || ! empty( $args['include'] ) || ! empty( $_GET['orderby'] ) || ! is_admin() || ! self::is_order_screen() ) {
			return $args;
		}
		$busy = true;
		$ids  = self::ordered_ids();
		$busy = false;
		if ( $ids ) {
			$args['include'] = $ids;
			$args['orderby'] = 'include';
		}
		return $args;
	}

	public static function enqueue_order( string $hook ): void {
		if ( 'edit-tags.php' !== $hook || ! self::is_order_screen() || ! self::can_sort() ) {
			return;
		}
		foreach ( array( 'css' => 'assets/sort.css', 'js' => 'assets/products-order.js' ) as $ext => $file ) {
			$ver = FWPP_VERSION . '.' . filemtime( FWPP_PATH . $file );
			if ( 'css' === $ext ) {
				wp_enqueue_style( 'fwpp-sort', FWPP_URL . $file, array(), $ver );
			} else {
				wp_enqueue_script( 'fwpp-products-order', FWPP_URL . $file, array( 'jquery-ui-sortable', 'wp-a11y' ), $ver, true );
			}
		}
		wp_localize_script(
			'fwpp-products-order',
			'fwppProductsOrder',
			array(
				'url'     => esc_url_raw( rest_url( 'fwpp/v1/swimlanes/order' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'saved'   => __( 'Order saved', '4wp-planner' ),
				'unsaved' => __( 'The order was not saved', '4wp-planner' ),
			)
		);
	}

	/* ---------- Matching ---------- */

	/**
	 * Terms with exactly this slug in any public taxonomy (except Planner's own).
	 *
	 * @return \WP_Term[]
	 */
	public static function matching_terms( string $slug ): array {
		$taxonomies = array_diff(
			get_taxonomies( array( 'public' => true ) ),
			array( 'post_format', 'nav_menu', self::TAXONOMY, Metrics::TAXONOMY )
		);
		$terms = get_terms(
			array(
				'taxonomy'   => array_values( $taxonomies ),
				'slug'       => $slug,
				'hide_empty' => false,
			)
		);
		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Record ids linked to a product (any public post type).
	 *
	 * @return int[]
	 */
	public static function material_ids( string $slug ): array {
		static $cache = array();
		if ( isset( $cache[ $slug ] ) ) {
			return $cache[ $slug ];
		}
		$terms = self::matching_terms( $slug );
		if ( ! $terms ) {
			$cache[ $slug ] = array();
			return array();
		}
		$tax_query = array( 'relation' => 'OR' );
		foreach ( $terms as $term ) {
			$tax_query[] = array(
				'taxonomy' => $term->taxonomy,
				'field'    => 'term_id',
				'terms'    => (int) $term->term_id,
			);
		}
		$cache[ $slug ] = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				)
			)
		);
		return $cache[ $slug ];
	}

	/**
	 * Records of a term: its composition from the product edit screen, otherwise by slug.
	 *
	 * @return int[]
	 */
	public static function records( \WP_Term $term ): array {
		return Swimlanes::is_composed( $term->term_id ) ? Swimlanes::material_ids( $term->term_id ) : self::material_ids( $term->slug );
	}

	/* ---------- Data for REST ---------- */

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$place = array_flip( self::ordered_ids() );
		usort(
			$terms,
			static function ( \WP_Term $a, \WP_Term $b ) use ( $place ): int {
				return ( $place[ $a->term_id ] ?? PHP_INT_MAX ) <=> ( $place[ $b->term_id ] ?? PHP_INT_MAX );
			}
		);
		$out = array();
		foreach ( $terms as $term ) {
			$m     = self::meta( $term->term_id );
			$out[] = array(
				'id'        => (int) $term->term_id,
				'name'      => $term->name,
				'slug'      => $term->slug,
				'page_url'  => $m['page_url'],
				'wporg'     => $m['wporg'],
				'github'    => $m['github'],
				'linked'    => array_values(
					array_map(
						static function ( \WP_Term $t ): string {
							return $t->taxonomy;
						},
						self::matching_terms( $term->slug )
					)
				),
				'type'      => self::type( $term->term_id ),
				'materials' => count( self::records( $term ) ),
			);
		}
		return $out;
	}

	/**
	 * Analytics of a product for a period.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function report( int $term_id, string $start, string $end ): ?array {
		$term = get_term( $term_id, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$ids       = self::records( $term );
		$materials = Series_Stats::materials( $ids, $start, $end );

		$by_type = array();
		$social  = array(
			'published' => 0,
			'scheduled' => 0,
			'waiting'   => 0,
			'failed'    => 0,
		);
		foreach ( $materials as $m ) {
			$type = (string) $m['type'];
			if ( ! isset( $by_type[ $type ] ) ) {
				$obj              = get_post_type_object( $type );
				$by_type[ $type ] = array(
					'label'     => $obj ? $obj->labels->name : $type,
					'published' => 0,
					'updated'   => 0,
					'scheduled' => 0,
				);
			}
			if ( isset( $by_type[ $type ][ $m['action'] ] ) ) {
				++$by_type[ $type ][ $m['action'] ];
			}
			foreach ( $m['social'] as $event ) {
				if ( isset( $social[ $event['status'] ] ) ) {
					++$social[ $event['status'] ];
				}
			}
		}

		$items = get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => self::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
			)
		);
		$tasks = array();
		foreach ( $items as $item ) {
			$f = Item_Meta::format_item( $item );
			// Period tasks plus upcoming ones (next 14 days) so planned releases are visible.
			$until = max( $end, wp_date( 'Y-m-d', strtotime( '+14 days' ) ) );
			if ( '' === $f['due_date'] || ( $f['due_date'] >= $start && $f['due_date'] <= $until ) ) {
				$tasks[] = array(
					'id'         => $f['id'],
					'title'      => $f['title'],
					'type_label' => $f['type_label'],
					'status'     => $f['status'],
					'due_date'   => $f['due_date'],
				);
			}
		}

		return array(
			'product'   => array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
				'slug' => $term->slug,
			),
			'start'     => $start,
			'end'       => $end,
			'total'     => count( $ids ),
			'by_type'   => $by_type,
			'social'    => $social,
			'materials' => $materials,
			'tasks'     => $tasks,
		);
	}

	public static function parent_file( $parent_file ) {
		global $current_screen;
		return ( $current_screen && self::TAXONOMY === $current_screen->taxonomy ) ? 'fwpp-planner' : $parent_file;
	}

	public static function submenu_file( $submenu_file ) {
		global $current_screen;
		return ( $current_screen && self::TAXONOMY === $current_screen->taxonomy ) ? 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . Post_Types::ITEM : $submenu_file;
	}
}
