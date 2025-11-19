/**
 * Discourse Murmurations Admin JavaScript
 */

(function($) {
    'use strict';

    $(document).ready(function() {
        initTabs();
        initActions();
        initShortcode();
        loadStats();
    });

    /**
     * Initialize tab functionality
     */
    function initTabs() {
        $('.dm-tab-button').on('click', function() {
            var tab = $(this).data('tab');

            // Update active tab button
            $('.dm-tab-button').removeClass('active');
            $(this).addClass('active');

            // Show corresponding settings section
            $('#discourse-murmurations-admin form').removeClass().addClass('dm-tab-' + tab);
        });

        // Set default active tab
        $('.dm-tab-button').first().trigger('click');
    }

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