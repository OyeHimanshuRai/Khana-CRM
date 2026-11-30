/*
 | Storefront behaviour that is not about the cart: the phone menu, the sticky
 | header's shadow, the catalogue's filter fold, and a gentle reveal of cards
 | as they scroll into view. Everything here is an enhancement - without
 | JavaScript the menu is the scrolling category row, the filters are open and
 | every card is visible.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var header = document.querySelector('.shop-header');
    var toggle = document.querySelector('[data-shop-menu-toggle]');
    var narrow = window.matchMedia('(max-width: 860px)');

    /* ------------------------------------------------------------ phone menu */
    function setMenu(open) {
        if (!header || !toggle) return;
        header.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
        document.body.classList.toggle('shop-menu-open', open && narrow.matches);
    }

    if (toggle && header) {
        toggle.addEventListener('click', function () {
            setMenu(!header.classList.contains('is-open'));
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && header.classList.contains('is-open')) {
                setMenu(false);
                toggle.focus();
            }
        });

        document.addEventListener('click', function (e) {
            if (!header.classList.contains('is-open')) return;
            if (header.contains(e.target)) {
                if (e.target.closest('a[href]')) setMenu(false);
                return;
            }
            setMenu(false);
        });

        var onChange = function () { if (!narrow.matches) setMenu(false); };
        if (narrow.addEventListener) narrow.addEventListener('change', onChange);
        else if (narrow.addListener) narrow.addListener(onChange);
    }

    /* ------------------------------------------------ header shadow on scroll */
    if (header) {
        var ticking = false;
        var onScroll = function () {
            ticking = false;
            header.classList.toggle('is-scrolled', window.scrollY > 4);
        };
        window.addEventListener('scroll', function () {
            if (!ticking) { ticking = true; requestAnimationFrame(onScroll); }
        }, { passive: true });
        onScroll();
    }

    /* ------------------------------- catalogue filters: closed on a phone */
    var fold = document.querySelector('[data-shop-filters]');
    if (fold) {
        var active = /[?&](q|brand_id|min_price|max_price|sort)=[^&]+/.test(window.location.search);
        var sync = function () { fold.open = !narrow.matches || active; };
        sync();
        if (narrow.addEventListener) narrow.addEventListener('change', sync);
    }

    /* ----------------------------------------------------- scroll reveal */
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!reduce && 'IntersectionObserver' in window) {
        var targets = document.querySelectorAll('.shop-card, .shop-home-category, .shop-home-section-heading, .shop-panel');
        if (targets.length) {
            root.classList.add('shop-reveal');
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) {
                    if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
                });
            }, { rootMargin: '0px 0px -6% 0px', threshold: 0.05 });
            targets.forEach(function (el, i) {
                el.style.setProperty('--reveal-delay', Math.min(i % 6, 5) * 40 + 'ms');
                io.observe(el);
            });
        }
    }
})();
