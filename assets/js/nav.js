'use strict';

document.addEventListener('DOMContentLoaded', function () {
    var mqNarrow = window.matchMedia('(max-width: 768px)');
    var mqHoverNone = window.matchMedia('(hover: none)');
    var dropdowns = document.querySelectorAll('[data-nav-dropdown]');

    function useClickToggle() {
        return mqNarrow.matches || mqHoverNone.matches;
    }

    function closeAll() {
        dropdowns.forEach(function (dd) {
            dd.classList.remove('is-open');
            var btn = dd.querySelector('.nav-dropdown-toggle');
            if (btn) {
                btn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    function setOpen(dd, open) {
        if (open) {
            dd.classList.add('is-open');
        } else {
            dd.classList.remove('is-open');
        }
        var btn = dd.querySelector('.nav-dropdown-toggle');
        if (btn) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    dropdowns.forEach(function (dd) {
        dd.addEventListener('click', function (e) {
            e.stopPropagation();
        });

        var toggle = dd.querySelector('.nav-dropdown-toggle');
        if (!toggle) {
            return;
        }

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            if (!useClickToggle()) {
                return;
            }
            var willOpen = !dd.classList.contains('is-open');
            closeAll();
            if (willOpen) {
                setOpen(dd, true);
            }
        });
    });

    document.addEventListener('click', function () {
        closeAll();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeAll();
        }
    });
});