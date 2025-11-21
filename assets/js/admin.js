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

        // Initialize dynamic tile provider UI with retries in case localization
        // hasn't been applied yet (race with other admin script registrations).
        var tileInitAttempts = 0;
        function tryInitTileUI() {
            tileInitAttempts++;
            try {
                if (window.dmTileProviders) {
                    console.debug && console.debug('dm-admin: initializing tile UI', window.dmTileProviders);
                    initTileProviderUI(window.dmTileProviders);
                    return;
                }
            } catch (e) {
                console.warn('dm-admin: tile UI init error', e);
            }
            if (tileInitAttempts < 8) {
                setTimeout(tryInitTileUI, 200);
            } else {
                console.debug && console.debug('dm-admin: tile UI init gave up after attempts');
            }
        }
        tryInitTileUI();
    });

    function initTileProviderUI(providers) {
        try {
            console.debug && console.debug('dm-admin: initTileProviderUI', providers);
            // Support both the manual-settings form (select by name) and the theme-page form (id'd elements)
            var $provider = $('select[name="discourse_murmurations_settings[tile_provider]"]');
            if ($provider.length === 0) $provider = $('#dm_tile_provider');
            console.debug && console.debug('dm-admin: provider element', $provider && $provider.length ? $provider : 'not found');

            var $style = $('select[name="discourse_murmurations_settings[tile_style]"]');
            if ($style.length === 0) $style = $('#dm_tile_style');

            var $keyInput = $('input[name="discourse_murmurations_settings[tile_api_key]"]');
            if ($keyInput.length === 0) $keyInput = $('#dm_tile_api_key');

            var $keyRow = null;
            if ($keyInput.length) {
                // prefer table cell parent but fall back to nearest container
                $keyRow = $keyInput.closest('tr');
                if (!$keyRow.length) $keyRow = $keyInput.closest('td');
                if (!$keyRow.length) $keyRow = $keyInput.parent();
            }

            function hideStyleRow() {
                if (!$style || $style.length === 0) return;
                var $tr = $style.closest('tr');
                if ($tr && $tr.length) $tr.hide();
                else $style.hide();
            }
            function showStyleRow() {
                if (!$style || $style.length === 0) return;
                var $tr = $style.closest('tr');
                if ($tr && $tr.length) $tr.show();
                else $style.show();
            }

            function populateStyles(providerKey, selected) {
                var meta = providers[providerKey] || {};
                var styles = meta.styles || {};
                // If no style element exists in the DOM, attempt to insert one next to the provider field
                if ((!$style || $style.length === 0) && Object.keys(styles).length > 0) {
                    // Try to insert as a new table row after provider's row if provider is inside a table
                    var $provRow = $provider.closest('tr');
                    console.debug && console.debug('dm-admin: inserting style select, provRow=', $provRow && $provRow.length ? $provRow : 'none');
                    if ($provRow && $provRow.length) {
                        var name = 'discourse_murmurations_settings[tile_style]';
                        var $newSelect = $('<select>').attr('name', name);
                        var $newTr = $('<tr>').append($('<th>').text('Tile Style')).append($('<td>').append($newSelect));
                        $provRow.after($newTr);
                        $style = $newSelect;
                    } else {
                        // Fallback: insert after provider element
                        var $newSelect = $('<select>').attr('name', 'discourse_murmurations_settings[tile_style]');
                        $provider.after($newSelect);
                        $style = $newSelect;
                    }
                }

                if (!$style || $style.length === 0) {
                    console.debug && console.debug('dm-admin: no style select present and no styles to populate');
                    return;
                }
                $style.empty();
                if (!styles || Object.keys(styles).length === 0) {
                    console.debug && console.debug('dm-admin: provider has no styles, hiding style row');
                    hideStyleRow();
                    return;
                }
                console.debug && console.debug('dm-admin: provider has styles, showing style row', styles);
                showStyleRow();
                Object.keys(styles).forEach(function(k){
                    var label = styles[k] || k;
                    var opt = $('<option>').attr('value', k).text(label);
                    if (k === selected) opt.prop('selected', true);
                    $style.append(opt);
                });
            }

            function updateKeyVisibility(providerKey) {
                var meta = providers[providerKey] || {};
                console.debug && console.debug('dm-admin: updateKeyVisibility for', providerKey, meta);
                if (!$keyRow) return;
                if (!meta.requires_key) {
                    $keyRow.hide();
                } else {
                    $keyRow.show();
                }
            }

            // initial populate using current values
            var currentProvider = $provider.val();
            var currentStyle = $style.val();
            populateStyles(currentProvider, currentStyle);
            updateKeyVisibility(currentProvider);

            $provider.on('change', function(){
                var v = $(this).val();
                populateStyles(v, '');
                updateKeyVisibility(v);
            });
        } catch (e) { console.warn('Tile UI init failed', e); }
    }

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