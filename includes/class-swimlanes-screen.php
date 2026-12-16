<?php
/**
 * Swimlanes screens: list and one swimlane. View only: materials are moderated on the product (Swimlane_Fields).
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Swimlanes_Screen {

	public static function enqueue(): void {
		foreach ( array( 'css', 'js' ) as $ext ) {
			$file = 'assets/swimlanes.' . $ext;
			$ver  = FWPP_VERSION . '.' . filemtime( FWPP_PATH . $file );
			if ( 'css' === $ext ) {
				wp_enqueue_style( 'fwpp-swimlanes', FWPP_URL . $file, array(), $ver );
			} else {
				wp_enqueue_script( 'fwpp-swimlanes', FWPP_URL . $file, array( 'jquery-ui-sortable', 'wp-a11y' ), $ver, true );
			}
		}
		wp_localize_script(
			'fwpp-swimlanes',
			'fwppSwimlanes',
			array(
				'search'  => esc_url_raw( rest_url( 'fwpp/v1/swimlanes/search' ) ),
				'order'   => esc_url_raw( rest_url( 'fwpp/v1/swimlanes/order' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'saved'   => __( 'Order saved', '4wp-planner' ),
				'unsaved' => __( 'The order was not saved', '4wp-planner' ),
				'send'    => esc_url_raw( rest_url( 'forwp-seo/v1/index-submit' ) ),
				'check'   => esc_url_raw( rest_url( 'forwp-seo/v1/gsc/post-index' ) ),
				'index'   => array(
					'good'      => __( 'Indexed', '4wp-planner' ),
					'failed'    => __( 'Not indexed', '4wp-planner' ),
					'scheduled' => __( 'Not checked', '4wp-planner' ),
				),
				'noCheck' => __( 'Not checked: no answer from the site', '4wp-planner' ),
				'failed'  => __( 'Not sent: no answer from the site', '4wp-planner' ),
				'engines' => array(
					'google'   => 'Google',
					'bing'     => 'Bing',
					'indexnow' => 'IndexNow',
				),
				'nothing' => __( 'Nothing found', '4wp-planner' ),
				'added'   => __( 'Already added', '4wp-planner' ),
				'error'   => __( 'Search failed', '4wp-planner' ),
				'remove'  => __( 'Remove', '4wp-planner' ),
				'open'    => __( 'Open publication', '4wp-planner' ),
				'pin'     => __( 'Click to pin', '4wp-planner' ),
				'close'   => __( 'Close', '4wp-planner' ),
			)
		);
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$id = isset( $_GET['swimlane'] ) ? absint( $_GET['swimlane'] ) : 0;
		// phpcs:enable
		$term = $id ? Swimlanes::get( $id ) : null;

		echo '<div class="wrap fwpp-wrap fwpp-sl">';
		if ( $term ) {
			self::single( $term );
		} else {
			if ( $id ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This swimlane does not exist.', '4wp-planner' ) . '</p></div>';
			}
			self::index();
		}
		echo '</div>';
	}

	/* ---------- List ---------- */

	private static function index(): void {
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Swimlanes', '4wp-planner' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( Products::url() ) . '">' . esc_html__( 'Add swimlane', '4wp-planner' ) . '</a><hr class="wp-header-end">';
		echo '<p class="description">' . esc_html__( 'A group of materials on one topic: a course, a plugin, a service. The site is the source, platforms and SEO follow it.', '4wp-planner' ) . '</p>';

		$all = Swimlanes::all();
		if ( ! $all ) {
			echo '<div class="fwpp-panel"><p>' . esc_html__( 'No swimlanes yet.', '4wp-planner' ) . '</p></div>';
			return;
		}

		$filter = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( (string) $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$types  = Products::types();
		$filter = isset( $types[ $filter ] ) ? $filter : '';
		$counts = array_count_values( array_map( static fn( WP_Term $one ): string => Products::type( $one->term_id ), $all ) );
		$views  = array( '<a href="' . esc_url( Swimlanes::url() ) . '"' . ( '' === $filter ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html__( 'All', '4wp-planner' ) . ' <span class="count">(' . count( $all ) . ')</span></a>' );
		foreach ( $types as $key => $label ) {
			if ( ! empty( $counts[ $key ] ) ) {
				$views[] = '<a href="' . esc_url( add_query_arg( 'type', $key, Swimlanes::url() ) ) . '"' . ( $key === $filter ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . (int) $counts[ $key ] . ')</span></a>';
			}
		}
		echo '<ul class="subsubsub"><li>' . implode( ' | </li><li>', $views ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		if ( '' !== $filter ) {
			$all = array_filter( $all, static fn( WP_Term $one ): bool => Products::type( $one->term_id ) === $filter );
		}

		$labels = Swimlanes::platforms();
		$icons  = Gaps::icons( array_keys( $labels ) );

		$can_sort = current_user_can( 'manage_categories' ) && count( $all ) > 1;

		echo '<table class="wp-list-table widefat striped fwpp-sl-list"><thead><tr>' . ( $can_sort ? '<th scope="col" class="fwpp-sl-sort"><span class="screen-reader-text">' . esc_html__( 'Order', '4wp-planner' ) . '</span></th>' : '' );
		foreach ( array( __( 'Swimlane', '4wp-planner' ), __( 'Type', '4wp-planner' ), __( 'On the site', '4wp-planner' ), __( 'Platforms: published / planned', '4wp-planner' ), __( 'Waiting for you', '4wp-planner' ), __( 'Indexed', '4wp-planner' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $all as $term ) {
			$materials = Swimlanes::materials( $term->term_id );
			$waiting   = 0;
			$indexed   = 0;
			$records   = array();
			foreach ( $materials as $m ) {
				$waiting            += count( array_filter( $m['platforms'], static fn( array $s ): bool => 'waiting' === $s['state'] ) );
				$indexed            += true === $m['seo']['indexed'] ? 1 : 0;
				$records[ $m['type'] ] = array( $m['label'], $m['plural'], ( $records[ $m['type'] ][2] ?? 0 ) + 1 );
			}

			echo '<tr data-id="' . (int) $term->term_id . '">';
			if ( $can_sort ) {
				/* translators: %s: swimlane name */
				echo '<td class="fwpp-sl-sort"><button type="button" aria-label="' . esc_attr( sprintf( __( 'Move %s: drag, or use the up and down arrow keys', '4wp-planner' ), $term->name ) ) . '"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button></td>';
			}
			echo '<td><a class="row-title" href="' . esc_url( Swimlanes::url( $term->term_id ) ) . '">' . esc_html( $term->name ) . '</a>';
			if ( '' !== $term->description ) {
				echo '<br><span class="description">' . esc_html( $term->description ) . '</span>';
			}
			echo '</td><td>' . esc_html( $types[ Products::type( $term->term_id ) ] ) . '</td><td>';
			$parts = array();
			foreach ( $records as $type ) {
				$parts[] = $type[2] . ' ' . ( 1 === $type[2] ? $type[0] : $type[1] );
			}
			echo $parts ? esc_html( implode( ' · ', $parts ) ) : '—';
			echo '</td><td><div class="fwpp-sl-chips">';
			foreach ( Swimlanes::coverage( $materials ) as $key => $c ) {
				$tone = $c['published'] === $c['total'] ? 'full' : ( $c['published'] ? 'part' : 'none' );
				echo '<span class="fwpp-sl-chip is-' . esc_attr( $tone ) . '" title="' . esc_attr( $labels[ $key ] ) . '"><span class="fwpp-gaps__icon">' . ( $icons[ $key ] ?? '' ) . '</span>' . (int) $c['published'] . '/' . (int) $c['total'] . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon markup of 4WP Social.
			}
			echo '</div></td><td>' . ( $waiting ? '<strong>' . (int) $waiting . '</strong>' : '—' ) . '</td><td>' . ( Swimlane_Seo::available() ? (int) $indexed . ' / ' . count( $materials ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/* ---------- One swimlane ---------- */

	private static function single( WP_Term $term ): void {
		$materials = Swimlanes::materials( $term->term_id );
		$can_edit  = current_user_can( 'manage_categories' );

		echo '<p class="fwpp-sl-back"><a href="' . esc_url( Swimlanes::url() ) . '">← ' . esc_html__( 'All swimlanes', '4wp-planner' ) . '</a></p>';
		echo '<h1 class="wp-heading-inline">' . esc_html( $term->name ) . '</h1> ';
		if ( $can_edit ) {
			echo '<a class="page-title-action" href="' . esc_url( (string) get_edit_term_link( $term, Products::TAXONOMY, Post_Types::ITEM ) ) . '">' . esc_html__( 'Edit product', '4wp-planner' ) . '</a>';
		}
		echo '<hr class="wp-header-end">';
		if ( '' !== $term->description ) {
			echo '<p class="description">' . esc_html( $term->description ) . '</p>';
		}
		if ( ! Swimlanes::platforms() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( '4WP Social is not active: platforms are not shown.', '4wp-planner' ) . '</p></div>';
		}
		if ( ! Swimlane_Seo::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( '4WP SEO Helper is not active: SEO data is not shown.', '4wp-planner' ) . '</p></div>';
		}

		if ( $materials ) {
			self::board( $materials );
		} else {
			echo '<div class="fwpp-panel"><p>' . esc_html__( 'No materials yet. Add them on the product edit screen.', '4wp-planner' ) . '</p></div>';
		}
		if ( $materials ) {
			echo '<div class="fwpp-grid-2 fwpp-sl-seo">';
			self::keywords( $materials );
			self::history( $materials );
			echo '</div>';
		}
	}

	/**
	 * The board: time goes down, the site is the first lane, platforms follow it. Details are in tooltips.
	 *
	 * @param array<int, array<string, mixed>> $materials Materials.
	 */
	private static function board( array $materials ): void {
		$coverage = Swimlanes::coverage( $materials );
		$labels   = array_intersect_key( Swimlanes::platforms(), $coverage );
		$icons    = Gaps::icons( array_keys( $coverage ) );
		$types    = Gaps::type_icons( array_unique( array_column( $materials, 'type' ) ) );
		$seo      = Swimlane_Seo::available();
		$keys     = array_keys( $labels );

		self::summary( $materials, $coverage );

		echo '<div class="fwpp-sl-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Swimlane', '4wp-planner' ) . '"><table class="fwpp-sl-board"><thead><tr><td class="fwpp-sl-date"></td><th scope="col" class="fwpp-sl-source">' . esc_html__( 'Source: site', '4wp-planner' ) . '</th>';
		foreach ( $labels as $key => $label ) {
			echo '<th scope="col"><span class="fwpp-gaps__icon">' . ( $icons[ $key ] ?? '' ) . '</span>' . esc_html( $label ) . '<small>' . (int) $coverage[ $key ]['published'] . '/' . (int) $coverage[ $key ]['total'] . '</small></th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icon markup of 4WP Social.
		}
		if ( $seo ) {
			echo '<th scope="col" class="is-seo">' . esc_html__( 'Google index', '4wp-planner' ) . '</th><th scope="col" class="is-seo">' . esc_html__( 'Page position', '4wp-planner' ) . '</th><th scope="col" class="fwpp-sl-words">' . esc_html__( 'Focus keyword', '4wp-planner' ) . '<small>' . esc_html__( 'position', '4wp-planner' ) . '</small></th>';
		}
		echo '</tr></thead><tbody>';

		$rows  = Swimlanes::timeline( $materials );
		$leads = array();
		foreach ( $rows as $row ) {
			foreach ( $row['cells'] as $key => $cell ) {
				$to = self::target( $row['material'], (string) $key );
				if ( $to && 'published' === $cell['state'] ) {
					$leads[ $to ] = ( $leads[ $to ] ?? 0 ) + 1;
				}
			}
		}

		$day = null;
		foreach ( $rows as $row ) {
			$m      = $row['material'];
			$icon   = 'lms_module' === $m['type'] ? 'dashicons-list-view' : $types[ $m['type'] ]['icon'];
			$class  = ( $row['date'] !== $day ? 'is-day ' : '' ) . ( $row['origin'] ? 'is-origin' : 'is-later' );

			echo '<tr class="' . esc_attr( $class ) . '" data-material="' . esc_attr( (string) $m['id'] ) . '"><th scope="row" class="fwpp-sl-date">' . ( $row['date'] !== $day ? esc_html( '' !== $row['date'] ? self::short_date( $row['date'] ) : __( 'No date', '4wp-planner' ) ) : '<span class="screen-reader-text">' . esc_html( self::date( $row['date'] ) ) . '</span>' ) . '</th>';
			$day = $row['date'];

			echo '<td class="fwpp-sl-source"><div><i class="fwpp-sl-dot is-' . ( $row['origin'] ? 'site' : 'echo' ) . '"></i><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
			echo '<a href="' . esc_url( $m['url'] ) . '" target="_blank" rel="noopener" data-card="' . (int) $m['id'] . '"><b>' . esc_html( $row['origin'] ? $m['label'] : __( 'Repost', '4wp-planner' ) ) . '</b> ' . esc_html( $m['title'] ) . '</a>';
			if ( $row['origin'] && '' !== $m['edit'] ) {
				echo '<span class="fwpp-sl-tools"><a href="' . esc_url( $m['url'] ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr__( 'View material', '4wp-planner' ) . '" title="' . esc_attr__( 'View material', '4wp-planner' ) . '"><span class="dashicons dashicons-visibility"></span></a><a href="' . esc_url( $m['edit'] ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr__( 'Edit material', '4wp-planner' ) . '" title="' . esc_attr__( 'Edit material', '4wp-planner' ) . '"><span class="dashicons dashicons-edit"></span></a>' . self::send_button( $m ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in send_button().
			}
			if ( $row['origin'] && isset( $leads[ $m['id'] ] ) ) {
				/* translators: %d: number of publications */
				$lead = sprintf( _n( '%d publication leads here', '%d publications lead here', $leads[ $m['id'] ], '4wp-planner' ), $leads[ $m['id'] ] );
				echo '<span class="fwpp-sl-in" tabindex="0" role="button" data-tip="' . esc_attr( $lead ) . '" aria-label="' . esc_attr( $lead ) . '">← ' . (int) $leads[ $m['id'] ] . '</span>';
			}
			echo '</div></td>';

			// The line from the source goes to the last platform reached on this day.
			$reach = -1;
			foreach ( $keys as $i => $key ) {
				if ( $row['origin'] && 'published' === ( $row['cells'][ $key ]['state'] ?? '' ) ) {
					$reach = $i;
				}
			}
			foreach ( $keys as $i => $key ) {
				echo '<td class="fwpp-sl-lane' . ( $i < $reach ? ' is-line' : ( $i === $reach ? ' is-line is-end' : '' ) ) . '">' . ( isset( $row['cells'][ $key ] ) ? self::dot( $row['cells'][ $key ], $labels[ $key ], $m['date'], self::target( $m, $key ) ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in dot().
			}
			if ( $seo ) {
				echo '<td class="fwpp-sl-lane is-seo">' . ( $row['origin'] ? self::index_dot( $m['seo'], (int) $m['id'] ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td class="is-seo fwpp-sl-position">' . ( $row['origin'] ? self::position( $m['seo'] ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td class="fwpp-sl-words">' . ( $row['origin'] ? self::words( $m ) : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		echo '<div class="fwpp-sl-cards" hidden>';
		foreach ( $materials as $m ) {
			self::card( $m );
		}
		echo '</div>';
		self::legend( $seo );
	}

	private static function legend( bool $seo ): void {
		echo '<div class="fwpp-sl-legend"><section><h2>' . esc_html__( 'Publications', '4wp-planner' ) . '</h2><ul>';
		$rows = array();
		foreach ( self::states() as $state => $label ) {
			$rows[] = array( '<i class="fwpp-sl-dot is-' . esc_attr( $state ) . '"></i>', $label, '' );
		}
		$rows[] = array( '<i class="fwpp-sl-dot is-echo"></i>', __( 'Repost', '4wp-planner' ), __( 'Reached a platform on another day than the site.', '4wp-planner' ) );
		$rows[] = array( '<span class="fwpp-sl-in">← 3</span>', __( 'Promoted page', '4wp-planner' ), __( 'So many publications lead to this page.', '4wp-planner' ) );
		self::legend_rows( $rows );
		echo '</ul></section>';

		if ( $seo ) {
			echo '<section class="is-google"><h2>' . esc_html__( 'Google', '4wp-planner' ) . '</h2><ul>';
			self::legend_rows(
				array(
					array( '<i class="fwpp-sl-dot is-good"></i>', __( 'Indexed', '4wp-planner' ), __( 'The page is in Google and can be found.', '4wp-planner' ) ),
					array( '<i class="fwpp-sl-dot is-failed"></i>', __( 'Not indexed', '4wp-planner' ), __( 'Google has not seen the page or has not added it. The reason is in the card.', '4wp-planner' ) ),
					array( '<i class="fwpp-sl-dot is-scheduled"></i>', __( 'Not checked', '4wp-planner' ), __( 'No answer from Search Console yet.', '4wp-planner' ) ),
					array( '<b>1.6</b>', __( 'Page position', '4wp-planner' ), __( 'Average place of the page for all its queries. 1–10 is the first page of Google.', '4wp-planner' ) ),
					array( '<b>12</b>', __( 'Focus keyword position', '4wp-planner' ), __( 'Place for this very phrase: from Positions or Search Console.', '4wp-planner' ) ),
					array( '<b>—</b>', __( 'No data for the phrase', '4wp-planner' ), __( 'It is not tracked in Positions, and Google has not shown the page for it.', '4wp-planner' ) ),
				)
			);
			echo '</ul></section>';
		}
		echo '</div><p class="description">' . esc_html__( 'TODO: agents from the server logs, backlinks', '4wp-planner' ) . '</p>';
	}

	/**
	 * @param array<int, array{0: string, 1: string, 2: string}> $rows Sign (HTML), name, meaning.
	 */
	private static function legend_rows( array $rows ): void {
		foreach ( $rows as $row ) {
			echo '<li><span class="fwpp-sl-sign">' . $row[0] . '</span><span><strong>' . esc_html( $row[1] ) . '</strong>' . ( '' !== $row[2] ? ' ' . esc_html( $row[2] ) : '' ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static signs.
		}
	}

	/**
	 * @return array<string, string>
	 */
	private static function states(): array {
		return array(
			'published' => __( 'Published', '4wp-planner' ),
			'scheduled' => __( 'Planned', '4wp-planner' ),
			'waiting'   => __( 'Waiting for you', '4wp-planner' ),
			'failed'    => __( 'Failed', '4wp-planner' ),
		);
	}

	/**
	 * @param array<int, array<string, mixed>>                 $materials Materials.
	 * @param array<string, array{published: int, total: int}> $coverage  Coverage.
	 */
	private static function summary( array $materials, array $coverage ): void {
		$waiting  = 0;
		$indexed  = 0;
		$enrolled = null;
		$views    = null;
		foreach ( $materials as $m ) {
			$waiting += count( array_filter( $m['platforms'], static fn( array $s ): bool => 'waiting' === $s['state'] ) );
			$indexed += true === $m['seo']['indexed'] ? 1 : 0;
			$enrolled = null === $m['seo']['enrolled'] ? $enrolled : (int) $enrolled + $m['seo']['enrolled'];
			$views    = null === $m['seo']['views'] ? $views : (int) $views + $m['seo']['views'];
		}
		$items = array(
			array( count( $materials ), __( 'materials', '4wp-planner' ) ),
			array( array_sum( array_column( $coverage, 'published' ) ) . '/' . array_sum( array_column( $coverage, 'total' ) ), __( 'on platforms', '4wp-planner' ) ),
			array( $waiting, __( 'waiting for you', '4wp-planner' ) ),
		);
		if ( Swimlane_Seo::available() ) {
			$items[] = array( $indexed . '/' . count( $materials ), __( 'indexed', '4wp-planner' ) );
		}
		if ( null !== $views ) {
			$items[] = array( $views, __( 'views', '4wp-planner' ) );
		}
		if ( null !== $enrolled ) {
			$items[] = array( $enrolled, __( 'enrolled', '4wp-planner' ) );
		}
		echo '<p class="fwpp-sl-summary">';
		foreach ( $items as $item ) {
			echo '<span><strong>' . esc_html( (string) $item[0] ) . '</strong> ' . esc_html( $item[1] ) . '</span>';
		}
		echo '</p>';
	}

	/**
	 * The page a publication on a platform leads to.
	 *
	 * @param array<string, mixed> $m Material.
	 */
	private static function target( array $m, string $platform ): int {
		return $m['promotes'][ $platform ] ?? $m['promotes']['default'] ?? 0;
	}

	/**
	 * One platform state: a dot, details in the tooltip.
	 *
	 * @param array<string, mixed> $s         State.
	 * @param string               $platform  Platform name.
	 * @param string               $site_date Day on the site.
	 * @param int                  $target    Promoted page.
	 */
	private static function dot( array $s, string $platform, string $site_date, int $target ): string {
		if ( 'moved' === $s['state'] ) {
			return '<span class="fwpp-sl-moved">' . esc_html( self::short_date( $s['date'] ) ) . '</span>';
		}
		$tip = $platform . "\n" . ( self::states()[ $s['state'] ] ?? $s['state'] ) . ( '' !== $s['date'] ? ' · ' . self::date( $s['date'] ) : ' · ' . __( 'no date', '4wp-planner' ) );
		if ( 'published' === $s['state'] && '' !== $site_date && $s['date'] > $site_date ) {
			$days = (int) round( ( strtotime( $s['date'] ) - strtotime( $site_date ) ) / DAY_IN_SECONDS );
			/* translators: %d: number of days */
			$tip .= "\n" . sprintf( _n( '%d day after the site', '%d days after the site', $days, '4wp-planner' ), $days );
		}
		$promotes = '';
		if ( $target ) {
			/* translators: %s: page title */
			$tip     .= "\n" . sprintf( __( 'Leads to: %s', '4wp-planner' ), Swimlanes::title( $target ) );
			$promotes = 'published' === $s['state'] ? ' data-promotes="' . $target . '"' : '';
		}
		return 'published' === $s['state'] && '' !== $s['url']
			? '<a class="fwpp-sl-dot is-published"' . $promotes . ' href="' . esc_url( $s['url'] ) . '" target="_blank" rel="noopener" data-tip="' . esc_attr( $tip ) . '" aria-label="' . esc_attr( $tip ) . '"></a>'
			: self::plain_dot( $s['state'], $tip, $promotes );
	}

	/**
	 * @param string $attr Escaped attributes.
	 */
	private static function plain_dot( string $state, string $tip, string $attr = '' ): string {
		return '<span class="fwpp-sl-dot is-' . esc_attr( $state ) . '"' . $attr . ' tabindex="0" role="button" data-tip="' . esc_attr( $tip ) . '" aria-label="' . esc_attr( $tip ) . '"></span>';
	}

	/**
	 * @param array<string, mixed> $seo SEO state.
	 */
	private static function index_text( array $seo ): string {
		$none  = __( 'no data', '4wp-planner' );
		$label = null === $seo['indexed'] ? __( 'Index not checked', '4wp-planner' ) : ( $seo['indexed'] ? __( 'Indexed', '4wp-planner' ) : __( 'Not indexed', '4wp-planner' ) );
		return $label . ( $seo['indexed'] || '' === $seo['coverage'] ? '' : ': ' . $seo['coverage'] )
			/* translators: %s: date */
			. "\n" . sprintf( __( 'Sent to index: %s', '4wp-planner' ), '' !== $seo['sent'] ? self::date( $seo['sent'] ) : $none )
			/* translators: %s: date */
			. "\n" . sprintf( __( 'Google crawled: %s', '4wp-planner' ), '' !== $seo['crawled'] ? self::date( $seo['crawled'] ) : $none );
	}

	/**
	 * @param array<string, mixed> $seo SEO state.
	 */
	private static function index_dot( array $seo, int $id ): string {
		return self::plain_dot( null === $seo['indexed'] ? 'scheduled' : ( $seo['indexed'] ? 'good' : 'failed' ), self::index_text( $seo ), ' data-index-dot="' . $id . '"' );
	}

	/**
	 * @param array<string, mixed> $seo SEO state.
	 */
	private static function position( array $seo ): string {
		if ( null === $seo['position'] ) {
			return '<span class="fwpp-sl-none">—</span>';
		}
		/* translators: %s: average position */
		$tip = sprintf( __( 'Page position: %s', '4wp-planner' ), self::number( $seo['position'] ) ) . "\n" . __( 'Average for all queries', '4wp-planner' ) . "\n" . self::traffic( $seo );
		if ( null !== $seo['position_was'] ) {
			/* translators: %s: average position */
			$tip .= "\n" . sprintf( __( 'Before: %s', '4wp-planner' ), self::number( $seo['position_was'] ) );
		}
		return '<span tabindex="0" role="button" data-tip="' . esc_attr( $tip ) . '">' . esc_html( self::number( $seo['position'] ) ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $seo SEO state.
	 */
	private static function traffic( array $seo ): string {
		/* translators: 1: clicks, 2: impressions */
		return sprintf( __( '%1$d clicks · %2$d shows', '4wp-planner' ), $seo['clicks'], $seo['impressions'] );
	}

	private static function number( float $value ): string {
		$value = round( $value, 1 );
		return number_format_i18n( $value, floor( $value ) === $value ? 0 : 1 );
	}

	/**
	 * Place for a phrase.
	 *
	 * @param array<string, mixed> $word Keyword.
	 */
	private static function place( array $word ): string {
		if ( 'found' === $word['state'] ) {
			return '<b>' . esc_html( self::number( $word['now'] ) ) . '</b>' . self::change( $word['now'], $word['was'] );
		}
		return '<span class="fwpp-sl-none">' . ( 'absent' === $word['state'] ? esc_html__( 'not found', '4wp-planner' ) : '—' ) . '</span>';
	}

	/**
	 * Focus keyword of a material on the board: the one with the best place, otherwise the main one. All are in the card.
	 *
	 * @param array<string, mixed> $m Material.
	 */
	private static function words( array $m ): string {
		if ( ! $m['keywords'] ) {
			return '<span class="fwpp-sl-none">' . esc_html__( 'not set', '4wp-planner' ) . '</span>';
		}
		$word = $m['keywords'][0];
		foreach ( $m['keywords'] as $one ) {
			if ( 'found' === $one['state'] && ( 'found' !== $word['state'] || $one['now'] < $word['now'] ) ) {
				$word = $one;
			}
		}
		$more = count( $m['keywords'] ) - 1;
		return '<div tabindex="0" role="button" data-card="' . (int) $m['id'] . '"><span>' . esc_html( $word['phrase'] ) . '</span>' . ( $more ? '<small>+' . $more . '</small>' : '' ) . '<em>' . self::place( $word ) . '</em></div>';
	}

	/**
	 * Card of a material: the same rows and the same size for every one. Shown by swimlanes.js.
	 *
	 * @param array<string, mixed> $m Material.
	 */
	private static function card( array $m ): void {
		$seo  = $m['seo'];
		$none = '—';
		$rows = array(
			array( __( 'On the site', '4wp-planner' ), trim( ( 'publish' === $m['status'] ? '' : self::status_label( $m['status'] ) . ' ' ) . self::date( $m['date'] ) ) ),
			array( __( 'Leads to', '4wp-planner' ), isset( $m['promotes']['default'] ) ? Swimlanes::title( $m['promotes']['default'] ) : '' ),
			'index'   => array( __( 'Google index', '4wp-planner' ), null === $seo['indexed'] ? __( 'Not checked', '4wp-planner' ) : ( $seo['indexed'] ? __( 'Indexed', '4wp-planner' ) : __( 'Not indexed', '4wp-planner' ) . ( '' !== $seo['coverage'] ? ': ' . $seo['coverage'] : '' ) ) ),
			array( __( 'Sent to index', '4wp-planner' ), self::date( $seo['sent'] ) ),
			'crawled' => array( __( 'Google crawled', '4wp-planner' ), self::date( $seo['crawled'] ) ),
			array( __( 'Page position', '4wp-planner' ), null === $seo['position'] ? '' : self::number( $seo['position'] ) . ' · ' . self::traffic( $seo ) ),
			array( __( 'Views', '4wp-planner' ), null === $seo['views'] ? '' : (string) $seo['views'] ),
			array( __( 'Enrolled', '4wp-planner' ), null === $seo['enrolled'] ? '' : (string) $seo['enrolled'] ),
		);

		echo '<div data-card-of="' . (int) $m['id'] . '"><p class="fwpp-sl-card-title"><small>' . esc_html( $m['label'] ) . '</small><strong>' . esc_html( $m['title'] ) . '</strong></p><dl>';
		$check = Swimlane_Seo::can_check( (int) $m['id'] );
		foreach ( $rows as $key => $row ) {
			$value = '' !== $row[1] ? $row[1] : $none;
			$attr  = is_string( $key ) ? ' data-' . $key . '-of="' . (int) $m['id'] . '"' : '';
			if ( 'index' === $key && $check ) {
				echo '<dt>' . esc_html( $row[0] ) . '</dt><dd class="fwpp-sl-check"><span' . $attr . ' title="' . esc_attr( $value ) . '">' . esc_html( $value ) . '</span><button type="button" class="button-link" data-check="' . (int) $m['id'] . '">' . esc_html__( 'Check', '4wp-planner' ) . '</button></dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attr is built from a key and an int.
				continue;
			}
			echo '<dt>' . esc_html( $row[0] ) . '</dt><dd' . $attr . ' title="' . esc_attr( $value ) . '">' . esc_html( $value ) . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attr is built from a key and an int.
		}
		echo '</dl>';
		if ( $m['senders'] ) {
			echo '<p class="fwpp-sl-send" data-send-of="' . (int) $m['id'] . '"><span>' . esc_html__( 'Send to index', '4wp-planner' ) . '</span>';
			foreach ( $m['senders'] as $provider => $one ) {
				echo '<button type="button" class="button button-small' . ( $one['sent'] ? ' is-sent' : '' ) . '" data-send="' . (int) $m['id'] . '" data-provider="' . esc_attr( $provider ) . '" title="' . esc_attr( $one['note'] ) . '"' . disabled( $one['on'], false, false ) . '>' . esc_html( $one['label'] ) . '</button>';
			}
			echo '</p>';
		}
		echo '<p class="fwpp-sl-card-head">' . esc_html__( 'Focus keywords', '4wp-planner' ) . '<span>' . esc_html__( 'position', '4wp-planner' ) . '</span></p><ul tabindex="0">';
		foreach ( $m['keywords'] as $word ) {
			$source = trim( $word['source'] . ' ' . self::date( $word['date'] ) );
			echo '<li><span>' . esc_html( $word['phrase'] ) . ( '' !== $source ? '<small>' . esc_html( $source ) . '</small>' : '' ) . '</span><em>' . self::place( $word ) . '</em></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in place().
		}
		if ( ! $m['keywords'] ) {
			echo '<li><span class="fwpp-sl-none">' . esc_html__( 'Not set', '4wp-planner' ) . '</span></li>';
		}
		echo '</ul><p class="fwpp-sl-foot"><a href="' . esc_url( $m['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open page', '4wp-planner' ) . '</a>';
		if ( '' !== $m['edit'] ) {
			echo '<a href="' . esc_url( $m['edit'] ) . '">' . esc_html__( 'Edit', '4wp-planner' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Row button: send the page to every search engine that is on.
	 *
	 * @param array<string, mixed> $m Material.
	 */
	private static function send_button( array $m ): string {
		$on = array_column( array_filter( $m['senders'], static fn( array $one ): bool => $one['on'] ), 'label' );
		if ( ! $on ) {
			return '';
		}
		/* translators: %s: search engines */
		$label = sprintf( __( 'Send to index: %s', '4wp-planner' ), implode( ', ', $on ) );
		return '<button type="button" data-send="' . (int) $m['id'] . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '"><span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span></button>';
	}

	/**
	 * Change of a position: a smaller number is better.
	 *
	 * @param int|float|null $now Now.
	 * @param int|float|null $was Before.
	 */
	private static function change( $now, $was ): string {
		if ( null === $now || null === $was ) {
			return '';
		}
		$diff = round( $was - $now, 1 );
		if ( 0.0 === (float) $diff ) {
			return '';
		}
		return ' <span class="fwpp-sl-change ' . ( $diff > 0 ? 'is-up' : 'is-down' ) . '">' . ( $diff > 0 ? '▲' : '▼' ) . esc_html( number_format_i18n( abs( $diff ), floor( $diff ) === (float) $diff ? 0 : 1 ) ) . '</span>';
	}

	/* ---------- SEO panels ---------- */

	/**
	 * @param array<int, array<string, mixed>> $materials Materials.
	 */
	private static function keywords( array $materials ): void {
		echo '<div class="fwpp-panel"><h2>' . esc_html__( 'SEO strategy: focus keywords', '4wp-planner' ) . '</h2>';
		if ( ! array_filter( array_column( $materials, 'keywords' ) ) ) {
			echo '<p>' . esc_html__( 'The materials have no focus keywords.', '4wp-planner' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Keyword', '4wp-planner' ) . '</th><th>' . esc_html__( 'Material', '4wp-planner' ) . '</th><th>' . esc_html__( 'Position', '4wp-planner' ) . '</th><th>' . esc_html__( 'Source', '4wp-planner' ) . '</th></tr></thead><tbody>';
		foreach ( $materials as $m ) {
			foreach ( $m['keywords'] as $word ) {
				$source = trim( $word['source'] . ' ' . self::date( $word['date'] ) );
				echo '<tr><td>' . esc_html( $word['phrase'] ) . '</td><td>' . esc_html( $m['title'] ) . '</td><td>' . self::place( $word ) . '</td><td>' . esc_html( '' !== $source ? $source : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in place().
			}
		}
		echo '</tbody></table></div>';
	}

	/**
	 * @param array<int, array<string, mixed>> $materials Materials.
	 */
	private static function history( array $materials ): void {
		$rows  = Swimlane_Seo::history( $materials );
		$kinds = array(
			'index_request' => __( 'Index requested', '4wp-planner' ),
			'sent'          => __( 'Sent', '4wp-planner' ),
			'send_failed'   => __( 'Send failed', '4wp-planner' ),
			'crawl'         => __( 'Google crawled', '4wp-planner' ),
			'inspect'       => __( 'Index status', '4wp-planner' ),
		);
		echo '<div class="fwpp-panel"><h2>' . esc_html__( 'Indexing history', '4wp-planner' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No indexing events yet.', '4wp-planner' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', '4wp-planner' ) . '</th><th>' . esc_html__( 'Event', '4wp-planner' ) . '</th><th>' . esc_html__( 'Material', '4wp-planner' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td class="fwpp-sl-nowrap">' . esc_html( mysql2date( 'd.m.Y H:i', $row['date'] . ':00' ) ) . '</td><td>' . esc_html( $kinds[ $row['kind'] ] . ( '' !== $row['note'] ? ': ' . $row['note'] : '' ) ) . '</td><td>' . esc_html( $row['title'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function date( string $day ): string {
		return '' !== $day ? (string) mysql2date( 'd.m.Y', $day . ' 00:00:00' ) : '';
	}

	/** Day and month; the year only when it is not the current one. */
	private static function short_date( string $day ): string {
		return (string) mysql2date( substr( $day, 0, 4 ) === wp_date( 'Y' ) ? 'd.m' : 'd.m.y', $day . ' 00:00:00' );
	}

	private static function status_label( string $status ): string {
		$object = get_post_status_object( $status );
		return $object ? (string) $object->label : $status;
	}
}
