// Sets the saved language and direction before the first paint, so an RTL
// reader does not see the page flip. A file, not an inline script: the hub's
// Content-Security-Policy allows scripts from 'self' only.
(function () {
  try {
    var l = localStorage.getItem('digiwp.lang');
    if (l) {
      document.documentElement.lang = l;
      document.documentElement.dir = l === 'fa' || l === 'ar' ? 'rtl' : 'ltr';
    }
  } catch (e) {}
})();
