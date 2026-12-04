// Runs before first paint (no flash of the wrong theme or direction).
// Reads only UI preferences; never anything sensitive.
(function () {
  var d = document.documentElement;
  var lang = 'ar';
  var theme = 'system';
  try {
    var l = localStorage.getItem('waffrli.language');
    if (l === 'ar' || l === 'en') lang = l;
    var t = localStorage.getItem('waffrli.theme');
    if (t === 'light' || t === 'dark' || t === 'system') theme = t;
  } catch (e) {
    // storage blocked: keep defaults
  }
  if (theme === 'system') {
    theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  d.lang = lang;
  d.dir = lang === 'ar' ? 'rtl' : 'ltr';
  d.dataset.theme = theme;
  d.style.colorScheme = theme;
})();
