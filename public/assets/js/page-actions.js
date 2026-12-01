/*
|------------------------------------------------------------------------------
| Small page actions, as data attributes
|------------------------------------------------------------------------------
| The pages used to carry these as inline handlers (onclick="..." onsubmit="..."). A Content-Security-Policy that
| allows inline handlers allows injected ones too, so the pages now say WHAT they want in a data attribute and
| this one script does it:
|
|   data-confirm="Sure?"            on a form (asks before it is submitted) or a button / link (asks before the click)
|   data-prompt-reason="Why?"       on a form: asks for a reason and puts it in the form's [name=reason] field
|   data-prompt-submit="form-id"    on a button / link: asks (data-prompt) for a reason, fills that form's
|                                   [name=reason] and submits it
|   data-autosubmit[="request"]     on a field: submits its form when it changes ("request" runs the form's
|                                   submit handlers, e.g. the AJAX one; the default submits it natively)
|   data-print / data-print-on-load print the page, on click / once loaded
|   data-reload                     reload the page on click
|   data-reload-on-success          on an AJAX form: reload the page when it succeeds
|   data-scroll-to="element-id"     scroll that element into view
|   data-step="up|down"             step the neighbouring number field (the quantity buttons)
|   data-wishlist-url="..."         toggle a dish on the wishlist
|
| Capture phase for the questions, so a "No" stops the form before the AJAX handler in app.js ever sees it.
*/
(function (window, document) {
    'use strict';

    function stop(e) { e.preventDefault(); e.stopImmediatePropagation(); }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute) { return; }

        if (form.hasAttribute('data-confirm') && !window.confirm(form.getAttribute('data-confirm'))) { stop(e); return; }

        if (form.hasAttribute('data-prompt-reason')) {
            var reason = window.prompt(form.getAttribute('data-prompt-reason'));
            if (!reason) { stop(e); return; }
            var field = form.querySelector('[name=reason]');
            if (field) { field.value = reason; }
        }
    }, true);

    document.addEventListener('click', function (e) {
        var target = e.target.closest ? e.target : e.target.parentElement;
        if (!target) { return; }

        var ask = target.closest('[data-confirm]');
        if (ask && ask.tagName !== 'FORM' && !window.confirm(ask.getAttribute('data-confirm'))) { stop(e); return; }

        var promptSubmit = target.closest('[data-prompt-submit]');
        if (promptSubmit) {
            e.preventDefault();
            var why = window.prompt(promptSubmit.getAttribute('data-prompt') || 'Reason?');
            var form = document.getElementById(promptSubmit.getAttribute('data-prompt-submit'));
            if (why && form) {
                var input = form.querySelector('[name=reason]');
                if (input) { input.value = why; }
                if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
            }
            return;
        }

        if (target.closest('[data-print]')) { window.print(); return; }
        if (target.closest('[data-reload]')) { window.location.reload(); return; }

        var scroll = target.closest('[data-scroll-to]');
        if (scroll) {
            var el = document.getElementById(scroll.getAttribute('data-scroll-to'));
            if (el) { el.scrollIntoView({ behavior: 'smooth' }); }
            return;
        }

        var step = target.closest('[data-step]');
        if (step) {
            var number = step.getAttribute('data-step') === 'down' ? step.nextElementSibling : step.previousElementSibling;
            if (number && number.stepUp) { if (step.getAttribute('data-step') === 'down') { number.stepDown(); } else { number.stepUp(); } }
            return;
        }

        var wish = target.closest('[data-wishlist-url]');
        if (wish) {
            var meta = document.querySelector('meta[name="csrf-token"]');
            window.fetch(wish.getAttribute('data-wishlist-url'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '', 'Accept': 'application/json' }
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (window.Toast && d && d.message) { window.Toast.success(d.message); }
            }).catch(function () { /* the heart simply does not change */ });
        }
    }, true);

    document.addEventListener('change', function (e) {
        var field = e.target.closest ? e.target.closest('[data-autosubmit]') : null;
        if (!field || !field.form) { return; }

        if (field.getAttribute('data-autosubmit') === 'request' && field.form.requestSubmit) { field.form.requestSubmit(); } else { field.form.submit(); }
    });

    document.addEventListener('ajax:success', function (e) {
        if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-reload-on-success')) { window.location.reload(); }
    });

    if (document.querySelector('[data-print-on-load]')) {
        window.addEventListener('load', function () { window.print(); });
    }
})(window, document);
