(function(){
    // Global config array will be populated by inline PHP using wp_add_inline_script
    function initOne(cfg){
        console.debug && console.debug('dm: initOne', cfg);
        var id = cfg.id;
        var src = cfg.src;
        var zoom = cfg.zoom || 2;
        var pluginUrl = cfg.pluginUrl || '';
        var container = document.getElementById(id);
        if (!container) return;

        function onReady(){
            if (typeof L === 'undefined') { return setTimeout(onReady, 100); }
            var map = L.map(id).setView([20,0], zoom);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap contributors' }).addTo(map);

            // Snap to integer pixels
            (function(){
                var adjustTimer = null;
                function adjustMapSize() {
                    // Avoid forcing inline pixel widths/heights on the map container.
                    // Setting container.style.width to the computed pixel width freezes
                    // the element at that pixel size and prevents responsive layouts
                    // (this caused maps to render at a small fixed width like 645px).
                    // Instead, only trigger Leaflet's invalidateSize when the computed
                    // size changes enough so the map can reflow and tile layers can
                    // repaint at the correct resolution.
                    var rect = container.getBoundingClientRect();
                    var w = Math.round(rect.width);
                    var h = Math.round(rect.height);
                    var changed = false;
                    if (Math.abs(container.clientWidth - w) >= 2 || Math.abs(container.clientHeight - h) >= 2) {
                        changed = true;
                    }
                    if (changed && typeof map.invalidateSize === 'function') {
                        // debounce slightly so rapid resizes don't thrash
                        setTimeout(function(){ map.invalidateSize(); }, 60);
                    }
                    return changed;
                }
                // Run once to ensure Leaflet sizes itself to the computed layout.
                adjustMapSize();
                window.addEventListener('resize', function(){ if (adjustTimer) clearTimeout(adjustTimer); adjustTimer = setTimeout(adjustMapSize, 120); });
            })();

            console.debug && console.debug('dm: fetching', src);
            fetch(src, {credentials: 'same-origin'}).then(function(r){
                console.debug && console.debug('dm: fetch status', r.status);
                return r.json();
            }).then(function(data){
                console.debug && console.debug('dm: fetched data', data && (data.data || data).length);
                var items = data.data || data;
                var bounds = [];
                var dmIconFallback = L.icon({
                    iconUrl: pluginUrl + 'assets/images/marker.svg',
                    iconSize: [36, 48],
                    iconAnchor: [18, 56],
                    popupAnchor: [0, -48],
                    className: 'dm-marker-icon'
                });

                var markersData = [];
                var sameGroups = {};

                // small color helpers: convert hex -> rgb and darken a hex color by percent
                function _hexToRgb(hex){
                    if (!hex) return null;
                    hex = hex.replace('#','');
                    if (hex.length === 3) hex = hex.split('').map(function(h){return h+h;}).join('');
                    var bigint = parseInt(hex,16);
                    return { r: (bigint >> 16) & 255, g: (bigint >> 8) & 255, b: bigint & 255 };
                }
                function _darkenHex(hex, percent){
                    var c = _hexToRgb(hex);
                    if (!c) return hex;
                    var p = Math.max(Math.min(percent,100),0)/100;
                    var r = Math.round(c.r * (1 - p));
                    var g = Math.round(c.g * (1 - p));
                    var b = Math.round(c.b * (1 - p));
                    return '#' + ((1 << 24) + (r << 16) + (g << 8) + b).toString(16).slice(1);
                }

                items.forEach(function(item){
                    var geo = item.geolocation;
                    if (!geo || geo.lat == null || geo.lon == null) return;
                    var lat = parseFloat(geo.lat), lon = parseFloat(geo.lon);
                    var displayName = item.name || item.username || '';
                    var bio = item.bio || item.description || item.about || item.user_bio || '';

                    // Split popup into top (name + location) and bottom (bio + buttons) so we can align
                    // the bio and buttons to the bottom of the right-hand column next to the photo.
                    var topHtml = '<div style="font-size:16px;font-weight:700;margin-bottom:6px;">' + displayName + '</div>' + (item.location ? (item.location + '<br/>') : '');
                    var bottomHtml = bio ? ('<div class="dm-bio" style="margin-top:6px;">' + bio + '</div>') : '';

                    if (item.avatar_url) {
                        // Layout: top row = avatar (left) and name/location (right).
                        // Below that the bio spans the full width and the buttons sit under the bio,
                        // left-aligned so they line up with the avatar.
                        popupHtml = '<div style="max-width:520px">'
                                  + '<div style="display:flex;gap:12px;align-items:center">'
                                      + '<img src="' + item.avatar_url + '" style="width:48px;height:48px;object-fit:cover;border-radius:4px;display:block" />'
                                      + '<div style="flex:1 1 auto;min-width:0;text-align:left">' + topHtml + '</div>'
                                  + '</div>'
                                  + (bottomHtml ? ('<div style="margin-top:8px;text-align:left;max-width:460px">' + bottomHtml + '</div>') : '')
                                  + '</div>';
                    } else {
                        popupHtml = topHtml + bottomHtml;
                    }

                        // resolve accent color from shortcode-config (cfg.accentColor)
                        var accent = (cfg && cfg.accentColor) ? cfg.accentColor : '#66bb6a';
                        var accentDark = _darkenHex(accent, 25);

                        try {
                            var website = item.website || '';
                            var buttonsHtml = '';
                            // Profile first so its position is stable; website appears when available.
                            var profile = item.profile_url || (item.url || '');
                            if (profile) {
                                var profileUrl = profile.replace(/\/+$/, '');
                                buttonsHtml += '<a class="dm-profile-btn" href="'+profileUrl+'" target="_blank" rel="noopener" style="display:inline-block;color:#fff;padding:6px 10px;border-radius:4px;text-decoration:none;font-size:13px;background:linear-gradient(180deg,'+accent+' 0%,'+accentDark+' 100%);margin-right:8px">View profile</a>';
                            }
                            if (website) {
                                if (!/^https?:\/\//i.test(website)) { website = 'http://' + website; }
                                buttonsHtml += '<a class="dm-website-link" href="'+website+'" target="_blank" rel="noopener" style="display:inline-block;background:#1976d2;color:#fff;padding:6px 10px;border-radius:4px;text-decoration:none;font-size:13px">Website</a>';
                            }

                            // If we used the avatar-layout, append the buttons into the bottomHtml container so they
                            // sit beneath the bio and aligned with the photo bottom. Otherwise, append to popupHtml.
                            if (item.avatar_url) {
                                if (buttonsHtml) {
                                    popupHtml = '<div style="max-width:520px">'
                                              + '<div style="display:flex;gap:12px;align-items:center">'
                                                  + '<img src="' + item.avatar_url + '" style="width:48px;height:48px;object-fit:cover;border-radius:4px;display:block" />'
                                                  + '<div style="flex:1 1 auto;min-width:0;text-align:left">' + topHtml + '</div>'
                                              + '</div>'
                                              + (bottomHtml ? ('<div style="margin-top:8px;text-align:left;max-width:460px">' + bottomHtml + '</div>') : '')
                                              + '<div style="margin-top:8px;text-align:left">' + buttonsHtml + '</div>'
                                              + '</div>';
                                }
                            } else {
                                if (buttonsHtml) popupHtml += '<div style="margin-top:8px">' + buttonsHtml + '</div>';
                            }
                        } catch(e){}

                    var markerIcon = dmIconFallback;
                    try {
                        if (item.avatar_url) {
                            var uid = 'dm' + Math.random().toString(36).substr(2,6);
                            var avatar = item.avatar_url;
                            var svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 72 96" width="48" height="64">'
                                + '<defs>'
                                + '<linearGradient id="g' + uid + '" x1="0" x2="0" y1="0" y2="1">'
                                + '<stop offset="0%" stop-color="' + accent + '"/>'
                                + '<stop offset="100%" stop-color="' + accentDark + '"/>'
                                + '</linearGradient>'
                                + '<clipPath id="cp' + uid + '"><circle cx="36" cy="26" r="17"/></clipPath>'
                                + '</defs>'
                                + '<path d="M36 0C22 0 10 12 10 26c0 18 22 46 26 52 4-6 26-34 26-52C62 12 50 0 36 0z" fill="url(#g' + uid + ')"/>'
                                + '<image href="' + avatar + '" x="18" y="8" width="36" height="36" preserveAspectRatio="xMidYMid slice" clip-path="url(#cp' + uid + ')"/>'
                                + '<circle cx="36" cy="26" r="18" fill="none" stroke="rgba(255,255,255,0.95)" stroke-width="2"/>'
                                + '</svg>';

                            markerIcon = L.divIcon({ className: 'dm-div-icon', html: svg, iconSize: [48,64], iconAnchor: [24,56], popupAnchor: [0,-60] });
                        }
                    } catch(e){}

                    var key = lat.toFixed(8) + ',' + lon.toFixed(8);
                    var marker = L.marker([lat, lon], {icon: markerIcon}).addTo(map);
                    marker.bindPopup(popupHtml);
                    var idxRef = markersData.length;
                    markersData.push({ marker: marker, lat: lat, lon: lon, key: key, _revealed: false, _inCluster: false });
                    if (!sameGroups[key]) sameGroups[key] = [];
                    sameGroups[key].push(idxRef);
                    bounds.push([lat, lon]);
                });

                function positionMarkers() {
                    try {
                        Object.keys(sameGroups).forEach(function(gkey){
                            var idxs = sameGroups[gkey];
                            if (!idxs || idxs.length === 0) return;
                            if (idxs.length === 1) { var md = markersData[idxs[0]]; md.marker.setLatLng([md.lat, md.lon]); return; }
                            var n = idxs.length; var radius = 18;
                            for (var i = 0; i < n; i++) {
                                var md = markersData[idxs[i]]; var orig = L.latLng(md.lat, md.lon); var p = map.latLngToLayerPoint(orig);
                                var angle = (i * (2 * Math.PI / n)); var dx = Math.cos(angle) * radius; var dy = Math.sin(angle) * radius;
                                var newPoint = L.point(p.x + dx, p.y + dy); var newLatLng = map.layerPointToLatLng(newPoint); md.marker.setLatLng(newLatLng);
                            }
                        });
                    } catch (e) {}
                }

                var clusterMarkers = [];
                var clusterSuppressUntil = 0;
                // When set, suppress the "decluster to individual markers" branch
                // for a short period so clicking a cluster that triggers a zoom
                // does not momentarily show all members before reclustering.
                var suppressDeclusterModeUntil = 0;
                function clearClusters(){
                    try {
                        clusterMarkers.forEach(function(cm){
                            try {
                                // clear inCluster flag on members
                                if (cm && cm._dm_members && Array.isArray(cm._dm_members)) {
                                    cm._dm_members.forEach(function(m){ try{ m._inCluster = false; }catch(e){} });
                                }
                            } catch(e) {}
                            try{ cm.remove(); }catch(e){}
                        });
                    } catch(e) {}
                    clusterMarkers = [];
                }

                // When a cluster is expanded we mark its member entries with _revealed = true
                // so subsequent clustering passes ignore them until the user navigates away.
                function unRevealAll() {
                    try {
                        markersData.forEach(function(md){ if (md) { md._revealed = false; } });
                        // remove any visible cluster markers too (they will be rebuilt)
                        clearClusters();
                    } catch (e) {}
                }

                function clusterNearbyMarkers(){
                    // Respect temporary suppression window to avoid reclustering immediately after expand
                    try { if (Date.now() < clusterSuppressUntil) return; } catch (e) {}
                    try {
                        // If zoom is high enough, disable clustering (decluster on zoom)
                        var declusterZoom = (cfg.declusterZoom || cfg.maxClusterZoom || 0);
                        var currentZoom = map.getZoom ? map.getZoom() : null;
                        if (declusterZoom && currentZoom !== null && currentZoom >= declusterZoom) {
                            // If we are temporarily suppressing the decluster behavior (e.g. because
                            // the user clicked a cluster and we're animating the zoom), skip the
                            // special "show all individual markers" branch and fall through to
                            // normal clustering so the UI doesn't flash individual markers.
                            if (Date.now() < suppressDeclusterModeUntil) {
                                // fall through to normal clustering
                            } else {
                                // ensure all markers are visible (remove cluster markers and add member markers)
                                clearClusters();
                                markersData.forEach(function(md){ if (md) { md._revealed = false; try{ md.marker.addTo(map); }catch(e){} } });
                                positionMarkers();
                                return;
                            }
                        }

                        clearClusters();
                        var pixelThreshold = (cfg.clusterThreshold || 8);

                        // Ensure markers that are not revealed or in a cluster are present on the map
                        // (they may have been removed previously when clustered). This guarantees
                        // non-clustered markers are visible and counted when computing clusters.
                        markersData.forEach(function(md){
                            try {
                                if (!md) return;
                                if (md._revealed) return;
                                if (md._inCluster) return;
                                // restore canonical position
                                try { md.marker.setLatLng([md.lat, md.lon]); } catch(e) {}
                                if (!md.marker._map) {
                                    md.marker.addTo(map);
                                    console.debug && console.debug('dm: re-added marker', md.key);
                                }
                            } catch(e) {}
                        });

                        // Consider only markers that are not currently revealed (expanded) for clustering
                        var visibleIdxs = markersData.map(function(md, idx){ return (md && !md._revealed) ? idx : null; }).filter(function(v){ return v !== null; });
                        if (visibleIdxs.length < 2) return;
                        var pts = visibleIdxs.map(function(idx){ var md = markersData[idx]; return map.latLngToLayerPoint(L.latLng(md.lat, md.lon)); });
                        var clustered = new Array(visibleIdxs.length).fill(false); var clusters = [];
                        for (var i = 0; i < pts.length; i++) { if (clustered[i]) continue; var cluster = [visibleIdxs[i]]; clustered[i] = true; for (var j = i+1; j < pts.length; j++) { if (clustered[j]) continue; var d = pts[i].distanceTo(pts[j]); if (d <= pixelThreshold) { cluster.push(visibleIdxs[j]); clustered[j] = true; } } if (cluster.length > 1) clusters.push(cluster); }
                        clusters.forEach(function(cluster){
                            var members = cluster.map(function(idx){ return markersData[idx]; });
                            var sumX=0,sumY=0; members.forEach(function(m){ var p = map.latLngToLayerPoint(L.latLng(m.lat,m.lon)); sumX+=p.x; sumY+=p.y; });
                            var cx=sumX/members.length, cy=sumY/members.length;
                            var centLatLng = map.layerPointToLatLng(L.point(cx,cy));
                            // Use a simple HTML payload. Add conservative inline styles so the badge renders
                            // even if theme CSS overrides the plugin stylesheet.
                            // Match the marker green gradient used elsewhere for consistent styling
                            var clusterAccent = (cfg && cfg.accentColor) ? cfg.accentColor : '#66bb6a';
                            var clusterDark = _darkenHex(clusterAccent,25);
                            var badgeStyle = 'display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:linear-gradient(180deg,' + clusterAccent + ' 0%,' + clusterDark + ' 100%);color:#fff;font-weight:700;font-size:13px;box-shadow:0 1px 3px rgba(0,0,0,0.4);line-height:1;';
                            var ci = L.divIcon({ className: 'dm-cluster-icon', html: '<div class="dm-cluster-count" style="' + badgeStyle + '">' + members.length + '</div>', iconSize: [40,40], iconAnchor: [20,20] });

                            var clusterMarker = L.marker(centLatLng,{icon:ci}).addTo(map);
                            clusterMarker._dm_members = members;
                            clusterMarkers.push(clusterMarker);

                            // Remove member markers from the map so only the cluster marker is visible and mark them inCluster
                            members.forEach(function(m){ try{ m._inCluster = true; m.marker.remove(); }catch(e){} });

                            // When a cluster is clicked, only zoom to / fit its bounds. Do not
                            // reveal individual members — the zoom itself is sufficient and
                            // reclustering on zoomend will redraw clusters appropriately.
                            clusterMarker.on('click', function(){
                                console.debug && console.debug('dm: cluster clicked, members=', this._dm_members.length);
                                var memberLatLngs = this._dm_members.map(function(m){ return [m.lat,m.lon]; });
                                var b = L.latLngBounds(memberLatLngs);
                                if (b.isValid() && b.getNorthEast().equals(b.getSouthWest())) {
                                    map.setView(b.getCenter(), Math.min(map.getZoom()+2, map.getMaxZoom()||18));
                                } else if (b.isValid()) {
                                    map.fitBounds(b.pad(0.5));
                                }
                                // Suppress reclustering for a short window while the map zooms
                                // as a result of this click so we don't momentarily expand
                                // the cluster. We do NOT reveal members here; reclustering
                                // will resume afterwards.
                                try {
                                    // Temporarily suppress reclustering and the special decluster
                                    // branch until the map finishes animating. Use map.once('zoomend')
                                    // / map.once('moveend') to clear suppression precisely when
                                    // the interaction is complete instead of relying on timers.
                                    clusterSuppressUntil = Date.now() + 10000;
                                    suppressDeclusterModeUntil = Date.now() + 10000;
                                    var clearSuppression = function(){
                                        try { clusterSuppressUntil = 0; suppressDeclusterModeUntil = 0; } catch(e) {}
                                        try { setTimeout(function(){ clusterNearbyMarkers(); }, 50); } catch(e) {}
                                    };
                                    try { map.once('zoomend', clearSuppression); } catch(e) {}
                                    try { map.once('moveend', clearSuppression); } catch(e) {}
                                } catch(e) {}
                            });
                        });
                    } catch(e) {}
                }

                clusterNearbyMarkers();
                var clusterTimer = null;
                map.on('moveend zoomend', function(){ if (clusterTimer) clearTimeout(clusterTimer); clusterTimer = setTimeout(clusterNearbyMarkers, 250); });

                positionMarkers();
                map.on('zoomend moveend resize', function(){ positionMarkers(); });
                if (bounds.length) { map.fitBounds(bounds, {maxZoom:12}); setTimeout(function(){ if (typeof map.invalidateSize === 'function') map.invalidateSize(); }, 60); }

            }).catch(function(err){ console.error('Failed to load Murmurations JSON', err); });
        }
        onReady();
    }

    // Process any configs pushed by PHP
    function runAll() {
        try {
            var cfgs = window.dmMurmConfigs || [];
            for (var i = 0; i < cfgs.length; i++) { try { initOne(cfgs[i]); } catch(e) {} }
        } catch(e) {}
    }

    // If configs are added later, observe and run
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
        setTimeout(runAll, 10);
    } else {
        document.addEventListener('DOMContentLoaded', runAll);
    }
})();
