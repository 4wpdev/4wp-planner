<?php
/**
 * Playbook — rules for building the publish plan (plan.py). Stored in the planner.
 *
 * The planner orchestrates: Git storage through 4WP Drive, platforms through 4WP Social.
 * Without either one the rules are read-only. On save in development the rules are written
 * to playbook.json next to FWPP_GAPS_FILE, as input for plan.py.
 *
 * @package ForWP\Planner
 */

namespace ForWP\Planner;

defined( 'ABSPATH' ) || exit;

final class Playbook {

	public const OPTION = 'fwpp_playbook';

	private const ACTION = 'fwpp_playbook_save';

	public static function boot(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_save' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'eligible'     => array(
				'require_site_url'        => true,
				'published_at_not_future' => true,
			),
			'limits'       => array(
				'per_day_total'        => 6,
				'per_platform_per_day' => 1,
				'per_series_per_day'   => 1,
			),
			'status_order' => array( 'ready', 'draft', 'missing' ),
			'rhythm'       => array(
				'video_types'      => array( 'video' ),
				'videos_then_text' => 3,
			),
			'order'        => array( 'trailer', 'episode', 'practice_case' ),
			'agent'        => array(
				'mode'               => 'api',
				'max_drafts_per_run' => 5,
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		return array_replace_recursive( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Missing orchestration dependencies (empty = all active).
	 *
	 * @return string[]
	 */
	public static function missing_dependencies(): array {
		$missing = array();
		if ( ! class_exists( '\ForWP\Drive\Api\GitHub_Client' ) ) {
			$missing[] = '4WP Drive';
		}
		if ( ! class_exists( '\ForWP\Social\Modules\Posting\Platform_Registry' ) ) {
			$missing[] = '4WP Social';
		}

		return $missing;
	}

	public static function can_edit(): bool {
		return current_user_can( 'manage_options' ) && ! self::missing_dependencies();
	}

	/**
	 * Local playbook.json path (development only), or ''.
	 */
	public static function local_file(): string {
		if ( ! defined( 'FWPP_GAPS_FILE' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return '';
		}

		return dirname( (string) FWPP_GAPS_FILE ) . '/playbook.json';
	}

	/**
	 * Write the rules for plan.py.
	 *
	 * @param array<string, mixed> $playbook Rules.
	 */
	public static function write_file( array $playbook ): bool {
		$file = self::local_file();
		if ( '' === $file ) {
			return false;
		}
		$json = wp_json_encode( $playbook, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return false !== file_put_contents( $file, (string) $json . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Post types for the "video" rhythm choice (same list as 4WP Social → Platforms).
	 *
	 * @return array<string, string> key => label.
	 */
	private static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $object ) {
			if ( 'attachment' !== $object->name && $object->show_ui ) {
				$out[ $object->name ] = (string) $object->labels->singular_name;
			}
		}

		return $out;
	}

	/**
	 * Comma list → clean keys.
	 *
	 * @param string $raw Raw text.
	 * @return string[]
	 */
	private static function keys_list( string $raw ): array {
		return array_values( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', $raw ) ) ) ) );
	}

	public static function handle_save(): void {
		if ( ! self::can_edit() ) {
			wp_die( esc_html__( 'You cannot change the playbook.', '4wp-planner' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$in   = wp_unslash( $_POST );
		$int  = static fn( string $k, int $min ): int => max( $min, absint( $in[ $k ] ?? $min ) );
		$data = array(
			'eligible'     => array(
				'require_site_url'        => ! empty( $in['require_site_url'] ),
				'published_at_not_future' => ! empty( $in['published_at_not_future'] ),
			),
			'limits'       => array(
				'per_day_total'        => $int( 'per_day_total', 1 ),
				'per_platform_per_day' => $int( 'per_platform_per_day', 1 ),
				'per_series_per_day'   => $int( 'per_series_per_day', 1 ),
			),
			'status_order' => self::keys_list( (string) ( $in['status_order'] ?? '' ) ),
			'rhythm'       => array(
				'video_types'      => array_values( array_intersect( array_map( 'sanitize_key', (array) ( $in['video_types'] ?? array() ) ), array_keys( self::post_types() ) ) ),
				'videos_then_text' => $int( 'videos_then_text', 0 ),
			),
			'order'        => self::keys_list( (string) ( $in['order'] ?? '' ) ),
			'agent'        => array(
				'mode'               => in_array( $in['agent_mode'] ?? '', array( 'api', 'signal_only' ), true ) ? (string) $in['agent_mode'] : 'api',
				'max_drafts_per_run' => $int( 'max_drafts_per_run', 0 ),
			),
		);
		// phpcs:enable

		update_option( self::OPTION, $data, false );
		$written = self::write_file( $data );

		wp_safe_redirect( add_query_arg( array( 'page' => 'fwpp-playbook', 'saved' => $written ? 'file' : '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		$pb       = self::get();
		$missing  = self::missing_dependencies();
		$editable = self::can_edit();
		$dis      = $editable ? '' : ' disabled';
		$file     = self::local_file();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( (string) $_GET['saved'] ) ) : '';
		if ( 'file' === $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved. playbook.json written for plan.py:', '4wp-planner' ) . ' <code>' . esc_html( $file ) . '</code></p></div>';
		} elseif ( '1' === $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', '4wp-planner' ) . '</p></div>';
		}
		if ( $missing ) {
			/* translators: %s: plugin names. */
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Read-only: %s not active. The planner orchestrates Git (4WP Drive) and platforms (4WP Social).', '4wp-planner' ), implode( ', ', $missing ) ) ) . '</p></div>';
		}

		$range = static function ( string $name, string $label, int $value, int $min, int $max, string $unit ) use ( $dis ): string {
			$id = 'fwpp-pb-' . $name;
			return '<div class="fwpp-pb-field"><label class="fwpp-pb-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
				. '<div class="fwpp-pb-range"><input type="range" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" value="' . esc_attr( (string) $value ) . '" data-pb="' . esc_attr( $name ) . '"' . $dis . '>'
				. '<output for="' . esc_attr( $id ) . '">' . esc_html( (string) $value ) . '</output><span class="fwpp-pb-range__unit">' . esc_html( $unit ) . '</span></div></div>';
		};
		$toggle = static function ( string $name, string $label, string $help, bool $on ) use ( $dis ): string {
			return '<label class="fwpp-pb-toggle"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" data-pb="' . esc_attr( $name ) . '"' . checked( $on, true, false ) . $dis . '><span class="fwpp-pb-toggle__switch" aria-hidden="true"></span>'
				. '<span class="fwpp-pb-toggle__text"><strong>' . esc_html( $label ) . '</strong><small>' . esc_html( $help ) . '</small></span></label>';
		};
		$sortable = static function ( string $name, string $label, array $list, array $labels ) use ( $editable ): string {
			$html = '<div class="fwpp-pb-field"><span class="fwpp-pb-field__label">' . esc_html( $label ) . '</span><ol class="fwpp-pb-sort" data-sort="' . esc_attr( $name ) . '">';
			foreach ( $list as $i => $key ) {
				$html .= '<li data-key="' . esc_attr( $key ) . '"><span class="fwpp-pb-sort__n">' . ( $i + 1 ) . '</span><span class="fwpp-pb-sort__label">' . esc_html( $labels[ $key ] ?? $key ) . '</span>';
				if ( $editable ) {
					$html .= '<button type="button" class="fwpp-pb-sort__btn" data-move="-1" aria-label="' . esc_attr__( 'Move up', '4wp-planner' ) . '"><span class="dashicons dashicons-arrow-up-alt2"></span></button>'
						. '<button type="button" class="fwpp-pb-sort__btn" data-move="1" aria-label="' . esc_attr__( 'Move down', '4wp-planner' ) . '"><span class="dashicons dashicons-arrow-down-alt2"></span></button>';
				}
				$html .= '</li>';
			}
			return $html . '</ol><input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( implode( ',', $list ) ) . '"></div>';
		};

		$types = self::post_types();
		?>
		<div class="fwpp-pb-intro">
			<h2 class="fwpp-pb-intro__title"><?php esc_html_e( 'Playbook', '4wp-planner' ); ?></h2>
			<p class="fwpp-pb-intro__text"><?php esc_html_e( 'Rules plan.py applies when it builds the publish plan. Which platforms exist and which content types they take comes from 4WP Social → Platforms; what is already published comes from Gaps.', '4wp-planner' ); ?></p>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fwpp-pb" id="fwpp-pb-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>

			<div class="fwpp-pb__preview-col">
				<p class="fwpp-pb-caption"><?php esc_html_e( 'One day by these rules', '4wp-planner' ); ?></p>
				<div class="fwpp-pb-frame">
					<div class="fwpp-pb-frame__chrome">
						<span class="fwpp-pb-frame__dot"></span><span class="fwpp-pb-frame__dot"></span><span class="fwpp-pb-frame__dot"></span>
						<span class="fwpp-pb-frame__label"><?php esc_html_e( 'Publish Plan', '4wp-planner' ); ?></span>
					</div>
					<div class="fwpp-pb-frame__body">
						<ol class="fwpp-pb-day" id="fwpp-pb-day"></ol>
						<ul class="fwpp-pb-facts" id="fwpp-pb-facts"></ul>
					</div>
				</div>
			</div>

			<div class="fwpp-pb__fields-col">
				<div class="fwpp-pb-card">
					<h3 class="fwpp-pb-card__title"><?php esc_html_e( 'Eligible', '4wp-planner' ); ?></h3>
					<p class="fwpp-pb-muted"><?php esc_html_e( 'What may enter the plan at all.', '4wp-planner' ); ?></p>
					<?php
					echo $toggle( 'require_site_url', __( 'Page on the site required', '4wp-planner' ), 'original.url', (bool) $pb['eligible']['require_site_url'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo $toggle( 'published_at_not_future', __( 'Skip a future site date', '4wp-planner' ), 'original.published_at', (bool) $pb['eligible']['published_at_not_future'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</div>

				<div class="fwpp-pb-card">
					<h3 class="fwpp-pb-card__title"><?php esc_html_e( 'Limits per day', '4wp-planner' ); ?></h3>
					<?php
					echo $range( 'per_day_total', __( 'Total', '4wp-planner' ), (int) $pb['limits']['per_day_total'], 1, 20, __( 'posts', '4wp-planner' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo $range( 'per_platform_per_day', __( 'Per platform', '4wp-planner' ), (int) $pb['limits']['per_platform_per_day'], 1, 5, __( 'posts', '4wp-planner' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo $range( 'per_series_per_day', __( 'One series on one platform', '4wp-planner' ), (int) $pb['limits']['per_series_per_day'], 1, 5, __( 'posts', '4wp-planner' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</div>

				<div class="fwpp-pb-card">
					<h3 class="fwpp-pb-card__title"><?php esc_html_e( 'Rhythm', '4wp-planner' ); ?></h3>
					<p class="fwpp-pb-muted"><?php esc_html_e( 'Video content types. Everything else counts as text.', '4wp-planner' ); ?></p>
					<fieldset class="fwpp-pb-choices">
						<legend class="screen-reader-text"><?php esc_html_e( 'Video types', '4wp-planner' ); ?></legend>
						<?php foreach ( $types as $key => $label ) : ?>
							<label class="fwpp-pb-choice">
								<input type="checkbox" name="video_types[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $pb['rhythm']['video_types'], true ) ); ?><?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php echo $range( 'videos_then_text', __( 'Videos before one text', '4wp-planner' ), (int) $pb['rhythm']['videos_then_text'], 0, 6, __( 'videos', '4wp-planner' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>

				<div class="fwpp-pb-card">
					<h3 class="fwpp-pb-card__title"><?php esc_html_e( 'Order', '4wp-planner' ); ?></h3>
					<?php
					echo $sortable( 'status_order', __( 'Status first', '4wp-planner' ), (array) $pb['status_order'], array( 'ready' => __( 'Ready — text exists', '4wp-planner' ), 'draft' => __( 'Draft', '4wp-planner' ), 'missing' => __( 'Missing — no text yet', '4wp-planner' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo $sortable( 'order', __( 'Inside a series', '4wp-planner' ), (array) $pb['order'], array( 'trailer' => __( 'Trailer', '4wp-planner' ), 'episode' => __( 'Episodes in turn', '4wp-planner' ), 'practice_case' => __( 'Practice case', '4wp-planner' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</div>

				<div class="fwpp-pb-card">
					<h3 class="fwpp-pb-card__title"><?php esc_html_e( 'Agent', '4wp-planner' ); ?></h3>
					<p class="fwpp-pb-muted"><?php esc_html_e( 'Level 3: drafts for missing texts. API writes them itself; Signal only notifies you.', '4wp-planner' ); ?></p>
					<fieldset class="fwpp-pb-choices">
						<legend class="screen-reader-text"><?php esc_html_e( 'Agent mode', '4wp-planner' ); ?></legend>
						<?php foreach ( array( 'api' => __( 'API', '4wp-planner' ), 'signal_only' => __( 'Signal only', '4wp-planner' ) ) as $value => $label ) : ?>
							<label class="fwpp-pb-choice">
								<input type="radio" name="agent_mode" value="<?php echo esc_attr( $value ); ?>" <?php checked( $pb['agent']['mode'], $value ); ?><?php echo $dis; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php echo $range( 'max_drafts_per_run', __( 'Max drafts per run', '4wp-planner' ), (int) $pb['agent']['max_drafts_per_run'], 0, 20, __( 'drafts', '4wp-planner' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>

				<?php if ( $editable ) : ?>
					<p class="fwpp-pb-actions"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save playbook', '4wp-planner' ); ?></button></p>
				<?php endif; ?>
			</div>
		</form>
		<?php
	}
}
