<?php
/**
 * Authentication and authorization boundary for publication writes received
 * from the KOBA-I WordPress egress gateway.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function koba_mark_gateway_application_password_authentication( $user, $application_password_item ) {
    unset( $application_password_item );
    $GLOBALS['koba_gateway_application_password_user_id'] = isset( $user->ID )
        ? (int) $user->ID
        : 0;
}
add_action(
    'application_password_did_authenticate',
    'koba_mark_gateway_application_password_authentication',
    10,
    2
);

function koba_normalize_gateway_site_origin( $value ) {
    $parts = parse_url( trim( (string) $value ) );
    if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
        return '';
    }
    $scheme = strtolower( (string) $parts['scheme'] );
    if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
        return '';
    }
    $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
    $port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
    return $scheme . '://' . $host . $port;
}

function koba_gateway_permission_error( $code, $message, $status ) {
    return new WP_Error( $code, $message, array( 'status' => $status ) );
}

function koba_authorize_gateway_publication_write( $request ) {
    $current_user = wp_get_current_user();
    $current_user_id = isset( $current_user->ID ) ? (int) $current_user->ID : 0;
    $application_password_user_id = isset( $GLOBALS['koba_gateway_application_password_user_id'] )
        ? (int) $GLOBALS['koba_gateway_application_password_user_id']
        : 0;

    if (
        $current_user_id <= 0 ||
        $application_password_user_id <= 0 ||
        $application_password_user_id !== $current_user_id
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_authentication_required',
            'Authenticated KOBA-I gateway credentials are required.',
            401
        );
    }

    if (
        get_option( 'koba_license_status' ) !== 'active' ||
        trim( (string) get_option( 'koba_license_key' ) ) === ''
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_site_not_authorized',
            'This WordPress site is not connected to an active KOBA-I workspace.',
            403
        );
    }

    $licensed_origin = koba_normalize_gateway_site_origin(
        get_option( 'koba_license_associated_website' )
    );
    $current_origin = koba_normalize_gateway_site_origin( home_url( '/' ) );
    if ( ! $licensed_origin || ! $current_origin || $licensed_origin !== $current_origin ) {
        return koba_gateway_permission_error(
            'koba_gateway_site_origin_mismatch',
            'The KOBA-I workspace is registered to another WordPress origin.',
            403
        );
    }

    $params = $request->get_json_params();
    $params = is_array( $params ) ? $params : array();
    $incoming_studio_key = isset( $params['studioKey'] ) && is_string( $params['studioKey'] )
        ? strtoupper( trim( $params['studioKey'] ) )
        : '';
    $licensed_studio_key = strtoupper( trim( (string) get_option( 'koba_license_key' ) ) );
    if ( ! $incoming_studio_key || ! hash_equals( $licensed_studio_key, $incoming_studio_key ) ) {
        return koba_gateway_permission_error(
            'koba_gateway_studio_key_mismatch',
            'The publication workspace does not match this WordPress installation.',
            403
        );
    }
    $incoming_origin = isset( $params['targetWpOrigin'] ) && is_string( $params['targetWpOrigin'] )
        ? koba_normalize_gateway_site_origin( $params['targetWpOrigin'] )
        : '';
    if ( ! $incoming_origin || $incoming_origin !== $current_origin ) {
        return koba_gateway_permission_error(
            'koba_gateway_destination_mismatch',
            'The publication destination does not match this WordPress installation.',
            403
        );
    }
    // Match the write handler's legacy default exactly. Omitting status must
    // never let an edit-only account create a published record.
    $status = sanitize_key( $params['status'] ?? 'published' );
    $required_capabilities = $status === 'published'
        ? array( 'publish_posts', 'publish_pages' )
        : array( 'edit_posts', 'edit_pages' );
    foreach ( $required_capabilities as $capability ) {
        if ( ! current_user_can( $capability ) ) {
            return koba_gateway_permission_error(
                'koba_gateway_capability_required',
                'The authenticated gateway user may not modify publications on this site.',
                403
            );
        }
    }

    foreach ( array( 'expectedPublicationId', 'expectedPageId' ) as $field ) {
        $expected_id = absint( $params[ $field ] ?? 0 );
        if ( $expected_id > 0 && ! current_user_can( 'edit_post', $expected_id ) ) {
            return koba_gateway_permission_error(
                'koba_gateway_publication_forbidden',
                'The authenticated gateway user may not modify the requested publication.',
                403
            );
        }
    }

    return true;
}

/** Serialize retries across both REST routes before resolving or creating posts. */
function koba_gateway_write_publication( $request ) {
    global $wpdb;
    $params = $request->get_json_params();
    $params = is_array( $params ) ? $params : array();
    $asset_key = sanitize_text_field( $params['assetKey'] ?? ( $params['asset_key'] ?? '' ) );
    if ( $asset_key === '' ) {
        return new WP_Error( 'missing_data', 'Missing assetKey identifier.', array( 'status' => 400 ) );
    }
    // INSERT IGNORE acquires the unique option_name only once, without the
    // add_option upsert or object-cache races. Never steal a timed-out lock.
    $lock_name = 'koba_publication_write_' . hash( 'sha256', $asset_key );
    $lock_token = wp_generate_uuid4();
    $acquired = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
        $lock_name, $lock_token
    ) );
    if ( $acquired !== 1 ) {
        return new WP_Error( 'koba_publication_busy',
            'This publication is already synchronizing. Retry after the current request completes.',
            array( 'status' => 409 ) );
    }
    try {
        return koba_agent_create_vault_page( $request );
    } finally {
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            $lock_name, $lock_token
        ) );
    }
}

function koba_find_publication_post_by_asset_key( $asset_key, $post_type ) {
    $query = new WP_Query(
        array(
            'post_type'      => $post_type,
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => array(
                'relation' => 'OR',
                array( 'key' => 'koba_asset_key', 'value' => $asset_key ),
                array( 'key' => 'assetKey', 'value' => $asset_key ),
                array( 'key' => '_koba_asset_key', 'value' => $asset_key ),
            ),
        )
    );

    return ! empty( $query->posts ) ? (int) $query->posts[0] : 0;
}

function koba_resolve_existing_publication_post( $expected_id, $asset_key, $post_type, $slug ) {
    if ( $expected_id > 0 ) {
        $expected_post = get_post( $expected_id );
        if ( ! $expected_post || $expected_post->post_type !== $post_type ) {
            return koba_gateway_permission_error(
                'publication_identity_conflict',
                'The saved WordPress publication identity no longer resolves to the expected record.',
                409
            );
        }
        $expected_asset_key = get_post_meta( $expected_id, 'koba_asset_key', true );
        if ( ! $expected_asset_key ) {
            $expected_asset_key = get_post_meta( $expected_id, 'assetKey', true );
        }
        if ( $expected_asset_key && $expected_asset_key !== $asset_key ) {
            return koba_gateway_permission_error(
                'publication_identity_conflict',
                'The saved WordPress record belongs to a different publication.',
                409
            );
        }
        return $expected_id;
    }

    $asset_post_id = koba_find_publication_post_by_asset_key( $asset_key, $post_type );
    if ( $asset_post_id > 0 ) {
        return $asset_post_id;
    }

    $slug_post = get_page_by_path( $slug, OBJECT, $post_type );
    if ( ! $slug_post ) {
        return 0;
    }
    $slug_asset_key = get_post_meta( $slug_post->ID, 'koba_asset_key', true );
    if ( ! $slug_asset_key ) {
        $slug_asset_key = get_post_meta( $slug_post->ID, 'assetKey', true );
    }
    if ( $slug_asset_key && $slug_asset_key !== $asset_key ) {
        return koba_gateway_permission_error(
            'publication_identity_conflict',
            'The requested WordPress slug belongs to a different publication.',
            409
        );
    }
    return (int) $slug_post->ID;
}

function koba_authorize_gateway_identity() {
    $current_user = wp_get_current_user();
    $current_user_id = isset( $current_user->ID ) ? (int) $current_user->ID : 0;
    $application_password_user_id = isset( $GLOBALS['koba_gateway_application_password_user_id'] )
        ? (int) $GLOBALS['koba_gateway_application_password_user_id']
        : 0;

    if (
        $current_user_id <= 0 ||
        $application_password_user_id <= 0 ||
        $application_password_user_id !== $current_user_id
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_authentication_required',
            'Authenticated KOBA-I gateway credentials are required.',
            401
        );
    }

    if (
        get_option( 'koba_license_status' ) !== 'active' ||
        trim( (string) get_option( 'koba_license_key' ) ) === ''
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_site_not_authorized',
            'This WordPress site is not connected to an active KOBA-I workspace.',
            403
        );
    }

    $licensed_origin = koba_normalize_gateway_site_origin(
        get_option( 'koba_license_associated_website' )
    );
    $current_origin = koba_normalize_gateway_site_origin( home_url( '/' ) );
    if ( ! $licensed_origin || ! $current_origin || $licensed_origin !== $current_origin ) {
        return koba_gateway_permission_error(
            'koba_gateway_site_origin_mismatch',
            'The KOBA-I workspace is registered to another WordPress origin.',
            403
        );
    }

    return true;
}

function koba_gateway_request_params( $request ) {
    $params = method_exists( $request, 'get_params' )
        ? $request->get_params()
        : $request->get_json_params();
    return is_array( $params ) ? $params : array();
}

function koba_authorize_gateway_publication_readback( $request ) {
    $identity_authorized = koba_authorize_gateway_identity();
    if ( is_wp_error( $identity_authorized ) ) {
        return $identity_authorized;
    }

    if ( ! current_user_can( 'read' ) ) {
        return koba_gateway_permission_error(
            'koba_gateway_capability_required',
            'The authenticated gateway user may not read publication receipts on this site.',
            403
        );
    }

    $params = koba_gateway_request_params( $request );
    $studio_key = $params['studioKey'] ?? null;
    $target_origin = $params['targetWpOrigin'] ?? null;
    $local_key = trim( (string) get_option( 'koba_license_key' ) );
    if ( ! is_string( $studio_key ) || ! hash_equals( $local_key, trim( $studio_key ) ) ||
         ! is_string( $target_origin ) || koba_normalize_gateway_site_origin( $target_origin ) !== koba_normalize_gateway_site_origin( home_url( '/' ) ) ) {
        return koba_gateway_permission_error( 'koba_gateway_receipt_site_mismatch', 'The readback request does not match this licensed WordPress site.', 403 );
    }
    $publication_id = absint( $params['publicationId'] ?? 0 );
    $page_id = absint( $params['pageId'] ?? 0 );
    if ( $publication_id <= 0 || $page_id <= 0 ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_identity_required',
            'Both WordPress record identifiers are required.',
            400
        );
    }

    foreach ( array( $publication_id, $page_id ) as $post_id ) {
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return koba_gateway_permission_error(
                'koba_gateway_publication_forbidden',
                'The authenticated gateway user may not read the requested publication receipt.',
                403
            );
        }
    }

    return true;
}

function koba_get_exact_publication_asset_key( $post_id ) {
    $asset_keys = array();
    foreach ( array( 'koba_asset_key', 'assetKey', '_koba_asset_key' ) as $meta_key ) {
        $asset_key = sanitize_text_field(
            trim( (string) get_post_meta( $post_id, $meta_key, true ) )
        );
        if ( $asset_key !== '' ) {
            $asset_keys[] = $asset_key;
        }
    }

    $asset_keys = array_values( array_unique( $asset_keys ) );
    return count( $asset_keys ) === 1 ? $asset_keys[0] : '';
}

function koba_get_publication_confirmation_receipt( $request ) {
    $params = koba_gateway_request_params( $request );
    $studio_key = trim( sanitize_text_field( $params['studioKey'] ?? '' ) );
    $target_wp_origin = koba_normalize_gateway_site_origin(
        $params['targetWpOrigin'] ?? ''
    );
    $asset_key = sanitize_text_field( $params['assetKey'] ?? '' );
    $requested_status = sanitize_key( $params['requestedStatus'] ?? '' );
    $publication_id = absint( $params['publicationId'] ?? 0 );
    $page_id = absint( $params['pageId'] ?? 0 );

    if (
        $studio_key === '' ||
        $target_wp_origin === '' ||
        $asset_key === '' ||
        $requested_status === '' ||
        $publication_id <= 0 ||
        $page_id <= 0
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_identity_required',
            'The server-owned site, publication, and WordPress record identities are required.',
            400
        );
    }

    $site_origin = koba_normalize_gateway_site_origin( home_url( '/' ) );
    $licensed_studio_key = trim( (string) get_option( 'koba_license_key' ) );
    if ( $studio_key !== $licensed_studio_key || $target_wp_origin !== $site_origin ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_site_mismatch',
            'The readback request does not match this licensed WordPress site.',
            403
        );
    }
    if ( ! in_array( $requested_status, array( 'draft', 'ready', 'published' ), true ) ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_status_invalid',
            'The requested publication state is invalid.',
            400
        );
    }

    $publication = get_post( $publication_id );
    $reader_page = get_post( $page_id );
    if ( ! $publication || $publication->post_type !== 'koba_publication' ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_publication_invalid',
            'The publication receipt does not resolve to the expected publication type.',
            409
        );
    }
    if ( ! $reader_page || $reader_page->post_type !== 'page' ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_page_invalid',
            'The publication receipt does not resolve to the expected reader page type.',
            409
        );
    }

    $publication_asset_key = koba_get_exact_publication_asset_key( $publication_id );
    $page_asset_key = koba_get_exact_publication_asset_key( $page_id );
    if ( $publication_asset_key !== $asset_key || $page_asset_key !== $asset_key ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_asset_mismatch',
            'The WordPress records belong to another publication.',
            409
        );
    }

    $publication_post_status = sanitize_key( $publication->post_status ?? '' );
    $page_post_status = sanitize_key( $reader_page->post_status ?? '' );
    $expected_wordpress_status = $requested_status === 'published' ? 'publish' : 'draft';
    if (
        $publication_post_status !== $expected_wordpress_status ||
        $page_post_status !== $expected_wordpress_status
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_status_mismatch',
            'The WordPress records do not match the requested publication state.',
            409
        );
    }

    $publication_state = sanitize_key(
        get_post_meta( $publication_id, '_koba_publication_status', true )
    );
    $page_publication_state = sanitize_key(
        get_post_meta( $page_id, '_koba_publication_status', true )
    );
    if (
        $publication_state !== $requested_status ||
        $page_publication_state !== $requested_status
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_state_mismatch',
            'The WordPress records do not match the requested publication state.',
            409
        );
    }

    $private_preview_url = '';
    if ( $requested_status !== 'published' ) {
        $private_preview_url = get_preview_post_link( $page_id );
        $private_preview_url = is_string( $private_preview_url )
            ? esc_url_raw( $private_preview_url )
            : '';
        $preview_origin = koba_normalize_gateway_site_origin( $private_preview_url );
        if ( $private_preview_url === '' || $preview_origin === '' || $preview_origin !== $site_origin ) {
            return koba_gateway_permission_error(
                'koba_gateway_private_preview_invalid',
                'WordPress did not establish a valid private preview for the reader page.',
                409
            );
        }
    }

    $publication_url = get_permalink( $publication_id );
    $reader_page_url = get_permalink( $page_id );
    $publication_url = is_string( $publication_url ) ? esc_url_raw( $publication_url ) : '';
    $reader_page_url = is_string( $reader_page_url ) ? esc_url_raw( $reader_page_url ) : '';
    if (
        $publication_url === '' ||
        $reader_page_url === '' ||
        koba_normalize_gateway_site_origin( $publication_url ) !== $site_origin ||
        koba_normalize_gateway_site_origin( $reader_page_url ) !== $site_origin
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_receipt_url_invalid',
            'WordPress did not resolve same-site publication URLs.',
            409
        );
    }

    return rest_ensure_response(
        array(
            'success'   => true,
            'asset_key' => $asset_key,
            'publication' => array(
                'id'        => $publication_id,
                'type'      => $publication->post_type,
                'status'    => $publication_post_status,
                'asset_key' => $publication_asset_key,
                'url'       => $publication_url,
            ),
            'reader_page' => array(
                'id'                  => $page_id,
                'type'                => $reader_page->post_type,
                'status'              => $page_post_status,
                'asset_key'           => $page_asset_key,
                'url'                 => $reader_page_url,
                'private_preview_url' => $private_preview_url,
            ),
        )
    );
}


function koba_gateway_integration_role_capabilities() {
    return array(
        'read'                     => true,
        'upload_files'             => true,
        'edit_posts'               => true,
        'edit_pages'               => true,
        'publish_posts'            => true,
        'publish_pages'            => true,
        'edit_published_posts'     => true,
        'edit_published_pages'     => true,
    );
}

function koba_register_gateway_integration_role() {
    $role_slug = 'koba_gateway_publisher';
    $required_capabilities = koba_gateway_integration_role_capabilities();
    $role = get_role( $role_slug );

    if ( ! $role ) {
        add_role(
            $role_slug,
            'KOBA-I Publishing Integration',
            $required_capabilities
        );
        return;
    }

    foreach ( array_keys( (array) $role->capabilities ) as $capability ) {
        if ( ! isset( $required_capabilities[ $capability ] ) ) {
            $role->remove_cap( $capability );
        }
    }
    foreach ( array_keys( $required_capabilities ) as $capability ) {
        if ( empty( $role->capabilities[ $capability ] ) ) {
            $role->add_cap( $capability, true );
        }
    }
}
add_action( 'init', 'koba_register_gateway_integration_role', 5 );

function koba_gateway_current_user_has_integration_role() {
    $current_user = wp_get_current_user();
    $roles = isset( $current_user->roles ) && is_array( $current_user->roles )
        ? array_map( 'sanitize_key', $current_user->roles )
        : array();
    return in_array( 'koba_gateway_publisher', $roles, true );
}

function koba_gateway_can_manage_asset_bound_record( $post_id, $asset_key, $expected_post_type ) {
    $post_id = absint( $post_id );
    $asset_key = sanitize_text_field( $asset_key );
    $expected_post_type = sanitize_key( $expected_post_type );
    if (
        $post_id <= 0 ||
        $asset_key === '' ||
        ! in_array( $expected_post_type, array( 'koba_publication', 'page' ), true ) ||
        ! koba_gateway_current_user_has_integration_role()
    ) {
        return false;
    }

    $post = get_post( $post_id );
    if ( ! $post || sanitize_key( $post->post_type ?? '' ) !== $expected_post_type ) {
        return false;
    }

    $stored_asset_key = koba_get_exact_publication_asset_key( $post_id );
    $publication_state = sanitize_key(
        get_post_meta( $post_id, '_koba_publication_status', true )
    );
    return $stored_asset_key === $asset_key &&
        in_array( $publication_state, array( 'draft', 'ready', 'published' ), true );
}

function koba_authorize_gateway_publication_preview( $request ) {
    $identity_authorized = koba_authorize_gateway_identity();
    if ( is_wp_error( $identity_authorized ) ) {
        return $identity_authorized;
    }
    if ( ! current_user_can( 'read' ) ) {
        return koba_gateway_permission_error(
            'koba_gateway_capability_required',
            'The authenticated gateway user may not establish publication previews.',
            403
        );
    }

    $params = koba_gateway_request_params( $request );
    $asset_key = sanitize_text_field( $params['assetKey'] ?? '' );
    $page_id = absint( $params['pageId'] ?? 0 );
    $studio_key = trim( sanitize_text_field( $params['studioKey'] ?? '' ) );
    $target_origin = koba_normalize_gateway_site_origin( $params['targetWpOrigin'] ?? '' );
    $licensed_studio_key = trim( (string) get_option( 'koba_license_key' ) );
    $site_origin = koba_normalize_gateway_site_origin( home_url( '/' ) );
    if (
        $asset_key === '' ||
        $page_id <= 0 ||
        $studio_key === '' ||
        $studio_key !== $licensed_studio_key ||
        $target_origin === '' ||
        $target_origin !== $site_origin
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_preview_identity_mismatch',
            'The private-preview request does not match this licensed WordPress site.',
            403
        );
    }
    $page = get_post( $page_id );
    if (
        ! $page ||
        sanitize_key( $page->post_type ?? '' ) !== 'page' ||
        sanitize_key( $page->post_status ?? '' ) !== 'draft' ||
        koba_get_exact_publication_asset_key( $page_id ) !== $asset_key ||
        ! in_array(
            sanitize_key( get_post_meta( $page_id, '_koba_publication_status', true ) ),
            array( 'draft', 'ready' ),
            true
        )
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_preview_page_mismatch',
            'The requested private preview is not the exact asset-bound draft reader page.',
            409
        );
    }
    if (
        ! current_user_can( 'edit_post', $page_id ) &&
        ! koba_gateway_can_manage_asset_bound_record( $page_id, $asset_key, 'page' )
    ) {
        return koba_gateway_permission_error(
            'koba_gateway_publication_forbidden',
            'The authenticated gateway user may not preview this publication.',
            403
        );
    }
    return true;
}

