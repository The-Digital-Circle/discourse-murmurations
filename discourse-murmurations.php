<?php
/**
 * Plugin Name: Discourse Murmurations
 * Description: Put discourse members on the map with Murmurations embeds.
 * Version: 1.0.1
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
    wp_register_style('dm-frontend', DM_PLUGIN_URL . 'assets/css/frontend.css', array(), '1.0');
    wp_register_script('dm-embed', DM_PLUGIN_URL . 'assets/js/murmurations-embed.js', array(), '1.0', true);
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
        'decluster_zoom' => 12,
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
                    // If a generator is available, run it to refresh cached output.
                    if (class_exists('DiscourseMurmurations_Generator')) {
                        $gen = new DiscourseMurmurations_Generator();
                        $data = $gen->generate_murmurations_json();

                        // Record last-updated timestamp so admin UI reflects activity.
                        update_option('murmurations_last_updated', current_time('mysql'));

                        // If cron scheduler exists, include stats from it.
                        if (class_exists('DiscourseMurmurations_Cron_Scheduler')) {
                            $cron = new DiscourseMurmurations_Cron_Scheduler();
                            $stats = $cron->get_update_stats();
                        } else {
                            $stats = array('generated_count' => count($data['data'] ?? array()));
                        }

                        return array(
                            'success' => true,
                            'message' => __('Manual update completed (generator run).', 'discourse-murmurations'),
                            'data' => $stats,
                        );
                    }

                    return array(
                        'success' => false,
                        'message' => __('Manual update not available: generator not present.', 'discourse-murmurations'),
                    );
                }
            };
        }
        return $inst;
    }
}
