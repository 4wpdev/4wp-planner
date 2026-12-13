<?php
/**
 * Abilities for AI agents (4WP MCP Connector): forwp-planner/*.
 *
 * Read: overview, projects, plans + 3T5F report, items, products, project entities, metrics, insights.
 * Write: create products, create / update plans and items.
 * Every ability proxies the fwpp/v1 REST routes, so validation and rules stay in one place.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public const CATEGORY = 'forwp-planner';

	public static function boot(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
	}

	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( '4WP Planner', '4wp-planner' ),
				'description' => __( 'Goals (3T5F), plans, items, products and entities of the internal planner.', '4wp-planner' ),
			)
		);
	}

	/* ---------- helpers ---------- */

	/**
	 * Run a fwpp/v1 REST route internally.
	 *
	 * @param array<string, mixed> $params Params.
	 * @return mixed|\WP_Error
	 */
	private static function rest( string $method, string $route, array $params = array() ) {
		$request = new \WP_REST_Request( $method, '/fwpp/v1/' . ltrim( $route, '/' ) );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		if ( $response->is_error() || $response->get_status() >= 400 ) {
			$message = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'Request failed.';
			return new \WP_Error( 'fwpp_ability', $message, array( 'status' => $response->get_status() ) );
		}
		return $data;
	}

	/**
	 * Drop admin-only SVG/dashicon maps from a REST payload (useless to an agent).
	 *
	 * @param mixed $data REST data or WP_Error.
	 * @return mixed
	 */
	private static function strip_icons( $data ) {
		if ( is_array( $data ) ) {
			unset( $data['icons'], $data['type_icons'], $data['can_sync'] );
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $p Plan.
	 * @return array<string, mixed>
	 */
	public static function slim_plan( array $p ): array {
		$r = (array) ( $p['report'] ?? array() );
		return array(
			'id'         => $p['id'],
			'title'      => $p['title'],
			'project_id' => $p['project_id'],
			'project'    => $p['project'],
			'period'     => $p['period'],
			'start_date' => $p['start_date'],
			'end_date'   => $p['end_date'],
			'status'     => $p['status'],
			'metric'     => $p['metric'] ?? '',
			't1_target'  => $r['t1_target'] ?? null,
			't2_record'  => $r['t2_record'] ?? null,
			'f1_fact'    => $r['f1_fact'] ?? null,
			'f1_source'  => $r['f1_source'] ?? '',
			'f2_fact_qa' => $r['f2_fact_qa'] ?? null,
			'highlights' => $p['highlights'] ?? array(),
			'item_count' => $p['item_count'],
		);
	}

	/**
	 * @param array<string, mixed> $i Item.
	 * @return array<string, mixed>
	 */
	public static function slim_item( array $i ): array {
		$series = is_array( $i['series'] ?? null ) ? $i['series'] : null;
		return array(
			'id'          => $i['id'],
			'title'       => $i['title'],
			'project_id'  => $i['project_id'],
			'project'     => $i['project'],
			'plan_id'     => $i['plan_id'],
			'plan'        => $i['plan'],
			'type'        => $i['type'],
			'status'      => $i['status'],
			'due_date'    => $i['due_date'],
			'product_id'  => $i['product_id'] ?? 0,
			'product'     => $i['product'] ?? '',
			'source_type' => $i['source_type'] ?? '',
			'series'      => $series ? array(
				'wp'        => $series['wp'],
				'social'    => $series['social'],
				'materials' => count( (array) $series['materials'] ),
			) : null,
		);
	}

	/**
	 * Keep the stored notes when the caller does not send them (REST update overwrites content).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private static function split_id( array $input ): array {
		$id = (int) ( $input['id'] ?? 0 );
		unset( $input['id'] );
		if ( ! isset( $input['notes'] ) ) {
			$post           = get_post( $id );
			$input['notes'] = $post ? $post->post_content : '';
		}
		return array( $id, $input );
	}

	/**
	 * @param array<string, mixed> $props    Properties.
	 * @param string[]             $required Required keys.
	 * @return array<string, mixed>|null Null when the ability takes no input.
	 */
	private static function schema( array $props, array $required = array() ): ?array {
		if ( ! $props ) {
			return null;
		}
		$schema = array(
			'type'                 => 'object',
			'properties'           => $props,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}

	/* ---------- registration ---------- */

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$read  = array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
		);
		$write = array(
			'annotations'  => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			),
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
		);
		$id    = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$date  = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);

		$plan_fields = array(
			'title'      => array( 'type' => 'string' ),
			'project_id' => $id,
			'period'     => array(
				'type' => 'string',
				'enum' => array_keys( Plan_Meta::PERIODS ),
			),
			'status'     => array(
				'type' => 'string',
				'enum' => array_keys( Plan_Meta::STATUSES ),
			),
			'start_date' => $date,
			'end_date'   => $date,
			'metric'     => array(
				'type'        => 'string',
				'description' => 'Outcome metric slug (see forwp-planner/list-metrics).',
			),
			'target'     => array(
				'type'        => 'integer',
				'description' => 'T1 target.',
			),
			'fact'       => array(
				'type'        => 'integer',
				'description' => 'F1 fact (manual). Leave out to use a provider such as GA4.',
			),
			'highlights' => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'maxItems'    => 3,
				'description' => 'T3 top-3 highlights.',
			),
			'notes'      => array( 'type' => 'string' ),
		);

		$item_fields = array(
			'title'           => array( 'type' => 'string' ),
			'project_id'      => $id,
			'plan_id'         => array( 'type' => 'integer' ),
			'type'            => array(
				'type' => 'string',
				'enum' => array_keys( Item_Meta::TYPES ),
			),
			'status'          => array(
				'type' => 'string',
				'enum' => array_keys( Item_Meta::STATUSES ),
			),
			'due_date'        => $date,
			'product_id'      => array(
				'type'        => 'integer',
				'description' => 'Product term id (see forwp-planner/list-products).',
			),
			'source_type'     => array(
				'type' => 'string',
				'enum' => array( '', 'taxonomy', 'parent', 'post' ),
			),
			'source_taxonomy' => array( 'type' => 'string' ),
			'source_term'     => array( 'type' => 'integer' ),
			'source_parent'   => array( 'type' => 'integer' ),
			'source_post'     => array( 'type' => 'integer' ),
			'notes'           => array( 'type' => 'string' ),
		);

		$abilities = array(
			'overview'         => array(
				'Planner overview',
				'Projects with their type and the current plan of each (T1 target, T2 record, F1 fact, F2 %). Start here.',
				self::schema( array() ),
				$read,
				array( self::class, 'run_overview' ),
			),
			'list-projects'    => array(
				'List projects',
				'All planner projects: id, title, type (goal | entities), entity source, plan and item counts.',
				self::schema( array() ),
				$read,
				static function () {
					return self::rest( 'GET', 'projects' );
				},
			),
			'list-plans'       => array(
				'List plans',
				'Plans (weekly / monthly / quarterly) with 3T5F numbers. Optional project filter.',
				self::schema( array( 'project_id' => $id ) ),
				$read,
				static function ( $input = array() ) {
					$plans = self::rest( 'GET', 'plans', array_filter( (array) $input ) );
					return is_wp_error( $plans ) ? $plans : array_map( array( self::class, 'slim_plan' ), $plans );
				},
			),
			'plan-report'      => array(
				'Plan report (3T5F)',
				'Full 3T5F report of one plan: T1 target, T2 record, T3 highlights, F1 fact and its source, F2 %, F5 funnel by series.',
				self::schema( array( 'plan_id' => $id ), array( 'plan_id' ) ),
				$read,
				static function ( $input = array() ) {
					return self::rest( 'GET', 'plans/' . (int) ( $input['plan_id'] ?? 0 ) . '/report' );
				},
			),
			'list-items'       => array(
				'List items',
				'Items (tasks, series, releases, posts, videos) with status, due date, product and series counts. Optional project / plan filter.',
				self::schema(
					array(
						'project_id' => $id,
						'plan_id'    => $id,
					)
				),
				$read,
				static function ( $input = array() ) {
					$items = self::rest( 'GET', 'items', array_filter( (array) $input ) );
					return is_wp_error( $items ) ? $items : array_map( array( self::class, 'slim_item' ), $items );
				},
			),
			'list-products'    => array(
				'List products',
				'Products: id, name, slug (identity), page, WP.org, GitHub, number of linked records (any record with a term of the same slug).',
				self::schema( array() ),
				$read,
				static function () {
					return self::rest( 'GET', 'products' );
				},
			),
			'project-entities' => array(
				'Project entities report',
				'For an entities project (products / taxonomy / CPT): per entity — linked records, site activity in the period (new / updated / scheduled by type), 4WP Social counts, tasks. Default period: last 30 days.',
				self::schema(
					array(
						'project_id' => $id,
						'start'      => $date,
						'end'        => $date,
					),
					array( 'project_id' )
				),
				$read,
				array( self::class, 'run_entities' ),
			),
			'list-metrics'     => array(
				'List metrics',
				'Metric registry: slug, label, kind (outcome can be a goal; activity explains it), source (manual / core / plugin), unit, aggregation.',
				self::schema( array() ),
				$read,
				static function () {
					return Plan_Meta::metrics();
				},
			),
			'insights'         => array(
				'Insights',
				'Warnings: overdue items, items without due date, releases without announce, overloaded weeks.',
				self::schema( array() ),
				$read,
				static function () {
					return self::rest( 'GET', 'insights' );
				},
			),
			'gaps'             => array(
				'Content gaps',
				'Publishing audit from publish-hub gaps.json: each material (package, title, type, series, url, path) with status per platform (posted / ready / draft…) and the list of missing platforms.',
				self::schema( array() ),
				$read,
				static function () {
					return self::strip_icons( self::rest( 'GET', 'gaps' ) );
				},
			),
			'publish-plan'     => array(
				'Content publish plan',
				'Day plan from publish-hub plan.json (plan.py): per day, which material goes to which platform, with status, type, series, url and repo path.',
				self::schema( array() ),
				$read,
				static function () {
					return self::strip_icons( self::rest( 'GET', 'publish-plan' ) );
				},
			),
			'playbook'         => array(
				'Playbook',
				'Rules the publish plan is built with: eligibility, daily limits, video/text rhythm, status and role order, agent mode.',
				self::schema( array() ),
				$read,
				static function () {
					return Playbook::get();
				},
			),
			'create-product'   => array(
				'Create product',
				'Add a product, course, series or group to the planner. It appears in Products and in the Swimlanes list at once. Check list-products first: the slug is the identity and must be new. Site records that have a term with the same slug join automatically; the record behind page_url becomes the main material. Returns the product with swimlane_url and edit_url.',
				self::schema(
					array(
						'name'        => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'slug'        => array(
							'type'        => 'string',
							'description' => 'Identity, e.g. 4wp-faq. Made from the name when empty.',
						),
						'type'        => array(
							'type'        => 'string',
							'enum'        => array_keys( Products::types() ),
							'default'     => 'product',
							'description' => 'product = plugin.',
						),
						'description' => array(
							'type'        => 'string',
							'description' => 'One line shown under the name in the Swimlanes list.',
						),
						'page_url'    => array(
							'type'        => 'string',
							'description' => 'Full URL of its page on this site.',
						),
						'wporg'       => array(
							'type'        => 'string',
							'description' => 'WordPress.org plugin slug.',
						),
						'github'      => array(
							'type'        => 'string',
							'description' => 'GitHub repository URL.',
						),
					),
					array( 'name' )
				),
				$write,
				static function ( $input = array() ) {
					return self::rest( 'POST', 'products', (array) $input );
				},
			),
			'create-plan'      => array(
				'Create plan',
				'Create a plan (goal period). End date is calculated from the period when empty. Set metric + target for a 3T5F goal.',
				self::schema( $plan_fields, array( 'title', 'project_id', 'start_date' ) ),
				$write,
				static function ( $input = array() ) {
					$plan = self::rest( 'POST', 'plans', (array) $input );
					return is_wp_error( $plan ) ? $plan : self::slim_plan( $plan );
				},
			),
			'update-plan'      => array(
				'Update plan',
				'Update a plan: status (close a week), target, fact, highlights, dates. Only given fields change.',
				self::schema( array_merge( array( 'id' => $id ), $plan_fields ), array( 'id' ) ),
				$write,
				static function ( $input = array() ) {
					list( $id, $data ) = self::split_id( (array) $input );
					$plan              = self::rest( 'PUT', 'plans/' . $id, $data );
					return is_wp_error( $plan ) ? $plan : self::slim_plan( $plan );
				},
			),
			'create-item'      => array(
				'Create item',
				'Create an item: a task, a release (plugin-release / plugin-update), a social post, a video or an article; optionally bound to a product or a series source.',
				self::schema( $item_fields, array( 'title', 'project_id' ) ),
				$write,
				static function ( $input = array() ) {
					$item = self::rest( 'POST', 'items', (array) $input );
					return is_wp_error( $item ) ? $item : self::slim_item( $item );
				},
			),
			'update-item'      => array(
				'Update item',
				'Update an item: status, due date, plan, product, title. Only given fields change. Series status is automatic.',
				self::schema( array_merge( array( 'id' => $id ), $item_fields ), array( 'id' ) ),
				$write,
				static function ( $input = array() ) {
					list( $id, $data ) = self::split_id( (array) $input );
					$item              = self::rest( 'PUT', 'items/' . $id, $data );
					return is_wp_error( $item ) ? $item : self::slim_item( $item );
				},
			),
		);

		foreach ( $abilities as $name => $a ) {
			$args = array(
				'label'               => $a[0],
				'description'         => $a[1],
				'category'            => self::CATEGORY,
				'execute_callback'    => $a[4],
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => $a[3],
			);
			if ( null !== $a[2] ) {
				$args['input_schema'] = $a[2];
			}
			wp_register_ability( self::CATEGORY . '/' . $name, $args );
		}
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run_overview() {
		$projects = self::rest( 'GET', 'projects' );
		if ( is_wp_error( $projects ) ) {
			return $projects;
		}
		$plans = self::rest( 'GET', 'plans' );
		if ( is_wp_error( $plans ) ) {
			return $plans;
		}
		$today = wp_date( 'Y-m-d' );
		$out   = array();
		foreach ( $projects as $project ) {
			$current = null;
			foreach ( $plans as $plan ) {
				if ( (int) $plan['project_id'] === (int) $project['id'] && 'active' === $plan['status'] && $plan['start_date'] <= $today && $plan['end_date'] >= $today ) {
					$current = self::slim_plan( $plan );
					break;
				}
			}
			$out[] = array(
				'id'            => $project['id'],
				'title'         => $project['title'],
				'project_type'  => $project['project_type'] ?? 'goal',
				'entity_source' => $project['entity_source'] ?? '',
				'plans'         => $project['plan_count'],
				'items'         => $project['item_count'],
				'current_plan'  => $current,
			);
		}
		return array(
			'today'    => $today,
			'projects' => $out,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run_entities( $input = array() ) {
		$input = (array) $input;
		$data  = self::rest(
			'GET',
			'projects/' . (int) ( $input['project_id'] ?? 0 ) . '/entities',
			array_filter(
				array(
					'start' => $input['start'] ?? '',
					'end'   => $input['end'] ?? '',
				)
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( $data['entities'] as &$entity ) {
			$entity['materials'] = count( (array) $entity['materials'] );
		}
		unset( $entity );
		return $data;
	}
}
