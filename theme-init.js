// Sets mode and language before the first paint (a file of its own instead of an inline script because of the CSP).
// The language comes from an old localStorage entry (the website then moves it into the cookie and deletes it), then from
// the cookie tl_lang shared with the PHP pages; same order as savedLang in src/lib/i18n/cookie.ts.
(function () {
	var root = document.documentElement;
	// The browser compares cookie paths character by character, and the server sets its cookies for /z%C3%A4hler. But Apache
	// redirects /zähler to /z%c3%a4hler/: load the page once more with uppercase hex digits. The marker prevents a loop if
	// something in front of the server always leads back to the lowercase ones; with storage blocked there is no reload.
	var path = location.pathname.replace(/%[0-9a-f]{2}/gi, function (hex) {
		return hex.toUpperCase();
	});
	try {
		if (path === location.pathname) {
			sessionStorage.removeItem('tl-reloaded');
		} else if (sessionStorage.getItem('tl-reloaded') !== path) {
			sessionStorage.setItem('tl-reloaded', path);
			// This page keeps running until the next one arrives; src/lib/i18n/index.ts must know that.
			root.dataset.reloading = '';
			location.replace(location.origin + path + location.search + location.hash);
		}
	} catch (e) {
		// storage blocked: the page stays under this spelling
	}
	var theme = null;
	var lang = null;
	try {
		theme = localStorage.getItem('tl-theme');
		lang = localStorage.getItem('tl-lang');
	} catch (e) {
		// storage blocked: system setting and browser language
	}
	if (lang !== 'de' && lang !== 'en') {
		var m = /(?:^|;\s*)tl_lang=(de|en)(?:;|$)/.exec(document.cookie);
		lang = m ? m[1] : null;
	}
	if (theme !== 'light' && theme !== 'dark') {
		try {
			theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
		} catch (e) {
			theme = 'light';
		}
	}
	if (lang !== 'de' && lang !== 'en') {
		lang = String(navigator.language || '').toLowerCase().indexOf('de') === 0 ? 'de' : 'en';
	}
	root.dataset.theme = theme;
	root.lang = lang;
	// Tab icon matching the mode (favicon.svg alone only follows the system setting).
	var icon = document.querySelector('link[rel="icon"]');
	if (icon) {
		icon.setAttribute('href', icon.getAttribute('href').replace(/favicon(-light|-dark)?\.svg$/, 'favicon-' + theme + '.svg'));
	}
})();
