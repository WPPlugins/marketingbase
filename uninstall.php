<?php
/**
 * Uninstall cleanup: remove all stored connection data.
 *
 * @package MarketingBase
 */

// Only run from the WordPress uninstall lifecycle.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$marketingbase_settings = get_option( 'marketingbase_settings' );

// Revoke the WooCommerce REST key we minted, if any, so it isn't orphaned.
if ( is_array( $marketingbase_settings ) && ! empty( $marketingbase_settings['wc_api_key_id'] ) ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce provides no API to delete keys.
	$wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => (int) $marketingbase_settings['wc_api_key_id'] ), array( '%d' ) );
}

delete_option( 'marketingbase_settings' );
delete_option( 'marketingbase_flash' );
// AI shopping agents: counts, cached key directories and address ranges.
delete_option( 'marketingbase_agent_stats' );
foreach ( array( 'https://chatgpt.com', 'https://agent.bot.goog' ) as $marketingbase_agent_url ) {
	delete_transient( 'marketingbase_agent_keys_' . md5( $marketingbase_agent_url ) );
}
delete_transient( 'marketingbase_agent_ranges_' . md5( 'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json' ) );
delete_transient( 'marketingbase_connect_state' );
// Left by this plugin's earlier name, if an upgrade never ran.
delete_option( 'lcup_settings' );
delete_transient( 'lcup_connect_state' );
wp_clear_scheduled_hook( 'lcup_heartbeat_event' );

// Clear any scheduled heartbeat left behind.
$marketingbase_timestamp = wp_next_scheduled( 'marketingbase_heartbeat_event' );
if ( $marketingbase_timestamp ) {
	wp_unschedule_event( $marketingbase_timestamp, 'marketingbase_heartbeat_event' );
}
wp_clear_scheduled_hook( 'marketingbase_heartbeat_event' );
