<?php
/**
 * Content Publish Plan — publish-hub scripts/audit/plan.json (plan.py output) plus manual edits.
 *
 * The plan lives in the hub: what is published is what the hub plan says.
 * Edits (queue / remove / add) are written straight into plan.json:
 * local file next to FWPP_GAPS_FILE in development, else GitHub via the 4WP Drive client.
 * plan.py keeps "pinned" items and never re-plans "removed" pairs.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Publish_Plan {

	private const REPO_PATH = 'scripts/audit/plan.json';

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		$can_edit = static function (): bool {
			return current_user_can( 'manage_options' );
		};

		register_rest_route(
			'fwpp/v1',
			'/publish-plan',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_get' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
			)
		);
		register_rest_route(
			'fwpp/v1',
			'/publish-plan/item',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_item' ),
				'permission_callback' => $can_edit,
				'args'                => array(
					'action'   => array(
						'required' => true,
						'enum'     => array( 'queue', 'unqueue', 'remove', 'add', 'cancel', 'reschedule', 'unapprove' ),
					),
					'date'     => array(
						'required' => true,
						'type'     => 'string',
						'pattern'  => '^\d{4}-\d{2}-\d{2}$',
					),
					'package'  => array(
						'required' => true,
						'type'     => 'string',
					),
					'platform' => array(
						'required' => true,
						'type'     => 'string',
					),
					'to'       => array(
						'type'    => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
					),
					'time'     => array(
						'type'    => 'string',
						'pattern' => '^(\d{2}:\d{2})?$',
					),
				),
			)
		);
		register_rest_route(
			'fwpp/v1',
			'/publish-plan/regenerate',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_regenerate' ),
				'permission_callback' => $can_edit,
				'args'                => array(
					'days' => array(
						'type'    => 'integer',
						'default' => 7,
						'minimum' => 1,
						'maximum' => 31,
					),
				),
			)
		);
	}

	/** Local plan.json (development only), or ''. */
	private static function local_file(): string {
		return defined( 'FWPP_GAPS_FILE' ) ? dirname( (string) FWPP_GAPS_FILE ) . '/plan.json' : '';
	}

	/** Edits need Drive (hub) and Social (platforms, queue). */
	private static function can_edit(): bool {
		return current_user_can( 'manage_options' ) && ! Playbook::missing_dependencies();
	}

	/** Regenerate runs the hub scripts: development only. */
	private static function can_regenerate(): bool {
		return self::can_edit() && Gaps::can_sync() && '' !== Gaps::python();
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_get() {
		$data = self::read();
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return rest_ensure_response( self::decorate( $data['plan'], $data['source'] ) );
	}

	/**
	 * Admin extras: icons, packaged candidates for "add", repo link base, flags.
	 *
	 * @param array<string, mixed> $plan   Plan.
	 * @param string               $source Where it was read from.
	 * @return array<string, mixed>
	 */
	private static function decorate( array $plan, string $source ): array {
		$platforms = array();
		$types     = array();
		foreach ( (array) $plan['days'] as $day ) {
			foreach ( (array) ( $day['items'] ?? array() ) as $item ) {
				$platforms[] = (string) ( $item['platform'] ?? '' );
				$types[]     = (string) ( $item['type'] ?? '' );
			}
		}

		foreach ( $plan['days'] as &$pday ) {
			foreach ( $pday['items'] as &$pitem ) {
				if ( 'scheduled' === ( $pitem['status'] ?? '' ) ) {
					$job               = self::social_job( (int) ( $pitem['post_id'] ?? 0 ), (string) $pitem['platform'] );
					$pitem['approved'] = $job && method_exists( '\ForWP\Social\Modules\Posting\Job_Repository', 'is_approved' )
						&& ! empty( \ForWP\Social\Modules\Posting\Job_Repository::options( $job )['approved'] );
					if ( $job ) {
						$pitem['run_at'] = gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $job->run_at . ' UTC' ) );
					}
				}
				if ( ! empty( $pitem['run_at'] ) ) {
					$t                   = strtotime( (string) $pitem['run_at'] );
					$pitem['run_date'] = wp_date( 'Y-m-d', $t );
					$pitem['run_time'] = wp_date( 'H:i', $t );
				}
			}
			unset( $pitem );
		}
		unset( $pday );

		$candidates = array();
		$gaps       = Gaps::get();
		if ( ! is_wp_error( $gaps ) ) {
			foreach ( (array) $gaps['items'] as $item ) {
				foreach ( (array) ( $item['packaged'] ?? array() ) as $platform ) {
					$candidates[] = array(
						'package'  => (string) $item['package'],
						'platform' => (string) $platform,
						'title'    => (string) ( $item['title'] ?? $item['package'] ),
						'type'     => (string) ( $item['type'] ?? '' ),
						'series'   => $item['series'] ?? null,
					);
					$platforms[]  = (string) $platform;
				}
			}
		}

		$plan['source']         = $source;
		$plan['candidates']     = $candidates;
		$plan['repo_url']       = self::repo_url();
		$plan['can_edit']       = self::can_edit();
		$plan['can_regenerate'] = self::can_regenerate();
		$plan['icons']          = Gaps::icons( array_values( array_unique( array_filter( $platforms ) ) ) );
		$plan['type_icons']     = Gaps::type_icons( array_values( array_unique( array_filter( $types ) ) ) );

		return $plan;
	}

	/** https://github.com/owner/repo/tree/branch/ for source links, or ''. */
	private static function repo_url(): string {
		if ( ! class_exists( '\ForWP\Drive\Admin\GitHub_Settings' ) ) {
			return '';
		}
		$cfg = \ForWP\Drive\Admin\GitHub_Settings::get_public();
		if ( empty( $cfg['owner'] ) || empty( $cfg['repo'] ) ) {
			return '';
		}
		return 'https://github.com/' . rawurlencode( (string) $cfg['owner'] ) . '/' . rawurlencode( (string) $cfg['repo'] ) . '/tree/' . rawurlencode( (string) ( $cfg['branch'] ?? 'main' ) ) . '/';
	}

	/**
	 * Queue / unqueue / remove / add one plan item, then write plan.json back to the hub.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_item( WP_REST_Request $request ) {
		if ( ! self::can_edit() ) {
			return new WP_Error( 'fwpp_plan_readonly', __( 'Plan is read-only: 4WP Drive and 4WP Social must be active.', '4wp-planner' ), array( 'status' => 403 ) );
		}

		$data = self::read();
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$plan     = $data['plan'];
		$action   = (string) $request['action'];
		$date     = (string) $request['date'];
		$package  = sanitize_text_field( (string) $request['package'] );
		$platform = sanitize_text_field( (string) $request['platform'] );
		$found    = false;

		if ( 'add' === $action ) {
			$entry = self::packaged_entry( $package, $platform );
			if ( is_wp_error( $entry ) ) {
				return $entry;
			}
			foreach ( $plan['days'] as $day ) {
				foreach ( (array) $day['items'] as $item ) {
					if ( $item['package'] === $package && $item['platform'] === $platform ) {
						return new WP_Error( 'fwpp_plan_dupe', __( 'Already in the plan.', '4wp-planner' ), array( 'status' => 409 ) );
					}
				}
			}
			$plan['removed'] = array_values(
				array_filter(
					(array) ( $plan['removed'] ?? array() ),
					static fn( $r ): bool => ! ( $r['package'] === $package && $r['platform'] === $platform )
				)
			);
			if ( ! empty( $request['time'] ) ) {
				$job = self::create_job( $entry, $date, (string) $request['time'] );
				if ( is_wp_error( $job ) ) {
					return $job;
				}
				$entry           = array_merge( $entry, $job );
				$entry['time']   = (string) $request['time'];
				$entry['queued'] = true;
			}
			foreach ( $plan['days'] as &$day ) {
				if ( $day['date'] === $date ) {
					$day['items'][] = $entry;
					$found          = true;
				}
			}
			unset( $day );
			if ( ! $found ) {
				$plan['days'][] = array(
					'date'  => $date,
					'items' => array( $entry ),
				);
				usort( $plan['days'], static fn( $a, $b ): int => strcmp( $a['date'], $b['date'] ) );
				$found = true;
			}
		} else {
			foreach ( $plan['days'] as &$day ) {
				if ( $day['date'] !== $date ) {
					continue;
				}
				foreach ( $day['items'] as $i => &$item ) {
					if ( $item['package'] !== $package || $item['platform'] !== $platform ) {
						continue;
					}
					if ( 'unapprove' === $action ) {
						$res = self::job_approve( (int) ( $item['post_id'] ?? 0 ), $platform, false );
						if ( is_wp_error( $res ) ) {
							return $res;
						}
						$found = true;
						break;
					}
					if ( 'reschedule' === $action ) {
						$to   = (string) ( $request['to'] ?: $date );
						$time = (string) ( $request['time'] ?: '' );
						$ts   = self::reschedule_job( (int) ( $item['post_id'] ?? 0 ), $platform, $to, $time );
						if ( is_wp_error( $ts ) ) {
							return $ts;
						}
						$found          = true;
						$item['run_at'] = gmdate( 'Y-m-d\TH:i:s+00:00', $ts );
						if ( $to !== $date ) {
							$move = $item;
							unset( $day['items'][ $i ] );
							$day['items'] = array_values( $day['items'] );
						}
						break;
					}
					if ( 'cancel' === $action ) {
						$cancel = self::cancel_job( (int) ( $item['post_id'] ?? 0 ), $platform );
						if ( is_wp_error( $cancel ) ) {
							return $cancel;
						}
						$action = 'remove';
					} elseif ( 'scheduled' === ( $item['status'] ?? '' ) ) {
						return new WP_Error( 'fwpp_plan_scheduled', __( 'Already scheduled in 4WP Social: change it there.', '4wp-planner' ), array( 'status' => 409 ) );
					}
					$found = true;
					if ( 'remove' === $action ) {
						unset( $day['items'][ $i ] );
						$day['items']      = array_values( $day['items'] );
						$plan['removed']   = (array) ( $plan['removed'] ?? array() );
						$plan['removed'][] = array(
							'package'  => $package,
							'platform' => $platform,
							'date'     => $date,
						);
					} elseif ( 'queue' === $action ) {
						$job = self::create_job( $item, (string) ( $request['to'] ?: $date ), (string) $request['time'] );
						if ( is_wp_error( $job ) ) {
							return $job;
						}
						$item = array_merge( $item, $job );
						$item['queued'] = true;
						$item['pinned'] = true;
						if ( ! empty( $request['time'] ) ) {
							$item['time'] = (string) $request['time'];
						}
						if ( ! empty( $request['to'] ) && $request['to'] !== $date ) {
							$move = $item;
							unset( $day['items'][ $i ] );
							$day['items'] = array_values( $day['items'] );
						}
					} else {
						unset( $item['queued'] );
						if ( empty( $item['added'] ) ) {
							unset( $item['pinned'] );
						}
					}
					break;
				}
				unset( $item );
			}
			unset( $day );
			if ( isset( $move ) ) {
				$plan = self::put_on_day( $plan, (string) $request['to'], $move );
			}
		}

		if ( ! $found ) {
			return new WP_Error( 'fwpp_plan_item', __( 'Item not found in the plan.', '4wp-planner' ), array( 'status' => 404 ) );
		}

		$saved = self::write( $plan, $data, sprintf( 'Publish plan: %s %s → %s (%s)', $action, $package, $platform, $date ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$fresh = self::read();
		return is_wp_error( $fresh ) ? $fresh : rest_ensure_response( self::decorate( $fresh['plan'], $fresh['source'] ) );
	}

	/**
	 * Append an item to a day, creating the day if needed.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @param array<string, mixed> $item Item.
	 * @return array<string, mixed>
	 */
	private static function put_on_day( array $plan, string $date, array $item ): array {
		foreach ( $plan['days'] as &$day ) {
			if ( $day['date'] === $date ) {
				$day['items'][] = $item;
				return $plan;
			}
		}
		unset( $day );
		$plan['days'][] = array(
			'date'  => $date,
			'items' => array( $item ),
		);
		usort( $plan['days'], static fn( $a, $b ): int => strcmp( $a['date'], $b['date'] ) );
		return $plan;
	}

	/**
	 * Move a queued 4WP Social job to a new site-local date and time.
	 *
	 * @return int|WP_Error New UTC timestamp.
	 */
	private static function reschedule_job( int $post_id, string $platform, string $date, string $time ) {
		if ( '' === $time ) {
			return new WP_Error( 'fwpp_plan_time', __( 'Set the time.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		if ( ! $post_id || ! class_exists( '\\ForWP\\Social\\Modules\\Posting\\Job_Repository' ) ) {
			return new WP_Error( 'fwpp_plan_resched', __( 'No 4WP Social job to reschedule.', '4wp-planner' ), array( 'status' => 404 ) );
		}
		$repo = new \ForWP\Social\Modules\Posting\Job_Repository();
		$job  = $repo->latest( $post_id, $platform );
		if ( ! $job || ! \ForWP\Social\Modules\Posting\Job_Repository::is_actionable( $job ) ) {
			return new WP_Error( 'fwpp_plan_resched_done', __( 'Job is posted, running or missing: cannot reschedule.', '4wp-planner' ), array( 'status' => 409 ) );
		}
		try {
			$ts = ( new \DateTimeImmutable( $date . ' ' . $time, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return new WP_Error( 'fwpp_plan_time', __( 'Bad date or time.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		$repo->update( (int) $job->id, array( 'run_at' => gmdate( 'Y-m-d H:i:s', $ts ) ) );
		if ( method_exists( $repo, 'approve' ) ) {
			$repo->approve( (int) $job->id, true );
		}
		return $ts;
	}

	/**
	 * Create an approved 4WP Social job for a plan item at a site-local date and time.
	 *
	 * @param array<string, mixed> $item Plan item.
	 * @return array<string, mixed>|WP_Error Item fields to merge (status, run_at, approved).
	 */
	private static function create_job( array $item, string $date, string $time ) {
		if ( '' === $time ) {
			return new WP_Error( 'fwpp_plan_time', __( 'Set the time.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		$post_id = (int) ( $item['post_id'] ?? 0 );
		if ( ! $post_id ) {
			return new WP_Error( 'fwpp_plan_no_post', __( 'Not on the site yet: no post to publish.', '4wp-planner' ), array( 'status' => 422 ) );
		}
		if ( ! class_exists( '\\ForWP\\Social\\Modules\\Posting\\Job_Repository' ) ) {
			return new WP_Error( 'fwpp_plan_no_social', __( '4WP Social is not active.', '4wp-planner' ), array( 'status' => 424 ) );
		}
		try {
			$ts = ( new \DateTimeImmutable( $date . ' ' . $time, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return new WP_Error( 'fwpp_plan_time', __( 'Bad date or time.', '4wp-planner' ), array( 'status' => 400 ) );
		}
		$repo = new \ForWP\Social\Modules\Posting\Job_Repository();
		$job  = $repo->latest( $post_id, (string) $item['platform'] );
		if ( $job && \ForWP\Social\Modules\Posting\Job_Repository::is_actionable( $job ) ) {
			$repo->update( (int) $job->id, array( 'run_at' => gmdate( 'Y-m-d H:i:s', $ts ) ) );
			$repo->approve( (int) $job->id, true );
		} else {
			$id = $repo->create( $post_id, (string) $item['platform'], $ts, \ForWP\Social\Modules\Posting\Job_Repository::SOURCE_PACKAGE, array( 'approved' => true ) );
			if ( ! $id ) {
				return new WP_Error( 'fwpp_plan_job', __( 'Could not create the 4WP Social job.', '4wp-planner' ), array( 'status' => 500 ) );
			}
		}
		return array(
			'status'   => 'scheduled',
			'run_at'   => gmdate( 'Y-m-d\TH:i:s+00:00', $ts ),
			'approved' => true,
		);
	}

	/**
	 * Set the approval flag on the 4WP Social job of a post on a platform.
	 *
	 * @return true|WP_Error
	 */
	private static function job_approve( int $post_id, string $platform, bool $approved ) {
		$job = self::social_job( $post_id, $platform );
		if ( ! $job || ! method_exists( '\ForWP\Social\Modules\Posting\Job_Repository', 'approve' ) ) {
			return new WP_Error( 'fwpp_plan_approve', __( 'No 4WP Social job found.', '4wp-planner' ), array( 'status' => 404 ) );
		}
		( new \ForWP\Social\Modules\Posting\Job_Repository() )->approve( (int) $job->id, $approved );
		return true;
	}

	/** Latest 4WP Social job of a post on a platform, or null. */
	private static function social_job( int $post_id, string $platform ): ?object {
		if ( ! $post_id || ! class_exists( '\ForWP\Social\Modules\Posting\Job_Repository' ) ) {
			return null;
		}
		return ( new \ForWP\Social\Modules\Posting\Job_Repository() )->latest( $post_id, $platform );
	}

	/**
	 * Delete the 4WP Social job of a post on a platform (not yet posted).
	 *
	 * @return true|WP_Error
	 */
	private static function cancel_job( int $post_id, string $platform ) {
		if ( ! $post_id || ! class_exists( '\ForWP\Social\Modules\Posting\Job_Repository' ) ) {
			return new WP_Error( 'fwpp_plan_cancel', __( 'No 4WP Social job to cancel.', '4wp-planner' ), array( 'status' => 404 ) );
		}
		$repo = new \ForWP\Social\Modules\Posting\Job_Repository();
		$job  = $repo->latest( $post_id, $platform );
		if ( ! $job ) {
			return true;
		}
		if ( ! \ForWP\Social\Modules\Posting\Job_Repository::is_actionable( $job ) ) {
			return new WP_Error( 'fwpp_plan_cancel_done', __( 'Already posted or running: cannot cancel.', '4wp-planner' ), array( 'status' => 409 ) );
		}
		$repo->delete( (int) $job->id );
		return true;
	}

	/**
	 * Plan entry for a packaged material on a platform (status ready + platform file present).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function packaged_entry( string $package, string $platform ) {
		$gaps = Gaps::get();
		if ( is_wp_error( $gaps ) ) {
			return $gaps;
		}
		foreach ( (array) $gaps['items'] as $item ) {
			if ( (string) $item['package'] !== $package ) {
				continue;
			}
			if ( ! in_array( $platform, (array) ( $item['packaged'] ?? array() ), true ) ) {
				break;
			}
			return array(
				'platform' => $platform,
				'package'  => $package,
				'title'    => $item['title'] ?? null,
				'type'     => $item['type'] ?? '',
				'series'   => $item['series'] ?? null,
				'episode'  => $item['episode'] ?? null,
				'status'   => $item['platforms'][ $platform ] ?? 'ready',
				'path'     => $item['path'] ?? '',
				'url'      => $item['url'] ?? null,
				'post_id'  => $item['post_id'] ?? null,
				'packaged' => true,
				'pinned'   => true,
				'added'    => true,
			);
		}
		return new WP_Error( 'fwpp_plan_not_packaged', __( 'Only packaged materials can be added (status ready and the platform file in the hub).', '4wp-planner' ), array( 'status' => 422 ) );
	}

	/**
	 * Development: export what the site already has planned, rebuild gaps.json, then plan.json.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_regenerate( WP_REST_Request $request ) {
		if ( ! self::can_regenerate() ) {
			return new WP_Error( 'fwpp_plan_regen_off', __( 'Regenerate works only in development with FWPP_GAPS_FILE and python3.', '4wp-planner' ), array( 'status' => 403 ) );
		}

		$dir   = dirname( (string) FWPP_GAPS_FILE );
		$saved = self::write_scheduled( $dir . '/scheduled.json' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$python = escapeshellarg( Gaps::python() );
		$log    = array();
		foreach ( array( 'gaps.py' => '', 'plan.py' => ' --days ' . (int) $request['days'] ) as $script => $args ) {
			$lines = array();
			$code  = 0;
			exec( $python . ' ' . escapeshellarg( $dir . '/' . $script ) . $args . ' 2>&1', $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
			if ( 0 !== $code ) {
				return new WP_Error( 'fwpp_plan_regen_run', $script . ': ' . implode( ' ', $lines ), array( 'status' => 500 ) );
			}
			$log = array_merge( $log, $lines );
		}

		$fresh = self::read();
		if ( is_wp_error( $fresh ) ) {
			return $fresh;
		}
		$out        = self::decorate( $fresh['plan'], $fresh['source'] );
		$out['log'] = implode( "\n", $log );
		return rest_ensure_response( $out );
	}

	/**
	 * scheduled.json: 4WP Social queue (post × platform × run_at) + future site posts.
	 *
	 * @return true|WP_Error
	 */
	private static function write_scheduled( string $file ) {
		$jobs = array();
		if ( class_exists( '\ForWP\Social\Modules\Posting\Calendar' ) ) {
			foreach ( \ForWP\Social\Modules\Posting\Calendar::scheduled( '', 1000 ) as $row ) {
				$jobs[] = array(
					'post_id'  => (int) $row['post_id'],
					'platform' => (string) $row['platform'],
					'status'   => (string) $row['status'],
					'run_at'   => (string) $row['run_at'],
					'title'    => (string) ( $row['title'] ?? '' ),
				);
			}
		}

		$posts = array();
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		foreach ( get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'future',
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'ASC',
			)
		) as $post ) {
			$posts[] = array(
				'post_id' => (int) $post->ID,
				'type'    => (string) $post->post_type,
				'slug'    => (string) $post->post_name,
				'date'    => (string) $post->post_date_gmt,
				'title'   => get_the_title( $post ),
			);
		}

		$json = wp_json_encode(
			array(
				'schema'       => 1,
				'generated_at' => gmdate( 'Y-m-d\TH:i:s+00:00' ),
				'jobs'         => $jobs,
				'posts'        => $posts,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		if ( false === file_put_contents( $file, str_replace( '    ', '  ', (string) $json ) . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'fwpp_plan_sched_write', __( 'Could not write scheduled.json.', '4wp-planner' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * @return array{plan: array<string, mixed>, source: string, sha: string}|WP_Error
	 */
	private static function read() {
		$raw    = null;
		$sha    = '';
		$source = '';

		$file = self::local_file();
		if ( '' !== $file && is_readable( $file ) ) {
			$raw    = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$source = $file;
		}

		if ( null === $raw ) {
			if ( ! class_exists( '\ForWP\Drive\Api\GitHub_Client' ) ) {
				return new WP_Error( 'fwpp_plan_no_drive', __( '4WP Drive is not active: plan.json cannot be read from GitHub.', '4wp-planner' ), array( 'status' => 424 ) );
			}
			$source = (string) apply_filters( 'fwpp_publish_plan_path', self::REPO_PATH );
			$res    = ( new \ForWP\Drive\Api\GitHub_Client() )->get_file( $source );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'fwpp_plan_read', $res->get_error_message(), array( 'status' => 502 ) );
			}
			$raw = $res['content'];
			$sha = $res['sha'];
		}

		$plan = json_decode( (string) $raw, true );
		if ( ! is_array( $plan ) || ! isset( $plan['days'] ) ) {
			return new WP_Error( 'fwpp_plan_json', __( 'plan.json is not valid. Run plan.py first.', '4wp-planner' ), array( 'status' => 502 ) );
		}

		return array(
			'plan'   => $plan,
			'source' => $source,
			'sha'    => $sha,
		);
	}

	/**
	 * Write plan.json back where it was read from.
	 *
	 * @param array<string, mixed>                       $plan Plan.
	 * @param array{source: string, sha: string}         $from read() result.
	 * @return true|WP_Error
	 */
	private static function write( array $plan, array $from, string $message ) {
		$plan['edited_at'] = gmdate( 'Y-m-d\TH:i:s+00:00' );
		$json              = str_replace( '    ', '  ', (string) wp_json_encode( $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . "\n";

		if ( '' === $from['sha'] ) {
			if ( false === file_put_contents( $from['source'], $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return new WP_Error( 'fwpp_plan_write', __( 'Could not write plan.json.', '4wp-planner' ), array( 'status' => 500 ) );
			}
			return true;
		}

		$put = ( new \ForWP\Drive\Api\GitHub_Client() )->put_file( $from['source'], $json, $from['sha'], $message );
		return is_wp_error( $put ) ? new WP_Error( 'fwpp_plan_write', $put->get_error_message(), array( 'status' => 502 ) ) : true;
	}
}
