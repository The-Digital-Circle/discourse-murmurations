<?php
/**
 * Cron Scheduler
 */

if (!defined('ABSPATH')) {
    exit;
}

class DiscourseMurmurations_Cron_Scheduler {

    /**
     * Constructor
     */
    public function __construct() {
        add_filter('cron_schedules', array($this, 'add_cron_schedules'));
    }

    /**
     * Initialize cron schedules
     */
    public function init() {
        $this->schedule_events();
    }

    /**
     * Add custom cron schedules
     */
    public function add_cron_schedules($schedules) {
        $schedules['six_hours'] = array(
            'interval' => 6 * HOUR_IN_SECONDS,
            'display' => __('Every 6 hours', 'discourse-murmurations'),
        );

        return $schedules;
    }

    /**
     * Schedule cron events
     */
    private function schedule_events() {
        $settings = get_option('discourse_murmurations_settings', array());
        $interval_hours = $settings['update_interval_hours'] ?? 6;

        // Convert hours to schedule name
        $schedule_name = $this->hours_to_schedule($interval_hours);

        // Schedule data update
        if (!wp_next_scheduled('murmurations_update_data')) {
            // Schedule the first occurrence at now + configured interval so "next update" shows a future time
            $first_time = time() + ($interval_hours * HOUR_IN_SECONDS);
            wp_schedule_event($first_time, $schedule_name, 'murmurations_update_data');
        }

        // Schedule cache cleanup
        if (!wp_next_scheduled('murmurations_cleanup_cache')) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'murmurations_cleanup_cache');
        }
    }

    /**
     * Convert hours to WordPress schedule name
     */
    private function hours_to_schedule($hours) {
        switch ($hours) {
            case 1:
                return 'hourly';
            case 6:
                return 'six_hours';
            case 12:
                return 'twicedaily';
            case 24:
                return 'daily';
            default:
                // Custom interval - create it
                $interval = $hours * HOUR_IN_SECONDS;
                add_filter('cron_schedules', function($schedules) use ($interval, $hours) {
                    $schedules["every_{$hours}_hours"] = array(
                        'interval' => $interval,
                        'display' => sprintf(__('Every %d hours', 'discourse-murmurations'), $hours),
                    );
                    return $schedules;
                });
                return "every_{$hours}_hours";
        }
    }

    /**
     * Reschedule events when settings change
     */
    public function reschedule_events() {
        // Clear existing schedules
        wp_clear_scheduled_hook('murmurations_update_data');

        // Schedule with new settings
        $this->schedule_events();
    }

    /**
     * Get next scheduled update time
     */
    public function get_next_update_time() {
        $next = wp_next_scheduled('murmurations_update_data');
        return $next ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next) : __('Not scheduled', 'discourse-murmurations');
    }

    /**
     * Get last update time
     */
    public function get_last_update_time() {
        $last_update = get_option('murmurations_last_updated');
        return $last_update ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($last_update)) : __('Never', 'discourse-murmurations');
    }

    /**
     * Get update statistics
     */
    public function get_update_stats() {
        global $wpdb;

        $users_table = $wpdb->prefix . 'murmurations_users';
        $cache_table = $wpdb->prefix . 'murmurations_cache';

        $stats = array(
            'total_users' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $users_table"),
            'geocoded_users' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $users_table WHERE latitude IS NOT NULL AND longitude IS NOT NULL"),
            'cache_entries' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $cache_table"),
            'last_update' => $this->get_last_update_time(),
            'next_update' => $this->get_next_update_time(),
        );

        return $stats;
    }
}