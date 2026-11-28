<?php
/**
 * Plugin Name:       WP Mailchimp Subscribe
 * Plugin URI:        https://github.com/Azanumer/wp-mailchimp-subscribe
 * Description:       Newsletter signup form for Mailchimp — [mailchimp_form] shortcode, double opt-in, honeypot + per-IP rate limit, no JavaScript, no extra database tables.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Azanumer
 * Author URI:        https://github.com/Azanumer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-mailchimp-subscribe
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WMS_VERSION', '1.0.0' );
define( 'WMS_OPTION', 'wms_settings' );

/**
 * Default settings.
 *
 * @return array
 */
function wms_default_settings() {
    return array(
        'api_key'       => '',
        'list_id'       => '',
        'double_optin'  => 1,
        'button_text'   => 'Subscribe',
        'success_text'  => 'Thanks! Please check your email to confirm your subscription.',
        'already_text'  => 'You are already subscribed — welcome back!',
        'rate_limit'    => 5, // Submissions per IP per hour.
    );
}

/**
 * Get the merged settings array.
 *
 * @return array
 */
function wms_get_settings() {
    $settings = get_option( WMS_OPTION, array() );
    if ( ! is_array( $settings ) ) {
        $settings = array();
    }

    return array_merge( wms_default_settings(), $settings );
}

/**
 * Mailchimp API keys end with the data-centre, e.g. abc123-us21.
 *
 * @param string $api_key API key.
 * @return string Data-centre (us1, us21, ...) or empty string.
 */
function wms_api_datacentre( $api_key ) {
    $parts = explode( '-', trim( $api_key ) );
    $dc    = end( $parts );

    return ( 1 < count( $parts ) && preg_match( '/^[a-z]{2}\d+$/', $dc ) ) ? $dc : '';
}

/**
 * Client IP, honouring Cloudflare / trusted proxies only via the shared filter.
 *
 * @return string
 */
function wms_client_ip() {
    $ip = '';
    if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
        $ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
    } elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
        $ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
    }

    return apply_filters( 'wms_client_ip', $ip );
}

/**
 * Subscribe an email address to the configured Mailchimp audience.
 *
 * @param string $email      Subscriber email.
 * @param string $first_name Optional first name.
 * @return array{ok: bool, code: string, message: string}
 */
function wms_subscribe( $email, $first_name = '' ) {
    $settings = wms_get_settings();

    if ( '' === $settings['api_key'] || '' === $settings['list_id'] ) {
        return array(
            'ok'      => false,
            'code'    => 'not_configured',
            'message' => __( 'Newsletter signup is not configured yet.', 'wp-mailchimp-subscribe' ),
        );
    }

    $dc = wms_api_datacentre( $settings['api_key'] );
    if ( '' === $dc ) {
        return array(
            'ok'      => false,
            'code'    => 'bad_api_key',
            'message' => __( 'Newsletter signup is not configured correctly.', 'wp-mailchimp-subscribe' ),
        );
    }

    $url = sprintf(
        'https://%s.api.mailchimp.com/3.0/lists/%s/members',
        $dc,
        rawurlencode( $settings['list_id'] )
    );

    $body = array(
        'email_address' => $email,
        // pending = double opt-in confirmation email; subscribed = immediate.
        'status'        => ! empty( $settings['double_optin'] ) ? 'pending' : 'subscribed',
    );
    if ( '' !== $first_name ) {
        $body['merge_fields'] = array( 'FNAME' => $first_name );
    }

    $response = wp_remote_post(
        $url,
        array(
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( 'user:' . $settings['api_key'] ),
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( $body ),
            'timeout' => 15,
        )
    );

    if ( is_wp_error( $response ) ) {
        return array(
            'ok'      => false,
            'code'    => 'request_failed',
            'message' => __( 'Could not reach the newsletter service. Please try again later.', 'wp-mailchimp-subscribe' ),
        );
    }

    $status_code = (int) wp_remote_retrieve_response_code( $response );
    $data        = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ! is_array( $data ) ) {
        $data = array();
    }

    if ( 200 === $status_code || 201 === $status_code ) {
        return array(
            'ok'      => true,
            'code'    => 'subscribed',
            'message' => $settings['success_text'],
        );
    }

    // 400 with title "Member Exists" = already on the list.
    if ( 400 === $status_code && isset( $data['title'] ) && 'Member Exists' === $data['title'] ) {
        return array(
            'ok'      => true,
            'code'    => 'already_subscribed',
            'message' => $settings['already_text'],
        );
    }

    $detail = isset( $data['detail'] ) ? (string) $data['detail'] : '';
    if ( '' !== $detail && false === stripos( $detail, 'api key' ) ) {
        $message = $detail;
    } else {
        // Never leak API-key problems to visitors.
        $message = __( 'Something went wrong. Please try again later.', 'wp-mailchimp-subscribe' );
    }

    return array(
        'ok'      => false,
        'code'    => 'mailchimp_error',
        'message' => $message,
    );
}

/**
 * Handle a form submission. Runs on init so the page can re-render with a message.
 *
 * @return void
 */
function wms_handle_submission() {
    if ( ! isset( $_POST['wms_submit'] ) ) {
        return;
    }

    // Honeypot: bots fill it, humans never see it.
    if ( ! empty( $_POST['wms_website'] ) ) {
        return;
    }

    if ( ! isset( $_POST['_wms_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wms_nonce'] ) ), 'wms_subscribe' ) ) {
        $GLOBALS['wms_result'] = array(
            'ok'      => false,
            'message' => __( 'Security check failed. Please try again.', 'wp-mailchimp-subscribe' ),
        );
        return;
    }

    $settings = wms_get_settings();

    // Per-IP rate limit: N submissions per hour, counted in a transient.
    $ip         = wms_client_ip();
    $limit_key  = 'wms_rate_' . md5( $ip );
    $attempts   = (int) get_transient( $limit_key );
    if ( $attempts >= max( 1, (int) $settings['rate_limit'] ) ) {
        $GLOBALS['wms_result'] = array(
            'ok'      => false,
            'message' => __( 'Too many signup attempts. Please try again later.', 'wp-mailchimp-subscribe' ),
        );
        return;
    }
    set_transient( $limit_key, $attempts + 1, HOUR_IN_SECONDS );

    $email = isset( $_POST['wms_email'] ) ? sanitize_email( wp_unslash( $_POST['wms_email'] ) ) : '';
    if ( '' === $email || ! is_email( $email ) ) {
        $GLOBALS['wms_result'] = array(
            'ok'      => false,
            'message' => __( 'Please enter a valid email address.', 'wp-mailchimp-subscribe' ),
        );
        return;
    }

    $first_name = isset( $_POST['wms_name'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_name'] ) ) : '';

    $GLOBALS['wms_result'] = wms_subscribe( $email, $first_name );
}
add_action( 'init', 'wms_handle_submission' );

/**
 * Render the signup form.
 *
 * @param array $atts Shortcode attributes.
 * @return string
 */
function wms_shortcode_form( $atts ) {
    $atts = shortcode_atts(
        array(
            'button' => '',
        ),
        $atts,
        'mailchimp_form'
    );

    $settings    = wms_get_settings();
    $button_text = '' !== $atts['button'] ? $atts['button'] : $settings['button_text'];
    $result      = isset( $GLOBALS['wms_result'] ) ? $GLOBALS['wms_result'] : null;

    ob_start();
    ?>
    <form class="wms-form" method="post" action="<?php echo esc_url( get_permalink() ); ?>">
        <?php wp_nonce_field( 'wms_subscribe', '_wms_nonce' ); ?>
        <?php if ( $result ) : ?>
            <p class="wms-message <?php echo $result['ok'] ? 'wms-success' : 'wms-error'; ?>"><?php echo esc_html( $result['message'] ); ?></p>
        <?php endif; ?>
        <p>
            <label for="wms-name"><?php esc_html_e( 'First name', 'wp-mailchimp-subscribe' ); ?></label><br />
            <input type="text" id="wms-name" name="wms_name" autocomplete="given-name" />
        </p>
        <p>
            <label for="wms-email"><?php esc_html_e( 'Email address', 'wp-mailchimp-subscribe' ); ?> *</label><br />
            <input type="email" id="wms-email" name="wms_email" required autocomplete="email" />
        </p>
        <p class="wms-honeypot" aria-hidden="true" style="position:absolute;left:-9999px;">
            <label for="wms-website"><?php esc_html_e( 'Leave this field empty', 'wp-mailchimp-subscribe' ); ?></label>
            <input type="text" id="wms-website" name="wms_website" tabindex="-1" autocomplete="off" />
        </p>
        <p>
            <button type="submit" name="wms_submit" value="1"><?php echo esc_html( $button_text ); ?></button>
        </p>
    </form>
    <?php
    return ob_get_clean();
}
add_shortcode( 'mailchimp_form', 'wms_shortcode_form' );

/**
 * Settings page under Settings → Mailchimp Subscribe.
 *
 * @return void
 */
function wms_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wp-mailchimp-subscribe' ) );
    }

    if ( isset( $_POST['wms_save'] ) ) {
        check_admin_referer( 'wms_save_settings' );

        $settings = array(
            'api_key'       => isset( $_POST['wms_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_api_key'] ) ) : '',
            'list_id'       => isset( $_POST['wms_list_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_list_id'] ) ) : '',
            'double_optin'  => isset( $_POST['wms_double_optin'] ) ? 1 : 0,
            'button_text'   => isset( $_POST['wms_button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_button_text'] ) ) : 'Subscribe',
            'success_text'  => isset( $_POST['wms_success_text'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_success_text'] ) ) : '',
            'already_text'  => isset( $_POST['wms_already_text'] ) ? sanitize_text_field( wp_unslash( $_POST['wms_already_text'] ) ) : '',
            'rate_limit'    => isset( $_POST['wms_rate_limit'] ) ? max( 1, (int) $_POST['wms_rate_limit'] ) : 5,
        );

        update_option( WMS_OPTION, $settings );

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'wp-mailchimp-subscribe' ) . '</p></div>';
    }

    $settings = wms_get_settings();
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Mailchimp Subscribe', 'wp-mailchimp-subscribe' ); ?></h1>
        <p>
            <?php esc_html_e( 'Place the form anywhere with the shortcode', 'wp-mailchimp-subscribe' ); ?>
            <code>[mailchimp_form]</code>
            <?php esc_html_e( '— or override the button text with', 'wp-mailchimp-subscribe' ); ?>
            <code>[mailchimp_form button="Join free"]</code>
        </p>
        <form method="post" action="">
            <?php wp_nonce_field( 'wms_save_settings' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="wms-api-key"><?php esc_html_e( 'Mailchimp API key', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td>
                        <input type="password" id="wms-api-key" name="wms_api_key" value="<?php echo esc_attr( $settings['api_key'] ); ?>" class="regular-text" autocomplete="off" />
                        <p class="description"><?php esc_html_e( 'From Mailchimp → Account → Extras → API keys. The key ends with your data centre (e.g. -us21).', 'wp-mailchimp-subscribe' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wms-list-id"><?php esc_html_e( 'Audience (list) ID', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td>
                        <input type="text" id="wms-list-id" name="wms_list_id" value="<?php echo esc_attr( $settings['list_id'] ); ?>" class="regular-text" />
                        <p class="description"><?php esc_html_e( 'From Mailchimp → Audience → Settings → Audience name and defaults. A 10-character hex ID.', 'wp-mailchimp-subscribe' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Double opt-in', 'wp-mailchimp-subscribe' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="wms_double_optin" value="1" <?php checked( $settings['double_optin'], 1 ); ?> />
                            <?php esc_html_e( 'Send a confirmation email before adding the subscriber (recommended, and required in the EU).', 'wp-mailchimp-subscribe' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wms-button-text"><?php esc_html_e( 'Button text', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td><input type="text" id="wms-button-text" name="wms_button_text" value="<?php echo esc_attr( $settings['button_text'] ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="wms-success-text"><?php esc_html_e( 'Success message', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td><input type="text" id="wms-success-text" name="wms_success_text" value="<?php echo esc_attr( $settings['success_text'] ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="wms-already-text"><?php esc_html_e( 'Already-subscribed message', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td><input type="text" id="wms-already-text" name="wms_already_text" value="<?php echo esc_attr( $settings['already_text'] ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="wms-rate-limit"><?php esc_html_e( 'Submissions per IP per hour', 'wp-mailchimp-subscribe' ); ?></label></th>
                    <td><input type="number" id="wms-rate-limit" name="wms_rate_limit" value="<?php echo esc_attr( $settings['rate_limit'] ); ?>" min="1" max="100" /></td>
                </tr>
            </table>
            <?php submit_button( __( 'Save Settings', 'wp-mailchimp-subscribe' ), 'primary', 'wms_save' ); ?>
        </form>
    </div>
    <?php
}

/**
 * Register the settings page.
 *
 * @return void
 */
function wms_register_settings_page() {
    add_options_page(
        __( 'Mailchimp Subscribe', 'wp-mailchimp-subscribe' ),
        __( 'Mailchimp Subscribe', 'wp-mailchimp-subscribe' ),
        'manage_options',
        'wp-mailchimp-subscribe',
        'wms_settings_page'
    );
}
add_action( 'admin_menu', 'wms_register_settings_page' );
