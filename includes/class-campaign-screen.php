<?php
/**
 * Campaign tabs of a swimlane: Plan, Materials, Clusters, Goals. View only.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Term;

defined( 'ABSPATH' ) || exit;

final class Campaign_Screen {

	/**
	 * Cards that are the tabs, and the open one. False: the timeline is open and the swimlane renders it.
	 *
	 * @param array<string, mixed>             $data      Campaign.
	 * @param array<int, array<string, mixed>> $materials Materials of the timeline.
	 */
	public static function render( WP_Term $term, array $data, array $materials ): bool {
		$cards = self::cards( $data, $materials );
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$tab   = isset( $cards[ $tab ] ) ? $tab : '';

		echo '<nav class="fwpp-cp-tabs" aria-label="' . esc_attr__( 'Swimlane views', '4wp-planner' ) . '">';
		foreach ( $cards as $key => $card ) {
			$url = Swimlanes::url( $term->term_id );
			echo '<a' . ( $key === $tab ? ' aria-current="page"' : '' ) . ' href="' . esc_url( '' === $key ? $url : add_query_arg( 'tab', $key, $url ) ) . '"><span class="fwpp-cp-tab-name">' . esc_html( $card['name'] ) . '</span><span class="fwpp-cp-tab-row"><span><strong>' . esc_html( $card['value'] ) . '</strong> ' . esc_html( $card['unit'] ) . '</span>';
			if ( '' !== $card['badge'] ) {
				echo '<em class="is-' . esc_attr( $card['tone'] ) . '">' . esc_html( $card['badge'] ) . '</em>';
			}
			echo '</span></a>';
		}
		echo '</nav>';

		if ( '' === $tab ) {
			return false;
		}
		self::$tab( $data, $term );
		return true;
	}

	/**
	 * @param array<string, mixed>             $data      Campaign.
	 * @param array<int, array<string, mixed>> $materials Materials of the timeline.
	 * @return array<string, array{name: string, value: string, unit: string, badge: string, tone: string}>
	 */
	private static function cards( array $data, array $materials ): array {
		$today    = current_time( 'Y-m-d' );
		$week     = Campaign::monday( $today );
		$coverage = Swimlanes::coverage( $materials );
		$waiting  = 0;
		foreach ( $materials as $m ) {
			$waiting += count( array_filter( $m['platforms'], static fn( array $s ): bool => 'waiting' === $s['state'] ) );
		}

		$this_week = 0;
		$published = 0;
		$late      = 0;
		$next      = '';
		foreach ( $data['materials'] as $material ) {
			$this_week += Campaign::monday( $material['date'] ) === $week ? 1 : 0;
			if ( 'published' === Campaign::record( (string) $material['slug'] )['state'] ) {
				++$published;
				continue;
			}
			$late += $material['date'] < $today ? 1 : 0;
			if ( $material['date'] >= $today && ( '' === $next || $material['date'] < $next ) ) {
				$next = $material['date'];
			}
		}

		$goals = self::places( array_column( $data['clusters'], 'query' ) );
		$all   = array_column( $data['clusters'], 'query' );
		foreach ( $data['clusters'] as $cluster ) {
			$all = array_merge( $all, array_column( $cluster['queries'], 'query' ) );
		}
		$all = self::places( $all );

		return array(
			''          => array(
				'name'  => __( 'Timeline', '4wp-planner' ),
				'value' => array_sum( array_column( $coverage, 'published' ) ) . '/' . array_sum( array_column( $coverage, 'total' ) ),
				'unit'  => __( 'on platforms', '4wp-planner' ),
				/* translators: %d: number of publications */
				'badge' => $waiting ? sprintf( __( '%d waiting', '4wp-planner' ), $waiting ) : '',
				'tone'  => 'warn',
			),
			'plan'      => array(
				'name'  => __( 'Plan', '4wp-planner' ),
				'value' => (string) $this_week,
				'unit'  => __( 'this week', '4wp-planner' ),
				/* translators: %s: date */
				'badge' => '' !== $next ? sprintf( __( 'next %s', '4wp-planner' ), self::day( $next ) ) : '',
				'tone'  => 'plain',
			),
			'materials' => array(
				'name'  => __( 'Materials', '4wp-planner' ),
				'value' => $published . '/' . count( $data['materials'] ),
				'unit'  => __( 'published', '4wp-planner' ),
				/* translators: %d: number of materials */
				'badge' => sprintf( __( '%d late', '4wp-planner' ), $late ),
				'tone'  => $late ? 'bad' : 'plain',
			),
			'clusters'  => array(
				'name'  => __( 'Clusters', '4wp-planner' ),
				'value' => $all['found'] . '/' . $all['total'],
				'unit'  => __( 'in Google', '4wp-planner' ),
			) + self::change( $all, $all['found'] - $all['found_was'] ),
			'goals'     => array(
				'name'  => __( 'Top 10 Goals', '4wp-planner' ),
				'value' => $goals['top'] . '/' . $goals['total'],
				'unit'  => __( 'in the top 10', '4wp-planner' ),
			) + self::change( $goals, $goals['top'] - $goals['top_was'] ),
		);
	}

	/**
	 * How many phrases are found in Google and are in its top 10, now and at the check before.
	 *
	 * @param array<int, string> $phrases Phrases.
	 * @return array{total: int, checked: int, found: int, found_was: int, top: int, top_was: int}
	 */
	private static function places( array $phrases ): array {
		$out = array(
			'total'     => count( $phrases ),
			'checked'   => 0,
			'found'     => 0,
			'found_was' => 0,
			'top'       => 0,
			'top_was'   => 0,
		);
		foreach ( $phrases as $phrase ) {
			$place = Swimlane_Seo::place( (string) $phrase );
			if ( ! $place ) {
				continue;
			}
			++$out['checked'];
			$out['found']     += null !== $place['now'] ? 1 : 0;
			$out['found_was'] += null !== $place['was'] ? 1 : 0;
			$out['top']       += null !== $place['now'] && $place['now'] <= 10 ? 1 : 0;
			$out['top_was']   += null !== $place['was'] && $place['was'] <= 10 ? 1 : 0;
		}
		return $out;
	}

	/**
	 * A change means something only when every phrase was checked.
	 *
	 * @param array<string, int> $places Places.
	 * @return array{badge: string, tone: string}
	 */
	private static function change( array $places, int $change ): array {
		$left = $places['total'] - $places['checked'];
		if ( $left ) {
			return array(
				/* translators: %d: number of queries */
				'badge' => sprintf( __( '%d not checked', '4wp-planner' ), $left ),
				'tone'  => 'plain',
			);
		}
		return array(
			'badge' => ( $change > 0 ? '+' : ( $change < 0 ? '−' : '' ) ) . abs( $change ),
			'tone'  => $change > 0 ? 'good' : ( $change < 0 ? 'bad' : 'plain' ),
		);
	}

	/**
	 * Second row under the cards, the same on every tab: numbers on the left, a hint on the right.
	 *
	 * @param array<int, array{0: int, 1: string}> $items Number and its name.
	 */
	private static function bar( array $items, string $hint = '' ): void {
		echo '<div class="fwpp-sl-summary">';
		foreach ( $items as $item ) {
			echo '<span><strong>' . (int) $item[0] . '</strong> ' . esc_html( $item[1] ) . '</span>';
		}
		if ( '' !== $hint ) {
			echo '<span class="fwpp-cp-note" role="status">' . esc_html( $hint ) . '</span>';
		}
		echo '</div>';
	}

	/* ---------- Plan ---------- */

	/**
	 * Lanes are the main queries, columns are weeks.
	 *
	 * @param array<string, mixed> $data Campaign.
	 */
	private static function plan( array $data, WP_Term $term ): void {
		$weeks = Campaign::weeks( $data );
		$today = current_time( 'Y-m-d' );
		$now   = Campaign::monday( $today );
		$edit  = Campaign_Dates::can_edit();
		$add   = Campaign_Create::can_create();

		self::bar(
			array(
				array( count( $data['clusters'] ), __( 'main queries', '4wp-planner' ) ),
				array( count( $data['materials'] ), __( 'new materials', '4wp-planner' ) ),
			),
			$add ? __( 'Drag a card to another week, click its date or add a new one with +.', '4wp-planner' ) : ( $edit ? __( 'Drag a card to another week or click its date.', '4wp-planner' ) : '' )
		);

		echo '<div class="fwpp-cp-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Plan', '4wp-planner' ) . '"><table class="fwpp-cp-plan"' . ( $edit ? ' data-swimlane="' . (int) $term->term_id . '" data-today="' . esc_attr( $today ) . '"' : '' ) . '><thead><tr><th scope="col">' . esc_html__( 'Query', '4wp-planner' ) . '</th>';
		foreach ( $weeks as $from => $to ) {
			echo '<th scope="col"' . ( $from === $now ? ' class="is-now"' : '' ) . '>' . esc_html( self::day( $from ) . ' – ' . self::day( $to ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $data['clusters'] as $i => $cluster ) {
			$new  = array();
			$old  = array();
			$rows = array_merge( array( $cluster['page'] + array( 'query' => $cluster['query'], 'date' => $cluster['date'] ) ), $cluster['queries'] );
			foreach ( $rows as $row ) {
				if ( isset( $row['material'] ) ) {
					$material = $data['materials'][ $row['material'] ] ?? null;
					if ( $material ) {
						$new[ Campaign::monday( $material['date'] ) ][ $row['material'] ] = $material;
					}
				} else {
					$old[ Campaign::monday( $row['date'] ) ][] = $row;
				}
			}
			$done = Campaign::progress( $data, $cluster );

			echo '<tr><th scope="row"><b>' . (int) ( $i + 1 ) . '</b> ' . esc_html( $cluster['query'] ) . '<small>' . (int) $done[0] . '/' . (int) $done[1] . ' ' . esc_html__( 'published', '4wp-planner' ) . '</small></th>';
			foreach ( $weeks as $from => $to ) {
				echo '<td data-week="' . esc_attr( $from ) . '"' . ( $from >= $now ? ' data-open="1"' : '' ) . ( $from === $now ? ' class="is-now"' : '' ) . '>';
				foreach ( $new[ $from ] ?? array() as $material ) {
					$record = Campaign::record( (string) $material['slug'] );
					$moves  = $edit && 'published' !== $record['state'];
					echo '<div class="fwpp-cp-card"' . ( $moves ? ' draggable="true" data-material="' . esc_attr( $material['id'] ) . '" data-date="' . esc_attr( $material['date'] ) . '"' : '' ) . '><span>' . self::dot( $record['state'] ) . ( $moves ? self::date_button( $material['date'], $today ) : esc_html( self::day( $material['date'] ) ) ) . '<em>' . esc_html( $record['type'] ) . '</em></span>' . self::link( $record, (string) $material['title'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in dot() and link().
				}
				if ( isset( $old[ $from ] ) ) {
					/* translators: %d: number of queries */
					echo '<details class="fwpp-cp-old"><summary>' . esc_html( sprintf( _n( '%d query to improve', '%d queries to improve', count( $old[ $from ] ), '4wp-planner' ), count( $old[ $from ] ) ) ) . '</summary><ul>';
					foreach ( $old[ $from ] as $row ) {
						echo '<li>' . esc_html( self::day( $row['date'] ) . ' ' . $row['query'] ) . self::answers( $data, $row ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					echo '</ul></details>';
				}
				if ( $add && $from >= $now ) {
					/* translators: 1: query, 2: week */
					$label = sprintf( __( 'New material: %1$s, %2$s', '4wp-planner' ), $cluster['query'], self::day( $from ) . ' – ' . self::day( $to ) );
					echo '<button type="button" class="fwpp-cp-add" data-lane="' . esc_attr( $cluster['query'] ) . '" data-day="' . esc_attr( max( $from, $today ) ) . '" aria-label="' . esc_attr( $label ) . '">+</button>';
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		self::legend();
		if ( $add ) {
			self::form( $today );
		}
	}

	/**
	 * New material: opened by the + of a cell, which gives the query and the week.
	 */
	private static function form( string $today ): void {
		echo '<dialog class="fwpp-cp-dialog" aria-labelledby="fwpp-cp-new"><form method="dialog"><h2 id="fwpp-cp-new">' . esc_html__( 'New material', '4wp-planner' ) . '</h2><p class="fwpp-cp-lane"></p>';
		echo '<label>' . esc_html__( 'Title', '4wp-planner' ) . '<input type="text" name="title" required autocomplete="off"></label>';
		echo '<label>' . esc_html__( 'Focus keyword', '4wp-planner' ) . '<input type="text" name="keyword" required autocomplete="off"></label>';
		echo '<div><label>' . esc_html__( 'Date', '4wp-planner' ) . '<input type="date" name="date" required min="' . esc_attr( $today ) . '"></label><label>' . esc_html__( 'Type', '4wp-planner' ) . '<select name="type">';
		foreach ( Campaign_Create::types() as $type => $name ) {
			echo '<option value="' . esc_attr( $type ) . '"' . selected( $type, 'post', false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></label></div><p class="fwpp-cp-error" role="alert"></p><footer><button type="button" class="button" data-close>' . esc_html__( 'Cancel', '4wp-planner' ) . '</button><button type="submit" class="button button-primary">' . esc_html__( 'Create', '4wp-planner' ) . '</button></footer></form></dialog>';
	}

	private static function date_button( string $date, string $today ): string {
		/* translators: %s: date */
		$label = sprintf( __( 'Change the date: %s', '4wp-planner' ), self::day( $date ) );
		return '<span class="fwpp-cp-date"><button type="button" aria-label="' . esc_attr( $label ) . '">' . esc_html( self::day( $date ) ) . '</button><input type="date" tabindex="-1" aria-hidden="true" value="' . esc_attr( $date ) . '" min="' . esc_attr( $today ) . '"></span>';
	}

	/* ---------- Materials ---------- */

	/**
	 * @param array<string, mixed> $data Campaign.
	 */
	private static function materials( array $data ): void {
		$lanes  = array();
		$counts = array();
		foreach ( $data['clusters'] as $cluster ) {
			foreach ( array_merge( array( $cluster['page'] ), $cluster['queries'] ) as $row ) {
				if ( isset( $row['material'] ) ) {
					$lanes[ $row['material'] ][ $cluster['query'] ] = true;
				}
			}
		}
		foreach ( $data['materials'] as $material ) {
			$state            = Campaign::record( (string) $material['slug'] )['state'];
			$counts[ $state ] = ( $counts[ $state ] ?? 0 ) + 1;
		}

		$items = array( array( count( $data['materials'] ), __( 'new materials', '4wp-planner' ) ) );
		foreach ( self::states() as $state => $label ) {
			if ( isset( $counts[ $state ] ) ) {
				$items[] = array( $counts[ $state ], mb_strtolower( $label ) );
			}
		}
		self::bar( $items );
		echo '<table class="wp-list-table widefat striped fwpp-cp-list"><thead><tr>';
		foreach ( array( __( 'Date', '4wp-planner' ), __( 'Status', '4wp-planner' ), __( 'Material', '4wp-planner' ), __( 'Focus keyword', '4wp-planner' ), __( 'Position', '4wp-planner' ), __( 'Goal', '4wp-planner' ), __( 'Type', '4wp-planner' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$today = current_time( 'Y-m-d' );
		foreach ( $data['materials'] as $material ) {
			$record = Campaign::record( (string) $material['slug'] );
			$late   = $material['date'] < $today && 'published' !== $record['state'];
			echo '<tr><td class="fwpp-sl-nowrap' . ( $late ? ' is-late' : '' ) . '">' . esc_html( self::day( $material['date'] ) . ( $late ? ' · ' . __( 'late', '4wp-planner' ) : '' ) ) . '</td>';
			echo '<td class="fwpp-sl-nowrap">' . self::dot( $record['state'] ) . esc_html( self::states()[ $record['state'] ] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . self::link( $record, (string) $material['title'] ) . '</td><td>' . esc_html( $material['keyword'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . self::place( (string) $material['keyword'] ) . '</td><td>' . esc_html( implode( ', ', array_keys( $lanes[ $material['id'] ] ?? array() ) ) ) . '</td><td>' . esc_html( $record['type'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
	}

	/* ---------- Clusters ---------- */

	/**
	 * A bracket: supporting queries feed the main query, main queries feed the goal page.
	 *
	 * @param array<string, mixed> $data Campaign.
	 */
	private static function clusters( array $data ): void {
		$sides = array_chunk( $data['clusters'], (int) ceil( count( $data['clusters'] ) / 2 ) );
		$goal  = Campaign::record( (string) ( $data['goal']['slug'] ?? '' ) );

		self::bar(
			array(
				array( count( $data['clusters'] ), __( 'main queries', '4wp-planner' ) ),
				array( count( array_merge( ...array_column( $data['clusters'], 'queries' ) ) ), __( 'supporting queries', '4wp-planner' ) ),
			),
			__( 'Supporting queries → main query → one page. The number is the place in Google, the best in a group is marked.', '4wp-planner' )
		);
		echo '<div class="fwpp-cp-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Clusters', '4wp-planner' ) . '"><div class="fwpp-cp-bracket">';
		foreach ( $sides as $n => $side ) {
			if ( 1 === $n ) {
				echo '<div class="fwpp-cp-goal"><small>' . esc_html__( 'Goal', '4wp-planner' ) . '</small>' . self::link( $goal, (string) ( $data['goal']['title'] ?? $data['title'] ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '<div class="fwpp-cp-side' . ( $n ? ' is-right' : '' ) . '">';
			foreach ( $side as $cluster ) {
				$best = self::best( $cluster['queries'] );
				echo '<section class="fwpp-cp-group"><ul>';
				foreach ( $cluster['queries'] as $query ) {
					$answers = Campaign::answers( $data, $query );
					$state   = in_array( 'published', array_column( $answers, 'state' ), true ) ? 'published' : ( $answers[0]['state'] ?? 'missing' );
					echo '<li' . ( $best === $query['query'] ? ' class="is-best"' : '' ) . '><div>' . self::dot( $state ) . '<span title="' . esc_attr( $query['query'] ) . '">' . esc_html( $query['query'] ) . '</span>' . self::place( (string) $query['query'] ) . '</div></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</ul><h2><span>' . esc_html( $cluster['query'] ) . '</span>' . self::place( (string) $cluster['query'] ) . '</h2></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</div>';
		}
		echo '</div></div>';
		self::legend();
	}

	/**
	 * The query with the best place in Google, '' when none is found.
	 *
	 * @param array<int, array<string, mixed>> $queries Queries.
	 */
	private static function best( array $queries ): string {
		$best  = '';
		$place = INF;
		foreach ( $queries as $query ) {
			$now = Swimlane_Seo::place( (string) $query['query'] )['now'] ?? null;
			if ( null !== $now && $now < $place ) {
				$place = $now;
				$best  = (string) $query['query'];
			}
		}
		return $best;
	}

	/* ---------- Goals ---------- */

	/**
	 * @param array<string, mixed> $data Campaign.
	 */
	private static function goals( array $data ): void {
		$chances = array(
			'top' => __( 'Top', '4wp-planner' ),
			'mid' => __( 'Mid', '4wp-planner' ),
			'low' => __( 'Low', '4wp-planner' ),
		);
		$measure = (array) ( $data['measure'] ?? array() );
		self::bar(
			array( array( count( $data['clusters'] ), __( 'goals', '4wp-planner' ) ) ),
			/* translators: 1: first day, 2: last day */
			isset( $measure['from'], $measure['to'] ) ? sprintf( __( 'Positions are compared: %1$s → %2$s.', '4wp-planner' ), self::day( $measure['from'] ), self::day( $measure['to'] ) ) : ''
		);
		echo '<ol class="fwpp-cp-goals">';
		foreach ( $data['clusters'] as $i => $cluster ) {
			$done   = Campaign::progress( $data, $cluster );
			$answer = Campaign::answers( $data, $cluster['page'] )[0] ?? null;
			$chance = (string) $cluster['chances'];
			$start  = (array) ( $cluster['start'] ?? array() );

			echo '<li><header><b>' . (int) ( $i + 1 ) . '</b><h2>' . esc_html( $cluster['query'] ) . '</h2></header>';
			echo '<p class="fwpp-cp-move"><span><small>' . esc_html( isset( $start['date'] ) ? self::day( $start['date'] ) : __( 'Start', '4wp-planner' ) ) . '</small>' . esc_html( isset( $start['position'] ) ? '#' . (int) $start['position'] : ( isset( $start['depth'] ) ? '> ' . (int) $start['depth'] : '—' ) ) . '</span><i aria-hidden="true">→</i><span><small>' . esc_html__( 'Now', '4wp-planner' ) . '</small>' . self::place( (string) $cluster['query'] ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<dl><dt>' . esc_html__( 'Q-ty', '4wp-planner' ) . '</dt><dd>' . esc_html( $cluster['qty'] ?? '—' ) . '</dd><dt>' . esc_html__( 'Chances', '4wp-planner' ) . '</dt><dd><span class="fwpp-cp-chance is-' . esc_attr( $chance ) . '">' . esc_html( $chances[ $chance ] ?? $chance ) . '</span></dd><dt>' . esc_html__( 'Page', '4wp-planner' ) . '</dt><dd>' . ( $answer ? self::link( $answer, '' !== $answer['name'] ? $answer['name'] : $answer['label'] ) : '—' ) . '</dd></dl>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<div class="fwpp-cp-ready"><progress max="' . (int) $done[1] . '" value="' . (int) $done[0] . '" aria-label="' . esc_attr__( 'Published', '4wp-planner' ) . '"></progress><span>' . (int) $done[0] . '/' . (int) $done[1] . '</span></div>';
			if ( ! empty( $cluster['top'] ) ) {
				echo '<details><summary>' . esc_html__( 'Now in the top', '4wp-planner' ) . '</summary><ol>';
				foreach ( $cluster['top'] as $one ) {
					echo '<li><a href="' . esc_url( $one['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $one['name'] ) . '</a></li>';
				}
				echo '</ol></details>';
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	/* ---------- Parts ---------- */

	/**
	 * @return array<string, string>
	 */
	private static function states(): array {
		return array(
			'published' => __( 'Published', '4wp-planner' ),
			'scheduled' => __( 'Scheduled', '4wp-planner' ),
			'progress'  => __( 'In progress', '4wp-planner' ),
			'missing'   => __( 'Not on this site', '4wp-planner' ),
		);
	}

	private static function dot( string $state ): string {
		$tones = array(
			'published' => 'published',
			'scheduled' => 'scheduled',
			'progress'  => 'waiting',
			'missing'   => 'missing',
		);
		return '<i class="fwpp-sl-dot is-' . esc_attr( $tones[ $state ] ?? 'missing' ) . '" title="' . esc_attr( self::states()[ $state ] ?? '' ) . '"></i>';
	}

	/**
	 * A published record opens on the site, any other one in the editor.
	 *
	 * @param array<string, mixed> $record Record.
	 */
	private static function link( array $record, string $text ): string {
		$url = 'published' === $record['state'] ? $record['url'] : $record['edit'];
		return '' !== $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>' : '<span>' . esc_html( $text ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $data Campaign.
	 * @param array<string, mixed> $row  Query.
	 */
	private static function answers( array $data, array $row ): string {
		$out = '';
		foreach ( Campaign::answers( $data, $row ) as $answer ) {
			$out .= '<small>' . self::dot( $answer['state'] ) . self::link( $answer, $answer['label'] ) . '</small>';
		}
		return $out;
	}

	/** Place in Google from Positions. */
	private static function place( string $phrase ): string {
		$place = Swimlane_Seo::place( $phrase );
		if ( ! $place ) {
			return '<em class="fwpp-cp-place is-none" title="' . esc_attr__( 'Not checked yet', '4wp-planner' ) . '">—</em>';
		}
		if ( null === $place['now'] ) {
			return '<em class="fwpp-cp-place is-none" title="' . esc_attr( __( 'Not found', '4wp-planner' ) . ', ' . $place['source'] . ', ' . $place['date'] ) . '">' . esc_html__( 'not found', '4wp-planner' ) . '</em>';
		}
		$move = null === $place['was'] ? 0 : (int) ( $place['was'] - $place['now'] );
		return '<em class="fwpp-cp-place" title="' . esc_attr( $place['source'] . ', ' . $place['date'] ) . '">#' . (int) $place['now'] . ( $move ? '<small class="fwpp-sl-change is-' . ( $move > 0 ? 'up">+' : 'down">−' ) . abs( $move ) . '</small>' : '' ) . '</em>';
	}

	private static function legend(): void {
		echo '<p class="fwpp-cp-legend">';
		foreach ( self::states() as $state => $label ) {
			echo '<span>' . self::dot( $state ) . esc_html( $label ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</p>';
	}

	private static function day( string $date ): string {
		return (string) wp_date( 'd.m', (int) strtotime( $date . ' 12:00 UTC' ), new \DateTimeZone( 'UTC' ) );
	}
}
