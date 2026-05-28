/* Admin UI helpers: tabs + image preview */
(function () {
    'use strict';

    function qs(sel) {
        return document.querySelector(sel);
    }

    function qsa(sel) {
        return Array.prototype.slice.call(document.querySelectorAll(sel));
    }

    function setActiveTab(tabKey) {
        var buttons = qsa('.admin-tab-btn[data-tab]');
        var panes = qsa('.admin-tab[data-tab-content]');

        buttons.forEach(function (btn) {
            var isActive = btn.getAttribute('data-tab') === tabKey;
            btn.classList.toggle('is-active', isActive);
        });

        panes.forEach(function (pane) {
            var isActive = pane.getAttribute('data-tab-content') === tabKey;
            pane.classList.toggle('is-active', isActive);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var tabButtons = qsa('.admin-tab-btn[data-tab]');
        if (tabButtons.length > 0) {
            tabButtons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    setActiveTab(btn.getAttribute('data-tab'));
                });
            });

            var initial = (document.body.getAttribute('data-admin-initial-tab') || 'dashboard');
            setActiveTab(initial);
        }

        function wirePreview(inputId, previewId) {
            var input = document.getElementById(inputId);
            var preview = document.getElementById(previewId);
            if (!input || !preview) return;

            input.addEventListener('change', function () {
                preview.innerHTML = '';
                var files = input.files;
                if (!files || files.length === 0) return;

                var filesArr = Array.prototype.slice.call(files);
                filesArr.forEach(function (file) {
                    if (!file.type || file.type.indexOf('image/') !== 0) return;

                    var card = document.createElement('div');
                    card.className = 'admin-upload-thumb';

                    var img = document.createElement('img');
                    img.alt = file.name || 'image preview';
                    card.appendChild(img);

                    preview.appendChild(card);

                    var reader = new FileReader();
                    reader.onload = function (e) {
                        img.src = e.target && e.target.result ? e.target.result : '';
                    };
                    reader.readAsDataURL(file);
                });
            });
        }

        wirePreview('attractionImages', 'attractionPreview');
        wirePreview('activityImages', 'activityPreview');
        wirePreview('placeImage', 'placePreview');

        var ratingInput = document.getElementById('attractionRating');
        if (ratingInput) {
            ratingInput.addEventListener('input', function () {
                var v = parseFloat(ratingInput.value);
                if (isNaN(v)) return;
                if (v < 0) ratingInput.value = '0';
                if (v > 5) ratingInput.value = '5';
            });
        }
    });
}());

