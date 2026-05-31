<?php
/**
 * Google Calendar OAuth + item sync (Planner → Google).
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Google_Sync {

	public const SETTINGS_OPTION = 'fwpp_google_settings';
	public const TOKENS_OPTION   = 'fwpp_google_tokens';
	public const SCOPE           = 'https://www.googleapis.com/auth/calendar';

	/**
	 * @return array{client_id: string, client_secret: string, connected: bool, email: string}
	 */
	public static function get_settings(): array {
		$stored = get_option( self::SETTINGS_OPTION, array() );
		$tokens = get_option( self::TOKENS_OPTION, array() );

		$client_id = defined( 'FWPP_GOOGLE_CLIENT_ID' ) ? (string) FWPP_GOOGLE_CLIENT_ID : (string) ( $stored['client_id'] ?? '' );
		$secret    = defined( 'FWPP_GOOGLE_CLIENT_SECRET' ) ? (string) FWPP_GOOGLE_CLIENT_SECRET : (string) ( $stored['client_secret'] ?? '' );

		return array(
			'client_id'     => $client_id,
			'client_secret' => '' !== $secret ? '********' : '',
			'has_secret'    => '' !== $secret,
			'connected'     => ! empty( $tokens['refresh_token'] ),
			'email'         => (string) ( $tokens['email'] ?? '' ),
			'redirect_uri'  => self::redirect_uri(),
		);
	}

	public static function save_settings( string $client_id, string $client_secret ): void {
		$existing = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$existing['client_id'] = sanitize_text_field( $client_id );

		if ( '' !== $client_secret && '********' !== $client_secret ) {
			$existing['client_secret'] = $client_secret;
		}

		update_option( self::SETTINGS_OPTION, $existing, false );
	}

	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=fwpp-calendars&fwpp_google_callback=1' );
	}

	public static function is_configured(): bool {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$client_id = defined( 'FWPP_GOOGLE_CLIENT_ID' ) ? FWPP_GOOGLE_CLIENT_ID : ( $settings['client_id'] ?? '' );
		$secret    = defined( 'FWPP_GOOGLE_CLIENT_SECRET' ) ? FWPP_GOOGLE_CLIENT_SECRET : ( $settings['client_secret'] ?? '' );

		return '' !== $client_id && '' !== $secret;
	}

	public static function is_connected(): bool {
		$tokens = get_option( self::TOKENS_OPTION, array() );
		return is_array( $tokens ) && ! empty( $tokens['refresh_token'] );
	}

	public static function get_auth_url(): string {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$client_id = defined( 'FWPP_GOOGLE_CLIENT_ID' ) ? FWPP_GOOGLE_CLIENT_ID : (string) ( $settings['client_id'] ?? '' );

		return add_query_arg(
			array(
				'client_id'     => $client_id,
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => self::SCOPE,
				'access_type'   => 'offline',
				'prompt'        => 'consent',
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
	}

	public static function handle_oauth_callback(): void {
		if ( ! is_admin() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['fwpp_google_callback'] ) || empty( $_GET['code'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = sanitize_text_field( wp_unslash( (string) $_GET['code'] ) );
		$result = self::exchange_code( $code );

		$redirect = add_query_arg(
			array(
				'page'             => 'fwpp-calendars',
				'fwpp_google_done' => $result['success'] ? '1' : '0',
				'fwpp_google_msg'  => rawurlencode( $result['message'] ),
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * @return array{success: bool, message: string}
	 */
	private static function exchange_code( string $code ): array {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$client_id = defined( 'FWPP_GOOGLE_CLIENT_ID' ) ? FWPP_GOOGLE_CLIENT_ID : (string) ( $settings['client_id'] ?? '' );
		$secret    = defined( 'FWPP_GOOGLE_CLIENT_SECRET' ) ? FWPP_GOOGLE_CLIENT_SECRET : (string) ( $settings['client_secret'] ?? '' );

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $client_id,
					'client_secret' => $secret,
					'redirect_uri'  => self::redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'success' => false, 'message' => $response->get_error_message() );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['refresh_token'] ) && empty( $body['access_token'] ) ) {
			return array( 'success' => false, 'message' => (string) ( $body['error_description'] ?? 'OAuth failed.' ) );
		}

		$existing = get_option( self::TOKENS_OPTION, array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		if ( ! empty( $body['refresh_token'] ) ) {
			$existing['refresh_token'] = $body['refresh_token'];
		}
		$existing['access_token'] = (string) ( $body['access_token'] ?? '' );
		$existing['expires_at']  = time() + (int) ( $body['expires_in'] ?? 3600 );

		$profile = self::api_request( 'GET', 'https://www.googleapis.com/oauth2/v2/userinfo', $existing['access_token'] );
		if ( ! empty( $profile['email'] ) ) {
			$existing['email'] = sanitize_email( (string) $profile['email'] );
		}

		update_option( self::TOKENS_OPTION, $existing, false );

		return array( 'success' => true, 'message' => 'Google Calendar connected.' );
	}

	public static function disconnect(): void {
		delete_option( self::TOKENS_OPTION );
	}

	/**
	 * @return array<int, array{id: string, summary: string, primary: bool}>
	 */
	public static function list_calendars(): array {
		$data = self::api_request( 'GET', 'https://www.googleapis.com/calendar/v3/users/me/calendarList' );
		if ( empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return array();
		}

		$out = array();
		foreach ( $data['items'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$out[] = array(
				'id'      => (string) $item['id'],
				'summary' => (string) ( $item['summary'] ?? $item['id'] ),
				'primary' => ! empty( $item['primary'] ),
			);
		}

		return $out;
	}

	/**
	 * Sync one item to Google Calendar.
	 *
	 * @return array{success: bool, message: string, event_id?: string}
	 */
	public static function sync_item( int $post_id ): array {
		if ( ! self::is_connected() ) {
			return array( 'success' => false, 'message' => 'Google not connected.' );
		}

		$post = get_post( $post_id );
		if ( ! $post || Post_Types::ITEM !== $post->post_type ) {
			return array( 'success' => false, 'message' => 'Invalid item.' );
		}

		$meta       = Item_Meta::get( $post_id );
		$connection = self::connection_for_project( $meta['project_id'] );

		if ( null === $connection ) {
			return array( 'success' => false, 'message' => 'No synced calendar for this project.' );
		}

		$calendar_id = (string) ( $connection['google_calendar_id'] ?? 'primary' );
		$event_id    = (string) get_post_meta( $post_id, '_fwpp_google_event_id', true );
		$stored_cal  = (string) get_post_meta( $post_id, '_fwpp_google_calendar_id', true );

		if ( '' === $meta['due_date'] || in_array( $meta['status'], array( 'done', 'published' ), true ) ) {
			if ( '' !== $event_id && ( '' === $stored_cal || $stored_cal === $calendar_id ) ) {
				self::delete_event( $calendar_id, $event_id );
			}
			delete_post_meta( $post_id, '_fwpp_google_event_id' );
			delete_post_meta( $post_id, '_fwpp_google_calendar_id' );
			return array( 'success' => true, 'message' => 'Removed from Google Calendar.' );
		}

		$payload = self::build_event_payload( $post, $meta );

		if ( '' !== $event_id && $stored_cal === $calendar_id ) {
			$url    = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id );
			$result = self::api_request( 'PUT', $url, null, $payload );
		} else {
			$url    = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode( $calendar_id ) . '/events';
			$result = self::api_request( 'POST', $url, null, $payload );
		}

		if ( empty( $result['id'] ) ) {
			return array( 'success' => false, 'message' => (string) ( $result['error']['message'] ?? 'Sync failed.' ) );
		}

		update_post_meta( $post_id, '_fwpp_google_event_id', sanitize_text_field( (string) $result['id'] ) );
		update_post_meta( $post_id, '_fwpp_google_calendar_id', sanitize_text_field( $calendar_id ) );

		return array(
			'success'  => true,
			'message'  => 'Synced to Google Calendar.',
			'event_id' => (string) $result['id'],
		);
	}

	public static function unsync_item( int $post_id ): void {
		$event_id   = (string) get_post_meta( $post_id, '_fwpp_google_event_id', true );
		$calendar_id = (string) get_post_meta( $post_id, '_fwpp_google_calendar_id', true );

		if ( '' !== $event_id && '' !== $calendar_id && self::is_connected() ) {
			self::delete_event( $calendar_id, $event_id );
		}

		delete_post_meta( $post_id, '_fwpp_google_event_id' );
		delete_post_meta( $post_id, '_fwpp_google_calendar_id' );
	}

	/**
	 * @return array{synced: int, failed: int, messages: string[]}
	 */
	public static function sync_all(): array {
		$items = get_posts(
			array(
				'post_type'      => Post_Types::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => 500,
			)
		);

		$synced   = 0;
		$failed   = 0;
		$messages = array();

		foreach ( $items as $post ) {
			$result = self::sync_item( (int) $post->ID );
			if ( $result['success'] ) {
				++$synced;
			} else {
				++$failed;
				$messages[] = $post->post_title . ': ' . $result['message'];
			}
		}

		return array(
			'synced'   => $synced,
			'failed'   => $failed,
			'messages' => array_slice( $messages, 0, 10 ),
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function connection_for_project( int $project_id ): ?array {
		foreach ( Calendars::all() as $calendar ) {
			if ( empty( $calendar['sync_enabled'] ) || 'google' !== ( $calendar['provider'] ?? '' ) ) {
				continue;
			}
			$cal_project = (int) ( $calendar['project_id'] ?? 0 );
			if ( 0 === $cal_project || $cal_project === $project_id ) {
				return $calendar;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $meta Item meta.
	 * @return array<string, mixed>
	 */
	private static function build_event_payload( \WP_Post $post, array $meta ): array {
		$end_date = gmdate( 'Y-m-d', strtotime( $meta['due_date'] . ' +1 day' ) );
		$desc     = wp_strip_all_tags( $post->post_content );
		$desc    .= "\n\n— 4WP Planner";
		$desc    .= "\nType: " . ( Item_Meta::TYPES[ $meta['type'] ] ?? $meta['type'] );
		$desc    .= "\nStatus: " . ( Item_Meta::STATUSES[ $meta['status'] ] ?? $meta['status'] );
		if ( $meta['project_id'] > 0 ) {
			$project = get_post( $meta['project_id'] );
			if ( $project instanceof \WP_Post ) {
				$desc .= "\nProject: " . $project->post_title;
			}
		}

		return array(
			'summary'               => $post->post_title,
			'description'           => trim( $desc ),
			'start'                 => array( 'date' => $meta['due_date'] ),
			'end'                   => array( 'date' => $end_date ),
			'extendedProperties'    => array(
				'private' => array(
					'fwpp_item_id' => (string) $post->ID,
				),
			),
		);
	}

	private static function delete_event( string $calendar_id, string $event_id ): void {
		$url = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id );
		self::api_request( 'DELETE', $url );
	}

	/**
	 * @param array<string, mixed>|null $body JSON body.
	 * @return array<string, mixed>
	 */
	private static function api_request( string $method, string $url, ?string $access_token = null, ?array $body = null ): array {
		$token = $access_token ?: self::get_access_token();
		if ( '' === $token ) {
			return array( 'error' => array( 'message' => 'No access token.' ) );
		}

		$args = array(
			'timeout' => 20,
			'method'  => strtoupper( $method ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'error' => array( 'message' => $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );

		if ( 204 === $code || '' === $raw ) {
			return array( 'success' => true );
		}

		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	private static function get_access_token(): string {
		$tokens = get_option( self::TOKENS_OPTION, array() );
		if ( ! is_array( $tokens ) || empty( $tokens['refresh_token'] ) ) {
			return '';
		}

		if ( ! empty( $tokens['access_token'] ) && ! empty( $tokens['expires_at'] ) && (int) $tokens['expires_at'] > time() + 60 ) {
			return (string) $tokens['access_token'];
		}

		$settings  = get_option( self::SETTINGS_OPTION, array() );
		$client_id = defined( 'FWPP_GOOGLE_CLIENT_ID' ) ? FWPP_GOOGLE_CLIENT_ID : (string) ( $settings['client_id'] ?? '' );
		$secret    = defined( 'FWPP_GOOGLE_CLIENT_SECRET' ) ? FWPP_GOOGLE_CLIENT_SECRET : (string) ( $settings['client_secret'] ?? '' );

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => $client_id,
					'client_secret' => $secret,
					'refresh_token' => $tokens['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return '';
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			return '';
		}

		$tokens['access_token'] = (string) $body['access_token'];
		$tokens['expires_at']   = time() + (int) ( $body['expires_in'] ?? 3600 );
		update_option( self::TOKENS_OPTION, $tokens, false );

		return (string) $tokens['access_token'];
	}
}
