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
     *
     * If an array reference is provided in $exclusions it will be populated
     * with counters describing how many rows were excluded by each rule. This
     * is useful for admin diagnostics during a full update run.
     */
    public function get_filtered_users_from_db(&$exclusions = null) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'murmurations_users';

        // Prefer recent records (30 days) to keep the JSON focused on active users,
        // but fall back to returning all rows if that yields no results. This
        // prevents accidental disappearance if timestamps are missing/old.
        $cutoff_query = "SELECT * FROM $table_name WHERE last_updated > %s ORDER BY last_updated DESC";
        $cutoff_date = date('Y-m-d H:i:s', strtotime('-30 days'));

        $results = $wpdb->get_results($wpdb->prepare($cutoff_query, $cutoff_date), ARRAY_A);
        if (empty($results)) {
            // Fallback: return all rows ordered by last_updated desc so older installs still show users
            $results = $wpdb->get_results("SELECT * FROM $table_name ORDER BY last_updated DESC", ARRAY_A);
        }

        $users = array();

        // Initialize exclusion counters if requested
        if (is_array($exclusions) || $exclusions === null) {
            $exclusions = array(
                'total_rows' => 0,
                'included' => 0,
                'excluded_system' => 0,
                'excluded_inactive' => 0,
                'excluded_no_location' => 0,
                'excluded_missing_badge' => 0,
                'excluded_missing_user_field' => 0,
            );
        }
        foreach ($results as $row) {
            $exclusions['total_rows'] = ($exclusions['total_rows'] ?? 0) + 1;
            $user_data = json_decode($row['user_data'], true);
            if ($user_data) {
                // Add database coordinates if available
                if (!empty($row['latitude']) && !empty($row['longitude'])) {
                    $user_data['latitude'] = (float) $row['latitude'];
                    $user_data['longitude'] = (float) $row['longitude'];
                }

                // Apply configured filters: require_location, exclude_inactive_days,
                // required_badge_slug, required_user_field_key/value
                $settings = get_option('discourse_murmurations_settings', array());

                // Exclude system user
                if (!empty($user_data['username']) && $user_data['username'] === 'system') {
                    if (is_array($exclusions)) $exclusions['excluded_system']++;
                    continue;
                }

                // Exclude inactive users
                $exclude_days = absint($settings['exclude_inactive_days'] ?? 0);
                if ($exclude_days > 0) {
                    $cutoff = strtotime("-{$exclude_days} days");
                    $last_seen = !empty($user_data['last_seen_at']) ? strtotime($user_data['last_seen_at']) : 0;
                    $created = !empty($user_data['created_at']) ? strtotime($user_data['created_at']) : 0;
                    $ref = $last_seen ?: $created;
                    if ($ref && $ref < $cutoff) {
                        if (is_array($exclusions)) $exclusions['excluded_inactive']++;
                        continue;
                    }
                }

                // Require location (either textual or geocoded)
                if (!empty($settings['require_location'])) {
                    $has_loc = false;
                    if (!empty($user_data['latitude']) && !empty($user_data['longitude'])) $has_loc = true;
                    if (!empty($user_data['location'])) $has_loc = true;
                    if (! $has_loc) {
                        if (is_array($exclusions)) $exclusions['excluded_no_location']++;
                        continue;
                    }
                }

                // Required badge slug
                if (!empty($settings['required_badge_slug'])) {
                    $needed = strtolower(trim($settings['required_badge_slug']));
                    $has_badge = false;
                    if (!empty($user_data['badges']) && is_array($user_data['badges'])) {
                        foreach ($user_data['badges'] as $b) {
                            if (!empty($b['slug']) && strtolower($b['slug']) === $needed) { $has_badge = true; break; }
                        }
                    }
                    if (! $has_badge) {
                        if (is_array($exclusions)) $exclusions['excluded_missing_badge']++;
                        continue;
                    }
                }

                // Required user field key/value
                if (!empty($settings['required_user_field_key'])) {
                    $key = $settings['required_user_field_key'];
                    $val = isset($settings['required_user_field_value']) ? (string)$settings['required_user_field_value'] : '';
                    // If the field key is required but no value was specified, require the field to exist and be non-empty.
                    $match = false;
                    if (!empty($user_data['user_fields']) && array_key_exists($key, $user_data['user_fields'])) {
                        $field = $user_data['user_fields'][$key];
                        if ($val !== '') {
                            // Require exact match (or one of the values if array)
                            if (is_array($field)) {
                                foreach ($field as $fv) { if ((string)$fv === $val) { $match = true; break; } }
                            } else {
                                if ((string)$field === $val) $match = true;
                            }
                        } else {
                            // No specific value required: accept any non-empty value
                            if (is_array($field)) {
                                foreach ($field as $fv) { if (strlen((string)$fv) > 0) { $match = true; break; } }
                            } else {
                                if (strlen((string)$field) > 0) $match = true;
                            }
                        }
                    }
                    if (! $match) {
                        if (is_array($exclusions)) $exclusions['excluded_missing_user_field']++;
                        continue;
                    }
                }
                $users[] = $user_data;
                if (is_array($exclusions)) $exclusions['included']++;
            }
        }

        // Deduplicate users by ID or username to handle any edge cases where duplicates exist in DB
        $deduped = array();
        $seen_ids = array();
        foreach ($users as $u) {
            $id = $u['id'] ?? $u['username'] ?? null;
            if ($id && !in_array($id, $seen_ids)) {
                $seen_ids[] = $id;
                $deduped[] = $u;
            }
        }

        return $deduped;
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
            // Ensure website is a safe URL and only allow http/https schemes.
            $clean = esc_url_raw($user['website']);
            $scheme = parse_url($clean, PHP_URL_SCHEME);
            if (in_array(strtolower($scheme), array('http', 'https'), true)) {
                $profile['website'] = $clean;
            }
        }

        // Add bio if available
        if (!empty($user['bio_raw'])) {
            $profile['bio'] = wp_strip_all_tags($user['bio_raw']);
        }

        // Add avatar if available
        if (!empty($user['avatar_template'])) {
            $avatar = $this->get_avatar_url($user);
            $profile['avatar_url'] = esc_url_raw($avatar);
        }

        // Remove any sensitive fields that should never be exposed in the public JSON
        // (defence-in-depth: even if upstream data inadvertently includes these).
        foreach (array('email', 'email_raw', 'email_verified') as $sensitive) {
            if (isset($profile[$sensitive])) unset($profile[$sensitive]);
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