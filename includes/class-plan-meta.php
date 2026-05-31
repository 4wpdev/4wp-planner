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
	 * @return array<string, mixed>
	 */
	public static function get( int $post_id ): array {
		return array(
			'project_id' => (int) get_post_meta( $post_id, '_fwpp_project_id', true ),
			'period'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_period', true ) ),
			'start_date' => (string) get_post_meta( $post_id, '_fwpp_start_date', true ),
			'end_date'   => (string) get_post_meta( $post_id, '_fwpp_end_date', true ),
			'status'     => sanitize_key( (string) get_post_meta( $post_id, '_fwpp_plan_status', true ) ),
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

		if ( array_key_exists( 'end_date', $data ) && null !== $data['end_date'] ) {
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
		);
	}
}
