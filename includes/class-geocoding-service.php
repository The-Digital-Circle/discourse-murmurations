<?php
/**
 * Geocoding Service
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscourseMurmurations_Geocoding_Service {

    /**
     * Cache table name
     */
    private $cache_table;

    /**
     * Rate limit (requests per second)
     */
    private $rate_limit;

    /**
     * Last request timestamp
     */
    private $last_request = 0;

    /**
     * Last error/debug info from geocoding provider
     */
    private $last_error = null;

    /**
     * Constructor
     */
    public function __construct() {
        global $wpdb;
        $this->cache_table = $wpdb->prefix . 'murmurations_cache';

        $settings = get_option('discourse_murmurations_settings', array());
        $this->rate_limit = $settings['geocoding_rate_limit'] ?? 1.0;
    }

    /**
     * Geocode a location string
     */
    public function geocode($location) {
        if (empty($location) || !is_string($location)) {
            return null;
        }

        $location = trim($location);

        // Check cache first
        $cached = $this->get_cached_coordinates($location);
        if ($cached !== null) {
            return $cached;
        }

        // Rate limiting
        $this->enforce_rate_limit();

        // Make geocoding request
        $coordinates = $this->geocode_location($location);

        if ($coordinates) {
            $this->cache_coordinates($location, $coordinates);
        }

        return $coordinates;
    }

    /**
     * Returns last error/debug info from the provider (array or null)
     */
    public function get_last_error() {
        return $this->last_error;
    }

    /**
     * Get cached coordinates
     */
    private function get_cached_coordinates($location) {
        global $wpdb;

        $cache_key = 'geocode_' . md5($location);

        $result = $wpdb->get_row($wpdb->prepare(
            "SELECT cache_value FROM {$this->cache_table} WHERE cache_key = %s AND (expires IS NULL OR expires > %s)",
            $cache_key,
            current_time('mysql')
        ));

        if ($result) {
            $data = json_decode($result->cache_value, true);
            if (json_last_error() === JSON_ERROR_NONE && isset($data['lat']) && isset($data['lon'])) {
                return $data;
            }
        }

        return null;
    }

    /**
     * Cache coordinates
     */
    private function cache_coordinates($location, $coordinates) {
        global $wpdb;

        $cache_key = 'geocode_' . md5($location);
        $settings = get_option('discourse_murmurations_settings', array());
        $cache_ttl_days = $settings['geocoding_cache_ttl_days'] ?? 180;

        $expires = date('Y-m-d H:i:s', strtotime("+{$cache_ttl_days} days"));

        $wpdb->replace(
            $this->cache_table,
            array(
                'cache_key' => $cache_key,
                'cache_value' => wp_json_encode($coordinates),
                'expires' => $expires,
            ),
            array('%s', '%s', '%s')
        );
    }

    /**
     * Enforce rate limiting
     */
    private function enforce_rate_limit() {
        $current_time = microtime(true);
        $time_since_last = $current_time - $this->last_request;

        if ($time_since_last < $this->rate_limit) {
            $sleep_time = $this->rate_limit - $time_since_last;
            usleep($sleep_time * 1000000); // Convert to microseconds
        }

        $this->last_request = microtime(true);
    }

    /**
     * Geocode location using Nominatim
     */
    private function geocode_location($location) {
        $url = 'https://nominatim.openstreetmap.org/search';
        $args = array(
            'q' => $location,
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
        );

        // Build full URL with query parameters so we request JSON instead of HTML page
        $full_url = $url . '?' . http_build_query($args);

        // Include a descriptive User-Agent per Nominatim usage policy. Preferably include the site URL
        // so the provider can contact the maintainer if needed.
        $site = home_url('/');
        $ua = 'DiscourseMurmurations/' . (defined('DISCOURSE_MURMURATIONS_VERSION') ? DISCOURSE_MURMURATIONS_VERSION : '1.0') . ' (' . $site . ')';
        $response = wp_remote_get($full_url, array(
            'headers' => array(
                'User-Agent' => $ua,
                'Accept' => 'application/json',
            ),
            'timeout' => 10,
        ));

        if (is_wp_error($response)) {
            $this->last_error = array('type' => 'wp_error', 'message' => $response->get_error_message());
            error_log('Geocoding API Error: ' . $response->get_error_message());
            return null;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $body = wp_remote_retrieve_body($response);
            $this->last_error = array('type' => 'http_error', 'status' => $status_code, 'body' => substr($body, 0, 2000));
            error_log('Geocoding API HTTP Error: ' . $status_code);
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $body = wp_remote_retrieve_body($response);
            $this->last_error = array('type' => 'json_error', 'message' => json_last_error_msg(), 'body' => substr($body, 0, 2000));
            error_log('Geocoding JSON decode error: ' . json_last_error_msg());
            return null;
        }

        if (empty($data) || !isset($data[0]['lat']) || !isset($data[0]['lon'])) {
            $body = wp_remote_retrieve_body($response);
            $this->last_error = array('type' => 'no_result', 'body' => substr($body, 0, 2000), 'parsed' => $data);
            return null;
        }

        return array(
            'lat' => (float) $data[0]['lat'],
            'lon' => (float) $data[0]['lon'],
        );
    }

    /**
     * Clean up expired cache entries
     */
    public function cleanup_expired_cache() {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$this->cache_table} WHERE expires < %s",
            current_time('mysql')
        ));
    }
}