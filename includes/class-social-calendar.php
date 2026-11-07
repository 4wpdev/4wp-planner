<?php
/**
 * Month grid of 4WP Social, reused for entity projects (same markup and styles).
 * Optional: without 4WP Social the Overview falls back to the Planner calendar.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Social_Calendar {

	private const CALENDAR = '\ForWP\Social\Modules\Posting\Calendar';

	public static function available(): bool {
		return defined( 'FORWP_SOCIAL_PATH' ) && class_exists( self::CALENDAR )
			&& is_readable( FORWP_SOCIAL_PATH . 'views/partials/queue-month.php' );
	}

	public static function enqueue(): void {
		if ( ! self::available() || ! defined( 'FORWP_SOCIAL_URL' ) ) {
			return;
		}
		$css = FORWP_SOCIAL_PATH . 'assets/admin.css';
		wp_enqueue_style( 'forwp-social-admin', FORWP_SOCIAL_URL . 'assets/admin.css', array( 'dashicons' ), is_readable( $css ) ? (string) filemtime( $css ) : null );
	}

	/**
	 * Record ids of all entities of a project source.
	 *
	 * @return array<int, true>
	 */
	private static function ids_for_source( string $source ): array {
		$ids = array();
		foreach ( Entities::list( $source ) as $entity ) {
			foreach ( Products::material_ids( (string) $entity['slug'] ) as $id ) {
				$ids[ (int) $id ] = true;
			}
			if ( 'record' === $entity['kind'] ) {
				$ids[ (int) $entity['id'] ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Rendered month grid (4WP Social markup) for a project, plus day data.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function render( int $project_id, string $month ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$calendar = self::CALENDAR;
		$month    = $calendar::month( $month );
		$source   = (string) get_post_meta( $project_id, '_fwpp_entity_source', true ) ?: 'products';
		$ids      = self::ids_for_source( $source );

		$keep   = static function ( array $rows ) use ( $ids ): array {
			return array_values(
				array_filter(
					$rows,
					static function ( array $e ) use ( $ids ): bool {
						return isset( $ids[ (int) ( $e['post_id'] ?? 0 ) ] );
					}
				)
			);
		};
		$events = $keep( $calendar::events( $month ) );
		$site   = $keep( $calendar::site_events( $month ) );

		// Neighbour months for the leading / trailing days of the grid.
		$adjacent_events = array();
		$adjacent_site   = array();
		foreach ( array( '-1 month', '+1 month' ) as $shift ) {
			$m               = gmdate( 'Y-m', (int) strtotime( $month . '-01 ' . $shift ) );
			$adjacent_events = array_merge( $adjacent_events, $keep( $calendar::events( $m ) ) );
			$adjacent_site   = array_merge( $adjacent_site, $keep( $calendar::site_events( $m ) ) );
		}

		$month_url       = static function ( string $m ): string {
			return '#fwpp-month=' . $m;
		};
		$calendar_titles = true;

		ob_start();
		require FORWP_SOCIAL_PATH . 'views/partials/queue-month.php';
		$html = (string) ob_get_clean();

		return array(
			'month'  => $month,
			'html'   => $html,
			'events' => array_merge( $events, $adjacent_events ),
			'site'   => array_merge( $site, $adjacent_site ),
		);
	}
}
