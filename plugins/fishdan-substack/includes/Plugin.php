<?php
/**
 * Plugin bootstrap.
 *
 * @package DFish\Substack
 */

namespace DFish\Substack;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the plugin's services to WordPress hooks.
 */
final class Plugin {
	private static ?Plugin $instance = null;

	public Credentials $credentials;
	public ApiClient $api;
	public Publisher $publisher;
	public Admin $admin;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->credentials = new Credentials();
		$this->api         = new ApiClient( $this->credentials );
		$this->publisher   = new Publisher( $this->credentials, $this->api, new BlockConverter() );
		$this->admin       = new Admin( $this->credentials, $this->api, $this->publisher );

		add_action( 'transition_post_status', array( $this->publisher, 'on_transition' ), 10, 3 );
		add_action( 'dfish_substack_process_post', array( $this->publisher, 'process' ) );
		add_action( 'dfish_substack_verify_post', array( $this->publisher, 'verify_email' ) );

		$this->admin->register();
		Updates::register();
	}

	public static function activate(): void {
		Options::ensure_defaults();
	}

	public static function deactivate(): void {
		wp_unschedule_hook( 'dfish_substack_process_post' );
		wp_unschedule_hook( 'dfish_substack_verify_post' );
	}
}