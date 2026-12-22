<?php
/**
 * Uninstall. Cron events, queued actions, locks, progress state and transients always go;
 * tables, options, user meta and the WP-CLI export folder (uploads/repeatwright/) survive only when
 * "Keep data on uninstall" is on.
 *
 * @package Repeatwright
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$repeatwright_settings = get_option( 'repeatwright_settings', array() );
$repeatwright_keep     = ! empty( $repeatwright_settings['keep_data'] );
$repeatwright_hooks    = array( 'repeatwright_nightly', 'repeatwright_recalc_batch', 'repeatwright_email_batch', 'repeatwright_update_customer', 'repeatwright_update_identities', 'repeatwright_weekly_digest' );

foreach ( $repeatwright_hooks as $repeatwright_hook ) {
	wp_unschedule_hook( $repeatwright_hook );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $repeatwright_hook );
	}
}

// Action Scheduler (shipped with WooCommerce) is not loaded when WooCommerce is inactive, so remove our rows directly when its tables exist.
$repeatwright_as_actions = $wpdb->prefix . 'actionscheduler_actions';
$repeatwright_as_logs    = $wpdb->prefix . 'actionscheduler_logs';
$repeatwright_as_groups  = $wpdb->prefix . 'actionscheduler_groups';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $repeatwright_as_actions ) ) === $repeatwright_as_actions && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $repeatwright_as_groups ) ) === $repeatwright_as_groups ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$repeatwright_group_id   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s LIMIT 1', $repeatwright_as_groups, 'repeatwright' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$repeatwright_action_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT action_id FROM %i WHERE hook IN (%s, %s, %s, %s, %s) OR ( %d > 0 AND group_id = %d )', $repeatwright_as_actions, $repeatwright_hooks[0], $repeatwright_hooks[1], $repeatwright_hooks[2], $repeatwright_hooks[3], $repeatwright_hooks[4], $repeatwright_group_id, $repeatwright_group_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( array_map( 'intval', (array) $repeatwright_action_ids ) as $repeatwright_action_id ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $repeatwright_as_logs ) ) === $repeatwright_as_logs ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $repeatwright_as_logs, array( 'action_id' => $repeatwright_action_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->delete( $repeatwright_as_actions, array( 'action_id' => $repeatwright_action_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$wpdb->delete( $repeatwright_as_groups, array( 'slug' => 'repeatwright' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

delete_option( 'repeatwright_recalc_state' );
delete_option( 'repeatwright_batch_lock' );
delete_option( 'repeatwright_pending_identities' );
delete_option( 'repeatwright_digest_last_sent' );
delete_option( 'repeatwright_digest_last_run' );
foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'repeatwright_email_lock_' ) . '%' ) ) as $repeatwright_lock ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( (string) $repeatwright_lock );
}
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_repeatwright_' ) . '%', $wpdb->esc_like( '_transient_timeout_repeatwright_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

if ( $repeatwright_keep ) {
	return;
}

foreach ( array( 'repeatwright_customers', 'repeatwright_customer_products', 'repeatwright_customer_coupons', 'repeatwright_customer_months', 'repeatwright_segments', 'repeatwright_segment_members', 'repeatwright_emails', 'repeatwright_email_log', 'repeatwright_cohorts' ) as $repeatwright_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $repeatwright_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
foreach ( array( 'repeatwright_settings', 'repeatwright_db_version', 'repeatwright_last_recalc', 'repeatwright_data_built', 'repeatwright_thresholds_cache', 'repeatwright_activated_at', 'repeatwright_erased_emails', 'repeatwright_digest_snapshot' ) as $repeatwright_option ) {
	delete_option( $repeatwright_option );
}
delete_metadata( 'user', 0, 'repeatwright_dismissed_notices', '', true );

// CSV files written by `wp repeatwright export --file=…` contain personal data.
$repeatwright_uploads = wp_upload_dir( null, false );
if ( empty( $repeatwright_uploads['error'] ) && ! empty( $repeatwright_uploads['basedir'] ) ) {
	$repeatwright_export_dir = trailingslashit( $repeatwright_uploads['basedir'] ) . 'repeatwright';
	if ( is_dir( $repeatwright_export_dir ) ) {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( WP_Filesystem() && $wp_filesystem ) {
			$wp_filesystem->delete( $repeatwright_export_dir, true, 'd' );
		}
	}
}
