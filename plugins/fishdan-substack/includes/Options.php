<?php
/**
 * Plugin settings.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and sanitizes the publishing options.
 */
final class Options {
	public const OPTION = 'dfish_substack_options';

	public const MODE_DRAFT        = 'draft';
	public const MODE_PUBLISH_EMAIL = 'publish_email';

	public const IMAGE_COVER_BODY = 'cover_body';
	public const IMAGE_COVER_ONLY = 'cover_only';
	public const IMAGE_NONE       = 'none';

	private const DEFAULTS = array(
		'mode'        => self::MODE_DRAFT,
		'post_types'  => array( 'post' ),
		'use_excerpt' => true,
		'image_mode'  => self::IMAGE_COVER_BODY,
	);

	/**
	 * @return array{mode:string,post_types:string[],use_excerpt:bool,image_mode:string}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$values = wp_parse_args( $stored, self::DEFAULTS );

		$values['mode']       = in_array( $values['mode'], array( self::MODE_DRAFT, self::MODE_PUBLISH_EMAIL ), true )
			? $values['mode']
			: self::MODE_DRAFT;
		$values['image_mode'] = in_array(
			$values['image_mode'],
			array( self::IMAGE_COVER_BODY, self::IMAGE_COVER_ONLY, self::IMAGE_NONE ),
			true
		)
			? $values['image_mode']
			: self::IMAGE_COVER_BODY;
		$values['post_types'] = is_array( $values['post_types'] )
			? array_values( array_unique( array_map( 'sanitize_key', $values['post_types'] ) ) )
			: array( 'post' );
		$values['use_excerpt'] = (bool) $values['use_excerpt'];

		return $values;
	}

	public static function ensure_defaults(): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::DEFAULTS, '', 'no' );
		}
	}

	/**
	 * Settings API sanitize callback.
	 *
	 * @param mixed $input Raw option value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$mode  = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : self::MODE_DRAFT;

		$public_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $public_types['attachment'] );

		$post_types = array();
		if ( ! empty( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
			$post_types = array_values(
				array_intersect(
					array_map( 'sanitize_key', $input['post_types'] ),
					array_keys( $public_types )
				)
			);
		}

		$image_mode = isset( $input['image_mode'] ) ? sanitize_key( $input['image_mode'] ) : self::IMAGE_COVER_BODY;

		return array(
			'mode'        => in_array( $mode, array( self::MODE_DRAFT, self::MODE_PUBLISH_EMAIL ), true )
				? $mode
				: self::MODE_DRAFT,
			'post_types'  => $post_types,
			'use_excerpt' => ! empty( $input['use_excerpt'] ),
			'image_mode'  => in_array(
				$image_mode,
				array( self::IMAGE_COVER_BODY, self::IMAGE_COVER_ONLY, self::IMAGE_NONE ),
				true
			)
				? $image_mode
				: self::IMAGE_COVER_BODY,
		);
	}

	public static function is_enabled_for( string $post_type ): bool {
		return in_array( $post_type, self::get()['post_types'], true );
	}
}