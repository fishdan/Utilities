<?php
/**
 * Minimal Substack API client.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An API failure with enough context to decide whether a retry is safe.
 */
final class ApiException extends \RuntimeException {
	public int $status;
	public bool $retryable;
	public bool $auth;

	public function __construct( string $message, int $status = 0, bool $retryable = false, bool $auth = false ) {
		parent::__construct( $message );
		$this->status    = $status;
		$this->retryable = $retryable;
		$this->auth      = $auth;
	}
}

/**
 * Talks to the same private endpoints as Substack's web editor.
 *
 * Substack does not provide a public API. This class intentionally covers
 * only the small create-draft-and-publish surface this plugin needs.
 */
final class ApiClient {
	private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
	private const TIMEOUT    = 60;
	private const MAX_IMAGE  = 20971520; // 20 MB.

	private Credentials $credentials;

	public function __construct( Credentials $credentials ) {
		$this->credentials = $credentials;
	}

	/**
	 * @param array<string,mixed>|null $payload JSON body.
	 * @param string|null              $base    Optional API origin. Defaults to the publication URL.
	 * @return array<string,mixed>
	 * @throws ApiException On any non-2xx response or transport failure.
	 */
	public function request( string $method, string $path, ?array $payload = null, ?string $base = null ): array {
		$base  = $base ?: $this->credentials->publication_url();
		$token = $this->credentials->session_token();

		if ( '' === $base || '' === $token ) {
			throw new ApiException(
				'Substack is not connected. Add the publication URL and session cookie in Settings > Substack Publisher.',
				0,
				false,
				true
			);
		}

		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Cookie'       => $this->session_cookie_header( $token ),
				'User-Agent'   => self::USER_AGENT,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);

		if ( null !== $payload ) {
			$args['body'] = wp_json_encode( $payload );
		}

		$response = wp_remote_request( $base . '/api/v1' . $path, $args );

		if ( is_wp_error( $response ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
			throw new ApiException(
				'Could not reach Substack: ' . $response->get_error_message(),
				0,
				true
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );

		if ( $status < 200 || $status >= 300 ) {
			$message = $this->error_message( $body );
			$auth    = 401 === $status || 403 === $status;

			if ( $auth ) {
				$this->credentials->mark_error(
					'Substack rejected the saved session cookie. Paste a fresh substack.sid cookie in Settings > Substack Publisher.'
				);
				$message = 'Substack rejected the session cookie. Cookies usually expire after two to four weeks. ' . $message;
			} elseif ( 429 === $status || $status >= 500 ) {
				$message = 'Substack returned HTTP ' . $status . '. ' . $message;
			} else {
				$message = 'Substack returned HTTP ' . $status . '. ' . $message;
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped when rendered in the admin UI.
			throw new ApiException( $message, $status, 429 === $status || $status >= 500, $auth );
		}

		if ( '' === trim( $body ) ) {
			$this->credentials->clear_error();
			return array();
		}

		$decoded = json_decode( $body, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			throw new ApiException( 'Substack returned a response that was not valid JSON.' );
		}

		$this->credentials->clear_error();

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * @return array{publication_id:int,user_id:int}
	 */
	public function whoami(): array {
		$publication_id = $this->credentials->publication_id();
		$user_id        = $this->credentials->user_id();

		if ( $publication_id > 0 && $user_id > 0 ) {
			return array(
				'publication_id' => $publication_id,
				'user_id'        => $user_id,
			);
		}

		$publication = $this->publication();
		$profile     = $this->request( 'GET', '/user/profile/self', null, 'https://substack.com' );

		$publication_id = $publication_id ?: (int) ( $publication['id'] ?? 0 );
		$user_id        = $user_id ?: (int) ( $profile['id'] ?? 0 );

		if ( $publication_id <= 0 || $user_id <= 0 ) {
			throw new ApiException( 'Substack did not return a publication ID and user ID. Check that the cookie belongs to an author on this publication.' );
		}

		if ( ! $this->profile_can_publish( $profile, $publication ) ) {
			throw new ApiException( 'The saved cookie is signed in, but that account is not an author on this publication.' );
		}

		$this->credentials->remember_identity( $publication_id, $user_id, $this->credentials->publication_name() );

		return array(
			'publication_id' => $publication_id,
			'user_id'        => $user_id,
		);
	}

	/**
	 * @param array<string,mixed> $profile
	 * @param array<string,mixed> $publication
	 */
	private function profile_can_publish( array $profile, array $publication ): bool {
		$publication_id = (int) ( $publication['id'] ?? 0 );
		$author_id      = (int) ( $publication['author_id'] ?? 0 );
		$user_id        = (int) ( $profile['id'] ?? 0 );

		if ( $author_id > 0 && $author_id === $user_id ) {
			return true;
		}

		$roles = isset( $profile['publicationUsers'] ) && is_array( $profile['publicationUsers'] )
			? $profile['publicationUsers']
			: array();

		foreach ( $roles as $role ) {
			if ( ! is_array( $role ) ) {
				continue;
			}

			$owned = isset( $role['publication'] ) && is_array( $role['publication'] ) ? $role['publication'] : array();
			if ( $publication_id > 0 && (int) ( $owned['id'] ?? 0 ) === $publication_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function publication(): array {
		return $this->request( 'GET', '/publication' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get_draft( int $post_id ): array {
		return $this->request( 'GET', '/drafts/' . $post_id );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function create_draft( array $payload ): array {
		return $this->request( 'POST', '/drafts', $payload );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function update_draft( int $post_id, array $payload ): array {
		return $this->request( 'PUT', '/drafts/' . $post_id, $payload );
	}

	/**
	 * Sets the public slug and reads it back.
	 *
	 * POST /drafts silently drops slug, while PUT accepts it. A successful PUT
	 * is not enough: Substack can replace the value, so verify it.
	 *
	 * @param mixed $current_slug Slug already returned by create_draft, if any.
	 * @throws ApiException
	 */
	public function ensure_slug( int $post_id, string $wanted, $current_slug = null ): string {
		if ( $wanted === $current_slug ) {
			return $wanted;
		}

		$this->update_draft( $post_id, array( 'slug' => $wanted ) );
		$draft = $this->get_draft( $post_id );
		$live  = $draft['slug'] ?? null;

		if ( $wanted !== $live ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are escaped in the admin UI.
			throw new ApiException(
				sprintf(
					'Substack did not keep the requested slug "%1$s" (it reports "%2$s"). Change the slug and retry.',
					$wanted,
					(string) $live
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $wanted;
	}

	/**
	 * Publishes now and asks Substack to email subscribers.
	 *
	 * This is deliberately a separate method with no retry wrapper. A retry
	 * after an ambiguous response could send the email twice.
	 *
	 * @return array<string,mixed>
	 */
	public function publish_and_email( int $post_id ): array {
		return $this->request(
			'POST',
			'/drafts/' . $post_id . '/publish',
			array(
				'send'               => true,
				'share_automatically' => false,
			)
		);
	}

	/**
	 * Uploads a local image as a data URI and returns its Substack CDN URL.
	 *
	 * @throws ApiException
	 */
	public function upload_image( string $path ): string {
		if ( ! is_readable( $path ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped when rendered in the admin UI.
			throw new ApiException( 'The featured image file is not readable: ' . basename( $path ) );
		}

		$size = filesize( $path );
		if ( false === $size || $size > self::MAX_IMAGE ) {
			throw new ApiException( 'The featured image is larger than 20 MB. Use a smaller image and retry.' );
		}

		$type = wp_check_filetype( $path );
		$mime = ! empty( $type['type'] ) ? $type['type'] : 'image/jpeg';

		if ( 0 !== strpos( $mime, 'image/' ) ) {
			throw new ApiException( 'The featured image is not a supported image file.' );
		}

		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local media file for upload.
		if ( false === $bytes ) {
			throw new ApiException( 'The featured image could not be read.' );
		}

		$response = $this->request(
			'POST',
			'/image',
			array( 'image' => 'data:' . $mime . ';base64,' . base64_encode( $bytes ) )
		);

		$url = (string) ( $response['url'] ?? '' );
		if ( '' === $url ) {
			throw new ApiException( 'Substack accepted the image but did not return a URL.' );
		}

		return $url;
	}

	public function edit_url( int $post_id ): string {
		return $this->credentials->publication_url() . '/publish/post/' . $post_id;
	}

	public function drafts_url(): string {
		return $this->credentials->publication_url() . '/publish/posts/drafts';
	}

	public function public_url( string $slug ): string {
		return $this->credentials->publication_url() . '/p/' . rawurlencode( $slug );
	}

	/**
	 * Substack currently issues substack.sid. Older sessions used connect.sid.
	 * Send both names with the same value so either server still authenticates.
	 */
	private function session_cookie_header( string $token ): string {
		return 'substack.sid=' . $token . '; connect.sid=' . $token;
	}

	private function error_message( string $body ): string {
		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) && ! empty( $decoded['error'] ) ) {
			return (string) $decoded['error'];
		}

		$plain = trim( wp_strip_all_tags( $body ) );
		return '' !== $plain ? substr( $plain, 0, 400 ) : 'No error details were returned.';
	}
}