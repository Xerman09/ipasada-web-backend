/*
 * Sets class="dark" on <html> before the page paints, so there is no white flash.
 * A plain file (not inline) because the Content Security Policy blocks inline scripts.
 * Choice is stored in localStorage: 'light', 'dark' or 'system'. Keep the default and key in sync
 * with resources/js/components/theme.js.
 */
(function () {
    var choice = 'system';
    try { choice = localStorage.getItem('itrike.portal.theme') || 'system'; } catch (e) {}
    var dark = choice === 'dark' || (choice === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
})();
