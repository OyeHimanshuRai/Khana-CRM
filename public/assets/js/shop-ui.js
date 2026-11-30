/*
 | Storefront behaviour that is not about the cart's arithmetic: the phone menu, the header that tucks away
 | while reading, the account menu, the cart badge that answers an "Add", the product photo switcher, the
 | filter fold, and a gentle reveal of cards as they scroll in. Everything is an enhancement - without
 | JavaScript the category row scrolls, the filters are open, every card is visible and forms post normally.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var header = document.querySelector('[data-shop-header]');
    var toggle = document.querySelector('[data-shop-menu-toggle]');
    var narrow = window.matchMedia('(max-width: 860px)');
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ------------------------------------------------------------ phone menu */
    function setMenu(open) {
        if (!header || !toggle) return;
        header.classList.toggle('is-open', open);
        if (open) header.classList.remove('is-hidden');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
        document.body.classList.toggle('shop-menu-open', open && narrow.matches);
    }

    if (toggle && header) {
        toggle.addEventListener('click', function () { setMenu(!header.classList.contains('is-open')); });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && header.classList.contains('is-open')) { setMenu(false); toggle.focus(); }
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
        if (narrow.addEventListener) narrow.addEventListener('change', onChange); else if (narrow.addListener) narrow.addListener(onChange);
    }

    /* ----------------- header: a shadow once scrolled, tucked away while reading down on a phone */
    if (header) {
        var lastY = window.scrollY;
        var ticking = false;
        var onScroll = function () {
            ticking = false;
            var y = window.scrollY;
            header.classList.toggle('is-scrolled', y > 4);
            if (narrow.matches && !header.classList.contains('is-open')) {
                if (y > lastY + 6 && y > 140) header.classList.add('is-hidden');
                else if (y < lastY - 6 || y < 80) header.classList.remove('is-hidden');
            } else {
                header.classList.remove('is-hidden');
            }
            lastY = y;
        };
        window.addEventListener('scroll', function () { if (!ticking) { ticking = true; requestAnimationFrame(onScroll); } }, { passive: true });
        onScroll();
    }

    /* ------------------------------------------- the account menu closes on an outside tap */
    var account = document.querySelector('[data-shop-account]');
    if (account) {
        document.addEventListener('click', function (e) { if (!account.contains(e.target)) account.open = false; });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') account.open = false; });
    }

    /* ----------------------- the search icon on a phone: jump to the search box if this page has one */
    var searchToggle = document.querySelector('[data-shop-search-toggle]');
    if (searchToggle) {
        searchToggle.addEventListener('click', function (e) {
            var box = document.querySelector('.shop-toolbar-search input');
            if (box) { e.preventDefault(); box.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' }); box.focus({ preventScroll: true }); }
        });
    }

    /* ------------------------------------------ catalogue filters: close the panel on an outside tap */
    var fold = document.querySelector('[data-shop-filters]');
    if (fold) {
        document.addEventListener('click', function (e) { if (fold.open && !fold.contains(e.target)) fold.open = false; });
    }

    /* ---------------------------------- the cart answers an "Add": badge count, a bump, a tick on the button */
    document.addEventListener('ajax:success', function (e) {
        var form = e.target;
        if (!form || !form.getAttribute || !/cart\/add/.test(form.getAttribute('action') || '')) return;

        var count = e.detail && e.detail.data && typeof e.detail.data.count !== 'undefined' ? e.detail.data.count : null;
        if (count !== null) {
            document.querySelectorAll('[data-shop-cart-count]').forEach(function (badge) {
                badge.textContent = count;
                badge.hidden = Number(count) < 1;
                badge.classList.remove('is-bump');
                void badge.offsetWidth;
                badge.classList.add('is-bump');
            });
        }

        var button = form.querySelector('.shop-add, .shop-btn');
        if (button && button.classList.contains('shop-add')) {
            button.classList.add('is-done');
            var label = button.querySelector('span');
            var old = label ? label.textContent : null;
            if (label) label.textContent = 'Added';
            window.setTimeout(function () { button.classList.remove('is-done'); if (label && old) label.textContent = old; }, 1600);
        }
    });

    /* ------------------------------------------------------ product page: switch the big photo */
    var gallery = document.querySelector('[data-shop-gallery]');
    if (gallery) {
        var main = gallery.querySelector('[data-shop-gallery-main]');
        gallery.querySelectorAll('[data-shop-thumb]').forEach(function (thumb) {
            thumb.addEventListener('click', function () {
                if (!main) return;
                main.src = thumb.getAttribute('data-shop-thumb');
                gallery.querySelectorAll('[data-shop-thumb]').forEach(function (t) { t.classList.toggle('is-active', t === thumb); });
            });
        });
    }

    /* ----------------------------------------------------- scroll reveal */
    if (!reduce && 'IntersectionObserver' in window) {
        var targets = document.querySelectorAll('.shop-card, .shop-home-category, .shop-home-section-heading, .shop-way, .shop-cta, .shop-pdp-info > *, .shop-panel');
        if (targets.length) {
            root.classList.add('shop-reveal');
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) {
                    if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
                });
            }, { rootMargin: '0px 0px -6% 0px', threshold: 0.05 });
            targets.forEach(function (el, i) {
                el.style.setProperty('--reveal-delay', Math.min(i % 6, 5) * 45 + 'ms');
                io.observe(el);
            });
        }
    }
})();
