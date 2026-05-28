'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var links = document.querySelectorAll('a[href^="#"]');
    var chips = document.querySelectorAll('.chip[data-filter]');
    var attractionCards = document.querySelectorAll('.attraction[data-category]');
    var revealTargets = document.querySelectorAll(
        '.label, h2, .subtitle, .card, .visit-card, .gallery-main, .gallery-side img, .cta-panel, .footer-grid > div'
    );

    links.forEach(function (link) {
        link.addEventListener('click', function (event) {
            var targetId = this.getAttribute('href');
            if (!targetId || targetId === '#') {
                return;
            }

            var target = document.querySelector(targetId);
            if (!target) {
                return;
            }

            event.preventDefault();
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    chips.forEach(function (chip) {
        chip.addEventListener('click', function () {
            var filter = chip.getAttribute('data-filter');

            chips.forEach(function (item) {
                item.classList.remove('active');
            });
            chip.classList.add('active');

            attractionCards.forEach(function (card) {
                var category = card.getAttribute('data-category');
                var show = filter === 'all' || filter === category;
                card.style.display = show ? '' : 'none';
            });
        });
    });

    var params = new URLSearchParams(window.location.search);
    var attrFilter = params.get('attr_filter');
    if (attrFilter) {
        var safeKey = attrFilter.toLowerCase().replace(/[^a-z0-9_-]/g, '');
        if (safeKey === 'adventure') {
            safeKey = 'school';
        }
        if (safeKey) {
            var matchChip = document.querySelector('.chip[data-filter="' + safeKey + '"]');
            if (matchChip) {
                matchChip.click();
            }
            var attractionsSection = document.getElementById('attractions');
            if (attractionsSection) {
                window.requestAnimationFrame(function () {
                    attractionsSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            }
        }
    }

    /* Card carousels (attractions/activities) */
    var carousels = document.querySelectorAll('[data-carousel]');
    carousels.forEach(function (carousel) {
        var slidesEl = carousel.querySelector('.carousel-slides');
        var slideEls = carousel.querySelectorAll('.carousel-slide');
        if (!slidesEl || !slideEls || slideEls.length <= 1) return;

        var prevBtn = carousel.querySelector('.carousel-btn.prev');
        var nextBtn = carousel.querySelector('.carousel-btn.next');
        var index = 0;
        var count = slideEls.length;
        var autoSlideDelay = 3200;
        var autoTimer = null;

        slidesEl.style.transform = 'translateX(0%)';

        function goTo(newIndex) {
            index = (newIndex + count) % count;
            slidesEl.style.transform = 'translateX(-' + (index * 100) + '%)';
        }

        function startAutoSlide() {
            stopAutoSlide();
            autoTimer = window.setInterval(function () {
                goTo(index + 1);
            }, autoSlideDelay);
        }

        function stopAutoSlide() {
            if (autoTimer) {
                window.clearInterval(autoTimer);
                autoTimer = null;
            }
        }

        if (prevBtn) {
            prevBtn.addEventListener('click', function () {
                goTo(index - 1);
            });
        }

        if (nextBtn) {
            nextBtn.addEventListener('click', function () {
                goTo(index + 1);
            });
        }

        carousel.addEventListener('mouseenter', stopAutoSlide);
        carousel.addEventListener('mouseleave', startAutoSlide);
        carousel.addEventListener('focusin', stopAutoSlide);
        carousel.addEventListener('focusout', startAutoSlide);

        startAutoSlide();
    });

    /* Showcase slider (5 cards per view) + modal */
    var showcase = document.querySelector('[data-showcase]');
    if (showcase) {
        var viewport = showcase.querySelector('.showcase-viewport');
        var track = showcase.querySelector('.showcase-track');
        var cards = showcase.querySelectorAll('.showcase-card');
        var prev = showcase.querySelector('.showcase-arrow.prev');
        var next = showcase.querySelector('.showcase-arrow.next');
        var dotsWrap = document.querySelector('[data-showcase-dots]');
        var index = 0;

        function perView() {
            var w = window.innerWidth || 1200;
            if (w <= 760) return 2;
            if (w <= 1120) return 3;
            return 5;
        }

        function pageCount() {
            var pv = perView();
            return Math.max(1, Math.ceil(cards.length / pv));
        }

        function clamp(v, min, max) {
            return Math.max(min, Math.min(max, v));
        }

        function buildDots() {
            if (!dotsWrap) return;
            dotsWrap.innerHTML = '';
            var count = pageCount();
            for (var i = 0; i < count; i++) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'showcase-dot' + (i === index ? ' is-active' : '');
                b.setAttribute('aria-label', 'Go to page ' + (i + 1));
                (function (page) {
                    b.addEventListener('click', function () {
                        goTo(page);
                    });
                })(i);
                dotsWrap.appendChild(b);
            }
        }

        function updateDots() {
            if (!dotsWrap) return;
            var dots = dotsWrap.querySelectorAll('.showcase-dot');
            dots.forEach(function (d, i) {
                if (i === index) d.classList.add('is-active');
                else d.classList.remove('is-active');
            });
        }

        function setArrowsDisabled() {
            if (prev) prev.disabled = index <= 0;
            if (next) next.disabled = index >= pageCount() - 1;
        }

        function translateXForIndex() {
            if (!viewport || !track) return 0;
            var viewportWidth = viewport.getBoundingClientRect().width;
            var pages = pageCount();
            if (pages <= 1) return 0;
            // Move by viewport width per page for smooth centered view.
            return -(index * viewportWidth);
        }

        function goTo(newIndex) {
            index = clamp(newIndex, 0, pageCount() - 1);
            track.style.transform = 'translateX(' + translateXForIndex() + 'px)';
            updateDots();
            setArrowsDisabled();
        }

        function onResize() {
            // Rebuild dots because perView can change.
            index = clamp(index, 0, pageCount() - 1);
            buildDots();
            goTo(index);
        }

        if (prev) prev.addEventListener('click', function () { goTo(index - 1); });
        if (next) next.addEventListener('click', function () { goTo(index + 1); });
        window.addEventListener('resize', function () {
            window.clearTimeout(window.__orionShowcaseResizeTimer__);
            window.__orionShowcaseResizeTimer__ = window.setTimeout(onResize, 120);
        });

        buildDots();
        goTo(0);

        // Modal
        var modal = null;
        var modalImg = null;
        var modalTitle = null;
        var modalDesc = null;

        function ensureModal() {
            if (modal) return;
            modal = document.createElement('div');
            modal.className = 'showcase-modal';
            modal.innerHTML = '' +
                '<div class="showcase-modal-backdrop" aria-hidden="true"></div>' +
                '<div class="showcase-modal-panel" role="dialog" aria-modal="true">' +
                '  <button type="button" class="showcase-modal-close" aria-label="Close">×</button>' +
                '  <img class="showcase-modal-hero" src="" alt="">' +
                '  <div class="showcase-modal-body">' +
                '    <h3 class="showcase-modal-title"></h3>' +
                '    <p class="showcase-modal-desc"></p>' +
                '  </div>' +
                '</div>';
            document.body.appendChild(modal);

            modalImg = modal.querySelector('.showcase-modal-hero');
            modalTitle = modal.querySelector('.showcase-modal-title');
            modalDesc = modal.querySelector('.showcase-modal-desc');

            function close() {
                modal.classList.remove('is-open');
                document.body.style.overflow = '';
            }

            modal.querySelector('.showcase-modal-backdrop').addEventListener('click', close);
            modal.querySelector('.showcase-modal-close').addEventListener('click', close);
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) close();
            });

            modal.__close = close;
        }

        function openModalFromCard(card) {
            ensureModal();
            var title = card.getAttribute('data-showcase-title') || '';
            var desc = card.getAttribute('data-showcase-desc') || '';
            var descHtml = card.getAttribute('data-showcase-desc-html') || '';
            var img = card.getAttribute('data-showcase-img') || '';

            modalImg.src = img;
            modalImg.alt = title;
            modalTitle.textContent = title;
            if (descHtml) {
                modalDesc.innerHTML = descHtml;
            } else {
                modalDesc.textContent = desc;
            }

            modal.classList.add('is-open');
            document.body.style.overflow = 'hidden';
        }

        cards.forEach(function (card) {
            card.addEventListener('click', function () { openModalFromCard(card); });
            card.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    openModalFromCard(card);
                }
            });
            var btn = card.querySelector('.showcase-btn');
            if (btn) {
                btn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    openModalFromCard(card);
                });
            }
        });
    }

    if ('IntersectionObserver' in window) {
        revealTargets.forEach(function (element) {
            element.classList.add('reveal');
        });

        var observer = new IntersectionObserver(function (entries, obs) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) {
                    return;
                }
                entry.target.classList.add('is-visible');
                obs.unobserve(entry.target);
            });
        }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

        revealTargets.forEach(function (element) {
            observer.observe(element);
        });
    }

    /* Image lightbox (modal zoom) for carousel + gallery photos */
    var lightbox = null;
    var lbImg = null;
    var lbWrap = null;
    var lbZoom = 1;
    var lbMinZoom = 1;
    var lbMaxZoom = 5;
    var lbItems = [];
    var lbIndex = 0;
    var lbPrevBtn = null;
    var lbNextBtn = null;

    function clamp(value, min, max) {
        return Math.max(min, Math.min(max, value));
    }

    function setBodyScrollLocked(locked) {
        document.body.style.overflow = locked ? 'hidden' : '';
    }

    function ensureLightbox() {
        if (lightbox) return;

        lightbox = document.createElement('div');
        lightbox.className = 'orion-lightbox';
        lightbox.setAttribute('role', 'dialog');
        lightbox.setAttribute('aria-modal', 'true');
        lightbox.style.display = 'none';

        lightbox.innerHTML = '' +
            '<div class="orion-lightbox-backdrop" aria-hidden="true"></div>' +
            '<div class="orion-lightbox-panel">' +
            '  <button type="button" class="orion-lightbox-close" aria-label="Close">×</button>' +
            '  <button type="button" class="orion-lightbox-nav prev" data-action="prev_image" aria-label="Previous image">‹</button>' +
            '  <button type="button" class="orion-lightbox-nav next" data-action="next_image" aria-label="Next image">›</button>' +
            '  <div class="orion-lightbox-toolbar" role="toolbar" aria-label="Image zoom controls">' +
            '    <button type="button" class="orion-lightbox-btn" data-action="zoom_out" aria-label="Zoom out">−</button>' +
            '    <div class="orion-lightbox-zoom-label" aria-live="polite"></div>' +
            '    <button type="button" class="orion-lightbox-btn" data-action="zoom_in" aria-label="Zoom in">+</button>' +
            '    <button type="button" class="orion-lightbox-btn" data-action="reset" aria-label="Reset zoom">Reset</button>' +
            '  </div>' +
            '  <div class="orion-lightbox-image-wrap">' +
            '    <img class="orion-lightbox-img" src="" alt="">' +
            '  </div>' +
            '</div>';

        document.body.appendChild(lightbox);

        lbImg = lightbox.querySelector('.orion-lightbox-img');
        lbWrap = lightbox.querySelector('.orion-lightbox-image-wrap');
        lbPrevBtn = lightbox.querySelector('.orion-lightbox-nav.prev');
        lbNextBtn = lightbox.querySelector('.orion-lightbox-nav.next');

        var closeBtn = lightbox.querySelector('.orion-lightbox-close');
        closeBtn.addEventListener('click', closeLightbox);

        // Close when clicking backdrop
        var backdrop = lightbox.querySelector('.orion-lightbox-backdrop');
        backdrop.addEventListener('click', closeLightbox);

        // Zoom buttons
        var toolbar = lightbox.querySelector('.orion-lightbox-toolbar');
        toolbar.addEventListener('click', function (e) {
            var btn = e.target;
            if (!btn || !btn.getAttribute) return;
            var action = btn.getAttribute('data-action');
            if (!action) return;

            if (action === 'zoom_in') setZoom(lbZoom + 0.25);
            if (action === 'zoom_out') setZoom(lbZoom - 0.25);
            if (action === 'reset') setZoom(1);
        });
        if (lbPrevBtn) {
            lbPrevBtn.addEventListener('click', function () {
                showLightboxItem(lbIndex - 1, true);
            });
        }
        if (lbNextBtn) {
            lbNextBtn.addEventListener('click', function () {
                showLightboxItem(lbIndex + 1, true);
            });
        }

        // Close on Escape
        document.addEventListener('keydown', function (e) {
            if (!lightbox || !lightbox.classList.contains('is-open')) return;
            if (e.key === 'Escape') {
                closeLightbox();
                return;
            }
            if (e.key === 'ArrowLeft' && lbItems.length > 1) {
                e.preventDefault();
                showLightboxItem(lbIndex - 1, true);
            }
            if (e.key === 'ArrowRight' && lbItems.length > 1) {
                e.preventDefault();
                showLightboxItem(lbIndex + 1, true);
            }
        });

        // Wheel to zoom
        lightbox.addEventListener('wheel', function (e) {
            if (!lightbox.classList.contains('is-open')) return;
            e.preventDefault();

            // Wheel up -> zoom in, wheel down -> zoom out
            var dir = e.deltaY < 0 ? 1 : -1;
            var next = lbZoom * (dir > 0 ? 1.12 : 1 / 1.12);
            setZoom(next);
        }, { passive: false });
    }

    function updateZoomLabel() {
        var label = lightbox.querySelector('.orion-lightbox-zoom-label');
        if (label) label.textContent = Math.round(lbZoom * 100) + '%';
    }

    function setZoom(nextZoom) {
        lbZoom = clamp(nextZoom, lbMinZoom, lbMaxZoom);
        if (lbImg) {
            lbImg.style.transform = 'scale(' + lbZoom + ')';
        }
        updateZoomLabel();
    }

    function showLightboxItem(nextIndex, resetZoom) {
        if (!lbImg || !lbItems || lbItems.length === 0) return;
        lbIndex = (nextIndex + lbItems.length) % lbItems.length;

        var item = lbItems[lbIndex] || { src: '', alt: '' };
        lbImg.src = item.src || '';
        lbImg.alt = item.alt || '';

        if (lbPrevBtn) {
            lbPrevBtn.style.display = lbItems.length > 1 ? 'grid' : 'none';
        }
        if (lbNextBtn) {
            lbNextBtn.style.display = lbItems.length > 1 ? 'grid' : 'none';
        }

        if (resetZoom) {
            setZoom(1);
            if (lbWrap) {
                lbWrap.scrollLeft = 0;
                lbWrap.scrollTop = 0;
            }
        }
    }

    function openLightbox(imgEl) {
        ensureLightbox();
        if (!imgEl || !imgEl.getAttribute) return;

        var src = imgEl.getAttribute('src') || '';
        var alt = imgEl.getAttribute('alt') || '';
        if (!src) return;

        var items = [];
        var startIndex = 0;
        var carouselRoot = imgEl.closest('[data-carousel]');
        var galleryRoot = imgEl.closest('#gallery');

        if (carouselRoot) {
            var carouselImgs = carouselRoot.querySelectorAll('.carousel-slide img');
            carouselImgs.forEach(function (node) {
                items.push({
                    src: node.getAttribute('src') || '',
                    alt: node.getAttribute('alt') || ''
                });
            });
            startIndex = Array.prototype.indexOf.call(carouselImgs, imgEl);
        } else if (galleryRoot) {
            var galleryImgs = galleryRoot.querySelectorAll('img');
            galleryImgs.forEach(function (node) {
                items.push({
                    src: node.getAttribute('src') || '',
                    alt: node.getAttribute('alt') || ''
                });
            });
            startIndex = Array.prototype.indexOf.call(galleryImgs, imgEl);
        } else {
            items.push({ src: src, alt: alt });
            startIndex = 0;
        }

        if (!items.length) {
            items.push({ src: src, alt: alt });
            startIndex = 0;
        }

        lbItems = items;
        showLightboxItem(startIndex >= 0 ? startIndex : 0, true);

        lightbox.style.display = 'flex';
        lightbox.classList.add('is-open');
        setBodyScrollLocked(true);
    }

    function closeLightbox() {
        if (!lightbox) return;
        lightbox.classList.remove('is-open');
        lightbox.style.display = 'none';
        setBodyScrollLocked(false);
    }

    // Bind all carousel/gallery images to open the lightbox
    var zoomTargets = document.querySelectorAll(
        '.carousel-slide img, #gallery img'
    );
    zoomTargets.forEach(function (img) {
        img.style.cursor = 'zoom-in';
        img.addEventListener('click', function (e) {
            e.preventDefault();
            openLightbox(img);
        });
    });

    /* Map page behavior (Leaflet) */
    var mapCanvas = document.getElementById('map-canvas');
    if (mapCanvas && window.L && window.__ORION_MAP_LOCATIONS__) {
        var locations = window.__ORION_MAP_LOCATIONS__ || [];
        var center = window.__ORION_MAP_CENTER__ || { lat: 14.8, lng: 120.6 };
        var zoom = window.__ORION_MAP_ZOOM__ || 12;

        var map = L.map('map-canvas', { zoomControl: true }).setView([center.lat, center.lng], zoom);

        L.tileLayer(
            'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
            {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }
        ).addTo(map);

        var markersById = {};
        var activeLocationId = null;

        var listEmptyEl = document.getElementById('mapListEmpty');
        var listEl = document.getElementById('mapLocationList');
        var searchInput = document.getElementById('mapSearch');
        var searchClearBtn = document.getElementById('mapSearchClear');
        var gpsBtn = document.getElementById('gpsBtn');
        var gpsStatus = document.getElementById('gpsStatus');

        var mapMarkerIcon = L.divIcon({
            className: '',
            html: '<div class="map-marker-dot" aria-hidden="true"></div>',
            iconSize: [18, 18],
            iconAnchor: [9, 9]
        });

        function buildPopupHtml(location) {
            var safeName = location.name || '';
            var safeDesc = location.desc || '';
            var safeType = location.type || '';
            var safeImage = location.image || '';

            return (
                '<div>' +
                    (safeImage ? '<img class="map-popup-img" src="' + safeImage + '" alt="' + safeName + '">' : '') +
                    '<div class="map-popup-title">' + safeName + '</div>' +
                    '<div class="map-popup-desc">' + safeType + '<br>' + safeDesc + '</div>' +
                '</div>'
            );
        }

        function setActiveLocation(id, shouldOpenPopup) {
            activeLocationId = id;
            var activeBtn = listEl ? listEl.querySelector('.map-location-item.active') : null;
            if (activeBtn) {
                activeBtn.classList.remove('active');
            }

            var btn = listEl ? listEl.querySelector('.map-location-item[data-location-id="' + id + '"]') : null;
            if (btn) {
                btn.classList.add('active');
            }

            var marker = markersById[id];
            if (marker && shouldOpenPopup) {
                marker.openPopup();
            }
        }

        function createListItem(location) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'map-location-item';
            btn.setAttribute('data-location-id', location.id);

            var dot = document.createElement('span');
            dot.className = 'map-location-dot';
            dot.setAttribute('aria-hidden', 'true');

            var meta = document.createElement('div');
            meta.className = 'map-location-meta';

            var name = document.createElement('p');
            name.className = 'map-location-name';
            name.textContent = location.name || '';

            var type = document.createElement('p');
            type.className = 'map-location-type';
            type.textContent = location.type || '';

            meta.appendChild(name);
            meta.appendChild(type);

            btn.appendChild(dot);
            btn.appendChild(meta);

            btn.addEventListener('click', function () {
                var marker = markersById[location.id];
                if (marker) {
                    map.flyTo([location.lat, location.lng], Math.max(zoom + 2, 15), { animate: true });
                    setActiveLocation(location.id, true);
                }
            });

            return btn;
        }

        function renderList(filteredLocations) {
            if (!listEl) return;

            listEl.innerHTML = '';
            if (!filteredLocations || filteredLocations.length === 0) {
                if (listEmptyEl) listEmptyEl.style.display = 'block';
                return;
            }
            if (listEmptyEl) listEmptyEl.style.display = 'none';

            filteredLocations.forEach(function (location) {
                listEl.appendChild(createListItem(location));
            });

            if (activeLocationId) {
                var btn = listEl.querySelector('.map-location-item[data-location-id="' + activeLocationId + '"]');
                if (btn) {
                    btn.classList.add('active');
                }
            }
        }

        function normalize(value) {
            return (value || '').toString().toLowerCase().trim();
        }

        function matchesQuery(location, query) {
            if (!query) return true;
            return (
                normalize(location.name).indexOf(query) !== -1 ||
                normalize(location.type).indexOf(query) !== -1 ||
                normalize(location.desc).indexOf(query) !== -1
            );
        }

        function showMarkersByIds(idsToShow) {
            locations.forEach(function (loc) {
                var marker = markersById[loc.id];
                if (!marker) return;

                var visible = idsToShow && idsToShow.has ? idsToShow.has(loc.id) : true;
                if (visible) {
                    if (!map.hasLayer(marker)) {
                        marker.addTo(map);
                    }
                } else {
                    if (map.hasLayer(marker)) {
                        map.removeLayer(marker);
                    }
                }
            });
        }

        function initMarkersAndList() {
            locations.forEach(function (location) {
                var marker = L.marker([location.lat, location.lng], { icon: mapMarkerIcon });
                marker.bindPopup(buildPopupHtml(location), { closeButton: true, maxWidth: 320 });
                marker.on('click', function () {
                    setActiveLocation(location.id, false);
                    marker.openPopup();
                });
                marker.addTo(map);
                markersById[location.id] = marker;
            });

            renderList(locations);
        }

        initMarkersAndList();

        if (searchInput) {
            searchInput.addEventListener('input', function () {
                var query = normalize(this.value);
                var filtered = locations.filter(function (loc) {
                    return matchesQuery(loc, query);
                });

                var ids = new Set(filtered.map(function (loc) { return loc.id; }));
                showMarkersByIds(ids);
                renderList(filtered);
            });
        }

        if (searchClearBtn && searchInput) {
            searchClearBtn.addEventListener('click', function () {
                searchInput.value = '';
                var event = new Event('input', { bubbles: true });
                searchInput.dispatchEvent(event);
                searchInput.focus();
            });
        }

        if (gpsBtn) {
            gpsBtn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    if (gpsStatus) gpsStatus.textContent = 'GPS not supported in this browser.';
                    return;
                }

                if (gpsStatus) gpsStatus.textContent = 'Getting your location...';
                gpsBtn.disabled = true;

                navigator.geolocation.getCurrentPosition(
                    function (pos) {
                        var lat = pos.coords.latitude;
                        var lng = pos.coords.longitude;

                        if (gpsStatus) gpsStatus.textContent = 'Showing your location.';

                        // Update or create a user marker
                        if (window.__ORION_USER_MARKER__) {
                            window.__ORION_USER_MARKER__.setLatLng([lat, lng]);
                        } else {
                            window.__ORION_USER_MARKER__ = L.circleMarker([lat, lng], {
                                radius: 9,
                                color: '#1f7a39',
                                fillColor: '#1f7a39',
                                fillOpacity: 0.25,
                                weight: 3
                            }).addTo(map);
                        }

                        window.__ORION_USER_MARKER__.bindPopup('You are here', { closeButton: true }).openPopup();
                        map.flyTo([lat, lng], 15, { animate: true });
                        gpsBtn.disabled = false;
                    },
                    function (err) {
                        if (gpsStatus) gpsStatus.textContent = 'Could not get location: ' + (err && err.message ? err.message : 'Unknown error');
                        gpsBtn.disabled = false;
                    },
                    { enableHighAccuracy: true, timeout: 10000, maximumAge: 5000 }
                );
            });
        }
    }

    /* Contact Us modal */
    var contactModal = document.getElementById('contact-modal');
    var contactOpenBtn = document.getElementById('contact-us-btn');

    if (contactModal && contactOpenBtn) {
        var contactCloseEls = contactModal.querySelectorAll('[data-contact-close]');

        function openContactModal() {
            contactModal.hidden = false;
            contactModal.setAttribute('aria-hidden', 'false');
            contactModal.classList.add('is-open');
            document.body.style.overflow = 'hidden';
            var closeBtn = contactModal.querySelector('.contact-modal-close');
            if (closeBtn) closeBtn.focus();
        }

        function closeContactModal() {
            contactModal.classList.remove('is-open');
            contactModal.setAttribute('aria-hidden', 'true');
            contactModal.hidden = true;
            document.body.style.overflow = '';
            contactOpenBtn.focus();
        }

        contactOpenBtn.addEventListener('click', function (event) {
            event.preventDefault();
            openContactModal();
        });

        contactCloseEls.forEach(function (el) {
            el.addEventListener('click', closeContactModal);
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && contactModal.classList.contains('is-open')) {
                closeContactModal();
            }
        });
    }
});
