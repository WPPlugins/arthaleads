<?php
/**
 * Runs when the plugin is deleted (not deactivated) from the WordPress admin.
 * Removes all options stored by Arthaleads Integration.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'arthaleads_options' );
delete_option( 'arthaleads_review' );

// Enquiries still waiting to be sent hold visitors' details: remove them too.
wp_clear_scheduled_hook( 'arthaleads_send_waiting' );
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'arthaleads_q_' ) . '%' ) ) as $arthaleads_name ) {
    delete_option( $arthaleads_name );
}
