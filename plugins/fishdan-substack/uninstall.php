<?php
/**
 * Removes local plugin data.
 *
 * This does not change or delete any post on Substack.
 *
 * @package DFish\Substack
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$dfish_substack_post_meta = array(
	'_dfish_substack_state',
	'_dfish_substack_post_id',
	'_dfish_substack_slug',
	'_dfish_substack_url',
	'_dfish_substack_edit_url',
	'_dfish_substack_error',
	'_dfish_substack_warnings',
	'_dfish_substack_email_sent_at',
	'_dfish_substack_email_pending',
	'_dfish_substack_email_checks',
	'_dfish_substack_attempts',
	'_dfish_substack_lock',
);

foreach ( $dfish_substack_post_meta as $dfish_substack_key ) {
	delete_metadata( 'post', 0, $dfish_substack_key, '', true );
}

delete_option( 'dfish_substack_options' );
delete_option( 'dfish_substack_credentials' );
delete_option( 'external_updates-fishdan-substack' );
delete_site_option( 'external_updates-fishdan-substack' );

wp_unschedule_hook( 'dfish_substack_process_post' );
wp_unschedule_hook( 'dfish_substack_verify_post' );

delete_transient( 'dfish_substack_notice_' . get_current_user_id() );