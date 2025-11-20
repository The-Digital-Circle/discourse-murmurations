/**
 * Discourse Murmurations Admin JavaScript
 */

(function($) {
    'use strict';

    $(document).ready(function() {
        initActions();
        initShortcode();
        loadStats();
        pollUpdateStatus();
        // initialize WP color picker for any color fields
        if ($.fn.wpColorPicker) {
            $('.dm-color-field').wpColorPicker();
        }
    });

    var pollInterval = null;
    function pollUpdateStatus() {
        // Start a single polling loop that updates the status box every 3s
        if (pollInterval) return;
        function fetch() {
            $.ajax({
                url: dm_ajax.ajax_url,
                type: 'POST',
                data: { action: 'discourse_murmurations_update_status', nonce: dm_ajax.nonce },
                success: function(resp) {
                    if (!resp || !resp.success) return;
                    renderUpdateStatus(resp.data);
                }
            });
        }
        fetch();
        pollInterval = setInterval(fetch, 3000);
    }

    function renderUpdateStatus(status) {
        if (!status) return;
        var html = '';
        var phase = status.phase || 'idle';
        if (phase === 'idle') {
            html = '<p><em>No active update.</em></p>';
        } else {
            html += '<p><strong>Phase:</strong> ' + (status.phase || '') + '</p>';
            html += '<p><strong>Message:</strong> ' + (status.message || '') + '</p>';
            if (typeof status.processed !== 'undefined') {
                var total = status.total || 0;
                var pct = total ? Math.round((status.processed / total) * 100) : 0;
                html += '<p><strong>Progress:</strong> ' + status.processed + (total ? (' / ' + total + ' (' + pct + '%)') : '') + '</p>';
            }
            if (typeof status.geocoded !== 'undefined') {
                html += '<p><strong>Geocoded:</strong> ' + status.geocoded + '</p>';
            }
            if (typeof status.generated_count !== 'undefined') {
                html += '<p><strong>Generated:</strong> ' + status.generated_count + '</p>';
            }
            // Show per-filter exclusion counters when available
            if (status.exclusions) {
                try {
                    var ex = status.exclusions;
                    html += '<div class="dm-exclusions">';
                    html += '<h4>Filter diagnostics</h4>';
                    html += '<ul>';
                    html += '<li><strong>Total rows examined:</strong> ' + (ex.total_rows || 0) + '</li>';
                    html += '<li><strong>Included:</strong> ' + (ex.included || 0) + '</li>';
                    html += '<li><strong>Excluded — system user:</strong> ' + (ex.excluded_system || 0) + '</li>';
                    html += '<li><strong>Excluded — inactive:</strong> ' + (ex.excluded_inactive || 0) + '</li>';
                    html += '<li><strong>Excluded — missing location:</strong> ' + (ex.excluded_no_location || 0) + '</li>';
                    html += '<li><strong>Excluded — missing badge:</strong> ' + (ex.excluded_missing_badge || 0) + '</li>';
                    html += '<li><strong>Excluded — missing user field:</strong> ' + (ex.excluded_missing_user_field || 0) + '</li>';
                    html += '</ul>';
                    html += '</div>';
                } catch (e) {}
            }
            if (status.started_at) html += '<p><strong>Started:</strong> ' + status.started_at + '</p>';
            if (status.finished_at) html += '<p><strong>Finished:</strong> ' + status.finished_at + '</p>';
        }
        $('#dm-status').html(html);
        // Stop polling if done
        if (status.phase === 'done') {
            clearInterval(pollInterval);
            pollInterval = null;
        }
    }

    /**
     * Initialize tab functionality
     */
    // Tabs removed — all sections are visible on the page.

    /**
     * Initialize action buttons
     */
    function initActions() {
        // Test connection
        $('#test-connection').on('click', function() {
            testConnection();
        });

        // Manual update
        $('#manual-update').on('click', function() {
            manualUpdate();
        });
    }

    /**
     * Shortcode copy helper
     */
    function initShortcode() {
        $('#dm-copy-shortcode').on('click', function() {
            var code = $('#dm-shortcode').text();
            if (!code) return;
            // Try clipboard API first
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(function() {
                    showStatus('success', 'Shortcode copied to clipboard');
                }).catch(function() {
                    fallbackCopy(code);
                });
            } else {
                fallbackCopy(code);
            }

            function fallbackCopy(text) {
                var $temp = $('<textarea>');
                $('body').append($temp);
                $temp.val(text).select();
                try {
                    document.execCommand('copy');
                    showStatus('success', 'Shortcode copied to clipboard');
                } catch (e) {
                    showStatus('error', 'Copy failed — please select and copy the shortcode manually');
                }
                $temp.remove();
            }
        });
    }

    /**
     * Test API connection
     */
    function testConnection() {
        var button = $('#test-connection');
        var originalText = button.text();

        button.prop('disabled', true).html('<span class="dm-loading"></span>Testing...');

        $.ajax({
            url: dm_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'discourse_murmurations_test_connection',
                nonce: dm_ajax.nonce
            },
            success: function(response) {
                showStatus(response.success ? 'success' : 'error', response.message);
                if (response.success && response.data) {
                    showStatus('info', 'Found ' + response.data.length + ' users in API response');
                }
            },
            error: function() {
                showStatus('error', 'AJAX request failed');
            },
            complete: function() {
                button.prop('disabled', false).text(originalText);
            }
        });
    }

    /**
     * Manual data update
     */
    function manualUpdate() {
        var button = $('#manual-update');
        var originalText = button.text();

        button.prop('disabled', true).html('<span class="dm-loading"></span>Updating...');

        $.ajax({
            url: dm_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'discourse_murmurations_manual_update',
                nonce: dm_ajax.nonce
            },
            success: function(response) {
                showStatus(response.success ? 'success' : 'error', response.message);
                if (response.success) {
                    loadStats();
                }
            },
            error: function(xhr, status, error) {
                showStatus('error', 'Update failed: ' + error);
            },
            complete: function() {
                button.prop('disabled', false).text(originalText);
            }
        });
    }

    /**
     * Load and display statistics
     */
    function loadStats() {
        $.ajax({
            url: dm_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'discourse_murmurations_get_stats',
                nonce: dm_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    displayStats(response.data);
                }
            }
        });
    }

    /**
     * Display statistics
     */
    function displayStats(stats) {
        var html = '<h3>Statistics</h3>';
        html += '<div class="dm-stats-grid">';

        html += '<div class="dm-stat-item">';
        html += '<span class="dm-stat-value">' + stats.total_users + '</span>';
        html += '<span class="dm-stat-label">Total Users</span>';
        html += '</div>';

        html += '<div class="dm-stat-item">';
        html += '<span class="dm-stat-value">' + stats.geocoded_users + '</span>';
        html += '<span class="dm-stat-label">Geocoded Users</span>';
        html += '</div>';

        html += '<div class="dm-stat-item">';
        html += '<span class="dm-stat-value">' + stats.cache_entries + '</span>';
        html += '<span class="dm-stat-label">Cache Entries</span>';
        html += '</div>';

        html += '</div>';

        html += '<p><strong>Last Update:</strong> ' + stats.last_update + '</p>';
        html += '<p><strong>Next Update:</strong> ' + stats.next_update + '</p>';

        $('#dm-stats').html(html);
    }

    /**
     * Show status message
     */
    function showStatus(type, message) {
        var cssClass = 'dm-status-' + type;
        var html = '<div class="' + cssClass + '">' + message + '</div>';
        $('#dm-status').html(html);

        // Auto-hide after 5 seconds
        setTimeout(function() {
            $('#dm-status').fadeOut(function() {
                $(this).html('').show();
            });
        }, 5000);
    }

})(jQuery);