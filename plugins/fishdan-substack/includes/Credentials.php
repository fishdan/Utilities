<?php
/**
 * Encrypted Substack connection credentials.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the publication URL, an encrypted Substack session cookie, and identity cache.
 *
 * The cookie is a password. It is encrypted with a key derived from WordPress
 * salts. Administrators can see the saved value on the settings page.
 */
final class Credentials {
	public const OPTION = 'dfish_substack_credentials';

	private const CIPHER = 'aes-256-gcm';

	/**
	 * @return array<string,mixed>
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	public function publication_url(): string {
		return (string) ( $this->get()['publication_url'] ?? '' );
	}

	public function has_token(): bool {
		$values = $this->get();
		return ! empty( $values['session_token'] );
	}

	public function is_configured(): bool {
		return '' !== $this->publication_url() && $this->has_token();
	}

	/**
	 * @throws \RuntimeException When the cookie cannot be decrypted.
	 */
	public function session_token(): string {
		$values = $this->get();
		if ( empty( $values['session_token'] ) ) {
			return '';
		}

		$packed = base64_decode( (string) $values['session_token'], true );
		if ( false === $packed || strlen( $packed ) < 29 ) {
			throw new \RuntimeException( 'The saved Substack cookie is not readable. Paste it again in the plugin settings.' );
		}

		$iv         = substr( $packed, 0, 12 );
		$tag        = substr( $packed, 12, 16 );
		$ciphertext = substr( $packed, 28 );
		$plaintext  = openssl_decrypt( $ciphertext, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag );

		if ( false === $plaintext ) {
			throw new \RuntimeException( 'The saved Substack cookie could not be decrypted. This usually means the WordPress security salts changed. Paste the cookie again.' );
		}

		return $plaintext;
	}

	/**
	 * Saves the connection. A blank cookie keeps the existing one only when the
	 * publication origin is unchanged, so a cookie is never sent to a new host.
	 *
	 * @throws \InvalidArgumentException For an invalid URL.
	 * @throws \RuntimeException When encryption is unavailable.
	 */
	/**
	 * Keeps a pasted session cookie intact.
	 *
	 * WordPress sanitize_text_field() strips %xx sequences, which destroys
	 * values such as s%3A... that Substack issues.
	 */
	public static function sanitize_session_token( string $token ): string {
		$token = trim( wp_check_invalid_utf8( $token ) );
		$token = str_replace( array( "\r", "\n", "\t", ' ' ), '', $token );

		if ( '' === $token ) {
			return '';
		}

		if ( preg_match( '/[<>]/', $token ) ) {
			throw new \InvalidArgumentException( 'The session cookie contains invalid characters. Copy the substack.sid value again.' );
		}

		return $token;
	}

	public function save( string $publication_url, string $session_token ): void {
		$url      = $this->normalize_url( $publication_url );
		$existing = $this->get();
		$old_url  = (string) ( $existing['publication_url'] ?? '' );

		$values = array(
			'publication_url' => $url,
			'session_token'   => $existing['session_token'] ?? '',
			'publication_id'  => $existing['publication_id'] ?? 0,
			'user_id'         => $existing['user_id'] ?? 0,
			'publication_name' => $existing['publication_name'] ?? '',
			'last_error'      => '',
			'last_error_at'   => 0,
		);

		if ( '' !== $session_token ) {
			$values['session_token']    = $this->encrypt( trim( $session_token ) );
			$values['publication_id']   = 0;
			$values['user_id']          = 0;
			$values['publication_name'] = '';
		} elseif ( $url !== $old_url ) {
			$values['session_token']    = '';
			$values['publication_id']   = 0;
			$values['user_id']          = 0;
			$values['publication_name'] = '';
		}

		$this->update( $values );
	}

	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * @param array<string,mixed> $values
	 */
	public function update( array $values ): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $values, '', 'no' );
			return;
		}

		update_option( self::OPTION, $values, false );
	}

	public function remember_identity( int $publication_id, int $user_id, string $name = '' ): void {
		$values                    = $this->get();
		$values['publication_id']  = $publication_id;
		$values['user_id']         = $user_id;
		$values['publication_name'] = $name;
		$values['last_error']      = '';
		$values['last_error_at']   = 0;
		$this->update( $values );
	}

	public function publication_id(): int {
		return (int) ( $this->get()['publication_id'] ?? 0 );
	}

	public function user_id(): int {
		return (int) ( $this->get()['user_id'] ?? 0 );
	}

	public function publication_name(): string {
		return (string) ( $this->get()['publication_name'] ?? '' );
	}

	public function mark_error( string $message ): void {
		$values                  = $this->get();
		$values['last_error']    = $message;
		$values['last_error_at'] = time();
		$this->update( $values );
	}

	public function last_error(): string {
		return (string) ( $this->get()['last_error'] ?? '' );
	}

	public function clear_error(): void {
		$values = $this->get();
		if ( empty( $values['last_error'] ) && empty( $values['last_error_at'] ) ) {
			return;
		}

		$values['last_error']    = '';
		$values['last_error_at'] = 0;
		$this->update( $values );
	}

	public function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			throw new \InvalidArgumentException( 'Enter the Substack publication URL.' );
		}

		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}

		$url   = untrailingslashit( esc_url_raw( $url ) );
		$parts = wp_parse_url( $url );

		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			throw new \InvalidArgumentException( 'Use an HTTPS Substack publication URL, such as https://yourname.substack.com.' );
		}

		if ( ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) || ( ! empty( $parts['path'] ) && '/' !== $parts['path'] ) ) {
			throw new \InvalidArgumentException( 'Use the publication root URL without a path, query string, or fragment.' );
		}

		return $url;
	}

	private function encrypt( string $plaintext ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			throw new \RuntimeException( 'The PHP OpenSSL extension is required to store the Substack cookie securely.' );
		}

		$iv  = random_bytes( 12 );
		$tag = '';
		$ciphertext = openssl_encrypt(
			$plaintext,
			self::CIPHER,
			$this->key(),
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			'',
			16
		);

		if ( false === $ciphertext ) {
			throw new \RuntimeException( 'The Substack cookie could not be encrypted.' );
		}

		return base64_encode( $iv . $tag . $ciphertext );
	}

	private function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|dfish-substack-credentials', true );
	}
}