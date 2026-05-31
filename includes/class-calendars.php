<?php
/**
 * Calendar integrations (Google, ICS). Not a UI module — external sync layer.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Calendars {

	public const OPTION_KEY = 'fwpp_calendars';

	public const PROVIDERS = array(
		'google' => 'Google Calendar',
		'ics'    => 'ICS feed',
	);

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		return is_array( $stored ) ? array_values( $stored ) : array();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $calendar ) {
			if ( isset( $calendar['id'] ) && $calendar['id'] === $id ) {
				return $calendar;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $data Calendar payload.
	 * @return array<string, mixed>
	 */
	public static function save( array $data ): array {
		$calendars = self::all();
		$id        = ! empty( $data['id'] ) ? sanitize_key( (string) $data['id'] ) : 'cal_' . wp_generate_password( 8, false );

		$entry = array(
			'id'                 => $id,
			'label'              => sanitize_text_field( (string) ( $data['label'] ?? '' ) ),
			'provider'           => self::sanitize_provider( (string) ( $data['provider'] ?? 'google' ) ),
			'project_id'         => max( 0, (int) ( $data['project_id'] ?? 0 ) ),
			'ics_enabled'        => ! empty( $data['ics_enabled'] ),
			'sync_enabled'       => ! empty( $data['sync_enabled'] ),
			'google_calendar_id' => sanitize_text_field( (string) ( $data['google_calendar_id'] ?? 'primary' ) ),
		);

		$found = false;
		foreach ( $calendars as $i => $calendar ) {
			if ( $calendar['id'] === $id ) {
				$calendars[ $i ] = $entry;
				$found             = true;
				break;
			}
		}

		if ( ! $found ) {
			$calendars[] = $entry;
		}

		update_option( self::OPTION_KEY, $calendars, false );

		return $entry;
	}

	public static function delete( string $id ): bool {
		$calendars = array_values(
			array_filter(
				self::all(),
				static function ( array $calendar ) use ( $id ): bool {
					return ( $calendar['id'] ?? '' ) !== $id;
				}
			)
		);

		update_option( self::OPTION_KEY, $calendars, false );

		return true;
	}

	public static function ics_url( int $project_id = 0 ): string {
		if ( $project_id > 0 ) {
			return home_url( '/fwpp-calendar-' . $project_id . '.ics' );
		}

		return home_url( '/fwpp-calendar.ics' );
	}

	/**
	 * Google Calendar "create event" URL for a plan item.
	 */
	public static function google_add_url( string $title, string $due_date, string $details = '' ): string {
		if ( '' === $due_date || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due_date ) ) {
			return '';
		}

		$start = str_replace( '-', '', $due_date );
		$end   = gmdate( 'Ymd', strtotime( $due_date . ' +1 day' ) );

		return add_query_arg(
			array(
				'action'  => 'TEMPLATE',
				'text'    => $title,
				'dates'   => $start . '/' . $end,
				'details' => wp_strip_all_tags( $details ),
				'sf'      => 'true',
				'output'  => 'xml',
			),
			'https://calendar.google.com/calendar/render'
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function format_for_api(): array {
		return array_map(
			static function ( array $calendar ): array {
				$project_id = (int) ( $calendar['project_id'] ?? 0 );
				$project    = $project_id > 0 ? get_post( $project_id ) : null;

				return array(
					'id'                 => (string) ( $calendar['id'] ?? '' ),
					'label'              => (string) ( $calendar['label'] ?? '' ),
					'provider'           => (string) ( $calendar['provider'] ?? 'google' ),
					'provider_label'     => self::PROVIDERS[ $calendar['provider'] ?? '' ] ?? 'Google Calendar',
					'project_id'         => $project_id,
					'project'            => $project instanceof \WP_Post ? $project->post_title : '',
					'ics_enabled'        => ! empty( $calendar['ics_enabled'] ),
					'sync_enabled'       => ! empty( $calendar['sync_enabled'] ),
					'google_calendar_id' => (string) ( $calendar['google_calendar_id'] ?? 'primary' ),
					'ics_url'            => self::ics_url( $project_id ),
				);
			},
			self::all()
		);
	}

	public static function ics_feed( int $project_id = 0 ): string {
		$meta_query = array(
			array(
				'key'     => '_fwpp_due_date',
				'compare' => 'EXISTS',
			),
		);

		if ( $project_id > 0 ) {
			$meta_query[] = array(
				'key'   => '_fwpp_project_id',
				'value' => $project_id,
			);
		}

		$items = get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => 500,
				'meta_query'     => $meta_query,
			)
		);

		$name = $project_id > 0 ? '4WP Planner — Project ' . $project_id : '4WP Planner';

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//4WP Planner//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::ics_escape( $name ),
		);

		foreach ( $items as $post ) {
			$meta = Item_Meta::get( (int) $post->ID );
			if ( '' === $meta['due_date'] ) {
				continue;
			}

			$start   = str_replace( '-', '', $meta['due_date'] );
			$end     = gmdate( 'Ymd', strtotime( $meta['due_date'] . ' +1 day' ) );
			$summary = self::ics_escape( $post->post_title );
			$desc    = self::ics_escape( wp_strip_all_tags( $post->post_content ) );

			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:fwpp-' . $post->ID . '@4wp.dev';
			$lines[] = 'DTSTART;VALUE=DATE:' . $start;
			$lines[] = 'DTEND;VALUE=DATE:' . $end;
			$lines[] = 'SUMMARY:' . $summary;
			if ( '' !== $desc ) {
				$lines[] = 'DESCRIPTION:' . $desc;
			}
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		return implode( "\r\n", $lines ) . "\r\n";
	}

	private static function sanitize_provider( string $provider ): string {
		$provider = sanitize_key( $provider );
		return array_key_exists( $provider, self::PROVIDERS ) ? $provider : 'google';
	}

	private static function ics_escape( string $value ): string {
		return str_replace( array( '\\', ';', ',', "\n", "\r" ), array( '\\\\', '\\;', '\\,', '\\n', '' ), $value );
	}
}
