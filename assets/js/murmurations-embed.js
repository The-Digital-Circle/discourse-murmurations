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
            // Configure tile provider from inline config when available
            try {
                var tpl = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
                var attr = '&copy; OpenStreetMap contributors';
                var opts = { maxZoom: 19 };
                if (cfg && cfg.tileProvider) {
                    var tp = cfg.tileProvider;
                    if (tp.template) {
                        tpl = String(tp.template);
                        // substitute simple placeholders
                        try { if (tp.style) tpl = tpl.replace(/\{style\}/g, encodeURIComponent(tp.style)); } catch(e){}
                        // key handling: if provider requires a key but none supplied, fallback or strip
                        try {
                            if (tp.key && String(tp.key).length) {
                                tpl = tpl.replace(/\{key\}/g, encodeURIComponent(tp.key));
                            } else {
                                if (tp.requires_key) {
                                    // provider requires a key but none provided — fall back to OSM and warn
                                    console.warn('dm: tile provider "' + (tp.label || tpl) + '" requires an API key but none is configured; falling back to OpenStreetMap.');
                                    tpl = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
                                    attr = '&copy; OpenStreetMap contributors';
                                } else {
                                    // remove placeholder so Leaflet won't throw
                                    tpl = tpl.replace(/\{key\}/g, '');
                                }
                            }
                        } catch(e){}
                        // handle common retina/@2x placeholders by removing them from the template
                        // and adjusting tileSize/zoomOffset so Leaflet requests correct tiles
                        if (tpl.indexOf('{@2x}') !== -1 || tpl.indexOf('@2x') !== -1) {
                            tpl = tpl.replace('{@2x}', '').replace('@2x', '');
                            // Many providers using @2x expect 512px tiles; adjust zoomOffset so tiles line up
                            opts.tileSize = 512;
                            opts.zoomOffset = -1;
                        }
                    }
                    if (tp.attribution) attr = tp.attribution;
                    // if template uses {s} provide common subdomains
                    if (tpl.indexOf('{s}') !== -1) opts.subdomains = ['a','b','c','d'];
                    // Request tiles using CORS so responses are non-opaque when the provider allows it.
                    // Use the actual page origin for logging; Leaflet/image crossOrigin accepts 'anonymous'
                    try {
                        if (typeof window !== 'undefined' && window.location) {
                            // prefer anonymous CORS request so browser sends Origin/Referer which tile providers use for domain whitelisting
                            if (opts.crossOrigin === undefined) opts.crossOrigin = 'anonymous';
                            // Ensure Referer contains the origin only; this helps providers that whitelist domains
                            if (opts.referrerPolicy === undefined) opts.referrerPolicy = 'origin';
                            console.debug && console.debug('dm: tile CORS', { crossOrigin: opts.crossOrigin, referrerPolicy: opts.referrerPolicy, origin: window.location.origin });
                        }
                    } catch (e) {}
                    // allow provider to supply explicit tile options (e.g., maxZoom, tileSize)
                    try { if (tp.options && typeof tp.options === 'object') { Object.keys(tp.options).forEach(function(k){ opts[k]=tp.options[k]; }); } } catch(e){}
                }
                // Enforce a conservative maximum zoom to avoid requesting missing tiles
                // (e.g., Stamen raster tiles are incomplete above zoom 16).
                try { opts.maxZoom = 16; } catch (e) {}
                L.tileLayer(tpl, Object.assign({ attribution: attr }, opts)).addTo(map);

                // When popups open, set CSS variables on the Leaflet popup wrapper so
                // we can style the outer wrapper and tip based on the configured accent color.
                map.on && map.on('popupopen', function(e){
                    try {
                        var el = e && e.popup && e.popup.getElement ? e.popup.getElement() : null;
                        if (!el) return;
                        var accent = (cfg && cfg.accentColor) ? cfg.accentColor : '#66bb6a';
                        var rgb = _hexToRgb(accent) || { r: 102, g: 187, b: 106 };
                        var top = 'rgba(' + rgb.r + ',' + rgb.g + ',' + rgb.b + ',0.06)';
                        var bottom = 'rgba(' + rgb.r + ',' + rgb.g + ',' + rgb.b + ',0.02)';
                        var border = 'rgba(' + rgb.r + ',' + rgb.g + ',' + rgb.b + ',0.12)';
                        var buttonBg = 'rgba(' + rgb.r + ',' + rgb.g + ',' + rgb.b + ',0.14)';
                        var buttonBorder = accent;
                        // set CSS custom properties on the popup wrapper element
                        try {
                            el.style.setProperty('--dm-popup-top', top);
                            el.style.setProperty('--dm-popup-bottom', bottom);
                            el.style.setProperty('--dm-popup-border', border);
                            el.style.setProperty('--dm-popup-button-bg', buttonBg);
                            el.style.setProperty('--dm-popup-button-border', buttonBorder);
                            el.style.setProperty('--dm-popup-button-color', '#1b1b1b');
                        } catch (e) {}
                    } catch (e) {}
                });
            } catch (e) {
                // fallback to OSM
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
            }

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
                
                // Small client-side sanitizers: escape HTML for text and ensure URLs use http/https
                function escapeHtml(str) {
                    if (str == null) return '';
                    return String(str)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;');
                }
                function safeUrl(u) {
                    if (!u) return '';
                    try {
                        var parsed = new URL(u, window.location.origin);
                        var scheme = parsed.protocol.replace(':','');
                        if (scheme === 'http' || scheme === 'https') return parsed.href;
                    } catch(e) {}
                    return '';
                }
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

                // Marker style from config: 'default' or 'watercolour'
                var markerStyle = (cfg && cfg.markerStyle) ? String(cfg.markerStyle) : 'default';

                // (No-op placeholder kept for compatibility.)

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

                    // Build popup DOM safely (use DOM APIs to avoid XSS from JSON content)
                    var popupEl = document.createElement('div');
                    popupEl.style.maxWidth = '520px';
                    // If using watercolour marker style, give popups a softer, paper-like appearance
                    if (markerStyle === 'watercolour') {
                        try {
                            popupEl.style.background = 'linear-gradient(180deg,#fffdf8 0%,#fbf6ef 100%)';
                            popupEl.style.border = '1px solid rgba(0,0,0,0.06)';
                            popupEl.style.borderRadius = '10px';
                            popupEl.style.padding = '10px';
                            popupEl.style.boxShadow = '0 10px 30px rgba(0,0,0,0.12)';
                            popupEl.style.color = '#222';
                        } catch (e) {}
                    }

                    // Top row: name (bold) and optional location
                    var topRow = document.createElement('div');
                    var title = document.createElement('div');
                    title.style.cssText = 'font-size:16px;font-weight:700;margin-bottom:6px;';
                    title.textContent = displayName || '';
                    topRow.appendChild(title);
                    if (item.location) {
                        var loc = document.createElement('div');
                        loc.textContent = item.location;
                        topRow.appendChild(loc);
                    }

                    // Bio
                    var bioEl = null;
                    if (bio) {
                        bioEl = document.createElement('div');
                        bioEl.className = 'dm-bio';
                        bioEl.style.marginTop = '6px';
                        bioEl.textContent = bio;
                    }

                    // Buttons
                    var buttonsContainer = document.createElement('div');
                    buttonsContainer.style.marginTop = '8px';
                    var accent = (cfg && cfg.accentColor) ? cfg.accentColor : '#66bb6a';
                    var accentDark = _darkenHex(accent, 25);

                    try {
                        var website = safeUrl(item.website || '');
                        var profile = item.profile_url || (item.url || '');
                        var profileUrl = safeUrl(profile ? profile.replace(/\/+$/, '') : '');

                        // helper for soft rgba background when using watercolour style
                        var accentRgba = null;
                        try { var _rgb = _hexToRgb(accent); if (_rgb) accentRgba = 'rgba(' + _rgb.r + ',' + _rgb.g + ',' + _rgb.b + ',0.14)'; } catch(e){}

                        if (profileUrl) {
                            var aProfile = document.createElement('a');
                            aProfile.className = 'dm-profile-btn';
                            aProfile.href = profileUrl;
                            aProfile.target = '_blank';
                            aProfile.rel = 'noopener';
                            aProfile.style.cssText = 'display:inline-block;color:#fff;padding:6px 10px;border-radius:4px;text-decoration:none;font-size:13px;margin-right:8px;';
                            if (markerStyle === 'watercolour' && accentRgba) {
                                aProfile.style.background = accentRgba;
                                aProfile.style.color = '#1b1b1b';
                                aProfile.style.border = '1px solid ' + accent;
                            } else {
                                aProfile.style.background = 'linear-gradient(180deg,' + accent + ' 0%,' + accentDark + ' 100%)';
                            }
                            aProfile.textContent = 'View profile';
                            buttonsContainer.appendChild(aProfile);
                        }

                        if (website) {
                            var aWebsite = document.createElement('a');
                            aWebsite.className = 'dm-website-link';
                            aWebsite.href = website;
                            aWebsite.target = '_blank';
                            aWebsite.rel = 'noopener';
                            aWebsite.style.cssText = 'display:inline-block;padding:6px 10px;border-radius:4px;text-decoration:none;font-size:13px';
                            if (markerStyle === 'watercolour' && accentRgba) {
                                aWebsite.style.background = 'rgba(0,0,0,0.06)';
                                aWebsite.style.color = '#1b1b1b';
                                aWebsite.style.border = '1px solid rgba(0,0,0,0.06)';
                            } else {
                                aWebsite.style.cssText += 'background:#1976d2;color:#fff;';
                            }
                            aWebsite.textContent = 'Website';
                            buttonsContainer.appendChild(aWebsite);
                        }
                    } catch (e) {}

                    // Assemble layout: avatar (if present) + right column with topRow and bio
                    if (item.avatar_url) {
                        var row = document.createElement('div');
                        row.style.cssText = 'display:flex;gap:12px;align-items:center';

                        var img = document.createElement('img');
                        img.style.cssText = 'width:48px;height:48px;object-fit:cover;border-radius:4px;display:block';
                        img.src = safeUrl(item.avatar_url) || (pluginUrl + 'assets/images/marker.svg');
                        img.alt = '';
                        row.appendChild(img);

                        var right = document.createElement('div');
                        right.style.cssText = 'flex:1 1 auto;min-width:0;text-align:left';
                        right.appendChild(topRow);
                        row.appendChild(right);

                        popupEl.appendChild(row);
                        if (bioEl) {
                            // ensure spacing consistent
                            var bioWrap = document.createElement('div');
                            bioWrap.style.cssText = 'margin-top:8px;text-align:left;max-width:460px';
                            bioWrap.appendChild(bioEl.cloneNode(true));
                            popupEl.appendChild(bioWrap);
                        }
                        if (buttonsContainer.children.length) {
                            var btnWrap = document.createElement('div');
                            btnWrap.style.textAlign = 'left';
                            btnWrap.style.marginTop = '8px';
                            btnWrap.appendChild(buttonsContainer);
                            popupEl.appendChild(btnWrap);
                        }
                    } else {
                        // No avatar: simple vertical layout
                        popupEl.appendChild(topRow);
                        if (bioEl) popupEl.appendChild(bioEl);
                        if (buttonsContainer.children.length) popupEl.appendChild(buttonsContainer);
                    }

                    var markerIcon = dmIconFallback;
                    var markerStyle = (cfg && cfg.markerStyle) ? String(cfg.markerStyle) : 'default';
                    try {
                        if (item.avatar_url) {
                            var uid = 'dm' + Math.random().toString(36).substr(2,6);
                            var avatar = safeUrl(item.avatar_url) || '';
                            try {
                                // Build SVG via DOM APIs and serialize to string to avoid string concat injection
                                var svgNS = 'http://www.w3.org/2000/svg';
                                var svgEl = document.createElementNS(svgNS, 'svg');
                                svgEl.setAttribute('viewBox', '0 0 72 96');
                                svgEl.setAttribute('width', '48');
                                svgEl.setAttribute('height', '64');

                                var defs = document.createElementNS(svgNS, 'defs');

                                var grad = document.createElementNS(svgNS, 'linearGradient');
                                grad.setAttribute('id', 'g' + uid);
                                grad.setAttribute('x1', '0'); grad.setAttribute('x2', '0'); grad.setAttribute('y1', '0'); grad.setAttribute('y2', '1');
                                var stop1 = document.createElementNS(svgNS, 'stop'); stop1.setAttribute('offset', '0%'); stop1.setAttribute('stop-color', accent);
                                var stop2 = document.createElementNS(svgNS, 'stop'); stop2.setAttribute('offset', '100%'); stop2.setAttribute('stop-color', accentDark);
                                grad.appendChild(stop1); grad.appendChild(stop2);

                                var clip = document.createElementNS(svgNS, 'clipPath'); clip.setAttribute('id', 'cp' + uid);
                                var clipCircle = document.createElementNS(svgNS, 'circle'); clipCircle.setAttribute('cx', '36'); clipCircle.setAttribute('cy', '26'); clipCircle.setAttribute('r', '17');
                                clip.appendChild(clipCircle);

                                defs.appendChild(grad); defs.appendChild(clip);
                                svgEl.appendChild(defs);

                                if (markerStyle === 'watercolour') {
                                    // Softer watercolour-like blob shape
                                    var path = document.createElementNS(svgNS, 'path');
                                    path.setAttribute('d', 'M36 2c-9 0-18 6-22 13-4 7-2 16 2 24 4 8 14 20 20 26 6-6 16-18 20-26 4-8 6-17 2-24-4-7-13-13-22-13z');
                                    path.setAttribute('fill', 'url(#g' + uid + ')');
                                    path.setAttribute('opacity', '0.95');
                                    svgEl.appendChild(path);
                                    // subtle paper edge
                                    var edge = document.createElementNS(svgNS, 'path');
                                    edge.setAttribute('d', 'M36 2c-9 0-18 6-22 13-4 7-2 16 2 24 4 8 14 20 20 26 6-6 16-18 20-26 4-8 6-17 2-24-4-7-13-13-22-13z');
                                    edge.setAttribute('fill', 'none');
                                    edge.setAttribute('stroke', 'rgba(255,255,255,0.85)');
                                    edge.setAttribute('stroke-width', '2');
                                    edge.setAttribute('stroke-linejoin', 'round');
                                    svgEl.appendChild(edge);
                                } else {
                                    var path = document.createElementNS(svgNS, 'path');
                                    path.setAttribute('d', 'M36 0C22 0 10 12 10 26c0 18 22 46 26 52 4-6 26-34 26-52C62 12 50 0 36 0z');
                                    path.setAttribute('fill', 'url(#g' + uid + ')');
                                    svgEl.appendChild(path);
                                }

                                var imgEl = document.createElementNS(svgNS, 'image');
                                if (avatar) {
                                    imgEl.setAttributeNS(null, 'href', avatar);
                                } else {
                                    imgEl.setAttributeNS(null, 'href', pluginUrl + 'assets/images/marker.svg');
                                }
                                imgEl.setAttribute('x', '18'); imgEl.setAttribute('y', '8'); imgEl.setAttribute('width', '36'); imgEl.setAttribute('height', '36');
                                imgEl.setAttribute('preserveAspectRatio', 'xMidYMid slice');
                                imgEl.setAttribute('clip-path', 'url(#cp' + uid + ')');
                                svgEl.appendChild(imgEl);

                                if (markerStyle === 'watercolour') {
                                    // soft white halo
                                    var halo = document.createElementNS(svgNS, 'ellipse');
                                    halo.setAttribute('cx', '36'); halo.setAttribute('cy', '26'); halo.setAttribute('rx', '18'); halo.setAttribute('ry', '18');
                                    halo.setAttribute('fill', 'none'); halo.setAttribute('stroke', 'rgba(255,255,255,0.9)'); halo.setAttribute('stroke-width', '2');
                                    svgEl.appendChild(halo);
                                } else {
                                    var circ = document.createElementNS(svgNS, 'circle');
                                    circ.setAttribute('cx', '36'); circ.setAttribute('cy', '26'); circ.setAttribute('r', '18');
                                    circ.setAttribute('fill', 'none'); circ.setAttribute('stroke', 'rgba(255,255,255,0.95)'); circ.setAttribute('stroke-width', '2');
                                    svgEl.appendChild(circ);
                                }

                                var svgHtml = (new XMLSerializer()).serializeToString(svgEl);
                                markerIcon = L.divIcon({ className: 'dm-div-icon', html: svgHtml, iconSize: [48,64], iconAnchor: [24,56], popupAnchor: [0,-60] });
                            } catch (e) {
                                // fallback to simple icon
                                markerIcon = dmIconFallback;
                            }
                        }
                    } catch(e){}

                    var key = lat.toFixed(8) + ',' + lon.toFixed(8);
                    var marker = L.marker([lat, lon], {icon: markerIcon}).addTo(map);
                    try {
                        // Bind popup without a close button; users can click outside to dismiss.
                        // Add a className so we can style the Leaflet popup wrapper/tip
                        // for different marker styles (e.g., watercolour).
                        var popupClass = 'dm-popup';
                        try { if (markerStyle === 'watercolour') popupClass += ' dm-popup--watercolour'; } catch(e){}
                        marker.bindPopup(popupEl, { closeButton: false, className: popupClass });
                    } catch (e) {
                        // fallback to empty string without close button
                        try { marker.bindPopup('', { closeButton: false }); } catch (e) {}
                    }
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
                            var clusterStyleMode = (cfg && cfg.markerStyle) ? String(cfg.markerStyle) : 'default';
                            var ci = null;
                            if (clusterStyleMode === 'watercolour') {
                                // Watercolour-style cluster: softer, slightly irregular badge
                                var wcStyle = 'display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:50%;background:radial-gradient(circle at 30% 30%,' + clusterAccent + ' 0%,' + clusterDark + ' 70%);color:#fff;font-weight:700;font-size:13px;box-shadow:0 6px 18px rgba(0,0,0,0.25);line-height:1;border:3px solid rgba(255,255,255,0.9);transform:translateY(-2px);';
                                ci = L.divIcon({ className: 'dm-cluster-icon dm-cluster-watercolour', html: '<div class="dm-cluster-count" style="' + wcStyle + '">' + members.length + '</div>', iconSize: [48,48], iconAnchor: [24,24] });
                            } else {
                                var badgeStyle = 'display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:linear-gradient(180deg,' + clusterAccent + ' 0%,' + clusterDark + ' 100%);color:#fff;font-weight:700;font-size:13px;box-shadow:0 1px 3px rgba(0,0,0,0.4);line-height:1;';
                                ci = L.divIcon({ className: 'dm-cluster-icon', html: '<div class="dm-cluster-count" style="' + badgeStyle + '">' + members.length + '</div>', iconSize: [40,40], iconAnchor: [20,20] });
                            }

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
