<?php
/**
 * Admin Settings
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscourseMurmurations_Admin_Settings {

    /**
     * Settings page slug
     */
    private $settings_page = 'discourse-murmurations';

    /**
     * Option name
     */
    private $option_name = 'discourse_murmurations_settings';

    /**
     * (no-op) reserved
     */

    /**
     * Constructor
     */
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        // Run migration early to move any stored API key into the non-autoload option
        add_action('admin_init', array($this, 'maybe_migrate_api_key'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('wp_ajax_discourse_murmurations_test_connection', array($this, 'ajax_test_connection'));
        add_action('wp_ajax_discourse_murmurations_manual_update', array($this, 'ajax_manual_update'));
        add_action('wp_ajax_discourse_murmurations_get_stats', array($this, 'ajax_get_stats'));
    add_action('wp_ajax_discourse_murmurations_update_status', array($this, 'ajax_update_status'));
    // Expose a simple public admin-ajax endpoint as a reliable fallback for environments
    // where pretty permalinks or REST rewrites aren't available.
    add_action('wp_ajax_nopriv_murmurations_map', array($this, 'ajax_murmurations_map'));
    add_action('wp_ajax_murmurations_map', array($this, 'ajax_murmurations_map'));
        add_filter('plugin_action_links_' . plugin_basename(dirname(__DIR__) . '/discourse-murmurations.php'), array($this, 'add_settings_link'));
    }

    /**
     * Migrate any existing API key stored in the autoloaded settings into the
     * non-autoload option. This runs once on admin pages and is idempotent.
     */
    public function maybe_migrate_api_key() {
        // If separate option already exists, nothing to do
        if (get_option('discourse_murmurations_api_key') !== false) return;

        $opts = get_option($this->option_name, array());
        if (!empty($opts['discourse_api_key'])) {
            $key = sanitize_text_field($opts['discourse_api_key']);
            // Store in non-autoload option and remove from autoloaded settings
            add_option('discourse_murmurations_api_key', $key, '', 'no');
            unset($opts['discourse_api_key']);
            update_option($this->option_name, $opts);
        }
    }

    /**
     * Check if IP is private/loopback/reserved
     */
    private function is_private_ip($ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // IPv4 private ranges
            $parts = explode('.', $ip);
            $first = intval($parts[0]);
            $second = intval($parts[1]);
            if ($first === 10) return true;
            if ($first === 127) return true;
            if ($first === 169 && $second === 254) return true;
            if ($first === 192 && $second === 168) return true;
            if ($first === 172 && ($second >= 16 && $second <= 31)) return true;
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // IPv6: check for unique local addresses (fc00::/7) and link-local fe80::/10 and loopback ::1
            $ip = strtolower($ip);
            if (strpos($ip, '::1') !== false) return true;
            if (strpos($ip, 'fe80:') === 0) return true;
            if (strpos($ip, 'fc') === 0 || strpos($ip, 'fd') === 0) return true;
            return false;
        }
        return false;
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_options_page(
            __('Discourse Murmurations', 'discourse-murmurations'),
            __('Discourse Murmurations', 'discourse-murmurations'),
            'manage_options',
            $this->settings_page,
            array($this, 'settings_page')
        );
    }

    /**
     * Register settings
     */
    public function register_settings() {
        // Some admin entry points (notably admin-ajax) do not load the full
        // admin include files where functions like add_settings_section() live.
        // Avoid registering settings during AJAX requests to prevent fatal
        // "undefined function" errors in those contexts.
        if (defined('DOING_AJAX') && DOING_AJAX) {
            return;
        }
        register_setting(
            $this->option_name,
            $this->option_name,
            array($this, 'sanitize_settings')
        );

        // Discourse Settings Section
        add_settings_section(
            'discourse_settings',
            __('Discourse Configuration', 'discourse-murmurations'),
            array($this, 'discourse_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'discourse_base_url',
            __('Base URL', 'discourse-murmurations'),
            array($this, 'discourse_base_url_callback'),
            $this->settings_page,
            'discourse_settings'
        );

        add_settings_field(
            'discourse_api_key',
            __('API Key', 'discourse-murmurations'),
            array($this, 'discourse_api_key_callback'),
            $this->settings_page,
            'discourse_settings'
        );

        add_settings_field(
            'discourse_api_username',
            __('API Username', 'discourse-murmurations'),
            array($this, 'discourse_api_username_callback'),
            $this->settings_page,
            'discourse_settings'
        );

        // Filtering Settings Section
        add_settings_section(
            'filtering_settings',
            __('User Filtering', 'discourse-murmurations'),
            array($this, 'filtering_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'min_posts',
            __('Minimum Posts', 'discourse-murmurations'),
            array($this, 'min_posts_callback'),
            $this->settings_page,
            'filtering_settings'
        );

        add_settings_field(
            'exclude_inactive_days',
            __('Exclude Inactive (Days)', 'discourse-murmurations'),
            array($this, 'exclude_inactive_days_callback'),
            $this->settings_page,
            'filtering_settings'
        );

        add_settings_field(
            'require_location',
            __('Require Location', 'discourse-murmurations'),
            array($this, 'require_location_callback'),
            $this->settings_page,
            'filtering_settings'
        );

        add_settings_field(
            'required_badge_slug',
            __('Required Badge Slug', 'discourse-murmurations'),
            array($this, 'required_badge_slug_callback'),
            $this->settings_page,
            'filtering_settings'
        );


        add_settings_field(
            'required_user_field_key',
            __('Required User Field Key', 'discourse-murmurations'),
            array($this, 'required_user_field_key_callback'),
            $this->settings_page,
            'filtering_settings'
        );

        add_settings_field(
            'required_user_field_value',
            __('Required User Field Value (optional)', 'discourse-murmurations'),
            array($this, 'required_user_field_value_callback'),
            $this->settings_page,
            'filtering_settings'
        );

        // Geocoding Settings Section
        add_settings_section(
            'geocoding_settings',
            __('Geocoding Configuration', 'discourse-murmurations'),
            array($this, 'geocoding_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'geocoding_rate_limit',
            __('Rate Limit (requests/sec)', 'discourse-murmurations'),
            array($this, 'geocoding_rate_limit_callback'),
            $this->settings_page,
            'geocoding_settings'
        );

        add_settings_field(
            'geocoding_cache_ttl_days',
            __('Cache TTL (days)', 'discourse-murmurations'),
            array($this, 'geocoding_cache_ttl_days_callback'),
            $this->settings_page,
            'geocoding_settings'
        );

        // Appearance Settings Section
        add_settings_section(
            'appearance_settings',
            __('Appearance', 'discourse-murmurations'),
            array($this, 'appearance_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'accent_color',
            __('Accent Color', 'discourse-murmurations'),
            array($this, 'accent_color_callback'),
            $this->settings_page,
            'appearance_settings'
        );

        // Output Settings Section
        add_settings_section(
            'output_settings',
            __('Output Configuration', 'discourse-murmurations'),
            array($this, 'output_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'murmurations_title',
            __('Map Title', 'discourse-murmurations'),
            array($this, 'murmurations_title_callback'),
            $this->settings_page,
            'output_settings'
        );

        

        add_settings_field(
            'murmurations_description',
            __('Map Description', 'discourse-murmurations'),
            array($this, 'murmurations_description_callback'),
            $this->settings_page,
            'output_settings'
        );

        add_settings_field(
            'pretty_print',
            __('Pretty Print JSON', 'discourse-murmurations'),
            array($this, 'pretty_print_callback'),
            $this->settings_page,
            'output_settings'
        );

        // Scheduling Settings Section
        add_settings_section(
            'scheduling_settings',
            __('Update Scheduling', 'discourse-murmurations'),
            array($this, 'scheduling_settings_section_callback'),
            $this->settings_page
        );

        add_settings_field(
            'update_interval_hours',
            __('Update Interval (hours)', 'discourse-murmurations'),
            array($this, 'update_interval_hours_callback'),
            $this->settings_page,
            'scheduling_settings'
        );

        add_settings_field(
            'user_list_delay',
            __('API Request Delay (seconds)', 'discourse-murmurations'),
            array($this, 'user_list_delay_callback'),
            $this->settings_page,
            'scheduling_settings'
        );

        // registered via admin_init
    }

    /**
     * Sanitize settings
     */
    public function sanitize_settings($input) {
        $sanitized = array();

        // Discourse settings
        $raw_base = trim($input['discourse_base_url'] ?? '');
        $clean_base = esc_url_raw($raw_base);
        // Validate scheme and host, and prevent saving private/internal addresses
        if ($clean_base) {
            $parsed = parse_url($clean_base);
            $scheme = strtolower($parsed['scheme'] ?? '');
            $host = $parsed['host'] ?? '';
            if (!in_array($scheme, array('http','https'), true) || empty($host)) {
                add_settings_error($this->option_name, 'invalid_base_url', __('Base URL must be a valid http(s) URL.', 'discourse-murmurations'), 'error');
                $clean_base = '';
            } else {
                // Resolve host to one or more IPs and ensure none are private/internal
                $ips = gethostbynamel($host) ?: array();
                $blocked = false;
                foreach ($ips as $ip) {
                    if ($this->is_private_ip($ip)) { $blocked = true; break; }
                }
                if ($blocked) {
                    add_settings_error($this->option_name, 'invalid_base_url_private', __('Base URL resolves to a private or loopback address; this is not allowed for security reasons.', 'discourse-murmurations'), 'error');
                    $clean_base = '';
                }
            }
        }
        $sanitized['discourse_base_url'] = $clean_base;
        // Move API key to a separate non-autoload option for safer storage. Keep field blank in autoloaded settings.
        $api_key = sanitize_text_field($input['discourse_api_key'] ?? '');
        $remove_key = !empty($input['discourse_api_key_remove']);
        if ($remove_key) {
            delete_option('discourse_murmurations_api_key');
            $sanitized['discourse_api_key'] = '';
        } elseif (!empty($api_key)) {
            // If a separate option doesn't exist, add it with autoload='no' to avoid it being autoloaded.
            if (get_option('discourse_murmurations_api_key') === false) {
                add_option('discourse_murmurations_api_key', $api_key, '', 'no');
            } else {
                update_option('discourse_murmurations_api_key', $api_key);
            }
            // Do not store the raw API key in the main settings array
            $sanitized['discourse_api_key'] = '';
        } else {
            // preserve empty
            $sanitized['discourse_api_key'] = '';
        }
        $sanitized['discourse_api_username'] = sanitize_text_field($input['discourse_api_username'] ?? 'system');

        // Filtering settings
        $sanitized['min_posts'] = absint($input['min_posts'] ?? 1);
        $sanitized['exclude_inactive_days'] = absint($input['exclude_inactive_days'] ?? 365);
        $sanitized['require_location'] = !empty($input['require_location']);
        $sanitized['required_badge_slug'] = sanitize_text_field($input['required_badge_slug'] ?? '');
        // New configurable user-field requirement
        $sanitized['required_user_field_key'] = sanitize_text_field($input['required_user_field_key'] ?? '');
        $sanitized['required_user_field_value'] = sanitize_text_field($input['required_user_field_value'] ?? '');

        // Geocoding settings
        $sanitized['geocoding_rate_limit'] = floatval($input['geocoding_rate_limit'] ?? 1.0);
        $sanitized['geocoding_cache_ttl_days'] = absint($input['geocoding_cache_ttl_days'] ?? 180);

    // Appearance
    $sanitized['accent_color'] = sanitize_hex_color($input['accent_color'] ?? '#66bb6a');
    // Marker style: default or watercolour
    $sanitized['marker_style'] = sanitize_text_field($input['marker_style'] ?? 'default');

        // Tile provider settings
        $providers = function_exists('dm_get_tile_providers') ? dm_get_tile_providers() : array();
        $prov_in = sanitize_text_field($input['tile_provider'] ?? '');
        if ($prov_in && isset($providers[$prov_in])) {
            $sanitized['tile_provider'] = $prov_in;
        } else {
            $sanitized['tile_provider'] = $sanitized['tile_provider'] ?? ($options['tile_provider'] ?? 'osm');
        }
        $sanitized['tile_style'] = sanitize_text_field($input['tile_style'] ?? '');
        // Ensure we fall back to existing option if present
        $existing_opts = get_option($this->option_name, array());
        if (empty($sanitized['tile_provider'])) {
            $sanitized['tile_provider'] = $existing_opts['tile_provider'] ?? 'osm';
        }

        // Tile API key: store in a separate non-autoload option similar to discourse_api_key
        $tile_key = sanitize_text_field($input['tile_api_key'] ?? '');
        $remove_tile_key = !empty($input['tile_api_key_remove']);
        if ($remove_tile_key) {
            delete_option('discourse_murmurations_tile_api_key');
            $sanitized['tile_api_key'] = '';
        } elseif (!empty($tile_key)) {
            if (get_option('discourse_murmurations_tile_api_key') === false) {
                add_option('discourse_murmurations_tile_api_key', $tile_key, '', 'no');
            } else {
                update_option('discourse_murmurations_tile_api_key', $tile_key);
            }
            $sanitized['tile_api_key'] = '';
        } else {
            $sanitized['tile_api_key'] = '';
        }

        // Output settings
        $sanitized['murmurations_title'] = sanitize_text_field($input['murmurations_title'] ?? '');
        $sanitized['murmurations_description'] = sanitize_text_field($input['murmurations_description'] ?? '');
        $sanitized['pretty_print'] = !empty($input['pretty_print']);

        // Scheduling settings
        $sanitized['update_interval_hours'] = absint($input['update_interval_hours'] ?? 6);
        $sanitized['user_list_delay'] = floatval($input['user_list_delay'] ?? 1.0);

        return $sanitized;
    }

    /**
     * Settings page callback
     */
    public function settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have sufficient permissions to access this page.'));
        }

        ?>
        <div class="wrap">
            <h1><?php _e('Discourse Murmurations Settings', 'discourse-murmurations'); ?></h1>

            <?php settings_errors(); ?>

            <div id="discourse-murmurations-admin">
                <!-- Tabs removed: show all settings sections on one page for simplicity -->

                <?php
                // (Debug output removed)
                ?>
                <?php
                // Manual settings form: render and save settings directly instead of relying
                // on the WP settings API rendering. This is a simpler, reliable fallback
                // that avoids mismatches between registration and rendering timing.

                // Handle form submission
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dm_manual_save'])) {
                    if (!current_user_can('manage_options')) {
                        wp_die(__('You do not have sufficient permissions to perform this action.'));
                    }

                    check_admin_referer('discourse_murmurations_save', 'discourse_murmurations_nonce');

                    $posted = $_POST[$this->option_name] ?? array();
                    $san = $this->sanitize_settings($posted);
                    update_option($this->option_name, $san);

                    echo '<div class="updated"><p>' . __('Settings saved.', 'discourse-murmurations') . '</p></div>';
                }

                // Load current options for display
                $options = get_option($this->option_name, array());
                // Render manual form
                // Inline CSS removed from here; styles are added via wp_add_inline_style() in enqueue_scripts().
                ?>
                <?php
                // Capture the manual form output so we can log and inspect it when troubleshooting.
                ob_start();
                ?>
                <form method="post" action="">
                    <?php wp_nonce_field('discourse_murmurations_save', 'discourse_murmurations_nonce'); ?>

                    <h2><?php _e('Discourse Configuration', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Base URL', 'discourse-murmurations'), array($this, 'discourse_base_url_callback')); ?>
                        <?php $this->render_field_row(__('API Key', 'discourse-murmurations'), array($this, 'discourse_api_key_callback')); ?>
                        <?php $this->render_field_row(__('API Username', 'discourse-murmurations'), array($this, 'discourse_api_username_callback')); ?>
                    </table>

                    <h2><?php _e('User Filtering', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Minimum Posts', 'discourse-murmurations'), array($this, 'min_posts_callback')); ?>
                        <?php $this->render_field_row(__('Exclude Inactive (Days)', 'discourse-murmurations'), array($this, 'exclude_inactive_days_callback')); ?>
                        <?php $this->render_field_row(__('Require Location', 'discourse-murmurations'), array($this, 'require_location_callback')); ?>
                        <?php $this->render_field_row(__('Required Badge Slug', 'discourse-murmurations'), array($this, 'required_badge_slug_callback')); ?>
                        <?php $this->render_field_row(__('Required User Field Key', 'discourse-murmurations'), array($this, 'required_user_field_key_callback')); ?>
                        <?php $this->render_field_row(__('Required User Field Value (optional)', 'discourse-murmurations'), array($this, 'required_user_field_value_callback')); ?>
                    </table>

                    <h2><?php _e('Geocoding Configuration', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Rate Limit (requests/sec)', 'discourse-murmurations'), array($this, 'geocoding_rate_limit_callback')); ?>
                        <?php $this->render_field_row(__('Cache TTL (days)', 'discourse-murmurations'), array($this, 'geocoding_cache_ttl_days_callback')); ?>
                    </table>

                    <h2><?php _e('Appearance', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Accent Color', 'discourse-murmurations'), array($this, 'accent_color_callback')); ?>
                        <?php $this->render_field_row(__('Marker Style', 'discourse-murmurations'), array($this, 'marker_style_callback')); ?>
                        <?php $this->render_field_row(__('Tile Provider', 'discourse-murmurations'), array($this, 'tile_provider_callback')); ?>
                        <?php $this->render_field_row(__('Tile Style', 'discourse-murmurations'), array($this, 'tile_style_callback')); ?>
                        <?php $this->render_field_row(__('Tile API Key', 'discourse-murmurations'), array($this, 'tile_api_key_callback')); ?>
                    </table>

                    <h2><?php _e('Output Configuration', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Map Title', 'discourse-murmurations'), array($this, 'murmurations_title_callback')); ?>
                        <?php $this->render_field_row(__('Map Description', 'discourse-murmurations'), array($this, 'murmurations_description_callback')); ?>
                        <?php $this->render_field_row(__('Pretty Print JSON', 'discourse-murmurations'), array($this, 'pretty_print_callback')); ?>
                    </table>

                    <h2><?php _e('Update Scheduling', 'discourse-murmurations'); ?></h2>
                    <table class="form-table">
                        <?php $this->render_field_row(__('Update Interval (hours)', 'discourse-murmurations'), array($this, 'update_interval_hours_callback')); ?>
                        <?php $this->render_field_row(__('API Request Delay (seconds)', 'discourse-murmurations'), array($this, 'user_list_delay_callback')); ?>
                    </table>

                    <p class="submit">
                        <input type="hidden" name="dm_manual_save" value="1" />
                        <?php submit_button(); ?>
                    </p>
                </form>
                <?php
                $form_html = ob_get_clean();
                // Output the manual form HTML (debug logging removed)
                echo $form_html;
                ?>

                <div class="dm-actions">
                    <button id="test-connection" class="button"><?php _e('Test Connection', 'discourse-murmurations'); ?></button>
                    <button id="manual-update" class="button button-primary"><?php _e('Manual Update', 'discourse-murmurations'); ?></button>
                </div>

                <div id="dm-status"></div>
                <div id="dm-stats"></div>

                <h2><?php _e('Map Endpoints / Quick Tests', 'discourse-murmurations'); ?></h2>
                <p><?php _e('Use the links below to fetch the generated Murmurations JSON. If your server does not support pretty permalinks or .htaccess, use the index.php fallback or the admin-ajax endpoint.', 'discourse-murmurations'); ?></p>
                <ul>
                    <li><?php _e('Pretty REST (may 404 if rewrites disabled):', 'discourse-murmurations'); ?>
                        <code><?php echo esc_url( home_url('/wp-json/murmurations/v1/map') ); ?></code>
                    </li>
                    <li><?php _e('Index.php REST fallback (always works):', 'discourse-murmurations'); ?>
                        <code><?php echo esc_url( home_url('/index.php?rest_route=/murmurations/v1/map') ); ?></code>
                    </li>
                    <li><?php _e('Admin-Ajax fallback (public):', 'discourse-murmurations'); ?>
                        <code><?php echo esc_url( admin_url('admin-ajax.php') . '?action=murmurations_map' ); ?></code>
                    </li>
                    <li><?php _e('Static file (if enabled):', 'discourse-murmurations'); ?>
                        <code><?php $up = wp_get_upload_dir(); echo esc_url( trailingslashit($up['baseurl']) . 'murmurations/murmurations.json' ); ?></code>
                    </li>
                </ul>
                
                <h2><?php _e('Shortcode / Embed', 'discourse-murmurations'); ?></h2>
                <p><?php _e('Embed the interactive Leaflet map in any post or page using the shortcode below. You can override the default data source, width, height and initial zoom via attributes.', 'discourse-murmurations'); ?></p>
                <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;">
                    <code id="dm-shortcode">[murmurations_map]</code>
                    <button id="dm-copy-shortcode" class="button"><?php _e('Copy', 'discourse-murmurations'); ?></button>
                </div>
                <p style="margin-top:0;"><?php _e('Examples:', 'discourse-murmurations'); ?></p>
                <ul>
                    <li><code>[murmurations_map]</code> &mdash; <?php _e('Default embed (uses index.php REST fallback, 85% width, 500px height).', 'discourse-murmurations'); ?></li>
                    <li><code>[murmurations_map width="100%" height="600px" zoom="3"]</code> &mdash; <?php _e('Full-width, taller map with higher initial zoom.', 'discourse-murmurations'); ?></li>
                    <li><code>[murmurations_map src="' . esc_url( home_url('/index.php?rest_route=/murmurations/v1/map') ) . '"]</code> &mdash; <?php _e('Explicitly set the JSON source URL (useful if you host a static JSON file).', 'discourse-murmurations'); ?></li>
                </ul>
            </div>
        </div>
        <?php
    }

    /**
     * Enqueue admin scripts and styles
     */
    public function enqueue_scripts($hook) {
        if ($hook !== 'settings_page_discourse-murmurations') {
            return;
        }

        // Ensure WP color picker is available for color fields
        wp_enqueue_script('wp-color-picker');
        wp_enqueue_style('wp-color-picker');

        wp_enqueue_script(
            'discourse-murmurations-admin',
            DISCOURSE_MURMURATIONS_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery','wp-color-picker'),
            DISCOURSE_MURMURATIONS_VERSION,
            true
        );

        wp_enqueue_style(
            'discourse-murmurations-admin',
            DISCOURSE_MURMURATIONS_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            DISCOURSE_MURMURATIONS_VERSION
        );

        // Add a small, targeted inline stylesheet to ensure our .form-table inside
        // the plugin admin container renders as expected even if other admin/theme
        // rules interfere. This is more reliable than echoing a <style> block while
        // rendering the page and keeps styles scoped to our admin page.
        $inline_css = "#discourse-murmurations-admin .form-table{display:table}#discourse-murmurations-admin .form-table tr{display:table-row}#discourse-murmurations-admin .form-table th,#discourse-murmurations-admin .form-table td{display:table-cell}.dm-color-field{display:inline-block}";
        wp_add_inline_style('discourse-murmurations-admin', $inline_css);

        wp_localize_script('discourse-murmurations-admin', 'dm_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('discourse_murmurations_admin'),
        ));

        // Provide tile provider metadata to the admin JS so we can dynamically
        // update style dropdowns and show/hide the API key input.
        if (function_exists('dm_get_tile_providers')) {
            $providers = dm_get_tile_providers();
        } else {
            $providers = array();
        }
        wp_localize_script('discourse-murmurations-admin', 'dmTileProviders', $providers);
    }

    /**
     * Appearance section callback
     */
    public function appearance_settings_section_callback() {
        echo '<p>' . __('Customize the visual appearance of the map (colors, badges, etc.).', 'discourse-murmurations') . '</p>';
    }

    /**
     * Accent color field callback
     */
    public function accent_color_callback() {
        $options = get_option($this->option_name);
        $value = $options['accent_color'] ?? '#66bb6a';
        echo '<input type="text" name="' . $this->option_name . '[accent_color]" value="' . esc_attr($value) . '" class="dm-color-field" data-default-color="#66bb6a">';
        echo '<p class="description">' . __('Primary accent color used for cluster badges and action buttons.', 'discourse-murmurations') . '</p>';
    }

    /**
     * Marker style select callback
     */
    public function marker_style_callback() {
        $options = get_option($this->option_name);
        $value = $options['marker_style'] ?? 'default';
        $name = $this->option_name . '[marker_style]';
        $choices = array('default' => __('Default', 'discourse-murmurations'), 'watercolour' => __('Watercolour', 'discourse-murmurations'));
        echo '<select name="' . esc_attr($name) . '">';
        foreach ($choices as $k => $label) {
            echo '<option value="' . esc_attr($k) . '" ' . selected($value, $k, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">' . __('Choose an alternate marker/cluster style. "Watercolour" gives softer shapes that match watercolor basemaps; highlight color is still respected.', 'discourse-murmurations') . '</p>';
    }

    /**
     * Tile provider select callback
     */
    public function tile_provider_callback() {
        $options = get_option($this->option_name);
        $value = $options['tile_provider'] ?? 'osm';
        $providers = function_exists('dm_get_tile_providers') ? dm_get_tile_providers() : array();
        $name = $this->option_name . '[tile_provider]';
        echo '<select name="' . esc_attr($name) . '">';
        foreach ($providers as $key => $p) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($value, $key, false) . '>' . esc_html($p['label']) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">' . __('Choose the tile provider for the map. Some providers offer multiple styles.', 'discourse-murmurations') . '</p>';
    }

    /**
     * Tile style select callback
     */
    public function tile_style_callback() {
        $options = get_option($this->option_name);
        $provider = $options['tile_provider'] ?? 'osm';
        $value = $options['tile_style'] ?? '';
        $providers = function_exists('dm_get_tile_providers') ? dm_get_tile_providers() : array();
        $styles = array();
        if (!empty($providers[$provider]['styles'])) $styles = $providers[$provider]['styles'];
        if (empty($styles)) {
            echo '<em>' . __('No style variants for the selected provider.', 'discourse-murmurations') . '</em>';
            return;
        }
        $name = $this->option_name . '[tile_style]';
        echo '<select name="' . esc_attr($name) . '">';
        foreach ($styles as $k => $label) {
            echo '<option value="' . esc_attr($k) . '" ' . selected($value, $k, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">' . __('Style variant for the selected tile provider.', 'discourse-murmurations') . '</p>';
    }

    /**
     * Tile API key callback
     */
    public function tile_api_key_callback() {
        $options = get_option($this->option_name);
        $stored = get_option('discourse_murmurations_tile_api_key', '');
        $placeholder = $stored ? __('Stored (leave blank to keep current)', 'discourse-murmurations') : '';
        echo '<input type="password" name="' . $this->option_name . '[tile_api_key]" value="" class="regular-text" placeholder="' . esc_attr($placeholder) . '">';
        if ($stored) {
            echo '<p class="description">' . __('A tile API key is stored. Leave blank to keep it, enter a new key to replace it, or check the box to remove it.', 'discourse-murmurations') . '</p>';
            echo '<label style="display:block;margin-top:6px;"><input type="checkbox" name="' . $this->option_name . '[tile_api_key_remove]" value="1"> ' . __('Remove stored Tile API key', 'discourse-murmurations') . '</label>';
        }
    }

    /**
     * Helper to render a table row for a field by calling its callback and capturing output
     */
    private function render_field_row($title, $callback) {
        ob_start();
        if (is_callable($callback)) call_user_func($callback);
        $html = ob_get_clean();
        echo '<tr><th scope="row"><label>' . $title . '</label></th><td>' . $html . '</td></tr>';
    }

    /**
     * AJAX test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('discourse_murmurations_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions'));
        }

        if (! class_exists('DiscourseMurmurations_API')) {
            wp_send_json(array(
                'success' => false,
                'message' => __('API class not available. Ensure the plugin core files are loaded.', 'discourse-murmurations'),
            ));
        }

        $api = new DiscourseMurmurations_API();
        $result = $api->test_connection();

        wp_send_json($result);
    }

    /**
     * AJAX get stats
     */
    public function ajax_get_stats() {
        check_ajax_referer('discourse_murmurations_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions'));
        }

        global $wpdb;
        $users_table = $wpdb->prefix . 'murmurations_users';
        $cache_table = $wpdb->prefix . 'murmurations_cache';

        // Check that plugin database tables exist. If not, tell the admin to (re)activate the plugin to create them.
        $missing = array();
        $users_exists = $wpdb->get_var("SHOW TABLES LIKE '$users_table'");
        if ($users_exists !== $users_table) {
            $missing[] = $users_table;
        }
        $cache_exists = $wpdb->get_var("SHOW TABLES LIKE '$cache_table'");
        if ($cache_exists !== $cache_table) {
            $missing[] = $cache_table;
        }

        if (!empty($missing)) {
            wp_send_json(array(
                'success' => false,
                'message' => sprintf(
                    __('Missing required database tables: %s. Please (re)activate the plugin to create them, or run the activation routine via WP-CLI.', 'discourse-murmurations'),
                    implode(', ', $missing)
                ),
            ));
        }

        if (! class_exists('DiscourseMurmurations_Cron_Scheduler')) {
            wp_send_json(array(
                'success' => false,
                'message' => __('Cron scheduler not available. Ensure the plugin core files are loaded.', 'discourse-murmurations'),
            ));
        }

        $cron = new DiscourseMurmurations_Cron_Scheduler();
        $stats = $cron->get_update_stats();

        wp_send_json(array(
            'success' => true,
            'data' => $stats,
        ));
    }

    /**
     * AJAX: return current full-update status for polling in admin UI
     */
    public function ajax_update_status() {
        check_ajax_referer('discourse_murmurations_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions'));
        }

        $status = get_transient('murmurations_update_status');
        if ($status === false) {
            wp_send_json(array('success' => true, 'data' => array('phase' => 'idle')));
        }

        wp_send_json(array('success' => true, 'data' => $status));
    }

    /**
     * Add settings link to plugin list
     */
    public function add_settings_link($links) {
        $settings_link = '<a href="' . admin_url('options-general.php?page=discourse-murmurations') . '">' . __('Settings') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    // Section callbacks
    public function discourse_settings_section_callback() {
        echo '<p>' . __('Configure your Discourse instance connection settings.', 'discourse-murmurations') . '</p>';
    }

    public function filtering_settings_section_callback() {
        echo '<p>' . __('Configure which users to include in the Murmurations map.', 'discourse-murmurations') . '</p>';
    }

    public function geocoding_settings_section_callback() {
        echo '<p>' . __('Configure geocoding service settings for location coordinates.', 'discourse-murmurations') . '</p>';
    }

    public function output_settings_section_callback() {
        echo '<p>' . __('Configure the Murmurations JSON output format.', 'discourse-murmurations') . '</p>';
    }

    public function scheduling_settings_section_callback() {
        echo '<p>' . __('Configure automatic update scheduling.', 'discourse-murmurations') . '</p>';
    }

    // Field callbacks
    public function discourse_base_url_callback() {
        $options = get_option($this->option_name);
        $value = $options['discourse_base_url'] ?? '';
        echo '<input type="url" name="' . $this->option_name . '[discourse_base_url]" value="' . esc_attr($value) . '" class="regular-text" required>';
    }

    public function discourse_api_key_callback() {
        $options = get_option($this->option_name);
        $stored = get_option('discourse_murmurations_api_key', '');
        $placeholder = $stored ? __('Stored (leave blank to keep current)', 'discourse-murmurations') : '';
        echo '<input type="password" name="' . $this->option_name . '[discourse_api_key]" value="" class="regular-text" placeholder="' . esc_attr($placeholder) . '">';
        if ($stored) {
            echo '<p class="description">' . __('An API key is stored for connecting to Discourse. Leave the field blank to keep it, enter a new key to replace it, or check the box to remove it.', 'discourse-murmurations') . '</p>';
            echo '<label style="display:block;margin-top:6px;"><input type="checkbox" name="' . $this->option_name . '[discourse_api_key_remove]" value="1"> ' . __('Remove stored API key', 'discourse-murmurations') . '</label>';
        }
    }

    public function discourse_api_username_callback() {
        $options = get_option($this->option_name);
        $value = $options['discourse_api_username'] ?? 'system';
        echo '<input type="text" name="' . $this->option_name . '[discourse_api_username]" value="' . esc_attr($value) . '" class="regular-text">';
    }

    public function min_posts_callback() {
        $options = get_option($this->option_name);
        $value = $options['min_posts'] ?? 1;
        echo '<input type="number" name="' . $this->option_name . '[min_posts]" value="' . esc_attr($value) . '" min="0">';
    }

    public function exclude_inactive_days_callback() {
        $options = get_option($this->option_name);
        $value = $options['exclude_inactive_days'] ?? 365;
        echo '<input type="number" name="' . $this->option_name . '[exclude_inactive_days]" value="' . esc_attr($value) . '" min="0">';
    }

    public function require_location_callback() {
        $options = get_option($this->option_name);
        $checked = !empty($options['require_location']) ? 'checked' : '';
        echo '<input type="checkbox" name="' . $this->option_name . '[require_location]" value="1" ' . $checked . '>';
    }

    public function required_badge_slug_callback() {
        $options = get_option($this->option_name);
        $value = $options['required_badge_slug'] ?? '';
        echo '<input type="text" name="' . $this->option_name . '[required_badge_slug]" value="' . esc_attr($value) . '" class="regular-text">';
        echo '<p class="description">' . __('Leave empty to not require any specific badge.', 'discourse-murmurations') . '</p>';
    }

    public function require_user_field_4_callback() {
        // Legacy UI removed. This callback remains for compatibility but will not render any control.
        echo '<p class="description">' . __('(Removed) Legacy "Require user field 4" option has been removed. Please use the "Required User Field Key" and "Required User Field Value" fields instead.', 'discourse-murmurations') . '</p>';
    }

    public function required_user_field_key_callback() {
        $options = get_option($this->option_name);
        $value = $options['required_user_field_key'] ?? '';
        echo '<input type="text" name="' . $this->option_name . '[required_user_field_key]" value="' . esc_attr($value) . '" class="regular-text">';
        echo '<p class="description">' . __('Enter the numeric or string key of the Discourse custom user field to require (e.g. 4). Leave empty to not require any user field.', 'discourse-murmurations') . '</p>';
    }

    public function required_user_field_value_callback() {
        $options = get_option($this->option_name);
        $value = $options['required_user_field_value'] ?? '';
        echo '<input type="text" name="' . $this->option_name . '[required_user_field_value]" value="' . esc_attr($value) . '" class="regular-text">';
        echo '<p class="description">' . __('Optional: when set, the user field must equal this value (case-insensitive). Leave empty to accept any non-empty value.', 'discourse-murmurations') . '</p>';
    }

    public function geocoding_rate_limit_callback() {
        $options = get_option($this->option_name);
        $value = $options['geocoding_rate_limit'] ?? 1.0;
        echo '<input type="number" name="' . $this->option_name . '[geocoding_rate_limit]" value="' . esc_attr($value) . '" step="0.1" min="0.1">';
    }

    public function geocoding_cache_ttl_days_callback() {
        $options = get_option($this->option_name);
        $value = $options['geocoding_cache_ttl_days'] ?? 180;
        echo '<input type="number" name="' . $this->option_name . '[geocoding_cache_ttl_days]" value="' . esc_attr($value) . '" min="1">';
    }

    public function murmurations_title_callback() {
        $options = get_option($this->option_name);
        $value = $options['murmurations_title'] ?? '';
        echo '<input type="text" name="' . $this->option_name . '[murmurations_title]" value="' . esc_attr($value) . '" class="regular-text">';
    }

    public function murmurations_description_callback() {
        $options = get_option($this->option_name);
        $value = $options['murmurations_description'] ?? '';
        echo '<textarea name="' . $this->option_name . '[murmurations_description]" rows="3" class="large-text">' . esc_textarea($value) . '</textarea>';
    }
    

    public function pretty_print_callback() {
        $options = get_option($this->option_name);
        $checked = !empty($options['pretty_print']) ? 'checked' : '';
        echo '<input type="checkbox" name="' . $this->option_name . '[pretty_print]" value="1" ' . $checked . '>';
    }

    public function update_interval_hours_callback() {
        $options = get_option($this->option_name);
        $value = $options['update_interval_hours'] ?? 6;
        echo '<input type="number" name="' . $this->option_name . '[update_interval_hours]" value="' . esc_attr($value) . '" min="1" max="24">';
    }

    public function user_list_delay_callback() {
        $options = get_option($this->option_name);
        $value = $options['user_list_delay'] ?? 1.0;
        echo '<input type="number" name="' . $this->option_name . '[user_list_delay]" value="' . esc_attr($value) . '" step="0.1" min="0">';
    }

    /**
     * AJAX manual update - triggered from admin UI
     */
    public function ajax_manual_update() {
        check_ajax_referer('discourse_murmurations_admin', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions'));
        }

        if (!function_exists('discourse_murmurations')) {
            wp_send_json(array(
                'success' => false,
                'message' => __('Plugin not initialized', 'discourse-murmurations'),
            ));
        }

        $plugin = discourse_murmurations();

        // Delegate to main plugin to perform the update
        $result = $plugin->trigger_manual_update();

        wp_send_json($result);
    }

    /**
     * Public admin-ajax endpoint that returns the Murmurations JSON.
     * This is a fallback for hosts that don't expose pretty REST endpoints.
     */
    public function ajax_murmurations_map() {
        // No capability required; this endpoint is intentionally public so external services
        // can fetch the map even if REST rewrites are unavailable.
        if (! class_exists('DiscourseMurmurations_Generator')) {
            wp_send_json(array(
                'success' => false,
                'message' => __('Murmurations generator not available', 'discourse-murmurations'),
            ));
        }

        $generator = new DiscourseMurmurations_Generator();
        $data = $generator->generate_murmurations_json();

        // Use wp_send_json so WordPress sets correct headers and exits cleanly.
        wp_send_json($data);
    }
}