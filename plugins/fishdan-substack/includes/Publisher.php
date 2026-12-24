<?php
/**
 * WordPress publishing workflow.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates Substack drafts from first-published WordPress posts and, when
 * explicitly enabled, publishes them with subscriber email.
 *
 * There is intentionally no update path. Once a post is live on Substack,
 * editing WordPress never rewrites the article or sends another email.
 */
final class Publisher {
	public const STATE_QUEUED      = 'queued';
	public const STATE_DRAFT       = 'draft';
	public const STATE_PUBLISHING  = 'publishing';
	public const STATE_PUBLISHED   = 'published';
	public const STATE_NEEDS_REVIEW = 'needs_review';
	public const STATE_NEEDS_AUTH  = 'needs_auth';
	public const STATE_CANCELLED   = 'cancelled';

	private const META_STATE         = '_dfish_substack_state';
	private const META_POST_ID       = '_dfish_substack_post_id';
	private const META_SLUG          = '_dfish_substack_slug';
	private const META_URL           = '_dfish_substack_url';
	private const META_EDIT_URL      = '_dfish_substack_edit_url';
	private const META_ERROR         = '_dfish_substack_error';
	private const META_WARNINGS      = '_dfish_substack_warnings';
	private const META_EMAIL_SENT_AT = '_dfish_substack_email_sent_at';
	private const META_EMAIL_PENDING = '_dfish_substack_email_pending';
	private const META_EMAIL_CHECKS  = '_dfish_substack_email_checks';
	private const META_ATTEMPTS      = '_dfish_substack_attempts';
	private const META_LOCK          = '_dfish_substack_lock';

	private Credentials $credentials;
	private ApiClient $api;
	private BlockConverter $converter;

	public function __construct( Credentials $credentials, ApiClient $api, BlockConverter $converter ) {
		$this->credentials = $credentials;
		$this->api         = $api;
		$this->converter   = $converter;
	}

	/**
	 * Queues first publication only.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Old post status.
	 * @param \WP_Post $post       Post being transitioned.
	 */
	public function on_transition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		if ( wp_is_post_revision( $post->ID ) || ! Options::is_enabled_for( $post->post_type ) ) {
			return;
		}

		// A previous draft or a manual review must never turn into an automatic
		// second send when the WordPress post is published again.
		if ( '' !== (string) get_post_meta( $post->ID, self::META_STATE, true ) ) {
			return;
		}

		if ( ! $this->credentials->is_configured() ) {
			$this->set_state( $post->ID, self::STATE_NEEDS_AUTH );
			$this->set_error(
				$post->ID,
				'Substack is not connected. Nothing was sent. Configure Settings > Substack Publisher, then use Retry.'
			);
			return;
		}

		$this->set_state( $post->ID, self::STATE_QUEUED );
		$this->schedule_process( $post->ID, 5 );
	}

	/**
	 * WP-Cron entry point.
	 */
	public function process( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! Options::is_enabled_for( $post->post_type ) ) {
			return;
		}

		if ( 'publish' !== $post->post_status ) {
			$state = $this->state( $post_id );
			if ( ! in_array( $state, array( self::STATE_PUBLISHED, self::STATE_CANCELLED ), true ) ) {
				$this->set_state( $post_id, self::STATE_CANCELLED );
				$this->set_error( $post_id, 'The WordPress post is no longer published, so nothing was sent to Substack.' );
			}
			return;
		}

		$state = $this->state( $post_id );
		if ( self::STATE_PUBLISHED === $state || self::STATE_CANCELLED === $state ) {
			return;
		}

		if ( ! $this->credentials->is_configured() ) {
			$this->set_state( $post_id, self::STATE_NEEDS_AUTH );
			$this->set_error( $post_id, 'Substack is not connected. Nothing was sent.' );
			return;
		}

		if ( ! $this->acquire_lock( $post_id ) ) {
			return;
		}

		$stage    = 'create';
		$draft_id = (int) get_post_meta( $post_id, self::META_POST_ID, true );

		try {
			if ( $draft_id <= 0 ) {
				$converted = $this->converter->convert( $post->post_content );
				$doc       = $converted['doc'];

				if ( empty( $doc['content'] ) ) {
					throw new ConversionException(
						array( 'The post has no supported content to send. Nothing was sent to Substack.' )
					);
				}

				$this->set_warnings( $post_id, $converted['warnings'] );

				$identity = $this->api->whoami();
				$image    = $this->featured_image_url( $post );

				if ( $image && Options::IMAGE_COVER_BODY === Options::get()['image_mode'] ) {
					array_unshift(
						$doc['content'],
						array(
							'type'    => 'captionedImage',
							'content' => array(
								array(
									'type'  => 'image2',
									'attrs' => array( 'src' => $image ),
								),
							),
						)
					);
				}

				$payload = $this->draft_payload( $post, $doc, $identity['user_id'], $image );
				$draft   = $this->api->create_draft( $payload );
				$draft_id = (int) ( $draft['id'] ?? 0 );

				if ( $draft_id <= 0 ) {
					throw new ApiException( 'Substack created a draft but did not return its ID. Check Substack before retrying to avoid a duplicate.' );
				}

				// Persist the ID before any other write so a later failure updates
				// this draft instead of creating another one.
				update_post_meta( $post_id, self::META_POST_ID, $draft_id );

				$slug = $this->slug_for( $post );
				$this->api->ensure_slug( $draft_id, $slug, $draft['slug'] ?? null );
				update_post_meta( $post_id, self::META_SLUG, $slug );
				update_post_meta( $post_id, self::META_EDIT_URL, $this->api->edit_url( $draft_id ) );
				$this->set_state( $post_id, self::STATE_DRAFT );
				$this->clear_error( $post_id );
			} else {
				$stage = 'sync';
				$slug  = $this->slug_for( $post );
				$this->api->ensure_slug( $draft_id, $slug );
				update_post_meta( $post_id, self::META_SLUG, $slug );
				update_post_meta( $post_id, self::META_EDIT_URL, $this->api->edit_url( $draft_id ) );
				$this->set_state( $post_id, self::STATE_DRAFT );
				$this->clear_error( $post_id );
			}

			if ( Options::MODE_PUBLISH_EMAIL !== Options::get()['mode'] ) {
				$this->set_state( $post_id, self::STATE_DRAFT );
				return;
			}

			$stage = 'publish_check';
			$this->publish_flow( $post_id, $draft_id );
		} catch ( ConversionException $exception ) {
			$this->set_state( $post_id, self::STATE_NEEDS_REVIEW );
			$this->set_error( $post_id, $exception->getMessage() );
		} catch ( ApiException $exception ) {
			$this->handle_api_exception( $post_id, $exception, $stage, $draft_id );
		} catch ( \Throwable $exception ) {
			$this->set_state(
				$post_id,
				$draft_id > 0 ? self::STATE_DRAFT : self::STATE_NEEDS_REVIEW
			);
			$this->set_error( $post_id, 'Substack publishing failed: ' . $exception->getMessage() );
		} finally {
			$this->release_lock( $post_id );
		}
	}

	/**
	 * Verifies a published post without ever calling publish again.
	 */
	public function verify_email( int $post_id ): void {
		$draft_id = (int) get_post_meta( $post_id, self::META_POST_ID, true );
		if ( $draft_id <= 0 || self::STATE_PUBLISHED !== $this->state( $post_id ) ) {
			return;
		}

		try {
			$draft = $this->api->get_draft( $draft_id );
		} catch ( ApiException $exception ) {
			if ( $exception->auth ) {
				$this->credentials->mark_error( $exception->getMessage() );
			}
			return;
		}

		if ( empty( $draft['is_published'] ) ) {
			$this->set_state( $post_id, self::STATE_NEEDS_REVIEW );
			$this->set_error(
				$post_id,
				'Substack no longer reports this post as published. It was not republished and no new email was sent.'
			);
			return;
		}

		$this->mark_published( $post_id, $draft );

		if ( '' === (string) get_post_meta( $post_id, self::META_EMAIL_SENT_AT, true ) ) {
			$checks = (int) get_post_meta( $post_id, self::META_EMAIL_CHECKS, true );
			if ( $checks < 3 ) {
				update_post_meta( $post_id, self::META_EMAIL_CHECKS, $checks + 1 );
				$delays = array( 120, 300, 900 );
				$this->schedule_verification( $post_id, $delays[ $checks ] );
			}
		}
	}

	/**
	 * Manual status check. Never publishes.
	 */
	public function verify( int $post_id ): void {
		$draft_id = (int) get_post_meta( $post_id, self::META_POST_ID, true );
		if ( $draft_id <= 0 ) {
			$this->set_error( $post_id, 'There is no Substack draft to check.' );
			return;
		}

		try {
			$draft = $this->api->get_draft( $draft_id );
		} catch ( ApiException $exception ) {
			$this->set_error( $post_id, $exception->getMessage() );
			return;
		}

		if ( ! empty( $draft['is_published'] ) ) {
			$this->mark_published( $post_id, $draft );
			$this->clear_error( $post_id );
			return;
		}

		$this->set_state( $post_id, self::STATE_DRAFT );
		$this->clear_error( $post_id );
	}

	/**
	 * Manual retry after a failure.
	 *
	 * If a draft exists, process() first reads its state. It only calls the
	 * email-sending publish endpoint after Substack confirms it is unpublished.
	 */
	public function retry( int $post_id ): void {
		if ( self::STATE_PUBLISHED === $this->state( $post_id ) ) {
			$this->verify_email( $post_id );
			return;
		}

		if ( self::STATE_CANCELLED === $this->state( $post_id ) ) {
			$this->set_state( $post_id, self::STATE_QUEUED );
		}

		delete_post_meta( $post_id, self::META_ATTEMPTS );
		$this->clear_error( $post_id );
		$this->process( $post_id );
	}

	/**
	 * @return array{state:string,post_id:int,slug:string,url:string,edit_url:string,error:string,warnings:string[],email_sent_at:string,email_pending:bool}
	 */
	public function status( int $post_id ): array {
		$warnings = get_post_meta( $post_id, self::META_WARNINGS, true );

		return array(
			'state'         => $this->state( $post_id ),
			'post_id'       => (int) get_post_meta( $post_id, self::META_POST_ID, true ),
			'slug'          => (string) get_post_meta( $post_id, self::META_SLUG, true ),
			'url'           => (string) get_post_meta( $post_id, self::META_URL, true ),
			'edit_url'      => (string) get_post_meta( $post_id, self::META_EDIT_URL, true ),
			'error'         => (string) get_post_meta( $post_id, self::META_ERROR, true ),
			'warnings'      => is_array( $warnings ) ? $warnings : array(),
			'email_sent_at' => (string) get_post_meta( $post_id, self::META_EMAIL_SENT_AT, true ),
			'email_pending' => (bool) get_post_meta( $post_id, self::META_EMAIL_PENDING, true ),
		);
	}

	/**
	 * @param array<string,mixed> $doc
	 * @return array<string,mixed>
	 */
	private function draft_payload( \WP_Post $post, array $doc, int $user_id, ?string $image ): array {
		$payload = array(
			'draft_title'    => $this->title_for( $post ),
			'draft_subtitle' => $this->subtitle_for( $post ),
			'draft_body'     => wp_json_encode( $doc ),
			'draft_bylines'  => array(
				array(
					'id'       => $user_id,
					'is_guest' => false,
				),
			),
			'type'           => 'newsletter',
			'audience'       => 'everyone',
		);

		if ( $image && Options::IMAGE_NONE !== Options::get()['image_mode'] ) {
			$payload['cover_image'] = $image;
		}

		return $payload;
	}

	private function publish_flow( int $post_id, int $draft_id ): void {
		// Never send if the post was published manually since the queue ran.
		$remote = $this->api->get_draft( $draft_id );
		if ( ! empty( $remote['is_published'] ) ) {
			$this->mark_published( $post_id, $remote );
			$this->add_warning(
				$post_id,
				'The post was already published on Substack. This plugin did not send another email.'
			);
			return;
		}

		$this->set_state( $post_id, self::STATE_PUBLISHING );

		try {
			$response = $this->api->publish_and_email( $draft_id );
		} catch ( ApiException $exception ) {
			$remote = $this->safe_get_draft( $draft_id );

			if ( $remote && ! empty( $remote['is_published'] ) ) {
				$this->mark_published( $post_id, $remote );
				$this->add_warning(
					$post_id,
					'The publish request returned an error, but Substack reports the post is live. No retry was sent; verify email delivery in Substack.'
				);
				$this->schedule_verification( $post_id, 120 );
				return;
			}

			$this->set_state( $post_id, self::STATE_NEEDS_REVIEW );
			$this->set_error(
				$post_id,
				'The publish request failed and was not retried automatically. Check Substack, then use "Retry publish + email" only if the post is still a draft. ' . $exception->getMessage()
			);
			return;
		}

		// A successful publish is recorded immediately. Do not gate this on a
		// follow-up read: a failed verification must never permit a second send.
		$remote = $this->safe_get_draft( $draft_id );
		$this->mark_published( $post_id, $remote ?: $response );
		$this->add_warning(
			$post_id,
			'Substack accepted the publish request. Email delivery is shown once Substack reports it.'
		);
		$this->schedule_verification( $post_id, 120 );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function safe_get_draft( int $draft_id ): ?array {
		try {
			return $this->api->get_draft( $draft_id );
		} catch ( ApiException $exception ) {
			if ( $exception->auth ) {
				$this->credentials->mark_error( $exception->getMessage() );
			}
			return null;
		}
	}

	/**
	 * @param array<string,mixed> $draft
	 */
	private function mark_published( int $post_id, array $draft ): void {
		$this->set_state( $post_id, self::STATE_PUBLISHED );

		$slug = (string) ( $draft['slug'] ?? get_post_meta( $post_id, self::META_SLUG, true ) );
		if ( '' !== $slug ) {
			update_post_meta( $post_id, self::META_SLUG, $slug );
			update_post_meta( $post_id, self::META_URL, $this->api->public_url( $slug ) );
		}

		$email_sent_at = (string) ( $draft['email_sent_at'] ?? '' );
		if ( '' !== $email_sent_at ) {
			update_post_meta( $post_id, self::META_EMAIL_SENT_AT, $email_sent_at );
			delete_post_meta( $post_id, self::META_EMAIL_PENDING );
		} else {
			update_post_meta( $post_id, self::META_EMAIL_PENDING, 1 );
		}
	}

	private function handle_api_exception(
		int $post_id,
		ApiException $exception,
		string $stage,
		int $draft_id
	): void {
		if ( $exception->auth ) {
			$this->set_state( $post_id, self::STATE_NEEDS_AUTH );
			$this->set_error( $post_id, $exception->getMessage() );
			return;
		}

		if ( $draft_id > 0 ) {
			$this->set_state( $post_id, self::STATE_DRAFT );
		} else {
			$this->set_state( $post_id, self::STATE_NEEDS_REVIEW );
		}

		$this->set_error( $post_id, $exception->getMessage() );

		// Retrying is safe only when no publish request was made. If a draft
		// exists, this stage only reads or updates that draft.
		if ( $draft_id > 0 && in_array( $stage, array( 'sync', 'publish_check' ), true ) && $exception->retryable ) {
			$this->schedule_retry( $post_id );
		}
	}

	private function schedule_retry( int $post_id ): void {
		$attempts = (int) get_post_meta( $post_id, self::META_ATTEMPTS, true );
		if ( $attempts >= 3 ) {
			return;
		}

		update_post_meta( $post_id, self::META_ATTEMPTS, $attempts + 1 );
		$delays = array( 60, 300, 900 );
		$this->schedule_process( $post_id, $delays[ $attempts ] );
	}

	private function schedule_process( int $post_id, int $delay ): void {
		$args = array( $post_id );
		if ( ! wp_next_scheduled( 'dfish_substack_process_post', $args ) ) {
			wp_schedule_single_event( time() + $delay, 'dfish_substack_process_post', $args );
		}
	}

	private function schedule_verification( int $post_id, int $delay ): void {
		$args = array( $post_id );
		if ( ! wp_next_scheduled( 'dfish_substack_verify_post', $args ) ) {
			wp_schedule_single_event( time() + $delay, 'dfish_substack_verify_post', $args );
		}
	}

	private function featured_image_url( \WP_Post $post ): ?string {
		$mode = Options::get()['image_mode'];
		if ( Options::IMAGE_NONE === $mode ) {
			return null;
		}

		$attachment_id = (int) get_post_thumbnail_id( $post );
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$path = get_attached_file( $attachment_id );
		if ( is_string( $path ) && is_readable( $path ) ) {
			return $this->api->upload_image( $path );
		}

		$url = wp_get_attachment_image_url( $attachment_id, 'full' );
		if ( $url ) {
			return $url;
		}

		throw new ApiException( 'The featured image could not be read or uploaded.' );
	}

	private function title_for( \WP_Post $post ): string {
		$title = trim(
			html_entity_decode(
				wp_strip_all_tags( $post->post_title ),
				ENT_QUOTES,
				get_bloginfo( 'charset' ) ?: 'UTF-8'
			)
		);

		return '' !== $title ? $title : sprintf( 'Post %d', $post->ID );
	}

	private function subtitle_for( \WP_Post $post ): string {
		if ( ! Options::get()['use_excerpt'] || '' === trim( $post->post_excerpt ) ) {
			return '';
		}

		return trim( wp_strip_all_tags( strip_shortcodes( $post->post_excerpt ) ) );
	}

	private function slug_for( \WP_Post $post ): string {
		$slug = strtolower( remove_accents( rawurldecode( $post->post_name ) ) );
		$slug = trim( preg_replace( '/[^a-z0-9]+/', '-', $slug ), '-' );

		if ( strlen( $slug ) > 60 ) {
			$slug = rtrim( substr( $slug, 0, 60 ), '-' );
		}

		return '' !== $slug ? $slug : 'post-' . $post->ID;
	}

	private function state( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META_STATE, true );
	}

	private function set_state( int $post_id, string $state ): void {
		update_post_meta( $post_id, self::META_STATE, $state );
	}

	private function set_error( int $post_id, string $message ): void {
		update_post_meta( $post_id, self::META_ERROR, $message );
	}

	private function clear_error( int $post_id ): void {
		delete_post_meta( $post_id, self::META_ERROR );
	}

	/**
	 * @param string[] $warnings
	 */
	private function set_warnings( int $post_id, array $warnings ): void {
		if ( empty( $warnings ) ) {
			delete_post_meta( $post_id, self::META_WARNINGS );
			return;
		}

		update_post_meta( $post_id, self::META_WARNINGS, array_values( $warnings ) );
	}

	private function add_warning( int $post_id, string $message ): void {
		$warnings   = get_post_meta( $post_id, self::META_WARNINGS, true );
		$warnings   = is_array( $warnings ) ? $warnings : array();
		$warnings[] = $message;
		update_post_meta( $post_id, self::META_WARNINGS, array_values( array_unique( $warnings ) ) );
	}

	private function acquire_lock( int $post_id ): bool {
		$existing = (int) get_post_meta( $post_id, self::META_LOCK, true );

		if ( $existing > 0 && time() - $existing < 15 * MINUTE_IN_SECONDS ) {
			return false;
		}

		if ( $existing > 0 ) {
			delete_post_meta( $post_id, self::META_LOCK );
		}

		return (bool) add_post_meta( $post_id, self::META_LOCK, time(), true );
	}

	private function release_lock( int $post_id ): void {
		delete_post_meta( $post_id, self::META_LOCK );
	}
}