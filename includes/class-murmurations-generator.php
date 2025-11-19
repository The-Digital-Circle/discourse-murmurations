<?php
/**
 * Murmurations JSON Generator
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscourseMurmurations_Generator {

    /**
     * Generate Murmurations JSON from stored users
     */
    public function generate_murmurations_json() {
        // Check cache first
        $cached_data = get_transient('murmurations_map_data');
        if ($cached_data !== false) {
            return $cached_data;
        }

        // Generate from database
        $users = $this->get_filtered_users_from_db();
        return $this->generate_from_users($users);
    }

    /**
     * Generate JSON from user array
     */
    public function generate_from_users($users) {
        $settings = get_option('discourse_murmurations_settings', array());

        $profiles = array();
        foreach ($users as $user) {
            $profile = $this->generate_profile($user);
            if ($profile) {
                $profiles[] = $profile;
            }
        }

        $data = array(
            'version' => '2.0.0',
            'title' => $settings['murmurations_title'] ?? __('Community Map', 'discourse-murmurations'),
            'description' => $settings['murmurations_description'] ?? __('Community members', 'discourse-murmurations'),
            'last_updated' => current_time('c'),
            'count' => count($profiles),
            'data' => $profiles,
        );

        // Cache the result
        set_transient('murmurations_map_data', $data, 6 * HOUR_IN_SECONDS);

        return $data;
    }

    /**
     * Get filtered users from database
     */
    private function get_filtered_users_from_db() {
        global $wpdb;

        $table_name = $wpdb->prefix . 'murmurations_users';

        $query = "SELECT * FROM $table_name WHERE last_updated > %s ORDER BY last_updated DESC";
        $cutoff_date = date('Y-m-d H:i:s', strtotime('-30 days'));

        $results = $wpdb->get_results($wpdb->prepare($query, $cutoff_date), ARRAY_A);

        $users = array();
        foreach ($results as $row) {
            $user_data = json_decode($row['user_data'], true);
            if ($user_data) {
                // Add database coordinates if available
                if (!empty($row['latitude']) && !empty($row['longitude'])) {
                    $user_data['latitude'] = (float) $row['latitude'];
                    $user_data['longitude'] = (float) $row['longitude'];
                }
                $users[] = $user_data;
            }
        }

        return $users;
    }

    /**
     * Get users with pagination
     */
    public function get_users_paginated($page = 1, $per_page = 50, $has_location = null) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'murmurations_users';
        $offset = ($page - 1) * $per_page;

        $where_clauses = array();
        $where_values = array();

        if ($has_location !== null) {
            if ($has_location) {
                $where_clauses[] = 'latitude IS NOT NULL AND longitude IS NOT NULL';
            } else {
                $where_clauses[] = '(latitude IS NULL OR longitude IS NULL)';
            }
        }

        $where_sql = '';
        if (!empty($where_clauses)) {
            $where_sql = 'WHERE ' . implode(' AND ', $where_clauses);
        }

        $query = $wpdb->prepare(
            "SELECT * FROM $table_name $where_sql ORDER BY last_updated DESC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        );

        $results = $wpdb->get_results($query, ARRAY_A);

        $users = array();
        foreach ($results as $row) {
            $user_data = json_decode($row['user_data'], true);
            if ($user_data) {
                // Add coordinates from database
                if (!empty($row['latitude']) && !empty($row['longitude'])) {
                    $user_data['latitude'] = (float) $row['latitude'];
                    $user_data['longitude'] = (float) $row['longitude'];
                }
                $users[] = $user_data;
            }
        }

        // Get total count
        $count_query = "SELECT COUNT(*) FROM $table_name $where_sql";
        $total_count = $wpdb->get_var($count_query);

        return array(
            'users' => $users,
            'pagination' => array(
                'page' => $page,
                'per_page' => $per_page,
                'total' => (int) $total_count,
                'total_pages' => ceil($total_count / $per_page),
            ),
        );
    }

    /**
     * Generate profile for a single user
     */
    private function generate_profile($user) {
        $profile = array(
            'name' => $user['name'] ?? $user['username'],
            'username' => $user['username'],
            'profile_url' => $this->get_profile_url($user),
            'created_at' => $user['created_at'],
            'last_seen_at' => $user['last_seen_at'] ?? null,
            'post_count' => $user['post_count'] ?? 0,
        );

        // Add location if available
        if (!empty($user['location'])) {
            $profile['location'] = $user['location'];
        }

        // Add coordinates if geocoded
        if (isset($user['latitude']) && isset($user['longitude'])) {
            $profile['geolocation'] = array(
                'lat' => $user['latitude'],
                'lon' => $user['longitude'],
            );
        }

        // Add website if available
        if (!empty($user['website'])) {
            $profile['website'] = $user['website'];
        }

        // Add bio if available
        if (!empty($user['bio_raw'])) {
            $profile['bio'] = wp_strip_all_tags($user['bio_raw']);
        }

        // Add avatar if available
        if (!empty($user['avatar_template'])) {
            $profile['avatar_url'] = $this->get_avatar_url($user);
        }

        return $profile;
    }

    /**
     * Get profile URL for user
     */
    private function get_profile_url($user) {
        $settings = get_option('discourse_murmurations_settings', array());
        $base_url = $settings['discourse_base_url'] ?? '';

        if (empty($base_url)) {
            return '';
        }

        return rtrim($base_url, '/') . '/u/' . urlencode($user['username']);
    }

    /**
     * Get avatar URL for user
     */
    private function get_avatar_url($user) {
        if (empty($user['avatar_template'])) {
            return '';
        }

        $settings = get_option('discourse_murmurations_settings', array());
        $base_url = $settings['discourse_base_url'] ?? '';

        if (empty($base_url)) {
            return '';
        }

        // Replace {size} placeholder with 128
        $avatar_url = str_replace('{size}', '128', $user['avatar_template']);

        // Make absolute URL if relative
        if (strpos($avatar_url, 'http') !== 0) {
            $avatar_url = rtrim($base_url, '/') . $avatar_url;
        }

        return $avatar_url;
    }
}