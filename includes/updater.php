<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * KOBA-I Audio self-hosted updater.
 *
 * 6.3.1 hardening:
 * - Only ever touches this plugin's own install/upgrade (never other plugins).
 * - Normalises the unpacked folder to "koba-i-audio/" and refuses packages that
 *   would break the site (no top-level folder, no entry file, no vendor/).
 * - Validates the update feed and caches it briefly; "Check again" bypasses the cache.
 */
class KobaAudioUpdater {
    const FEED_CACHE_KEY = 'koba_ia_update_feed';
    const FEED_CACHE_TTL = 3600;

    private $file;
    private $plugin;
    private $basename;
    private $slug;
    private $active = false;
    private $username;
    private $repository;
    private $github_response;

    public function __construct( $file ) {
        $this->file     = $file;
        $this->plugin   = plugin_basename( $file );
        $this->basename = $this->plugin;
        $this->slug     = dirname( $this->plugin ) === '.' ? 'koba-i-audio' : dirname( $this->plugin );
        add_action( 'init', array( $this, 'set_plugin_properties' ) );
    }

    public function set_plugin_properties() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $this->active = is_plugin_active( $this->plugin );
    }

    public function set_username( $username ) {
        $this->username = $username;
    }

    public function set_repository( $repository ) {
        $this->repository = $repository;
    }

    public function initialize() {
        add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'modify_transient' ), 10, 1 );
        add_filter( 'plugins_api', array( $this, 'plugin_popup' ), 10, 3 );
        add_filter( 'upgrader_source_selection', array( $this, 'normalize_source' ), 10, 4 );
        add_filter( 'upgrader_post_install', array( $this, 'after_install' ), 10, 3 );
    }

    public function modify_transient( $transient ) {
        if ( ! is_object( $transient ) || empty( $transient->checked ) || ! is_array( $transient->checked ) ) {
            return $transient;
        }
        if ( ! isset( $transient->checked[ $this->plugin ] ) ) {
            return $transient;
        }

        $this->get_repository_info();
        if ( ! $this->github_response ) {
            return $transient;
        }

        $installed = (string) $transient->checked[ $this->plugin ];
        $item = (object) array(
            'id'          => $this->plugin,
            'plugin'      => $this->plugin,
            'url'         => 'https://audio.koba-i.com',
            'slug'        => $this->slug,
            'package'     => $this->github_response['download_url'],
            'new_version' => $this->github_response['version'],
            'tested'      => isset( $this->github_response['tested'] ) ? $this->github_response['tested'] : '6.9',
            'requires'    => isset( $this->github_response['requires'] ) ? $this->github_response['requires'] : '6.0',
        );

        if ( version_compare( $this->github_response['version'], $installed, 'gt' ) ) {
            $transient->response[ $this->plugin ] = $item;
            unset( $transient->no_update[ $this->plugin ] );
        } else {
            $item->new_version = $installed;
            $transient->no_update[ $this->plugin ] = $item;
            unset( $transient->response[ $this->plugin ] );
        }
        return $transient;
    }

    public function plugin_popup( $result, $action, $args ) {
        if ( $action !== 'plugin_information' || empty( $args->slug ) || $args->slug !== $this->slug ) {
            return $result;
        }
        $this->get_repository_info();
        if ( ! $this->github_response ) {
            return $result;
        }
        $sections = isset( $this->github_response['sections'] ) && is_array( $this->github_response['sections'] )
            ? $this->github_response['sections']
            : array();
        return (object) array(
            'plugin'            => $this->plugin,
            'name'              => isset( $this->github_response['name'] ) ? $this->github_response['name'] : 'KOBA-I Audio',
            'slug'              => $this->slug,
            'version'           => $this->github_response['version'],
            'author'            => 'KOBA-I',
            'author_profile'    => 'https://audio.koba-i.com',
            'last_updated'      => gmdate( 'Y-m-d' ),
            'homepage'          => 'https://audio.koba-i.com',
            'short_description' => isset( $sections['description'] ) ? $sections['description'] : '',
            'sections'          => $sections,
            'download_link'     => $this->github_response['download_url'],
            'tested'            => isset( $this->github_response['tested'] ) ? $this->github_response['tested'] : '6.9',
            'requires'          => isset( $this->github_response['requires'] ) ? $this->github_response['requires'] : '6.0',
        );
    }

    /**
     * Is this upgrader run about this plugin? Updates say so in $hook_extra;
     * uploads ("Add New > Upload") are recognised by the entry file in the package.
     */
    private function is_own_package( $source, $remote_source, $hook_extra ) {
        if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) ) {
            return $hook_extra['plugin'] === $this->plugin;
        }
        if ( ! is_array( $hook_extra ) || ( isset( $hook_extra['type'] ) && $hook_extra['type'] !== 'plugin' ) ) {
            return false;
        }
        $entry = basename( $this->file );
        return file_exists( trailingslashit( $source ) . $entry )
            || file_exists( trailingslashit( $remote_source ) . $entry );
    }

    public function normalize_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
        global $wp_filesystem;
        if ( is_wp_error( $source ) || ! $this->is_own_package( $source, $remote_source, $hook_extra ) ) {
            return $source;
        }

        $source        = untrailingslashit( $source );
        $remote_source = untrailingslashit( $remote_source );
        $entry         = basename( $this->file );

        if ( $source === $remote_source ) {
            return new WP_Error(
                'koba_ia_flat_package',
                'KOBA-I Audio package rejected: the zip has no top-level "koba-i-audio/" folder. Rebuild it with the plugin files inside that folder.'
            );
        }
        if ( ! file_exists( $source . '/' . $entry ) ) {
            return new WP_Error( 'koba_ia_missing_entry', 'KOBA-I Audio package rejected: ' . $entry . ' is missing.' );
        }
        if ( ! file_exists( $source . '/vendor/autoload.php' ) ) {
            return new WP_Error( 'koba_ia_missing_vendor', 'KOBA-I Audio package rejected: vendor/autoload.php is missing. The package was built without Composer dependencies.' );
        }

        if ( basename( $source ) === $this->slug ) {
            return trailingslashit( $source );
        }
        $target = $remote_source . '/' . $this->slug;
        if ( $wp_filesystem && $wp_filesystem->exists( $target ) ) {
            $wp_filesystem->delete( $target, true );
        }
        if ( ! $wp_filesystem || ! $wp_filesystem->move( $source, $target ) ) {
            return new WP_Error( 'koba_ia_rename_failed', 'KOBA-I Audio package could not be renamed to "' . $this->slug . '/".' );
        }
        return trailingslashit( $target );
    }

    public function after_install( $response, $hook_extra, $result ) {
        if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->plugin ) {
            return $response;
        }
        if ( $this->active && ! is_plugin_active( $this->plugin ) ) {
            activate_plugin( $this->plugin, '', false, true );
        }
        return $response;
    }

    private function feed_is_valid( $feed ) {
        return is_array( $feed )
            && ! empty( $feed['version'] ) && is_string( $feed['version'] )
            && preg_match( '/^\d+(\.\d+){1,3}$/', $feed['version'] )
            && ! empty( $feed['download_url'] ) && is_string( $feed['download_url'] )
            && strpos( $feed['download_url'], 'https://' ) === 0
            && substr( strtolower( wp_parse_url( $feed['download_url'], PHP_URL_PATH ) ), -4 ) === '.zip';
    }

    private function get_repository_info() {
        if ( ! is_null( $this->github_response ) || ! $this->repository ) {
            return;
        }

        $force = is_admin() && isset( $_GET['force-check'] );
        if ( ! $force ) {
            $cached = get_site_transient( self::FEED_CACHE_KEY );
            if ( $this->feed_is_valid( $cached ) ) {
                $this->github_response = $cached;
                return;
            }
        }

        // The query string keeps edge/proxy caches from serving a months-old feed.
        $request_uri = add_query_arg( 'koba_feed', (string) floor( time() / self::FEED_CACHE_TTL ), $this->repository );
        $response = wp_remote_get( $request_uri, array(
            'timeout' => 10,
            'headers' => array( 'Cache-Control' => 'no-cache', 'Accept' => 'application/json' ),
        ) );
        if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
            $this->github_response = false;
            return;
        }
        $feed = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! $this->feed_is_valid( $feed ) ) {
            $this->github_response = false;
            return;
        }
        $this->github_response = $feed;
        set_site_transient( self::FEED_CACHE_KEY, $feed, self::FEED_CACHE_TTL );
    }
}
