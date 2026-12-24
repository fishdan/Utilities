<?php
/**
 * Admin settings and post status UI.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, connection management, and per-post status.
 */
final class Admin {
	private Credentials $credentials;
	private ApiClient $api;
	private Publisher $publisher;

	public function __construct( Credentials $credentials, ApiClient $api, Publisher $publisher ) {
		$this->credentials = $credentials;
		$this->api         = $api;
		$this->publisher   = $publisher;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );

		add_action( 'admin_post_dfish_substack_save_connection', array( $this, 'save_connection' ) );
		add_action( 'admin_post_dfish_substack_test_connection', array( $this, 'test_connection' ) );
		add_action( 'admin_post_dfish_substack_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_post_dfish_substack_retry_post', array( $this, 'retry_post' ) );
		add_action( 'admin_post_dfish_substack_verify_post', array( $this, 'verify_post' ) );

		add_action( 'admin_init', array( $this, 'register_list_columns' ) );
	}

	public function admin_menu(): void {
		add_options_page(
			__( 'Substack Publisher', 'fishdan-substack' ),
			__( 'Substack Publisher', 'fishdan-substack' ),
			'manage_options',
			'fishdan-substack',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			'dfish_substack_options_group',
			Options::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Options::class, 'sanitize' ),
				'default'           => Options::get(),
			)
		);
	}

	public function register_list_columns(): void {
		foreach ( Options::get()['post_types'] as $post_type ) {
			add_filter( "manage_{$post_type}_posts_columns", array( $this, 'add_column' ) );
			add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'render_column' ), 10, 2 );
		}
	}

	public function admin_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$error = $this->credentials->last_error();
		if ( '' === $error ) {
			return;
		}

		$url = admin_url( 'options-general.php?page=fishdan-substack' );
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Substack Publisher:', 'fishdan-substack' ),
			esc_html( $error ),
			esc_url( $url ),
			esc_html__( 'Open settings', 'fishdan-substack' )
		);
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$options     = Options::get();
		$saved_token = '';
		$token_error = '';
		if ( $this->credentials->has_token() ) {
			try {
				$saved_token = $this->credentials->session_token();
			} catch ( \Throwable $exception ) {
				$token_error = $exception->getMessage();
			}
		}
		$notice = get_transient( 'dfish_substack_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( 'dfish_substack_notice_' . get_current_user_id() );
			printf(
				'<div class="notice notice-%1$s"><p>%2$s</p></div>',
				esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ),
				esc_html( $notice['message'] )
			);
		}

		settings_errors();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Substack Publisher', 'fishdan-substack' ); ?></h1>

			<p>
				<?php esc_html_e( 'Creates a Substack draft when a selected post type is published for the first time. Publish-and-email is a separate explicit mode.', 'fishdan-substack' ); ?>
			</p>

			<div class="notice notice-warning inline">
				<p>
					<?php esc_html_e( 'Substack has no public API. This plugin uses the same private endpoints as the Substack editor with your own session cookie. Cookies usually expire after two to four weeks. Only connect a publication you own.', 'fishdan-substack' ); ?>
				</p>
			</div>

			<h2><?php esc_html_e( 'Connection', 'fishdan-substack' ); ?></h2>
			<?php if ( $this->credentials->is_configured() ) : ?>
				<p>
					<strong><?php esc_html_e( 'Saved connection:', 'fishdan-substack' ); ?></strong>
					<?php echo esc_html( $this->credentials->publication_url() ); ?>
					<?php if ( $this->credentials->publication_name() ) : ?>
						(<?php echo esc_html( $this->credentials->publication_name() ); ?>)
					<?php endif; ?>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'Not connected.', 'fishdan-substack' ); ?></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dfish_substack_save_connection">
				<?php wp_nonce_field( 'dfish_substack_connection' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="dfish-substack-url"><?php esc_html_e( 'Publication URL', 'fishdan-substack' ); ?></label>
						</th>
						<td>
							<input
								class="regular-text"
								type="url"
								id="dfish-substack-url"
								name="publication_url"
								value="<?php echo esc_attr( $this->credentials->publication_url() ); ?>"
								placeholder="https://yourname.substack.com"
								required
							>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="dfish-substack-token"><?php esc_html_e( 'Substack session cookie', 'fishdan-substack' ); ?></label>
						</th>
						<td>
							<input
								class="large-text"
								type="text"
								id="dfish-substack-token"
								name="session_token"
								value="<?php echo esc_attr( $saved_token ); ?>"
								autocomplete="off"
								spellcheck="false"
								placeholder="s%3A..."
							>
							<p class="description">
								<?php esc_html_e( 'In a logged-in browser, open your publication, then DevTools > Application > Cookies > your publication domain, and copy the substack.sid value. If that cookie is missing, copy connect.sid instead. Leave Show URL-decoded unchecked. The saved value is shown here so you can confirm it. It is stored encrypted.', 'fishdan-substack' ); ?>
							</p>
							<?php if ( '' !== $token_error ) : ?>
								<p class="description" style="color:#b32d2e"><?php echo esc_html( $token_error ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save connection', 'fishdan-substack' ), 'primary', 'submit', false ); ?>
			</form>

			<?php if ( $this->credentials->is_configured() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
					<input type="hidden" name="action" value="dfish_substack_test_connection">
					<?php wp_nonce_field( 'dfish_substack_test_connection' ); ?>
					<?php submit_button( __( 'Test connection', 'fishdan-substack' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="dfish_substack_disconnect">
					<?php wp_nonce_field( 'dfish_substack_disconnect' ); ?>
					<?php
					submit_button(
						__( 'Disconnect', 'fishdan-substack' ),
						'delete',
						'submit',
						false,
						array(
							'onclick' => "return confirm('" . esc_js( __( 'Remove the saved Substack URL and cookie from this site?', 'fishdan-substack' ) ) . "');",
						)
					);
					?>
				</form>
			<?php endif; ?>

			<hr>

			<h2><?php esc_html_e( 'Publishing', 'fishdan-substack' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'dfish_substack_options_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'fishdan-substack' ); ?></th>
						<td>
							<fieldset>
								<label>
									<input type="radio" name="<?php echo esc_attr( Options::OPTION ); ?>[mode]" value="<?php echo esc_attr( Options::MODE_DRAFT ); ?>" <?php checked( Options::MODE_DRAFT, $options['mode'] ); ?>>
									<?php esc_html_e( 'Create drafts only', 'fishdan-substack' ); ?>
								</label>
								<br>
								<label>
									<input type="radio" name="<?php echo esc_attr( Options::OPTION ); ?>[mode]" value="<?php echo esc_attr( Options::MODE_PUBLISH_EMAIL ); ?>" <?php checked( Options::MODE_PUBLISH_EMAIL, $options['mode'] ); ?>>
									<?php esc_html_e( 'Publish and email subscribers', 'fishdan-substack' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Publish-and-email sends immediately through Substack. It cannot be unsent. Use drafts-only until you have verified the conversion on a test publication.', 'fishdan-substack' ); ?>
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'fishdan-substack' ); ?></th>
						<td>
							<fieldset>
								<?php
								$post_types = get_post_types( array( 'public' => true ), 'objects' );
								unset( $post_types['attachment'] );
								foreach ( $post_types as $post_type ) :
									?>
									<label>
										<input
											type="checkbox"
											name="<?php echo esc_attr( Options::OPTION ); ?>[post_types][]"
											value="<?php echo esc_attr( $post_type->name ); ?>"
											<?php checked( in_array( $post_type->name, $options['post_types'], true ) ); ?>
										>
										<?php echo esc_html( $post_type->labels->singular_name ); ?>
									</label><br>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Featured image', 'fishdan-substack' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( Options::OPTION ); ?>[image_mode]">
								<option value="<?php echo esc_attr( Options::IMAGE_COVER_BODY ); ?>" <?php selected( Options::IMAGE_COVER_BODY, $options['image_mode'] ); ?>>
									<?php esc_html_e( 'Use as Substack cover and first body image', 'fishdan-substack' ); ?>
								</option>
								<option value="<?php echo esc_attr( Options::IMAGE_COVER_ONLY ); ?>" <?php selected( Options::IMAGE_COVER_ONLY, $options['image_mode'] ); ?>>
									<?php esc_html_e( 'Use as Substack cover only', 'fishdan-substack' ); ?>
								</option>
								<option value="<?php echo esc_attr( Options::IMAGE_NONE ); ?>" <?php selected( Options::IMAGE_NONE, $options['image_mode'] ); ?>>
									<?php esc_html_e( 'Do not send the featured image', 'fishdan-substack' ); ?>
								</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Subtitle', 'fishdan-substack' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Options::OPTION ); ?>[use_excerpt]" value="1" <?php checked( $options['use_excerpt'] ); ?>>
								<?php esc_html_e( 'Use the post excerpt as the Substack subtitle', 'fishdan-substack' ); ?>
							</label>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save publishing settings', 'fishdan-substack' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function save_connection(): void {
		$this->authorize( 'dfish_substack_connection' );

		$url   = isset( $_POST['publication_url'] ) ? sanitize_text_field( wp_unslash( $_POST['publication_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is checked in authorize().
		$token = isset( $_POST['session_token'] ) ? Credentials::sanitize_session_token( wp_unslash( $_POST['session_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is checked in authorize(); cookie sanitizer preserves % encodings.

		try {
			$this->credentials->save( $url, $token );
			$message = $this->credentials->is_configured()
				? __( 'Connection saved. Use Test connection to verify it.', 'fishdan-substack' )
				: __( 'The URL was saved and the old cookie was cleared. Paste the substack.sid cookie for the new publication, then test the connection.', 'fishdan-substack' );
			$this->redirect_with_notice( 'success', $message );
		} catch ( \Throwable $exception ) {
			$this->redirect_with_notice( 'error', $exception->getMessage() );
		}
	}

	public function test_connection(): void {
		$this->authorize( 'dfish_substack_test_connection' );

		try {
			$identity    = $this->api->whoami();
			$publication = $this->api->publication();
			$name        = (string) ( $publication['name'] ?? '' );

			$this->credentials->remember_identity(
				$identity['publication_id'],
				$identity['user_id'],
				$name
			);

			$this->redirect_with_notice(
				'success',
				sprintf(
					/* translators: %s: Substack publication name. */
					__( 'Connected to %s. No posts were created or changed.', 'fishdan-substack' ),
					$name ?: $this->credentials->publication_url()
				)
			);
		} catch ( \Throwable $exception ) {
			$this->credentials->mark_error( $exception->getMessage() );
			$this->redirect_with_notice( 'error', $exception->getMessage() );
		}
	}

	public function disconnect(): void {
		$this->authorize( 'dfish_substack_disconnect' );
		$this->credentials->clear();
		$this->redirect_with_notice(
			'success',
			__( 'The Substack URL and cookie were removed from this site. Existing Substack posts were not changed.', 'fishdan-substack' )
		);
	}

	public function retry_post(): void {
		$post_id = $this->authorize_post( 'dfish_substack_retry_post' );

		$this->publisher->retry( $post_id );
		$this->redirect_to_post( $post_id );
	}

	public function verify_post(): void {
		$post_id = $this->authorize_post( 'dfish_substack_verify_post' );

		$this->publisher->verify( $post_id );
		$this->redirect_to_post( $post_id );
	}

	public function add_meta_boxes(): void {
		foreach ( Options::get()['post_types'] as $post_type ) {
			add_meta_box(
				'dfish-substack',
				__( 'Substack', 'fishdan-substack' ),
				array( $this, 'render_meta_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	public function render_meta_box( \WP_Post $post ): void {
		$this->render_publish_button( $post->ID );

		$status = $this->publisher->status( $post->ID );
		$mode   = Options::get()['mode'];

		if ( '' === $status['state'] ) {
			echo '<p>' . esc_html__( 'Not queued. Only first publication is sent automatically.', 'fishdan-substack' ) . '</p>';
			return;
		}

		printf(
			'<p><strong>%s</strong></p>',
			esc_html( $this->state_label( $status['state'] ) )
		);

		if ( $status['edit_url'] && $this->needs_edit_link( $status['state'] ) ) {
			printf(
				'<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
				esc_url( $status['edit_url'] ),
				esc_html__( 'Open Substack draft', 'fishdan-substack' )
			);
		}

		if ( $status['url'] ) {
			printf(
				'<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
				esc_url( $status['url'] ),
				esc_html__( 'View live Substack post', 'fishdan-substack' )
			);
		}

		if ( $status['email_sent_at'] ) {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: email timestamp returned by Substack. */
						__( 'Email sent at: %s', 'fishdan-substack' ),
						$status['email_sent_at']
					)
				)
			);
		} elseif ( $status['email_pending'] ) {
			printf(
				'<p>%s</p>',
				esc_html__( 'Published. Substack has not confirmed the email timestamp yet.', 'fishdan-substack' )
			);
		}

		if ( $status['error'] ) {
			printf(
				'<p style="color:#b32d2e">%s</p>',
				esc_html( $status['error'] )
			);
		}

		if ( ! empty( $status['warnings'] ) ) {
			echo '<ul style="list-style:disc;padding-left:18px">';
			foreach ( $status['warnings'] as $warning ) {
				printf( '<li>%s</li>', esc_html( $warning ) );
			}
			echo '</ul>';
		}

		if ( $status['post_id'] > 0 ) {
			$this->post_action_link(
				'dfish_substack_verify_post',
				__( 'Check Substack status', 'fishdan-substack' ),
				$post->ID
			);
		}

		if ( in_array(
			$status['state'],
			array(
				Publisher::STATE_DRAFT,
				Publisher::STATE_QUEUED,
				Publisher::STATE_PUBLISHING,
				Publisher::STATE_NEEDS_REVIEW,
				Publisher::STATE_NEEDS_AUTH,
				Publisher::STATE_CANCELLED,
			),
			true
		) ) {
			$is_email = Options::MODE_PUBLISH_EMAIL === $mode;
			$label    = $is_email
				? __( 'Retry publish + email', 'fishdan-substack' )
				: __( 'Retry Substack draft', 'fishdan-substack' );
			$confirm  = $is_email
				? __( 'This may publish the post and email all Substack subscribers. Continue?', 'fishdan-substack' )
				: '';

			$this->post_action_link(
				'dfish_substack_retry_post',
				$label,
				$post->ID,
				$confirm
			);
		}
	}

	public function add_column( array $columns ): array {
		$columns['dfish_substack'] = __( 'Substack', 'fishdan-substack' );
		return $columns;
	}

	public function render_column( string $column, int $post_id ): void {
		if ( 'dfish_substack' !== $column ) {
			return;
		}

		$status = $this->publisher->status( $post_id );
		if ( '' === $status['state'] ) {
			echo '&mdash;';
			return;
		}

		printf( '<span title="%s">%s</span>', esc_attr( $status['error'] ), esc_html( $this->state_label( $status['state'] ) ) );
	}

	/**
	 * Dashboard URL for the Publish on Substack button.
	 *
	 * Prefers the stored editor URL, then a URL built from the stored draft ID,
	 * then the publication drafts list. This never publishes or emails.
	 */
	public function dashboard_url( int $post_id ): string {
		$status   = $this->publisher->status( $post_id );
		$edit_url = esc_url_raw( trim( $status['edit_url'] ) );
		if ( '' !== $edit_url ) {
			return $edit_url;
		}

		$publication = $this->credentials->publication_url();
		if ( '' === $publication ) {
			return '';
		}

		if ( $status['post_id'] > 0 ) {
			return $this->api->edit_url( $status['post_id'] );
		}

		return $this->api->drafts_url();
	}

	private function render_publish_button( int $post_id ): void {
		if ( ! current_user_can( 'publish_posts' ) ) {
			return;
		}

		$url = $this->dashboard_url( $post_id );
		if ( '' === $url ) {
			return;
		}

		printf(
			'<p><a class="button button-secondary" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $url ),
			esc_html__( 'Publish on Substack', 'fishdan-substack' )
		);
	}

	private function post_action_link(
		string $action,
		string $label,
		int $post_id,
		string $confirm = ''
	): void {
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . $action . '&post_id=' . $post_id ),
			$action . '_' . $post_id
		);

		$attributes = '';
		if ( '' !== $confirm ) {
			$attributes = ' onclick="return confirm(\'' . esc_js( $confirm ) . '\');"';
		}

		printf(
			'<p><a class="button button-secondary" href="%1$s"%2$s>%3$s</a></p>',
			esc_url( $url ),
			$attributes, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_js() above.
			esc_html( $label )
		);
	}

	private function authorize( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change Substack settings.', 'fishdan-substack' ) );
		}

		check_admin_referer( $nonce_action );
	}

	private function authorize_post( string $nonce_action ): int {
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is checked immediately below.
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to change this post.', 'fishdan-substack' ) );
		}

		check_admin_referer( $nonce_action . '_' . $post_id );
		return $post_id;
	}

	private function redirect_with_notice( string $type, string $message ): void {
		set_transient(
			'dfish_substack_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'options-general.php?page=fishdan-substack' ) );
		exit;
	}

	private function redirect_to_post( int $post_id ): void {
		wp_safe_redirect( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) );
		exit;
	}

	private function state_label( string $state ): string {
		$labels = array(
			Publisher::STATE_QUEUED       => __( 'Queued', 'fishdan-substack' ),
			Publisher::STATE_DRAFT        => __( 'Substack draft created', 'fishdan-substack' ),
			Publisher::STATE_PUBLISHING   => __( 'Publishing', 'fishdan-substack' ),
			Publisher::STATE_PUBLISHED    => __( 'Published on Substack', 'fishdan-substack' ),
			Publisher::STATE_NEEDS_REVIEW => __( 'Needs review', 'fishdan-substack' ),
			Publisher::STATE_NEEDS_AUTH   => __( 'Connection needed', 'fishdan-substack' ),
			Publisher::STATE_CANCELLED    => __( 'Cancelled', 'fishdan-substack' ),
		);

		return $labels[ $state ] ?? $state;
	}

	/**
	 * Drafts and in-progress posts use the editor link. Published posts use
	 * the public link, which is shown separately.
	 */
	private function needs_edit_link( string $state ): bool {
		return in_array(
			$state,
			array(
				Publisher::STATE_DRAFT,
				Publisher::STATE_QUEUED,
				Publisher::STATE_PUBLISHING,
				Publisher::STATE_NEEDS_REVIEW,
				Publisher::STATE_NEEDS_AUTH,
			),
			true
		);
	}
}