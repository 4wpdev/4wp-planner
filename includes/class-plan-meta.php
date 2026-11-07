<?php
/**
 * Plan entity meta.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Plan_Meta {

	public const PERIODS = array(
		'weekly'    => 'Weekly',
		'monthly'   => 'Monthly',
		'quarterly' => 'Quarterly',
	);

	public const STATUSES = array(
		'draft'  => 'Draft',
		'active' => 'Active',
		'closed' => 'Closed',
	);

	/**
	 * Metric registry. Plugins extend via `forwp_planner_metrics`.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function metrics(): array {
		$base    = Metrics::all();
		$metrics = apply_filters( 'forwp_planner_metrics', $base );
		return is_array( $metrics ) ? $metrics : $base;
	}

	/**
	 * Metrics allowed as a goal (T1): outcome only.
	 *
	 * @return array<string, string> id => label
	 */
	public static function goal_metrics(): array {
		$out = array();
		foreach ( self::metrics() as $id => $metric ) {
			if ( isset( $metric['kind'] ) && 'outcome' === $metric['kind'] ) {
				$out[ (string) $id ] = (string) ( $metric['label'] ?? $id );
			}
		}
		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get( int $post_id ): array {
		$highlights = get_post_meta( $post_id, '_fwpp_highlights', true );
		$target     = get_post_meta( $post_id, '_fwpp_target', true );
		$fact       = get_post_meta( $post_id, '_fwpp_fact', true );

		return array(
			'project_id' => (int) get_post_meta( $post_id, '_fwpp_project_id', true ),
			'period'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_period', true ) ),
			'start_date' => (string) get_post_meta( $post_id, '_fwpp_start_date', true ),
			'end_date'   => (string) get_post_meta( $post_id, '_fwpp_end_date', true ),
			'status'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_plan_status', true ) ),
			'metric'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_metric', true ) ),
			'target'     => '' === $target ? null : (int) $target,
			'fact'       => '' === $fact ? null : (int) $fact,
			'highlights' => is_array( $highlights ) ? array_values( $highlights ) : array(),
		);
	}

	/**
	 * @param array<string, mixed> $data Meta payload.
	 */
	public static function update( int $post_id, array $data ): void {
		if ( array_key_exists( 'project_id', $data ) && null !== $data['project_id'] ) {
			update_post_meta( $post_id, '_fwpp_project_id', max( 0, (int) $data['project_id'] ) );
		}

		if ( array_key_exists( 'period', $data ) && null !== $data['period'] && '' !== (string) $data['period'] ) {
			$period = sanitize_key( (string) $data['period'] );
			update_post_meta( $post_id, '_fwpp_period', array_key_exists( $period, self::PERIODS ) ? $period : 'weekly' );
		}

		if ( array_key_exists( 'start_date', $data ) && null !== $data['start_date'] ) {
			$start = sanitize_text_field( (string) $data['start_date'] );
			update_post_meta( $post_id, '_fwpp_start_date', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ? $start : '' );
		}

		if ( array_key_exists( 'end_date', $data ) && null !== $data['end_date'] && '' !== trim( (string) $data['end_date'] ) ) {
			$end = sanitize_text_field( (string) $data['end_date'] );
			update_post_meta( $post_id, '_fwpp_end_date', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ? $end : '' );
		} elseif ( array_key_exists( 'start_date', $data ) || array_key_exists( 'period', $data ) ) {
			$meta  = self::get( $post_id );
			$start = $meta['start_date'];
			$period = $meta['period'] ?: 'weekly';
			if ( '' !== $start ) {
				update_post_meta( $post_id, '_fwpp_end_date', self::end_date_for_period( $start, $period ) );
			}
		}

		if ( array_key_exists( 'status', $data ) && null !== $data['status'] && '' !== (string) $data['status'] ) {
			$status = sanitize_key( (string) $data['status'] );
			update_post_meta( $post_id, '_fwpp_plan_status', array_key_exists( $status, self::STATUSES ) ? $status : 'draft' );
		}

		if ( array_key_exists( 'metric', $data ) && null !== $data['metric'] ) {
			$metric = sanitize_key( (string) $data['metric'] );
			update_post_meta( $post_id, '_fwpp_metric', array_key_exists( $metric, self::goal_metrics() ) ? $metric : '' );
		}

		foreach ( array( 'target', 'fact' ) as $key ) {
			if ( array_key_exists( $key, $data ) && null !== $data[ $key ] ) {
				$raw = trim( (string) $data[ $key ] );
				update_post_meta( $post_id, '_fwpp_' . $key, '' === $raw ? '' : max( 0, (int) $raw ) );
			}
		}

		if ( array_key_exists( 'highlights', $data ) && is_array( $data['highlights'] ) ) {
			$clean = array();
			foreach ( $data['highlights'] as $line ) {
				$line = sanitize_text_field( (string) $line );
				if ( '' !== $line ) {
					$clean[] = $line;
				}
			}
			update_post_meta( $post_id, '_fwpp_highlights', array_slice( $clean, 0, 3 ) );
		}
	}

	/**
	 * F1 for a plan: manual value wins; otherwise a provider (e.g. 4WP SEO Helper → GA4)
	 * may return it via `forwp_planner_metric_value`.
	 *
	 * @return array{value: int|null, source: string}
	 */
	public static function fact( int $post_id ): array {
		$meta = self::get( $post_id );
		if ( null !== $meta['fact'] ) {
			return array(
				'value'  => $meta['fact'],
				'source' => 'manual',
			);
		}
		if ( '' === $meta['metric'] || '' === $meta['start_date'] || '' === $meta['end_date'] || $meta['start_date'] > wp_date( 'Y-m-d' ) ) {
			return array(
				'value'  => null,
				'source' => '',
			);
		}
		/**
		 * Metric value for a period. Return int, or null to keep manual input.
		 *
		 * @param int|null $value  Value.
		 * @param string   $metric Metric slug.
		 * @param string   $start  Y-m-d.
		 * @param string   $end    Y-m-d.
		 */
		$value = apply_filters( 'forwp_planner_metric_value', null, $meta['metric'], $meta['start_date'], $meta['end_date'] );
		return array(
			'value'  => null === $value ? null : (int) $value,
			'source' => null === $value ? '' : 'auto',
		);
	}

	/**
	 * T2 — Top Record: best fact among closed plans with the same period and metric.
	 *
	 * @return array{value: int|null, plan_id: int, plan: string}
	 */
	public static function top_record( int $post_id, string $period, string $metric ): array {
		$record = array(
			'value'   => null,
			'plan_id' => 0,
			'plan'    => '',
		);

		if ( '' === $metric ) {
			return $record;
		}

		$ids = get_posts(
			array(
				'post_type'      => Post_Types::PLAN,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'post__not_in'   => array( $post_id ),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => '_fwpp_plan_status',
						'value' => 'closed',
					),
					array(
						'key'   => '_fwpp_period',
						'value' => $period,
					),
					array(
						'key'   => '_fwpp_metric',
						'value' => $metric,
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			$fact = self::fact( (int) $id )['value'];
			if ( null === $fact ) {
				continue;
			}
			if ( null === $record['value'] || (int) $fact > $record['value'] ) {
				$record = array(
					'value'   => (int) $fact,
					'plan_id' => (int) $id,
					'plan'    => get_the_title( (int) $id ),
				);
			}
		}

		return $record;
	}

	/**
	 * 3T5F report for a plan. F3–F5 arrive with metric providers (stage 3).
	 *
	 * @return array<string, mixed>
	 */
	public static function report( int $post_id ): array {
		$meta    = self::get( $post_id );
		$period  = $meta['period'] ?: 'weekly';
		$metrics = self::metrics();
		$record  = self::top_record( $post_id, $period, $meta['metric'] );
		$target  = $meta['target'];
		$f1      = self::fact( $post_id );
		$fact    = $f1['value'];

		return array(
			'metric'       => $meta['metric'],
			'metric_label' => (string) ( $metrics[ $meta['metric'] ]['label'] ?? '' ),
			't1_target'    => $target,
			't2_record'    => $record['value'],
			't2_plan_id'   => $record['plan_id'],
			't2_plan'      => $record['plan'],
			't3_highlights' => $meta['highlights'],
			'f1_fact'      => $fact,
			'f1_source'    => $f1['source'],
			'f2_fact_qa'   => ( null !== $target && $target > 0 && null !== $fact ) ? round( $fact / $target * 100, 1 ) : null,
			'f3_forecast'  => null,
			'f4_forecast_qa' => null,
			'f5_funnel'    => Series_Stats::funnel_for_plan( $post_id ),
		);
	}

	public static function end_date_for_period( string $start_date, string $period ): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			return '';
		}

		$ts = strtotime( $start_date . ' UTC' );
		if ( false === $ts ) {
			return '';
		}

		switch ( $period ) {
			case 'monthly':
				return gmdate( 'Y-m-d', strtotime( '+1 month -1 day', $ts ) );
			case 'quarterly':
				return gmdate( 'Y-m-d', strtotime( '+3 months -1 day', $ts ) );
			case 'weekly':
			default:
				return gmdate( 'Y-m-d', strtotime( '+6 days', $ts ) );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function format_plan( \WP_Post $post ): array {
		$meta    = self::get( (int) $post->ID );
		$project = $meta['project_id'] > 0 ? get_post( $meta['project_id'] ) : null;

		$item_count = count(
			get_posts(
				array(
					'post_type'      => Post_Types::ITEM,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array(
						array(
							'key'   => '_fwpp_plan_id',
							'value' => $post->ID,
						),
					),
				)
			)
		);

		$period = $meta['period'] ?: 'weekly';
		$status = $meta['status'] ?: 'draft';

		return array(
			'id'           => (int) $post->ID,
			'title'        => $post->post_title,
			'notes'        => $post->post_content,
			'project_id'   => $meta['project_id'],
			'project'      => $project instanceof \WP_Post ? $project->post_title : '',
			'period'       => $period,
			'period_label' => self::PERIODS[ $period ] ?? 'Weekly',
			'start_date'   => $meta['start_date'],
			'end_date'     => $meta['end_date'],
			'status'       => $status,
			'status_label' => self::STATUSES[ $status ] ?? 'Draft',
			'item_count'   => $item_count,
			'metric'       => $meta['metric'],
			'target'       => $meta['target'],
			'fact'         => $meta['fact'],
			'highlights'   => $meta['highlights'],
			'report'       => self::report( (int) $post->ID ),
		);
	}
}
