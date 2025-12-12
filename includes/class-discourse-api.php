<?php
/**
 * Discourse API Client
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscourseMurmurations_API {

    /**
     * Discourse base URL
     */
    private $base_url;

    /**
     * API key
     */
    private $api_key;

    /**
     * API username
     */
    private $api_username;

    /**
     * Settings
     */
    private $settings;

    /**
     * Constructor
     */
    public function __construct() {
        $this->settings = get_option('discourse_murmurations_settings', array());
        $this->base_url = rtrim($this->settings['discourse_base_url'] ?? '', '/');
        // API key migrated to a non-autoload option for better security. Fall back to settings for older installs.
        $this->api_key = get_option('discourse_murmurations_api_key', $this->settings['discourse_api_key'] ?? '');
        $this->api_username = $this->settings['discourse_api_username'] ?? 'system';
    }

    /**
     * Get users from Discourse API
     */
    public function get_users($limit = 100) {
        $all_users = array();
        $seen_user_ids = array();
        $page = 0;
        $max_pages = 10; // Prevent infinite loops

        while (count($all_users) < $limit && $page < $max_pages) {
            $users = $this->fetch_users_page($page);

            if (empty($users)) {
                break;
            }

            $new_users = array();
            $has_duplicates = false;

            foreach ($users as $user) {
                $user_id = $user['id'] ?? null;
                if (!$user_id || in_array($user_id, $seen_user_ids)) {
                    $has_duplicates = true;
                    continue; // Skip duplicates
                }

                $seen_user_ids[] = $user_id;
                $new_users[] = $user;

                if (count($all_users) + count($new_users) >= $limit) {
                    break;
                }
            }

            $all_users = array_merge($all_users, $new_users);

            // If we found duplicates, stop pagination
            if ($has_duplicates) {
                break;
            }

            $page++;

            // Add delay between requests
            $delay = $this->settings['user_list_delay'] ?? 1.0;
            if ($delay > 0) {
                sleep($delay);
            }
        }

        return array_slice($all_users, 0, $limit);
    }

    /**
     * Fetch a single page of users
     */
    private function fetch_users_page($page = 0) {
        $url = $this->base_url . '/admin/users/list/active.json';
        $args = array(
            'page' => $page,
            'show_emails' => 'false',
        );

        $response = $this->make_request($url, $args);

        if (is_wp_error($response)) {
            error_log('Discourse API Error: ' . $response->get_error_message());
            return array();
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('JSON decode error in Discourse API response');
            return array();
        }

        // Handle different response formats
        if (isset($data[0]) && is_array($data[0])) {
            // Array of users
            return $data;
        } elseif (isset($data['users']) && is_array($data['users'])) {
            // Object with users array
            return $data['users'];
        }

        return array();
    }

    /**
     * Get detailed user information
     */
    public function get_user_detail($username) {
        $url = $this->base_url . '/users/' . urlencode($username) . '.json';

        $response = $this->make_request($url);

        if (is_wp_error($response)) {
            error_log('Discourse API Error for user ' . $username . ': ' . $response->get_error_message());
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('JSON decode error for user ' . $username);
            return null;
        }

        return $data;
    }

    /**
     * Make HTTP request to Discourse API
     */
    private function make_request($url, $args = array()) {
        $headers = array(
            'Api-Key' => $this->api_key,
            'Api-Username' => $this->api_username,
            'Content-Type' => 'application/json',
        );

        $request_args = array(
            'headers' => $headers,
            'timeout' => 30,
            'redirection' => 5,
            'httpversion' => '1.1',
            'blocking' => true,
        );

        if (!empty($args)) {
            $url .= '?' . http_build_query($args);
        }

        return wp_remote_get($url, $request_args);
    }

    /**
     * Test API connection
     */
    public function test_connection() {
        $url = $this->base_url . '/admin/users/list/active.json';
        $args = array(
            'page' => 0,
            'show_emails' => 'false',
            'limit' => 1,
        );

        $response = $this->make_request($url, $args);

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'message' => $response->get_error_message(),
            );
        }

        $status_code = wp_remote_retrieve_response_code($response);

        if ($status_code !== 200) {
            return array(
                'success' => false,
                'message' => sprintf(__('HTTP %d error', 'discourse-murmurations'), $status_code),
            );
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return array(
                'success' => false,
                'message' => __('Invalid JSON response', 'discourse-murmurations'),
            );
        }

        return array(
            'success' => true,
            'message' => __('Connection successful', 'discourse-murmurations'),
            'data' => $data,
        );
    }
}