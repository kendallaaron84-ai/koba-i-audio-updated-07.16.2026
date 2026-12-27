<?php
/** Short-lived, asset-bound private reader preview handoff. */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'KOBA_PRIVATE_PREVIEW_TTL', 10 * MINUTE_IN_SECONDS );
define( 'KOBA_PRIVATE_PREVIEW_COOKIE', 'koba_private_preview_session' );
define( 'KOBA_PRIVATE_PREVIEW_CLEANUP_LIMIT', 100 );

add_action( 'rest_api_init', function () {
    register_rest_route( 'kobai/v1', '/publication-preview-grant', array(
        'methods'             => 'POST',
        'callback'            => 'koba_create_private_preview_grant',
        'permission_callback' => 'koba_authorize_gateway_publication_preview',
    ) );
} );

function koba_private_preview_option_key( $kind, $token ) {
    $kind = $kind === 'session' ? 'session' : 'grant';
    $token = trim( (string) $token );
    if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
        return '';
    }
    return '_koba_private_preview_' . $kind . '_' . hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
}

function koba_schedule_private_preview_cleanup( $expires_at ) {
    $run_at = max( time() + MINUTE_IN_SECONDS, (int) $expires_at + MINUTE_IN_SECONDS );
    if ( ! wp_next_scheduled( 'koba_cleanup_private_preview_records' ) ) {
        wp_schedule_single_event( $run_at, 'koba_cleanup_private_preview_records' );
    }
}

function koba_cleanup_private_preview_records() {
    global $wpdb;
    $pattern = $wpdb->esc_like( '_koba_private_preview_' ) . '%';
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d",
            $pattern,
            KOBA_PRIVATE_PREVIEW_CLEANUP_LIMIT
        ),
        ARRAY_A
    );
    $now = time();
    $remaining_expirations = array();
    foreach ( is_array( $rows ) ? $rows : array() as $row ) {
        $record = maybe_unserialize( $row['option_value'] ?? null );
        if ( ! is_array( $record ) || (int) ( $record['expires_at'] ?? 0 ) <= $now ) {
            delete_option( sanitize_key( $row['option_name'] ?? '' ) );
        } else {
            $remaining_expirations[] = (int) $record['expires_at'];
        }
    }
    if ( $remaining_expirations ) {
        wp_schedule_single_event(
            max( $now + MINUTE_IN_SECONDS, min( $remaining_expirations ) + MINUTE_IN_SECONDS ),
            'koba_cleanup_private_preview_records'
        );
    } elseif ( is_array( $rows ) && count( $rows ) === KOBA_PRIVATE_PREVIEW_CLEANUP_LIMIT ) {
        // The bounded batch was full but every row was removed. Continue once
        // so a later batch cannot remain stranded behind the deleted rows.
        wp_schedule_single_event( $now + MINUTE_IN_SECONDS, 'koba_cleanup_private_preview_records' );
    }
}
add_action( 'koba_cleanup_private_preview_records', 'koba_cleanup_private_preview_records' );

function koba_create_private_preview_grant( $request ) {
    $params = $request->get_json_params();
    $params = is_array( $params ) ? $params : array();
    $asset_key = sanitize_text_field( $params['assetKey'] ?? '' );
    $page_id = absint( $params['pageId'] ?? 0 );
    $reader_handoff = sanitize_text_field( $params['readerHandoff'] ?? '' );
    if ( ! preg_match( '/^preview\.[a-f0-9]{64}\.[A-Za-z0-9_-]{32,128}$/', $reader_handoff ) ) {
        return new WP_Error(
            'koba_private_preview_handoff_invalid',
            'The private reader handoff is invalid.',
            array( 'status' => 400 )
        );
    }
    $user_id = get_current_user_id();
    $expires_at = time() + KOBA_PRIVATE_PREVIEW_TTL;
    $grant_token = '';
    for ( $attempt = 0; $attempt < 3; $attempt++ ) {
        try {
            $candidate = bin2hex( random_bytes( 32 ) );
        } catch ( Exception $error ) {
            return new WP_Error(
                'koba_private_preview_entropy_failed',
                'WordPress could not establish a secure private preview.',
                array( 'status' => 503 )
            );
        }
        $key = koba_private_preview_option_key( 'grant', $candidate );
        if ( add_option( $key, array(
            'asset_key'     => $asset_key,
            'page_id'       => $page_id,
            'user_id'       => $user_id,
            'reader_handoff'=> $reader_handoff,
            'expires_at'    => $expires_at,
        ), '', false ) ) {
            $grant_token = $candidate;
            break;
        }
    }
    if ( $grant_token === '' ) {
        return new WP_Error(
            'koba_private_preview_grant_failed',
            'WordPress could not establish a secure private preview.',
            array( 'status' => 503 )
        );
    }
    koba_schedule_private_preview_cleanup( $expires_at );
    return array(
        'success'    => true,
        'launch_url' => add_query_arg( 'koba_private_preview', rawurlencode( $grant_token ), home_url( '/' ) ),
        'expires_at' => gmdate( 'c', $expires_at ),
    );
}

function koba_private_preview_record_is_valid( $record, $page_id, $asset_key ) {
    if ( ! is_array( $record ) || (int) ( $record['expires_at'] ?? 0 ) <= time() ) {
        return false;
    }
    if (
        absint( $record['page_id'] ?? 0 ) !== absint( $page_id ) ||
        sanitize_text_field( $record['asset_key'] ?? '' ) !== sanitize_text_field( $asset_key )
    ) {
        return false;
    }
    $page = get_post( $page_id );
    return $page &&
        sanitize_key( $page->post_type ?? '' ) === 'page' &&
        sanitize_key( $page->post_status ?? '' ) === 'draft' &&
        koba_get_exact_publication_asset_key( $page_id ) === $asset_key &&
        in_array(
            sanitize_key( get_post_meta( $page_id, '_koba_publication_status', true ) ),
            array( 'draft', 'ready' ),
            true
        );
}

function koba_resolve_private_preview_session() {
    if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
        return null;
    }
    $method = strtoupper( sanitize_text_field( $_SERVER['REQUEST_METHOD'] ?? '' ) );
    if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || empty( $_GET['preview'] ) ) {
        return null;
    }
    $page_id = absint( $_GET['page_id'] ?? 0 );
    $session_token = sanitize_text_field( wp_unslash( $_COOKIE[ KOBA_PRIVATE_PREVIEW_COOKIE ] ?? '' ) );
    $key = koba_private_preview_option_key( 'session', $session_token );
    $record = $key ? get_option( $key, null ) : null;
    $asset_key = is_array( $record ) ? sanitize_text_field( $record['asset_key'] ?? '' ) : '';
    if ( ! koba_private_preview_record_is_valid( $record, $page_id, $asset_key ) ) {
        if ( $key ) delete_option( $key );
        return null;
    }
    $preview_user = get_userdata( absint( $record['user_id'] ?? 0 ) );
    $roles = $preview_user && is_array( $preview_user->roles ?? null )
        ? array_map( 'sanitize_key', $preview_user->roles )
        : array();
    if ( ! in_array( 'koba_gateway_publisher', $roles, true ) ) {
        delete_option( $key );
        return null;
    }
    return array(
        'asset_key' => $asset_key,
        'page_id'   => $page_id,
        'user_id'   => (int) $preview_user->ID,
    );
}

function koba_consume_private_preview_grant() {
    if ( ! isset( $_GET['koba_private_preview'] ) ) {
        return;
    }
    $method = strtoupper( sanitize_text_field( $_SERVER['REQUEST_METHOD'] ?? '' ) );
    if ( $method !== 'GET' ) {
        wp_die( 'This private preview request method is not allowed.', 'Private preview unavailable', array( 'response' => 405 ) );
    }
    nocache_headers();
    header( 'Referrer-Policy: no-referrer' );
    header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
    $grant_token = sanitize_text_field( wp_unslash( $_GET['koba_private_preview'] ) );
    $key = koba_private_preview_option_key( 'grant', $grant_token );
    $record = $key ? get_option( $key, null ) : null;
    // delete_option is the atomic winner: a concurrent replay may read the
    // record, but only one request can delete and continue.
    if ( ! $key || ! is_array( $record ) || ! delete_option( $key ) ) {
        wp_die( 'This private preview link is invalid or has already been used.', 'Private preview unavailable', array( 'response' => 401 ) );
    }
    $page_id = absint( $record['page_id'] ?? 0 );
    $asset_key = sanitize_text_field( $record['asset_key'] ?? '' );
    if ( ! koba_private_preview_record_is_valid( $record, $page_id, $asset_key ) ) {
        wp_die( 'This private preview link has expired or no longer matches the draft.', 'Private preview unavailable', array( 'response' => 401 ) );
    }
    try {
        $session_token = bin2hex( random_bytes( 32 ) );
    } catch ( Exception $error ) {
        wp_die( 'WordPress could not establish a secure private preview.', 'Private preview unavailable', array( 'response' => 503 ) );
    }
    $session_key = koba_private_preview_option_key( 'session', $session_token );
    if ( ! add_option( $session_key, array(
        'asset_key'  => $asset_key,
        'page_id'    => $page_id,
        'user_id'    => absint( $record['user_id'] ?? 0 ),
        'expires_at' => min( (int) $record['expires_at'], time() + KOBA_PRIVATE_PREVIEW_TTL ),
    ), '', false ) ) {
        wp_die( 'WordPress could not establish a secure private preview.', 'Private preview unavailable', array( 'response' => 503 ) );
    }
    koba_schedule_private_preview_cleanup( (int) $record['expires_at'] );
    $cookie_set = setcookie( KOBA_PRIVATE_PREVIEW_COOKIE, $session_token, array(
        'expires'  => min( (int) $record['expires_at'], time() + KOBA_PRIVATE_PREVIEW_TTL ),
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ) );
    if ( ! $cookie_set ) {
        delete_option( $session_key );
        wp_die( 'WordPress could not establish a secure private-preview session.', 'Private preview unavailable', array( 'response' => 503 ) );
    }
    $preview_url = get_preview_post_link( $page_id );
    if ( ! is_string( $preview_url ) || $preview_url === '' ) {
        delete_option( $session_key );
        wp_die( 'WordPress could not resolve the private draft.', 'Private preview unavailable', array( 'response' => 409 ) );
    }
    $preview_url .= '#koba_reader_handoff=' . rawurlencode( (string) $record['reader_handoff'] );
    wp_safe_redirect( $preview_url, 302, 'KOBA-I Private Preview' );
    exit;
}
add_action( 'template_redirect', 'koba_consume_private_preview_grant', 0 );

function koba_authenticate_private_preview_request( $user_id ) {
    if ( $user_id ) {
        return $user_id;
    }
    $preview = koba_resolve_private_preview_session();
    if ( ! $preview ) return $user_id;
    nocache_headers();
    header( 'Referrer-Policy: no-referrer' );
    header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
    return (int) $preview['user_id'];
}
add_filter( 'determine_current_user', 'koba_authenticate_private_preview_request', 30 );

/**
 * Core preview checks edit_post/read_post. The least-privilege integration role
 * intentionally lacks edit_others_pages, so bridge only the exact GET/HEAD
 * draft page already authorized by the short-lived preview session.
 */
function koba_private_preview_map_meta_cap( $caps, $cap, $user_id, $args ) {
    if ( ! in_array( $cap, array( 'edit_post', 'read_post' ), true ) ) {
        return $caps;
    }
    $preview = koba_resolve_private_preview_session();
    $requested_post_id = absint( $args[0] ?? 0 );
    if (
        ! $preview ||
        (int) $preview['user_id'] !== (int) $user_id ||
        (int) $preview['page_id'] !== $requested_post_id
    ) {
        return $caps;
    }
    return array( 'read' );
}
add_filter( 'map_meta_cap', 'koba_private_preview_map_meta_cap', 10, 4 );
