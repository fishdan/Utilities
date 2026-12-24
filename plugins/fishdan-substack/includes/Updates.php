<?php
/**
 * GitHub release update checks.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers Plugin Update Checker against the configured GitHub repository.
 */
final class Updates {
	public const SLUG       = 'fishdan-substack';
	public const ASSET_NAME = 'fishdan-substack.zip';

	/**
	 * @var object|null
	 */
	private static $checker = null;

	public static function register(): void {
		$repo_url = self::repo_url();
		if ( '' === $repo_url ) {
			return;
		}

		$library = DFISH_SUBSTACK_DIR . 'plugin-update-checker/plugin-update-checker.php';
		if ( ! is_readable( $library ) ) {
			return;
		}

		require_once $library;

		if ( ! class_exists( '\YahnisElsts\PluginUpdateChecker\v6\PucFactory' ) ) {
			return;
		}

		self::$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
			$repo_url,
			DFISH_SUBSTACK_FILE,
			self::SLUG
		);

		$api = self::$checker->getVcsApi();
		if ( $api ) {
			$api->enableReleaseAssets(
				'/^' . preg_quote( self::ASSET_NAME, '/' ) . '$/',
				\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::REQUIRE_RELEASE_ASSETS
			);
			$api->setReleaseFilter(
				array( self::class, 'release_has_plugin_zip' ),
				\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::RELEASE_FILTER_SKIP_PRERELEASE,
				50
			);
		}

		add_filter(
			'puc_vcs_update_detection_strategies-' . self::SLUG,
			array( self::class, 'only_github_releases' )
		);
	}

	/**
	 * GitHub owner/name for plugin releases.
	 *
	 * The value comes from DFISH_SUBSTACK_GITHUB_REPO, then the
	 * dfish_substack_github_repo filter. fishdan/Utilities is rejected because
	 * that repository's release stream is shared with other tools.
	 */
	public static function github_repo(): string {
		$repo = defined( 'DFISH_SUBSTACK_GITHUB_REPO' ) ? (string) DFISH_SUBSTACK_GITHUB_REPO : '';
		$repo = (string) apply_filters( 'dfish_substack_github_repo', $repo );
		$repo = trim( $repo, "/ \t\n\r\0\x0B" );

		if ( '' === $repo || ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			return '';
		}

		if ( 'fishdan/Utilities' === $repo ) {
			return '';
		}

		return $repo;
	}

	/**
	 * Repository URL passed to Plugin Update Checker.
	 */
	public static function repo_url(): string {
		$repo = self::github_repo();
		if ( '' === $repo ) {
			return '';
		}

		return 'https://github.com/' . $repo . '/';
	}

	/**
	 * Accept only releases that publish the stable plugin zip.
	 *
	 * Plugin Update Checker strips a leading "v" from the tag before this
	 * callback runs.
	 *
	 * @param string $version_number Release version after the leading "v" is removed.
	 * @param object $release        GitHub release object.
	 */
	public static function release_has_plugin_zip( $version_number, $release ): bool {
		unset( $version_number );

		if ( ! is_object( $release ) || empty( $release->assets ) || ! is_array( $release->assets ) ) {
			return false;
		}

		foreach ( $release->assets as $asset ) {
			if ( is_object( $asset ) && isset( $asset->name ) && self::ASSET_NAME === $asset->name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Use GitHub releases only. Tags and branches can download a whole repository tree.
	 *
	 * @param array<string, callable> $strategies Update detection strategies.
	 * @return array<string, callable>
	 */
	public static function only_github_releases( $strategies ): array {
		if ( ! is_array( $strategies ) ) {
			return array();
		}

		if ( isset( $strategies['latest_release'] ) ) {
			return array(
				'latest_release' => $strategies['latest_release'],
			);
		}

		return array();
	}

	/**
	 * @return object|null
	 */
	public static function checker() {
		return self::$checker;
	}
}
