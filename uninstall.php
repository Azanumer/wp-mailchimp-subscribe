<?php
/**
 * Uninstall WP Mailchimp Subscribe — remove the settings option.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'wms_settings' );
