<?php
/**
 * Apiro Yoast Auto Filler Uninstall
 *
 * Uninstalling Apiro Yoast Auto Filler cleans up all database options.
 *
 * @package    ApiroYoastAutoFiller
 * @author     Fakhrul Alam
 * @license    GPL-2.0+
 * @link       https://www.gnu.org/licenses/gpl-2.0.html
 */

// If uninstall not called from WordPress, exit
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete options from options table
delete_option( 'ayaf_bulk_offset' );
delete_option( 'ayaf_last_processed_id' );
delete_option( 'ayaf_bulk_stats' );
delete_option( 'ayaf_change_log' );
delete_option( 'ayaf_engine_type' );
delete_option( 'ayaf_post_types' );
delete_option( 'ayaf_custom_api_url' );
delete_option( 'ayaf_custom_api_key' );
delete_option( 'ayaf_custom_api_model' );
delete_option( 'ayaf_bulk_failures' );
delete_post_meta_by_key( '_ayaf_draft_fill' );
