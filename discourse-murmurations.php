<?php
/**
 * Plugin Name: Discourse Murmurations
 * Description: Put discourse members on the map with Murmurations embeds.
 * Version: 1.0.6
 */

if (!defined('ABSPATH')) {
    exit;
}

// Intentionally minimal: register only the assets and shortcode, no other runtime logic.
define('DM_PLUGIN_FILE', __FILE__);
define('DM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DM_PLUGIN_URL', plugin_dir_url(__FILE__));
// Backwards-compatible constants expected by the legacy admin settings class
define('DISCOURSE_MURMURATIONS_PLUGIN_FILE', __FILE__);
define('DISCOURSE_MURMURATIONS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DISCOURSE_MURMURATIONS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('DISCOURSE_MURMURATIONS_VERSION', '1.0.1');

function dm_register_assets() {
    // Register Leaflet (prefer vendored local copy if present, otherwise fall back to CDN)
    $vendor_js = DM_PLUGIN_DIR . 'assets/vendor/leaflet/leaflet.js';
    $vendor_css = DM_PLUGIN_DIR . 'assets/vendor/leaflet/leaflet.css';
    if (file_exists($vendor_js) && file_exists($vendor_css)) {
        $leaflet_js_url = DM_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.js';
        $leaflet_css_url = DM_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.css';
    } else {
        // Conservative CDN fallback pinned to a known compatible version
        $leaflet_js_url = 'https://unpkg.com/leaflet@1.9.3/dist/leaflet.js';
        $leaflet_css_url = 'https://unpkg.com/leaflet@1.9.3/dist/leaflet.css';
    }
    wp_register_style('leaflet-css', $leaflet_css_url, array(), '1.9.3');
    wp_register_script('leaflet-js', $leaflet_js_url, array(), '1.9.3', true);

    // Register plugin frontend assets and ensure style/script ordering so Leaflet
    // is available when the embed script runs.
    wp_register_style('dm-frontend', DM_PLUGIN_URL . 'assets/css/frontend.css', array('leaflet-css'), '1.0');
    wp_register_script('dm-embed', DM_PLUGIN_URL . 'assets/js/murmurations-embed.js', array('leaflet-js'), '1.0', true);
}
add_action('init', 'dm_register_assets');

// Register admin assets and settings
function dm_admin_register_assets() {
    wp_register_script('dm-admin', DM_PLUGIN_URL . 'assets/js/admin.js', array('wp-color-picker','jquery'), '1.0', true);
    wp_register_style('dm-admin-css', DM_PLUGIN_URL . 'assets/css/admin.css', array(), '1.0');
}
// Load the richer admin settings UI when available
if (is_admin()) {
    $admin_file = DM_PLUGIN_DIR . 'includes/class-admin-settings.php';
    if (file_exists($admin_file)) {
        // Load admin settings class and supporting backend classes it expects
        require_once $admin_file;
        // Load core includes so admin AJAX handlers can instantiate API/generator classes
        $maybe = DM_PLUGIN_DIR . 'includes/';
        $core_files = array(
            'class-discourse-api.php',
            'class-murmurations-generator.php',
            'class-cron-scheduler.php',
            'class-geocoding-service.php',
        );
        foreach ($core_files as $f) {
            $path = $maybe . $f;
            if (file_exists($path)) require_once $path;
        }
        // Instantiate the admin settings handler immediately so it can register menus and ajax handlers
        if (class_exists('DiscourseMurmurations_Admin_Settings')) {
            new DiscourseMurmurations_Admin_Settings();
        }
    }
}

/**
 * Minimal REST route to serve the Murmurations JSON.
 * This allows the external embed script to fetch data even while the full plugin
 * bootstrap is being repaired. Uses the existing generator class when available.
 */
function dm_register_rest_routes() {
    register_rest_route('murmurations/v1', '/map', array(
        'methods' => 'GET',
        'callback' => 'dm_rest_murmurations_map',
        'permission_callback' => '__return_true',
    ));
}
add_action('rest_api_init', 'dm_register_rest_routes');

// Hook the scheduled update action to the update handler
add_action('murmurations_update_data', 'dm_perform_full_update');

/**
 * Ensure required DB tables exist. Uses dbDelta so this is safe to call repeatedly.
 */
function dm_ensure_tables() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset_collate = $wpdb->get_charset_collate();
    $users_table = $wpdb->prefix . 'murmurations_users';
    $cache_table = $wpdb->prefix . 'murmurations_cache';

    $sql = "CREATE TABLE $users_table (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      username varchar(191) NOT NULL,
      user_data longtext NOT NULL,
      latitude double DEFAULT NULL,
      longitude double DEFAULT NULL,
      last_updated datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY  (id),
      UNIQUE KEY username (username(191))
    ) $charset_collate;";
    dbDelta($sql);

    $sql2 = "CREATE TABLE $cache_table (
      cache_key varchar(191) NOT NULL,
      cache_value longtext NOT NULL,
      expires datetime DEFAULT NULL,
      PRIMARY KEY (cache_key)
    ) $charset_collate;";
    dbDelta($sql2);
}

/**
 * Perform a full fetch -> geocode -> store -> generate pipeline.
 * If called without arguments it will attempt to fetch a large number of users.
 * Returns an array of stats.
 */
function dm_perform_full_update($limit = 0) {
    global $wpdb;

    // Initialize status tracking transient so admin UI can poll progress.
    $status_key = 'murmurations_update_status';
    $status = array(
        'phase' => 'starting',
        'processed' => 0,
        'total' => null,
        'geocoded' => 0,
        'errors' => array(),
        'started_at' => current_time('mysql'),
        'last_update' => current_time('mysql'),
        'message' => 'Starting full update',
    );
    set_transient($status_key, $status, 15 * MINUTE_IN_SECONDS);

    // Ensure core classes are available
    $maybe = dirname(__FILE__) . '/includes/';
    $core_files = array(
        'class-discourse-api.php',
        'class-murmurations-generator.php',
        'class-geocoding-service.php',
        'class-cron-scheduler.php',
    );
    foreach ($core_files as $f) {
        $path = $maybe . $f;
        if (file_exists($path)) require_once $path;
    }

    // Ensure tables exist
    dm_ensure_tables();

    if (! class_exists('DiscourseMurmurations_API')) {
        return array('success' => false, 'message' => 'Discourse API class not available');
    }

    $api = new DiscourseMurmurations_API();
    $geocoder = class_exists('DiscourseMurmurations_Geocoding_Service') ? new DiscourseMurmurations_Geocoding_Service() : null;

    // Fetch users; use a high default limit (0 or negative => no limit handled by API pagination)
    $fetch_limit = intval($limit ?: 0);
    if ($fetch_limit <= 0) $fetch_limit = 100000; // pragmatic large upper bound

    $users = $api->get_users($fetch_limit);
    // Record total expected for progress reporting
    $status['total'] = count($users);
    $status['phase'] = 'fetching';
    $status['message'] = 'Fetched user list';
    $status['last_update'] = current_time('mysql');
    set_transient($status_key, $status, 15 * MINUTE_IN_SECONDS);

    $users_table = $wpdb->prefix . 'murmurations_users';
    $processed = 0;
    $geocoded = 0;

    // Detect whether the legacy schema includes a discourse_user_id column so
    // we can upsert it too. Some installs have an older schema; being tolerant
    // prevents accidental single-row collisions when a UNIQUE key exists on that column.
    $has_discourse_id = false;
    $col = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM $users_table LIKE %s", 'discourse_user_id'));
    if (!empty($col)) {
        $has_discourse_id = true;
    }

    foreach ($users as $idx => $u) {
        $username = $u['username'] ?? ($u['id'] ?? null);
        if (!$username) continue;

        // Skip the system user or placeholder accounts
        if ($username === 'system' || (isset($u['id']) && intval($u['id']) === -1)) {
            continue;
        }

        // Fetch detailed user profile from Discourse so we get location, bio, website, custom fields, badges, etc.
        $detail = null;
        try {
            $detail = $api->get_user_detail($username);
        } catch (Exception $e) {
            $detail = null;
        }
        // If get_user_detail returns a wrapper with 'user', use that; otherwise fall back to list record
        if (is_array($detail) && isset($detail['user']) && is_array($detail['user'])) {
            $u = $detail['user'];
            // If the API returned badges or user_badges in the wrapper, attach them
            if (!empty($detail['badges']) && is_array($detail['badges'])) {
                $u['badges'] = $detail['badges'];
            }
            if (!empty($detail['user_badges']) && is_array($detail['user_badges'])) {
                $u['user_badges'] = $detail['user_badges'];
            }
        }

        // Optionally geocode
        $lat = null; $lon = null;
        if (!empty($u['location']) && $geocoder) {
            $coords = $geocoder->geocode($u['location']);
            if ($coords && isset($coords['lat'])) {
                $lat = $coords['lat'];
                $lon = $coords['lon'];
            }
        }

        $now = current_time('mysql');
        $row_data = wp_json_encode($u);

        // Build insert array dynamically based on detected columns
        $insert = array(
            'username' => $username,
            'user_data' => $row_data,
            'latitude' => $lat,
            'longitude' => $lon,
            'last_updated' => $now,
        );
        $formats = array('%s','%s','%f','%f','%s');

        if ($has_discourse_id) {
            $insert['discourse_user_id'] = isset($u['id']) ? intval($u['id']) : 0;
            // Prepend discourse_user_id so column ordering is explicit; adjust formats
            $insert = array_merge(array('discourse_user_id' => $insert['discourse_user_id']), $insert);
            array_unshift($formats, '%d');
        }

        $wpdb->replace($users_table, $insert, $formats);

        $processed++;
        if ($lat !== null && $lon !== null) $geocoded++;

        // Periodically update status for admin polling (every 5 users)
        if ($processed % 5 === 0 || $processed === $status['total']) {
            $status['phase'] = 'writing';
            $status['processed'] = $processed;
            $status['geocoded'] = $geocoded;
            $status['last_update'] = current_time('mysql');
            $status['message'] = sprintf('Processed %d / %d users', $processed, $status['total'] ?? $processed);
            set_transient($status_key, $status, 15 * MINUTE_IN_SECONDS);
        }
    }

    // Clear cached JSON and regenerate. While generating, ask the generator
    // to provide per-filter exclusion counters so the admin UI can show why
    // particular users were omitted.
    delete_transient('murmurations_map_data');
    $exclusions = array();
    if (class_exists('DiscourseMurmurations_Generator')) {
        $gen = new DiscourseMurmurations_Generator();
        // Request filtered users and collect exclusion counters by reference
        $users = $gen->get_filtered_users_from_db($exclusions);
        $data = $gen->generate_from_users($users);
    } else {
        $data = array();
    }

    // Finalize status with generated count and exclusion counters
    $status['phase'] = 'generating';
    $status['last_update'] = current_time('mysql');
    $status['message'] = 'Generating JSON';
    $status['generated_count'] = count($data['data'] ?? array());
    $status['exclusions'] = $exclusions;
    set_transient($status_key, $status, 15 * MINUTE_IN_SECONDS);

    update_option('murmurations_last_updated', current_time('mysql'));

    // Mark done
    $status['phase'] = 'done';
    $status['last_update'] = current_time('mysql');
    $status['message'] = 'Full update completed';
    $status['finished_at'] = current_time('mysql');
    $status['generated_count'] = count($data['data'] ?? array());
    set_transient($status_key, $status, 60 * MINUTE_IN_SECONDS);

    return array(
        'success' => true,
        'message' => 'Full update completed',
        'data' => array(
            'processed' => $processed,
            'geocoded' => $geocoded,
            'generated_count' => count($data['data'] ?? array()),
        ),
    );
}
function dm_rest_murmurations_map($request) {
    // Try to include the generator class if it's available in includes/
    $gen_file = DM_PLUGIN_DIR . 'includes/class-murmurations-generator.php';
    if (file_exists($gen_file)) {
        require_once $gen_file;
    }

    if (class_exists('DiscourseMurmurations_Generator')) {
        $generator = new DiscourseMurmurations_Generator();
        $data = $generator->generate_murmurations_json();
        return rest_ensure_response($data);
    }

    return new WP_Error('no_generator', 'Murmurations generator not available', array('status' => 500));
}

function dm_shortcode_murmurations_map($atts = array()) {
    $atts = shortcode_atts(array(
        'width' => '85%',
        'height' => '500px',
        'cluster_threshold' => 8,
        'decluster_zoom' => 7,
        'map_id' => 'dm-murm-map',
        // Allow controlling the wrapper max-width. Use 'none' to omit max-width.
        'max_width' => '1100px',
    ), $atts, 'discourse_murmurations_map');

    wp_enqueue_style('dm-frontend');
    wp_enqueue_script('dm-embed');

    // read accent color from consolidated settings (fall back to legacy option)
    $settings = get_option('discourse_murmurations_settings', array());
    $accent = $settings['accent_color'] ?? get_option('dm_accent_color', '#66bb6a');

    $config = array(
        // fields expected by the external embed script
        'id' => $atts['map_id'],
        // Use index.php REST fallback to be robust when pretty permalinks / rewrites are disabled
        'src' => esc_url_raw( home_url('/index.php?rest_route=/murmurations/v1/map') ),
        'zoom' => 2,
        'pluginUrl' => DM_PLUGIN_URL,
        'clusterThreshold' => intval($atts['cluster_threshold']),
        'declusterZoom' => intval($atts['decluster_zoom']),
        'accentColor' => $accent,
    );

    $inline = 'window.dmMurmConfigs = window.dmMurmConfigs || []; window.dmMurmConfigs.push(' . wp_json_encode($config) . ');';
    wp_add_inline_script('dm-embed', $inline, 'before');

    $id = esc_attr($atts['map_id']);
    $width = esc_attr($atts['width']);
    $height = esc_attr($atts['height']);
    // Centered wrapper with optional max-width for nicer proportions and CSS var for accent color
    $max_width = trim($atts['max_width'] ?? '');
    // Treat several common values as "no max-width" so editors that strip
    // empty attributes can still request a full-width map. Supported values
    // to remove the constraint: '', 'none', '0', 'false', 'off', 'null'.
    $no_max_values = array('', 'none', '0', 'false', 'off', 'null');

    // If the author requested a full-width map (e.g. width="100%" or 100vw)
    // and max_width is left as the default, prefer to omit the max-width so
    // the map actually becomes full-width in its container. Editors that
    // strip empty attributes will otherwise cause shortcode_atts to supply
    // the default '1100px', which is surprising when width is 100%.
    $raw_width = trim($atts['width'] ?? '');
    $is_full_width = preg_match('/^100\s*(%|vw)?$/i', $raw_width) === 1;
    $default_max = '1100px';

    if (in_array(strtolower($max_width), $no_max_values, true) || ($is_full_width && $max_width === $default_max)) {
        $wrapper_style = 'style="width:' . $width . ';margin:0 auto; --dm-accent:' . esc_attr($accent) . ';"';
    } else {
        $wrapper_style = 'style="width:' . $width . ';max-width:' . esc_attr($max_width) . ';margin:0 auto; --dm-accent:' . esc_attr($accent) . ';"';
    }
    $map_style = 'style="width:100%;height:' . $height . ';"';
    return '<div class="dm-murm-wrapper" ' . $wrapper_style . '><div id="' . $id . '" ' . $map_style . ' class="dm-murm-map" aria-label="Murmurations map"></div></div>';
}
add_shortcode('discourse_murmurations_map', 'dm_shortcode_murmurations_map');
// Legacy shortcode name kept for backwards compatibility
add_shortcode('murmurations_map', 'dm_shortcode_murmurations_map');

// Initialize cron scheduler so automatic updates are scheduled.
// We create an instance early and call init on the 'init' action so that
// schedules are registered and events are created (this mirrors the
// original bootstrap behavior and ensures "Next Update" is populated).
$cron_file = DM_PLUGIN_DIR . 'includes/class-cron-scheduler.php';
if (file_exists($cron_file)) {
    require_once $cron_file;
    if (class_exists('DiscourseMurmurations_Cron_Scheduler')) {
        $dm_cron_scheduler = new DiscourseMurmurations_Cron_Scheduler();
        // Schedule the events once WP has fully initialized
        add_action('init', array($dm_cron_scheduler, 'init'));
    }
}

/**
 * Backwards-compatible accessor for older admin code that expects a
 * discourse_murmurations() function returning a plugin-like object with
 * trigger_manual_update(). The full plugin object was removed in a
 * refactor; provide a lightweight compatibility shim so admin AJAX actions
 * (and developer tools) continue to work without fatal errors.
 */
if (!function_exists('discourse_murmurations')) {
    function discourse_murmurations() {
        static $inst = null;
        if ($inst === null) {
            $inst = new class {
                /**
                 * Trigger a manual update. This compatibility shim attempts to
                 * run the generator (if present) to warm the cache and update
                 * the last-updated option. It is intentionally conservative —
                 * if the full fetch-and-store pipeline isn't available, it
                 * returns an informative failure instead of throwing.
                 */
                public function trigger_manual_update() {
                    // Perform a full update: fetch users from Discourse, geocode missing locations,
                    // upsert into the local users table, clear JSON cache and regenerate output.
                    global $wpdb;

                    // If the consolidated full-update helper exists, prefer it so logic
                    // is kept in a single place and scheduled/manual runs behave the same.
                    if (function_exists('dm_perform_full_update')) {
                        return dm_perform_full_update();
                    }

                    // Ensure required classes are available
                    if (! class_exists('DiscourseMurmurations_API')) {
                        return array('success' => false, 'message' => __('Discourse API class not available.', 'discourse-murmurations'));
                    }
                    if (! class_exists('DiscourseMurmurations_Geocoding_Service')) {
                        return array('success' => false, 'message' => __('Geocoding service not available.', 'discourse-murmurations'));
                    }
                    if (! class_exists('DiscourseMurmurations_Generator')) {
                        return array('success' => false, 'message' => __('Generator not available.', 'discourse-murmurations'));
                    }

                    $api = new DiscourseMurmurations_API();
                    $geocoder = new DiscourseMurmurations_Geocoding_Service();
                    $generator = new DiscourseMurmurations_Generator();

                    // Ensure our tables exist (simple CREATE TABLE IF NOT EXISTS)
                    $users_table = $wpdb->prefix . 'murmurations_users';
                    $cache_table = $wpdb->prefix . 'murmurations_cache';
                    $charset_collate = $wpdb->get_charset_collate();

                    $sql_users = "CREATE TABLE IF NOT EXISTS {$users_table} (
                        id bigint unsigned NOT NULL AUTO_INCREMENT,
                        user_id bigint unsigned DEFAULT NULL,
                        username varchar(191) DEFAULT '',
                        user_data longtext,
                        latitude double DEFAULT NULL,
                        longitude double DEFAULT NULL,
                        last_updated datetime DEFAULT NULL,
                        PRIMARY KEY  (id),
                        UNIQUE KEY user_id_idx (user_id),
                        KEY username_idx (username)
                    ) {$charset_collate};";

                    $sql_cache = "CREATE TABLE IF NOT EXISTS {$cache_table} (
                        id bigint unsigned NOT NULL AUTO_INCREMENT,
                        cache_key varchar(191) NOT NULL,
                        cache_value longtext,
                        expires datetime DEFAULT NULL,
                        PRIMARY KEY (id),
                        UNIQUE KEY cache_key_idx (cache_key)
                    ) {$charset_collate};";

                    // Use dbDelta if available for safer schema changes; otherwise execute raw.
                    if (function_exists('dbDelta')) {
                        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
                        dbDelta($sql_users);
                        dbDelta($sql_cache);
                    } else {
                        $wpdb->query($sql_users);
                        $wpdb->query($sql_cache);
                    }

                    // Fetch users from Discourse. Respect settings limit if provided.
                    $settings = get_option('discourse_murmurations_settings', array());
                    $fetch_limit = isset($settings['manual_fetch_limit']) ? absint($settings['manual_fetch_limit']) : 1000;

                    $all = array();
                    try {
                        $all = $api->get_users($fetch_limit);
                    } catch (Exception $e) {
                        return array('success' => false, 'message' => sprintf(__('Error fetching users: %s', 'discourse-murmurations'), $e->getMessage()));
                    }

                    $updated = 0; $geocoded = 0;
                    foreach ($all as $u) {
                        // Normalize user id / username
                        $uid = isset($u['id']) ? intval($u['id']) : null;
                        $username = isset($u['username']) ? sanitize_text_field($u['username']) : '';

                        // Determine coordinates: prefer explicit fields or geocode location
                        $lat = null; $lon = null;
                        if (!empty($u['latitude']) && !empty($u['longitude'])) {
                            $lat = (float) $u['latitude']; $lon = (float) $u['longitude'];
                        } elseif (!empty($u['location'])) {
                            $coords = $geocoder->geocode($u['location']);
                            if ($coords && isset($coords['lat']) && isset($coords['lon'])) {
                                $lat = (float) $coords['lat']; $lon = (float) $coords['lon'];
                                $geocoded++;
                            }
                        }

                        // Prepare record
                        $user_json = wp_json_encode($u);
                        $now = current_time('mysql');

                        // Upsert via replace keyed by user_id if available, otherwise by username
                        if ($uid) {
                            $wpdb->replace($users_table, array(
                                'user_id' => $uid,
                                'username' => $username,
                                'user_data' => $user_json,
                                'latitude' => $lat,
                                'longitude' => $lon,
                                'last_updated' => $now,
                            ), array('%d','%s','%s','%f','%f','%s'));
                        } else {
                            // No user id: try to replace by username unique key
                            $wpdb->replace($users_table, array(
                                'user_id' => null,
                                'username' => $username,
                                'user_data' => $user_json,
                                'latitude' => $lat,
                                'longitude' => $lon,
                                'last_updated' => $now,
                            ), array('%d','%s','%s','%f','%f','%s'));
                        }
                        $updated++;
                    }

                    // Clear cached JSON and regenerate
                    delete_transient('murmurations_map_data');
                    $data = $generator->generate_murmurations_json();

                    update_option('murmurations_last_updated', current_time('mysql'));

                    $stats = array(
                        'total_fetched' => count($all),
                        'updated' => $updated,
                        'geocoded' => $geocoded,
                        'generated_count' => count($data['data'] ?? array()),
                    );

                    return array('success' => true, 'message' => __('Manual update completed', 'discourse-murmurations'), 'data' => $stats);
                }
            };
        }
        return $inst;
    }
}
