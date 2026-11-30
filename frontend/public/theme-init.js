// Tema ilk boyamadan önce uygulanır (CSP: satır içi betik yok, bu dosya 'self' kaynağından yüklenir).
(function () {
  try {
    var t = localStorage.getItem('p360.theme');
    var dark = t === 'dark' || ((!t || t === 'system') && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (dark) document.documentElement.classList.add('dark');
  } catch (e) { /* depolama kapalı olabilir */ }
})();
