<?php
/**
 * Main reach metric per platform from 4WP Social analytics: views (YouTube, TikTok, Facebook),
 * reach (Instagram), impressions (LinkedIn). One goal metric per platform, never summed together.
 *
 * Reads only the daily rows 4WP Social already stored (its own daily sync); no platform API calls here.
 * Without 4WP Social the metrics are not listed and plans stay manual.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Social_Metrics {

	private const PREFIX    = 'video_views_';
	private const ANALYTICS = '\ForWP\Social\Modules\Analytics\Analytics';
	private const STORE     = '\ForWP\Social\Modules\Analytics\Metrics_Store';
	private const DAILY     = '\ForWP\Social\Contracts\Analytics_Daily_Interface';

	/** Site analytics is not a video platform. */
	private const SKIP = array( 'analytics.google.com' );

	public static function boot(): void {
		add_filter( 'forwp_planner_metrics', array( self::class, 'register' ) );
		add_filter( 'forwp_planner_metric_value', array( self::class, 'value' ), 10, 4 );
	}

	/**
	 * Platforms with a daily reach metric: metric slug => [source slug, label, stored key, key label].
	 * Views keep the `video_views_` slug; other platforms use their chart metric (`social_<key>_`).
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function platforms(): array {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		if ( ! class_exists( self::ANALYTICS ) || ! class_exists( self::STORE ) || ! interface_exists( self::DAILY ) ) {
			return $out;
		}
		$daily = ltrim( self::DAILY, '\\' );
		foreach ( call_user_func( array( self::ANALYTICS, 'sources' ) ) as $slug => $source ) {
			if ( in_array( $slug, self::SKIP, true ) || ! $source instanceof $daily ) {
				continue;
			}
			$defs = $source->metrics();
			$key  = isset( $defs['views'] ) ? 'views' : '';
			if ( '' === $key ) {
				foreach ( $defs as $k => $def ) {
					if ( ! empty( $def['chart'] ) ) {
						$key = (string) $k;
						break;
					}
				}
			}
			if ( '' === $key ) {
				continue;
			}
			$base   = sanitize_key( str_replace( '.', '_', (string) $slug ) );
			$id     = 'views' === $key ? self::PREFIX . $base : 'social_' . sanitize_key( $key ) . '_' . $base;
			$out[ $id ] = array( (string) $slug, (string) $source->label(), $key, (string) ( $defs[ $key ]['label'] ?? ucfirst( $key ) ) );
		}
		return $out;
	}

	/**
	 * @param array<string, array<string, string>> $metrics Planner registry.
	 * @return array<string, array<string, string>>
	 */
	public static function register( $metrics ) {
		$metrics = is_array( $metrics ) ? $metrics : array();
		foreach ( self::platforms() as $id => $platform ) {
			$metrics[ $id ] = array(
				/* translators: 1: metric, e.g. Views; 2: platform, e.g. YouTube */
				'label'       => sprintf( __( '%1$s · %2$s', '4wp-planner' ), $platform[3], $platform[1] ),
				'kind'        => 'outcome',
				'source'      => 'plugin',
				'provider'    => '4wp-social',
				'unit'        => strtolower( $platform[3] ),
				'aggregation' => 'sum',
				'description' => __( 'Daily values stored by 4WP Social analytics, summed for the plan period.', '4wp-planner' ),
			);
		}
		return $metrics;
	}

	/**
	 * Sum of the platform's daily metric for the period, or the given value when there are no stored days.
	 *
	 * @param int|null $value  Value from an earlier provider.
	 * @param string   $metric Metric slug.
	 * @param string   $start  Y-m-d.
	 * @param string   $end    Y-m-d.
	 * @return int|null
	 */
	public static function value( $value, $metric, $start, $end ) {
		$platforms = self::platforms();
		if ( null !== $value || ! isset( $platforms[ $metric ] ) ) {
			return $value;
		}
		$rows = call_user_func( array( self::STORE, 'rows' ), $platforms[ $metric ][0], (string) $start, (string) $end );
		if ( ! $rows ) {
			return $value;
		}
		$sum = 0.0;
		foreach ( $rows as $day ) {
			$sum += (float) ( $day[ $platforms[ $metric ][2] ] ?? 0 );
		}
		return (int) round( $sum );
	}
}
