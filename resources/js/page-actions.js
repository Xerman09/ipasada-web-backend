/**
 * Page actions without inline JavaScript, so the Content Security Policy can forbid inline
 * handlers (onclick="..."). One listener per event, on the whole document:
 *
 *   <form data-confirm="Delete this draft?">     asks first; Cancel stops the submit
 *   <button data-confirm="Discard this draft?">  asks first; Cancel stops the click
 *   <select data-autosubmit>                     submits its form when changed
 *   <button data-print>                          opens the print dialog
 *
 * Loaded by app.js and on its own by the print-only pages (reports, posters).
 */
document.addEventListener(
    'submit',
    (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    },
    true,
);

document.addEventListener(
    'click',
    (event) => {
        const el = event.target instanceof Element ? event.target.closest('[data-confirm]:not(form), [data-print]') : null;
        if (!el) return;
        if (el.hasAttribute('data-print')) {
            event.preventDefault();
            window.print();
        } else if (!window.confirm(el.dataset.confirm)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    },
    true,
);

document.addEventListener('change', (event) => {
    const el = event.target;
    if (el instanceof HTMLElement && el.hasAttribute('data-autosubmit') && el.form) {
        el.form.requestSubmit();
    }
});
