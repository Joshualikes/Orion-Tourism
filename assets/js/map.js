'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var config = window.__ORION_MAP_CONFIG__ || {};
    var center = config.center || { lat: 14.8187, lng: 120.5603 };
    var zoom = Number(config.zoom || 12.3);

    var mapCanvas = document.getElementById('map-canvas');
    if (!mapCanvas || !window.L) {
        console.error('Leaflet not loaded or #map-canvas missing.');
        return;
    }

    // Lock map to the "world" when zooming out.
    var worldBounds = L.latLngBounds(L.latLng(-85, -180), L.latLng(85, 180));

    var map = L.map('map-canvas', {
        zoomControl: true,
        scrollWheelZoom: true,
        zoomSnap: 0.25,
        zoomDelta: 0.5,
        minZoom: 2,
        maxBounds: worldBounds,
        maxBoundsViscosity: 1.0,
        worldCopyJump: true
    }).setView([center.lat, center.lng], zoom);

    // Base layers
    var osmLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        maxNativeZoom: 19,
        minZoom: 2,
        noWrap: true,
        attribution: '&copy; OpenStreetMap contributors'
    });

    // Satellite layer sometimes has limited zoom coverage; clamp to avoid "Map data not yet available".
    var esriLayer = L.tileLayer(
        'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
        {
            maxZoom: 19,
            maxNativeZoom: 17,
            minZoom: 2,
            noWrap: true,
            attribution: 'Tiles &copy; Esri'
        }
    );

    osmLayer.addTo(map);

    // Leaflet can render a blank map if the container size is computed after init.
    window.setTimeout(function () { map.invalidateSize(true); }, 60);
    window.addEventListener('resize', function () { map.invalidateSize(false); });

    var searchInput = document.getElementById('placeSearch');
    var placeList = document.getElementById('placeList');
    var filterButtons = document.querySelectorAll('.filter-btn');
    var nearbyBtn = document.getElementById('nearbyBtn');
    var toggle3dBtn = document.getElementById('toggle3dBtn');
    var geoStatus = document.getElementById('geoStatus');

    var allPlaces = [];
    var markers = [];
    var activeCategory = 'all';
    var searchText = '';
    var userCoords = null;
    var nearbyOnly = false;
    var satelliteMode = false;

    var maxZoomOSM = 19;
    var maxZoomSatellite = 17;

    function enforceZoomLimits() {
        var limit = satelliteMode ? maxZoomSatellite : maxZoomOSM;
        map.setMaxZoom(limit);
        if (map.getZoom() > limit) {
            map.setZoom(limit);
        }
    }

    map.on('zoomend', enforceZoomLimits);
    enforceZoomLimits();

    function escapeHtml(text) {
        return String(text || '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#39;');
    }

    function distanceKm(aLat, aLng, bLat, bLng) {
        var R = 6371;
        var dLat = (bLat - aLat) * (Math.PI / 180);
        var dLng = (bLng - aLng) * (Math.PI / 180);
        var p1 = Math.sin(dLat / 2) * Math.sin(dLat / 2);
        var p2 = Math.cos(aLat * (Math.PI / 180)) * Math.cos(bLat * (Math.PI / 180)) *
            Math.sin(dLng / 2) * Math.sin(dLng / 2);
        var c = 2 * Math.atan2(Math.sqrt(p1 + p2), Math.sqrt(1 - (p1 + p2)));
        return R * c;
    }

    function clearMarkers() {
        markers.forEach(function (entry) {
            map.removeLayer(entry);
        });
        markers = [];
    }

    function submitReviewFromForm(form) {
        var fd = new FormData(form);
        var pid = form.getAttribute('data-place-id') || '';
        if (pid && !fd.get('place_id')) {
            fd.append('place_id', pid);
        }

        fetch('map.php?api=reviews', { method: 'POST', body: fd })
            .then(function (res) {
                return res.text().then(function (text) {
                    var data;
                    try {
                        data = text ? JSON.parse(text) : {};
                    } catch (e) {
                        throw new Error('Server did not return JSON. Check PHP errors.');
                    }
                    if (!res.ok) {
                        throw new Error((data && data.message) || ('HTTP ' + res.status));
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to submit review.');
                alert('Review submitted.');
                fetchPlaces();
            })
            .catch(function (err) {
                alert(err.message || 'Unable to submit review.');
            });
    }

    function buildPopupElement(place) {
        var ratingText = place.review_count > 0
            ? (place.avg_rating + ' / 5 (' + place.review_count + ')')
            : 'No reviews yet';

        var wrap = document.createElement('div');
        wrap.className = 'map-popup';

        if (place.image) {
            var img = document.createElement('img');
            img.src = String(place.image);
            img.alt = String(place.name || '');
            wrap.appendChild(img);
        }

        var h3 = document.createElement('h3');
        h3.textContent = String(place.name || '');
        wrap.appendChild(h3);

        var meta = document.createElement('p');
        meta.className = 'meta';
        meta.textContent = String(place.category || '') + ' · Rating: ' + ratingText;
        wrap.appendChild(meta);

        var desc = document.createElement('p');
        desc.textContent = String(place.description || '');
        wrap.appendChild(desc);

        var form = document.createElement('form');
        form.className = 'review-form';
        form.setAttribute('data-place-id', String(place.id));
        form.setAttribute('action', '#');
        form.setAttribute('method', 'post');

        var hid = document.createElement('input');
        hid.type = 'hidden';
        hid.name = 'place_id';
        hid.value = String(place.id);
        form.appendChild(hid);

        var nameIn = document.createElement('input');
        nameIn.type = 'text';
        nameIn.name = 'reviewer_name';
        nameIn.placeholder = 'Your name';
        form.appendChild(nameIn);

        var sel = document.createElement('select');
        sel.name = 'rating';
        sel.required = true;
        var opt0 = document.createElement('option');
        opt0.value = '';
        opt0.textContent = 'Rate';
        sel.appendChild(opt0);
        [5, 4, 3, 2, 1].forEach(function (n) {
            var o = document.createElement('option');
            o.value = String(n);
            o.textContent = String(n);
            sel.appendChild(o);
        });
        form.appendChild(sel);

        var ta = document.createElement('textarea');
        ta.name = 'review_text';
        ta.placeholder = 'Write a short review...';
        form.appendChild(ta);

        var btn = document.createElement('button');
        btn.type = 'submit';
        btn.textContent = 'Submit Review';
        form.appendChild(btn);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitReviewFromForm(form);
        });

        wrap.appendChild(form);
        return wrap;
    }

    function filteredPlaces() {
        return allPlaces.filter(function (place) {
            var categoryOk = activeCategory === 'all' || place.category === activeCategory;
            var query = searchText.trim().toLowerCase();
            var textOk = !query ||
                (place.name || '').toLowerCase().includes(query) ||
                (place.description || '').toLowerCase().includes(query);
            var nearbyOk = true;
            if (nearbyOnly && userCoords) {
                var km = distanceKm(userCoords.lat, userCoords.lng, place.latitude, place.longitude);
                nearbyOk = km <= 5;
            }
            return categoryOk && textOk && nearbyOk;
        });
    }

    function renderList(places) {
        if (!placeList) return;
        placeList.innerHTML = '';
        if (!places.length) {
            placeList.innerHTML = '<div class="place-list-empty">No places found.</div>';
            return;
        }
        places.forEach(function (place) {
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'place-item';
            item.innerHTML = '<strong>' + escapeHtml(place.name) + '</strong><span>' + escapeHtml(place.category) + '</span>';
            item.addEventListener('click', function () {
                map.flyTo([place.latitude, place.longitude], Math.max(map.getZoom(), 15), { animate: true, duration: 0.75 });
            });
            placeList.appendChild(item);
        });
    }

    function renderMarkers(places) {
        clearMarkers();
        places.forEach(function (place) {
            var icon = L.divIcon({
                className: '',
                html: '<div class="place-marker" aria-hidden="true"></div>',
                iconSize: [18, 18],
                iconAnchor: [9, 9]
            });

            var marker = L.marker([place.latitude, place.longitude], {
                icon: icon,
                title: String(place.name || '')
            }).addTo(map);

            marker.on('click', function () {
                var content = buildPopupElement(place);
                marker.bindPopup(content, { maxWidth: 340, closeButton: true }).openPopup();
            });

            markers.push(marker);
        });
    }

    function refreshUI() {
        var places = filteredPlaces();
        renderList(places);
        renderMarkers(places);
    }

    function fetchPlaces() {
        fetch('map.php?api=places')
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to load places.');
                allPlaces = data.places || [];
                refreshUI();
            })
            .catch(function (err) {
                if (placeList) {
                    placeList.innerHTML = '<div class="place-list-empty">' + escapeHtml(err.message) + '</div>';
                }
            });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            searchText = searchInput.value || '';
            refreshUI();
        });
    }

    filterButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            filterButtons.forEach(function (b) { b.classList.remove('active'); });
            button.classList.add('active');
            activeCategory = button.getAttribute('data-category') || 'all';
            refreshUI();
        });
    });

    if (nearbyBtn) {
        nearbyBtn.addEventListener('click', function () {
            if (!navigator.geolocation) {
                if (geoStatus) geoStatus.textContent = 'Geolocation not supported.';
                return;
            }
            if (geoStatus) geoStatus.textContent = 'Detecting your location...';
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    userCoords = { lat: pos.coords.latitude, lng: pos.coords.longitude };
                    nearbyOnly = !nearbyOnly;
                    if (geoStatus) {
                        geoStatus.textContent = nearbyOnly
                            ? 'Showing places within 5km from your location.'
                            : 'Nearby filter disabled.';
                    }
                    refreshUI();
                },
                function (err) {
                    if (geoStatus) geoStatus.textContent = 'Unable to get your location: ' + (err.message || 'error');
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 4000 }
            );
        });
    }

    if (toggle3dBtn) {
        toggle3dBtn.addEventListener('click', function () {
            satelliteMode = !satelliteMode;
            if (satelliteMode) {
                map.removeLayer(osmLayer);
                esriLayer.addTo(map);
            } else {
                map.removeLayer(esriLayer);
                osmLayer.addTo(map);
            }
            enforceZoomLimits();
        });
    }

    fetchPlaces();
});

'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var config = window.__ORION_MAP_CONFIG__ || {};
    var center = config.center || { lat: 14.8187, lng: 120.5603 };
    var zoom = Number(config.zoom || 12.3);
    var streetViewBaseUrl = String(config.streetViewBaseUrl || 'https://www.mapillary.com/app/');

    var mapCanvas = document.getElementById('map-canvas');
    if (!mapCanvas || !window.L) {
        console.error('Leaflet not loaded or #map-canvas missing.');
        return;
    }

    var map = L.map('map-canvas', {
        zoomControl: true,
        scrollWheelZoom: true,
        zoomSnap: 0.25,
        zoomDelta: 0.5
    }).setView([center.lat, center.lng], zoom);

    var osmLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
    });

    var esriLayer = L.tileLayer(
        'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 19, attribution: 'Tiles &copy; Esri' }
    );

    osmLayer.addTo(map);

    // Leaflet can render a blank map if the container size is computed after init.
    // Force a resize pass once layout is settled.
    window.setTimeout(function () {
        map.invalidateSize(true);
    }, 60);
    window.addEventListener('resize', function () {
        map.invalidateSize(false);
    });

    var searchInput = document.getElementById('placeSearch');
    var placeList = document.getElementById('placeList');
    var filterButtons = document.querySelectorAll('.filter-btn');
    var nearbyBtn = document.getElementById('nearbyBtn');
    var toggle3dBtn = document.getElementById('toggle3dBtn');
    var geoStatus = document.getElementById('geoStatus');

    // Street view removed (per request).

    var allPlaces = [];
    var markers = [];
    var activeCategory = 'all';
    var searchText = '';
    var userCoords = null;
    var nearbyOnly = false;
    var satelliteMode = false;

    function escapeHtml(text) {
        return String(text || '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#39;');
    }

    function distanceKm(aLat, aLng, bLat, bLng) {
        var R = 6371;
        var dLat = (bLat - aLat) * (Math.PI / 180);
        var dLng = (bLng - aLng) * (Math.PI / 180);
        var p1 = Math.sin(dLat / 2) * Math.sin(dLat / 2);
        var p2 = Math.cos(aLat * (Math.PI / 180)) * Math.cos(bLat * (Math.PI / 180)) *
            Math.sin(dLng / 2) * Math.sin(dLng / 2);
        var c = 2 * Math.atan2(Math.sqrt(p1 + p2), Math.sqrt(1 - (p1 + p2)));
        return R * c;
    }

    function clearMarkers() {
        markers.forEach(function (entry) {
            map.removeLayer(entry);
        });
        markers = [];
    }

    // (intentionally no street view handler)

    function submitReviewFromForm(form) {
        var fd = new FormData(form);
        var pid = form.getAttribute('data-place-id') || '';
        if (pid && !fd.get('place_id')) {
            fd.append('place_id', pid);
        }

        fetch('map.php?api=reviews', {
            method: 'POST',
            body: fd
        })
            .then(function (res) {
                return res.text().then(function (text) {
                    var data;
                    try {
                        data = text ? JSON.parse(text) : {};
                    } catch (e) {
                        throw new Error('Server did not return JSON. Check PHP errors.');
                    }
                    if (!res.ok) {
                        throw new Error((data && data.message) || ('HTTP ' + res.status));
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to submit review.');
                alert('Review submitted.');
                fetchPlaces();
            })
            .catch(function (err) {
                alert(err.message || 'Unable to submit review.');
            });
    }

    function buildPopupElement(place) {
        var ratingText = place.review_count > 0
            ? (place.avg_rating + ' / 5 (' + place.review_count + ')')
            : 'No reviews yet';

        var wrap = document.createElement('div');
        wrap.className = 'map-popup';

        if (place.image) {
            var img = document.createElement('img');
            img.src = String(place.image);
            img.alt = String(place.name || '');
            wrap.appendChild(img);
        }

        var h3 = document.createElement('h3');
        h3.textContent = String(place.name || '');
        wrap.appendChild(h3);

        var meta = document.createElement('p');
        meta.className = 'meta';
        meta.textContent = String(place.category || '') + ' · Rating: ' + ratingText;
        wrap.appendChild(meta);

        var desc = document.createElement('p');
        desc.textContent = String(place.description || '');
        wrap.appendChild(desc);

        var form = document.createElement('form');
        form.className = 'review-form';
        form.setAttribute('data-place-id', String(place.id));
        form.setAttribute('action', '#');
        form.setAttribute('method', 'post');

        var hid = document.createElement('input');
        hid.type = 'hidden';
        hid.name = 'place_id';
        hid.value = String(place.id);
        form.appendChild(hid);

        var nameIn = document.createElement('input');
        nameIn.type = 'text';
        nameIn.name = 'reviewer_name';
        nameIn.placeholder = 'Your name';
        form.appendChild(nameIn);

        var sel = document.createElement('select');
        sel.name = 'rating';
        sel.required = true;
        var opt0 = document.createElement('option');
        opt0.value = '';
        opt0.textContent = 'Rate';
        sel.appendChild(opt0);
        [5, 4, 3, 2, 1].forEach(function (n) {
            var o = document.createElement('option');
            o.value = String(n);
            o.textContent = String(n);
            sel.appendChild(o);
        });
        form.appendChild(sel);

        var ta = document.createElement('textarea');
        ta.name = 'review_text';
        ta.placeholder = 'Write a short review...';
        form.appendChild(ta);

        var btn = document.createElement('button');
        btn.type = 'submit';
        btn.textContent = 'Submit Review';
        form.appendChild(btn);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitReviewFromForm(form);
        });

        wrap.appendChild(form);
        return wrap;
    }

    function filteredPlaces() {
        return allPlaces.filter(function (place) {
            var categoryOk = activeCategory === 'all' || place.category === activeCategory;
            var query = searchText.trim().toLowerCase();
            var textOk = !query ||
                (place.name || '').toLowerCase().includes(query) ||
                (place.description || '').toLowerCase().includes(query);
            var nearbyOk = true;
            if (nearbyOnly && userCoords) {
                var km = distanceKm(userCoords.lat, userCoords.lng, place.latitude, place.longitude);
                nearbyOk = km <= 5;
            }
            return categoryOk && textOk && nearbyOk;
        });
    }

    function renderList(places) {
        if (!placeList) return;
        placeList.innerHTML = '';
        if (!places.length) {
            placeList.innerHTML = '<div class="place-list-empty">No places found.</div>';
            return;
        }
        places.forEach(function (place) {
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'place-item';
            item.innerHTML = '<strong>' + escapeHtml(place.name) + '</strong><span>' + escapeHtml(place.category) + '</span>';
            item.addEventListener('click', function () {
                map.flyTo([place.latitude, place.longitude], Math.max(map.getZoom(), 15), { animate: true, duration: 0.75 });
            });
            placeList.appendChild(item);
        });
    }

    function renderMarkers(places) {
        clearMarkers();
        places.forEach(function (place) {
            var icon = L.divIcon({
                className: '',
                html: '<div class="place-marker" aria-hidden="true"></div>',
                iconSize: [18, 18],
                iconAnchor: [9, 9]
            });

            var marker = L.marker([place.latitude, place.longitude], {
                icon: icon,
                title: String(place.name || '')
            }).addTo(map);

            marker.on('click', function () {
                var content = buildPopupElement(place);
                marker.bindPopup(content, { maxWidth: 340, closeButton: true }).openPopup();
            });

            markers.push(marker);
        });
    }

    function refreshUI() {
        var places = filteredPlaces();
        renderList(places);
        renderMarkers(places);
    }

    function fetchPlaces() {
        fetch('map.php?api=places')
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to load places.');
                allPlaces = data.places || [];
                refreshUI();
            })
            .catch(function (err) {
                if (placeList) {
                    placeList.innerHTML = '<div class="place-list-empty">' + escapeHtml(err.message) + '</div>';
                }
            });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            searchText = searchInput.value || '';
            refreshUI();
        });
    }

    filterButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            filterButtons.forEach(function (b) { b.classList.remove('active'); });
            button.classList.add('active');
            activeCategory = button.getAttribute('data-category') || 'all';
            refreshUI();
        });
    });

    if (nearbyBtn) {
        nearbyBtn.addEventListener('click', function () {
            if (!navigator.geolocation) {
                if (geoStatus) geoStatus.textContent = 'Geolocation not supported.';
                return;
            }
            if (geoStatus) geoStatus.textContent = 'Detecting your location...';
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    userCoords = { lat: pos.coords.latitude, lng: pos.coords.longitude };
                    nearbyOnly = !nearbyOnly;
                    if (geoStatus) {
                        geoStatus.textContent = nearbyOnly
                            ? 'Showing places within 5km from your location.'
                            : 'Nearby filter disabled.';
                    }
                    refreshUI();
                },
                function (err) {
                    if (geoStatus) geoStatus.textContent = 'Unable to get your location: ' + (err.message || 'error');
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 4000 }
            );
        });
    }

    if (toggle3dBtn) {
        toggle3dBtn.addEventListener('click', function () {
            satelliteMode = !satelliteMode;
            if (satelliteMode) {
                map.removeLayer(osmLayer);
                esriLayer.addTo(map);
            } else {
                map.removeLayer(esriLayer);
                osmLayer.addTo(map);
            }
        });
    }

    fetchPlaces();
});

'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var config = window.__ORION_MAP_CONFIG__ || {};
    var token = config.mapboxToken || '';
    var center = config.center || { lat: 14.8187, lng: 120.5603 };
    var zoom = Number(config.zoom || 12.3);

    var mapCanvas = document.getElementById('map-canvas');
    if (!mapCanvas || !window.mapboxgl) return;
    var hasToken = !!token;
    if (hasToken) {
        mapboxgl.accessToken = token;
    }

    var fallbackStyle = {
        version: 8,
        sources: {
            osm: {
                type: 'raster',
                tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
                tileSize: 256,
                attribution: '&copy; OpenStreetMap contributors'
            }
        },
        layers: [
            {
                id: 'osm',
                type: 'raster',
                source: 'osm'
            }
        ]
    };

    var map = new mapboxgl.Map({
        container: 'map-canvas',
        style: hasToken ? 'mapbox://styles/mapbox/streets-v12' : fallbackStyle,
        center: [center.lng, center.lat],
        zoom: zoom,
        pitch: hasToken ? 50 : 0,
        bearing: hasToken ? -15 : 0,
        antialias: true
    });

    map.addControl(new mapboxgl.NavigationControl(), 'top-right');
    map.addControl(new mapboxgl.FullscreenControl(), 'top-right');

    var searchInput = document.getElementById('placeSearch');
    var placeList = document.getElementById('placeList');
    var filterButtons = document.querySelectorAll('.filter-btn');
    var nearbyBtn = document.getElementById('nearbyBtn');
    var toggle3dBtn = document.getElementById('toggle3dBtn');
    var geoStatus = document.getElementById('geoStatus');

    var allPlaces = [];
    var markers = [];
    var activeCategory = 'all';
    var searchText = '';
    var userCoords = null;
    var nearbyOnly = false;
    var threeDEnabled = hasToken;

    function escapeHtml(text) {
        return String(text || '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#39;');
    }

    function distanceKm(aLat, aLng, bLat, bLng) {
        var R = 6371;
        var dLat = (bLat - aLat) * (Math.PI / 180);
        var dLng = (bLng - aLng) * (Math.PI / 180);
        var p1 = Math.sin(dLat / 2) * Math.sin(dLat / 2);
        var p2 = Math.cos(aLat * (Math.PI / 180)) * Math.cos(bLat * (Math.PI / 180)) *
            Math.sin(dLng / 2) * Math.sin(dLng / 2);
        var c = 2 * Math.atan2(Math.sqrt(p1 + p2), Math.sqrt(1 - (p1 + p2)));
        return R * c;
    }

    function clearMarkers() {
        markers.forEach(function (entry) {
            entry.remove();
        });
        markers = [];
    }

    function submitReviewFromForm(form) {
        var fd = new FormData(form);
        var pid = form.getAttribute('data-place-id') || '';
        if (pid && !fd.get('place_id')) {
            fd.append('place_id', pid);
        }

        fetch('map.php?api=reviews', {
            method: 'POST',
            body: fd
        })
            .then(function (res) {
                return res.text().then(function (text) {
                    var data;
                    try {
                        data = text ? JSON.parse(text) : {};
                    } catch (e) {
                        throw new Error('Server did not return JSON. Check PHP errors.');
                    }
                    if (!res.ok) {
                        throw new Error((data && data.message) || ('HTTP ' + res.status));
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to submit review.');
                alert('Review submitted.');
                fetchPlaces();
            })
            .catch(function (err) {
                alert(err.message || 'Unable to submit review.');
            });
    }

    /**
     * Real DOM (not setHTML string) so submit handlers work inside Mapbox popups
     * (popup content can live in a shadow/isolated subtree where document-level
     * submit delegation never fires).
     */
    function buildPopupElement(place) {
        var ratingText = place.review_count > 0 ? (place.avg_rating + ' / 5 (' + place.review_count + ')') : 'No reviews yet';
        var wrap = document.createElement('div');
        wrap.className = 'map-popup';

        if (place.image) {
            var img = document.createElement('img');
            img.src = String(place.image);
            img.alt = String(place.name || '');
            wrap.appendChild(img);
        }

        var h3 = document.createElement('h3');
        h3.textContent = String(place.name || '');
        wrap.appendChild(h3);

        var meta = document.createElement('p');
        meta.className = 'meta';
        meta.textContent = String(place.category || '') + ' · Rating: ' + ratingText;
        wrap.appendChild(meta);

        var desc = document.createElement('p');
        desc.textContent = String(place.description || '');
        wrap.appendChild(desc);

        var form = document.createElement('form');
        form.className = 'review-form';
        form.setAttribute('data-place-id', String(place.id));
        form.setAttribute('action', '#');
        form.setAttribute('method', 'post');

        var hid = document.createElement('input');
        hid.type = 'hidden';
        hid.name = 'place_id';
        hid.value = String(place.id);
        form.appendChild(hid);

        var nameIn = document.createElement('input');
        nameIn.type = 'text';
        nameIn.name = 'reviewer_name';
        nameIn.placeholder = 'Your name';
        form.appendChild(nameIn);

        var sel = document.createElement('select');
        sel.name = 'rating';
        sel.required = true;
        var opt0 = document.createElement('option');
        opt0.value = '';
        opt0.textContent = 'Rate';
        sel.appendChild(opt0);
        [5, 4, 3, 2, 1].forEach(function (n) {
            var o = document.createElement('option');
            o.value = String(n);
            o.textContent = String(n);
            sel.appendChild(o);
        });
        form.appendChild(sel);

        var ta = document.createElement('textarea');
        ta.name = 'review_text';
        ta.placeholder = 'Write a short review...';
        form.appendChild(ta);

        var btn = document.createElement('button');
        btn.type = 'submit';
        btn.textContent = 'Submit Review';
        form.appendChild(btn);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submitReviewFromForm(form);
        });

        wrap.appendChild(form);
        return wrap;
    }

    function filteredPlaces() {
        return allPlaces.filter(function (place) {
            var categoryOk = activeCategory === 'all' || place.category === activeCategory;
            var query = searchText.trim().toLowerCase();
            var textOk = !query ||
                (place.name || '').toLowerCase().includes(query) ||
                (place.description || '').toLowerCase().includes(query);
            var nearbyOk = true;
            if (nearbyOnly && userCoords) {
                var km = distanceKm(userCoords.lat, userCoords.lng, place.latitude, place.longitude);
                nearbyOk = km <= 5;
            }
            return categoryOk && textOk && nearbyOk;
        });
    }

    function renderList(places) {
        if (!placeList) return;
        placeList.innerHTML = '';
        if (!places.length) {
            placeList.innerHTML = '<div class="place-list-empty">No places found.</div>';
            return;
        }
        places.forEach(function (place) {
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'place-item';
            item.innerHTML = '<strong>' + escapeHtml(place.name) + '</strong><span>' + escapeHtml(place.category) + '</span>';
            item.addEventListener('click', function () {
                map.flyTo({ center: [place.longitude, place.latitude], zoom: 15, speed: 0.9 });
            });
            placeList.appendChild(item);
        });
    }

    function renderMarkers(places) {
        clearMarkers();
        places.forEach(function (place) {
            var markerEl = document.createElement('div');
            markerEl.className = 'place-marker';
            markerEl.title = place.name;

            var popup = new mapboxgl.Popup({ offset: 25 }).setDOMContent(buildPopupElement(place));
            var marker = new mapboxgl.Marker(markerEl)
                .setLngLat([place.longitude, place.latitude])
                .setPopup(popup)
                .addTo(map);

            markers.push(marker);
        });
    }

    function refreshUI() {
        var places = filteredPlaces();
        renderList(places);
        renderMarkers(places);
    }

    function fetchPlaces() {
        fetch('map.php?api=places')
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data.ok) throw new Error(data.message || 'Failed to load places.');
                allPlaces = data.places || [];
                refreshUI();
            })
            .catch(function (err) {
                if (placeList) {
                    placeList.innerHTML = '<div class="place-list-empty">' + escapeHtml(err.message) + '</div>';
                }
            });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            searchText = searchInput.value || '';
            refreshUI();
        });
    }

    filterButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            filterButtons.forEach(function (b) { b.classList.remove('active'); });
            button.classList.add('active');
            activeCategory = button.getAttribute('data-category') || 'all';
            refreshUI();
        });
    });

    if (nearbyBtn) {
        nearbyBtn.addEventListener('click', function () {
            if (!navigator.geolocation) {
                if (geoStatus) geoStatus.textContent = 'Geolocation not supported.';
                return;
            }
            if (geoStatus) geoStatus.textContent = 'Detecting your location...';
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    userCoords = { lat: pos.coords.latitude, lng: pos.coords.longitude };
                    nearbyOnly = !nearbyOnly;
                    if (geoStatus) {
                        geoStatus.textContent = nearbyOnly
                            ? 'Showing places within 5km from your location.'
                            : 'Nearby filter disabled.';
                    }
                    refreshUI();
                },
                function (err) {
                    if (geoStatus) geoStatus.textContent = 'Unable to get your location: ' + (err.message || 'error');
                },
                { enableHighAccuracy: true, timeout: 12000, maximumAge: 4000 }
            );
        });
    }

    if (toggle3dBtn) {
        if (!hasToken) {
            toggle3dBtn.disabled = true;
            toggle3dBtn.title = '3D view needs Mapbox token + vector style.';
        }
        toggle3dBtn.addEventListener('click', function () {
            if (!hasToken) return;
            threeDEnabled = !threeDEnabled;
            map.easeTo({
                pitch: threeDEnabled ? 60 : 0,
                bearing: threeDEnabled ? -20 : 0,
                duration: 700
            });
        });
    }

    map.on('style.load', function () {
        if (hasToken) {
            map.setFog({});
        }
    });

    fetchPlaces();
});
