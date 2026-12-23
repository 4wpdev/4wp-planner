<?php
/**
 * SEO lanes of a swimlane: read-only data of 4WP SEO Helper, LMS4WP and 4WP Bundle.
 *
 * Every source is optional. null = no data, never a zero.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Swimlane_Seo {

	private const HISTORY   = '\Forwp\SeoHelper\Inventory\History';
	private const INDEXING  = '\Forwp\SeoHelper\Gsc\Indexing';
	private const SUBMIT    = '\Forwp\SeoHelper\IndexSubmit\Module';
	private const KEYWORDS  = '\Forwp\SeoHelper\SeoMeta\FocusKeyphrases';
	private const POSITIONS = '\Forwp\SeoHelper\Positions\Repository';
	private const TARGET    = '\Forwp\SeoHelper\Positions\Target';
	private const GSC_ADMIN = '\Forwp\SeoHelper\Gsc\Admin';
	private const GSC_DATA  = '\Forwp\SeoHelper\Gsc\Repository';
	private const GSC_TERM  = '\Forwp\SeoHelper\Gsc\ReportPeriod';
	private const GSC_URL   = '\Forwp\SeoHelper\Gsc\PropertyResolver';

	public static function available(): bool {
		return class_exists( self::INDEXING ) && class_exists( self::HISTORY );
	}

	/**
	 * A page of the live domain (Search Console property) as a page of this site: a local copy keeps live URLs in its fields.
	 */
	public static function site_url( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || wp_parse_url( home_url(), PHP_URL_HOST ) === $host || ! class_exists( self::TARGET ) || ! ( self::TARGET )::matches_url( $url ) ) {
			return $url;
		}
		return home_url( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	/** Live check of the Google index from the card: 4WP SEO Helper → Search Console, published pages only. */
	public static function can_check( int $post_id ): bool {
		return self::available() && current_user_can( 'manage_options' ) && 'publish' === get_post_status( $post_id );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state( int $post_id, string $post_type ): array {
		$out = array(
			'sent'         => '',
			'crawled'      => '',
			'coverage'     => '',
			'indexed'      => null,
			'clicks'       => null,
			'impressions'  => null,
			'position'     => null,
			'position_was' => null,
			'views'        => null,
			'enrolled'     => null,
		);

		if ( self::available() ) {
			$history = self::HISTORY;
			$fields  = ( self::INDEXING )::inventory_fields( $post_id );

			$out['coverage'] = (string) $fields['gsc_coverage'];
			$rank            = ( self::INDEXING )::inventory_status_rank( $fields );
			$out['indexed']  = 2 === $rank ? null : 3 === $rank;
			$out['crawled']  = self::day( (string) $fields['gsc_last_crawl'] );
			$out['sent']     = self::last_sent( $post_id, (int) $fields['gsc_index_requested_at'] );

			$rows = $history::latest_typed( array( $post_id ), 'gsc', 2 )[ $post_id ] ?? array();
			if ( $rows ) {
				$out['clicks']       = (int) ( $rows[0]['snapshot']['clicks'] ?? 0 );
				$out['impressions']  = (int) ( $rows[0]['snapshot']['impr'] ?? 0 );
				$out['position']     = (float) ( $rows[0]['snapshot']['pos'] ?? 0 );
				$out['position_was'] = isset( $rows[1] ) ? (float) ( $rows[1]['snapshot']['pos'] ?? 0 ) : null;
			}
		}

		$views = get_post_meta( $post_id, '_forwp_post_views_total', true );
		if ( '' !== $views ) {
			$out['views'] = (int) $views;
		}
		if ( 'lms_course' === $post_type ) {
			$out['enrolled'] = self::enrolled( $post_id );
		}

		return $out;
	}

	/**
	 * Search engines a page can be sent to from here (4WP SEO Helper → Index submit).
	 *
	 * @return array<string, array{label: string, on: bool, sent: bool, note: string}>
	 */
	public static function senders( int $post_id ): array {
		if ( ! class_exists( self::SUBMIT ) || ! current_user_can( 'manage_options' ) || 'publish' !== get_post_status( $post_id ) ) {
			return array();
		}
		$out = array();
		foreach ( ( self::SUBMIT )::all_providers() as $provider ) {
			$on   = ( self::SUBMIT )::is_enabled( $provider );
			$last = ( self::SUBMIT )::last_send( $post_id, $provider );
			$note = $on ? __( 'Not sent yet', '4wp-planner' ) : __( 'Turned off in 4WP SEO → Index submit', '4wp-planner' );
			if ( $on && $last && $last['at'] > 0 ) {
				$note = wp_date( 'd.m.Y H:i', $last['at'] ) . ': ' . $last['message'];
			}
			$out[ $provider ] = array(
				'label' => 'google' === $provider ? 'Google' : ( self::SUBMIT )::provider_label( $provider ),
				'on'    => $on,
				'sent'  => $on && ( self::SUBMIT )::is_sent_current( $post_id, $provider ),
				'note'  => $note,
			);
		}
		return $out;
	}

	/** Last successful send to any search engine. */
	private static function last_sent( int $post_id, int $requested_at ): string {
		$at = $requested_at;
		if ( class_exists( self::SUBMIT ) ) {
			foreach ( array( 'google', 'bing', 'indexnow' ) as $provider ) {
				$send = ( self::SUBMIT )::last_send( $post_id, $provider );
				if ( $send && $send['ok'] ) {
					$at = max( $at, (int) $send['at'] );
				}
			}
		}
		return $at > 0 ? (string) wp_date( 'Y-m-d', $at ) : '';
	}

	private static function day( string $date ): string {
		$at = '' !== $date ? strtotime( $date ) : 0;
		return $at ? (string) wp_date( 'Y-m-d', $at ) : '';
	}

	private static function enrolled( int $course_id ): ?int {
		if ( ! defined( 'LMS4WP_VERSION' ) ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One counter per view; LMS4WP has no public counter.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}lms4wp_enrollments WHERE course_id = %d AND status <> 'cancelled'", $course_id ) );
		return null === $count ? null : (int) $count;
	}

	/**
	 * Focus keywords of one record with the place in Google for each of them.
	 *
	 * A measured place wins: first the checks of Positions, then Search Console (this phrase and this page).
	 * state: found, absent (checked, the site is not in the results), none (no data).
	 *
	 * @return array<int, array{phrase: string, state: string, now: ?float, was: ?float, source: string, date: string}>
	 */
	public static function keywords( int $post_id ): array {
		if ( ! class_exists( self::KEYWORDS ) ) {
			return array();
		}
		$path = class_exists( self::GSC_URL ) ? ( self::GSC_URL )::url_path_key( (string) get_permalink( $post_id ) ) : '';
		$out  = array();
		foreach ( ( self::KEYWORDS )::read_for_post( $post_id, (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) ) as $phrase ) {
			$key   = ( self::KEYWORDS )::normalize_key( $phrase );
			$check = self::checks()[ $key ] ?? null;
			$shown = self::queries()[ $path ][ $key ] ?? null;
			$found = $check && 'found' === $check['state'] ? $check : ( $shown ?? $check );
			$out[ $key ] = array( 'phrase' => $phrase ) + ( $found ?? array(
				'state'  => 'none',
				'now'    => null,
				'was'    => null,
				'source' => '',
				'date'   => '',
			) );
		}
		return array_values( $out );
	}

	/**
	 * Place of a phrase from Positions, whether or not a record has it as the focus keyword.
	 *
	 * @return array{state: string, now: ?float, was: ?float, source: string, date: string}|null Null when it was never checked.
	 */
	public static function place( string $phrase ): ?array {
		return class_exists( self::KEYWORDS ) ? self::checks()[ ( self::KEYWORDS )::normalize_key( $phrase ) ] ?? null : null;
	}

	/**
	 * Phrases tracked in Positions. Tracked in several countries: the best place.
	 *
	 * @return array<string, array{state: string, now: ?float, was: ?float, source: string, date: string}>
	 */
	private static function checks(): array {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		if ( ! class_exists( self::POSITIONS ) ) {
			return $out;
		}
		$slices = ( self::POSITIONS )::daily_slices( 0, 5 );
		foreach ( ( self::POSITIONS )::list_tracked() as $query ) {
			// A failed check measured nothing.
			$days = array_values( array_filter( $slices[ $query['id'] ] ?? array(), static fn( array $day ): bool => '' === $day['error'] ) );
			if ( ! $days ) {
				continue;
			}
			$key = ( self::KEYWORDS )::normalize_key( $query['query_text'] );
			$now = $days[0]['position'];
			if ( isset( $out[ $key ] ) && ( null === $now || ( null !== $out[ $key ]['now'] && $out[ $key ]['now'] <= $now ) ) ) {
				continue;
			}
			$out[ $key ] = array(
				'state'  => null === $now ? 'absent' : 'found',
				'now'    => null === $now ? null : (float) $now,
				'was'    => isset( $days[1]['position'] ) ? (float) $days[1]['position'] : null,
				'source' => 'Positions, ' . strtoupper( $query['gl'] ),
				'date'   => (string) $days[0]['date'],
			);
		}
		return $out;
	}

	/**
	 * Search Console: page path => phrase => place, for the longest period the plugin keeps.
	 *
	 * @return array<string, array<string, array{state: string, now: ?float, was: ?float, source: string, date: string}>>
	 */
	private static function queries(): array {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( array( self::GSC_ADMIN, self::GSC_DATA, self::GSC_TERM, self::GSC_URL ) as $class ) {
			if ( ! class_exists( $class ) ) {
				return $out;
			}
		}
		$days     = ( self::GSC_TERM )::max_days();
		$class    = self::GSC_DATA;
		$data     = new $class();
		$property = trim( (string) ( self::GSC_ADMIN )::get_site_property() );
		$read     = static function ( string $period ) use ( $data, $property ): array {
			$map = array();
			foreach ( $data->get_query_page_rows( $property, 'web', $period ) as $row ) {
				$map[ ( self::GSC_URL )::url_path_key( (string) $row['page_key'] ) ][ ( self::KEYWORDS )::normalize_key( (string) $row['query_key'] ) ] = (float) $row['position'];
			}
			return $map;
		};
		$before   = $read( ( self::GSC_TERM )::period_key_previous( $days ) );
		foreach ( $read( ( self::GSC_TERM )::period_key_current( $days ) ) as $path => $phrases ) {
			foreach ( $phrases as $phrase => $now ) {
				$out[ $path ][ $phrase ] = array(
					'state'  => 'found',
					'now'    => $now,
					'was'    => $before[ $path ][ $phrase ] ?? null,
					/* translators: %d: number of days */
					'source' => sprintf( __( 'Search Console, %d days', '4wp-planner' ), $days ),
					'date'   => '',
				);
			}
		}
		return $out;
	}

	/**
	 * Index events of the materials, newest first.
	 *
	 * @param array<int, array<string, mixed>> $materials Materials.
	 * @return array<int, array{date: string, kind: string, title: string, note: string}>
	 */
	public static function history( array $materials, int $limit = 30 ): array {
		if ( ! self::available() ) {
			return array();
		}
		$out = array();
		foreach ( $materials as $m ) {
			$last = null;
			foreach ( array_reverse( ( self::HISTORY )::for_post( (int) $m['id'] ) ) as $row ) {
				$kind = (string) $row['event_type'];
				$note = (string) ( $row['snapshot']['cov'] ?? '' );
				if ( 'inspect' === $kind ) {
					// Only a change of the index status is an event.
					if ( '' === $note || $note === $last ) {
						continue;
					}
					$last = $note;
				} elseif ( ! in_array( $kind, array( 'index_request', 'crawl' ), true ) ) {
					continue;
				}
				$out[] = array(
					'date'  => get_date_from_gmt( (string) $row['occurred_at'], 'Y-m-d H:i' ),
					'kind'  => $kind,
					'title' => (string) $m['title'],
					'note'  => 'inspect' === $kind ? $note : '',
				);
			}
			foreach ( self::sends( (int) $m['id'] ) as $send ) {
				$out[] = $send + array( 'title' => (string) $m['title'] );
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( $b['date'], $a['date'] ) );
		return array_slice( $out, 0, $limit );
	}

	/**
	 * Last sends of a record; search engines notified in the same minute are one event.
	 *
	 * @return array<string, array{date: string, kind: string, note: string}>
	 */
	private static function sends( int $post_id ): array {
		$out = array();
		foreach ( class_exists( self::SUBMIT ) ? array( 'google', 'bing', 'indexnow' ) : array() as $provider ) {
			$send = ( self::SUBMIT )::last_send( $post_id, $provider );
			if ( ! $send ) {
				continue;
			}
			$date = (string) wp_date( 'Y-m-d H:i', $send['at'] );
			$kind = $send['ok'] ? 'sent' : 'send_failed';
			$note = ( self::SUBMIT )::provider_label( $provider ) . ( $send['ok'] ? '' : ' — ' . $send['message'] );
			$key  = $date . $kind;

			$out[ $key ] = array(
				'date' => $date,
				'kind' => $kind,
				'note' => isset( $out[ $key ] ) ? $out[ $key ]['note'] . ', ' . $note : $note,
			);
		}
		return $out;
	}
}
