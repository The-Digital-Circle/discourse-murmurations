<?php
/**
 * Plugin Name: Discourse Murmurations (Safe Mode)
 * Description: Minimal safe placeholder to avoid site crashes while we fix the plugin.
 * Version: 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// Intentionally minimal: register only the assets and shortcode, no other runtime logic.
define('DM_PLUGIN_FILE', __FILE__);
define('DM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('DM_PLUGIN_URL', plugin_dir_url(__FILE__));

function dm_register_assets() {
    wp_register_style('dm-frontend', DM_PLUGIN_URL . 'assets/css/frontend.css', array(), '1.0');
    wp_register_script('dm-embed', DM_PLUGIN_URL . 'assets/js/murmurations-embed.js', array(), '1.0', true);
}
add_action('init', 'dm_register_assets');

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
    ), $atts, 'discourse_murmurations_map');

    wp_enqueue_style('dm-frontend');
    wp_enqueue_script('dm-embed');

    $config = array(
        // fields expected by the external embed script
        'id' => $atts['map_id'],
        // Use index.php REST fallback to be robust when pretty permalinks / rewrites are disabled
        'src' => esc_url_raw( home_url('/index.php?rest_route=/murmurations/v1/map') ),
        'zoom' => 2,
        'pluginUrl' => DM_PLUGIN_URL,
        'clusterThreshold' => intval($atts['cluster_threshold']),
        'declusterZoom' => intval($atts['decluster_zoom']),
    );

    $inline = 'window.dmMurmConfigs = window.dmMurmConfigs || []; window.dmMurmConfigs.push(' . wp_json_encode($config) . ');';
    wp_add_inline_script('dm-embed', $inline, 'before');

    $id = esc_attr($atts['map_id']);
    $width = esc_attr($atts['width']);
    $height = esc_attr($atts['height']);
    // Centered wrapper with max-width for nicer proportions
    $wrapper_style = 'style="width:' . $width . ';max-width:1100px;margin:0 auto;"';
    $map_style = 'style="width:100%;height:' . $height . ';"';
    return '<div class="dm-murm-wrapper" ' . $wrapper_style . '><div id="' . $id . '" ' . $map_style . ' class="dm-murm-map" aria-label="Murmurations map"></div></div>';
}
add_shortcode('discourse_murmurations_map', 'dm_shortcode_murmurations_map');
// Legacy shortcode name kept for backwards compatibility
add_shortcode('murmurations_map', 'dm_shortcode_murmurations_map');
