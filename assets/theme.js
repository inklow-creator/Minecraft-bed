(() => {
  let theme = 'light';
  try { theme = localStorage.getItem('goldcraft-theme') || 'light'; } catch (_) {}
  document.documentElement.dataset.theme = theme === 'dark' ? 'dark' : 'light';
  const sheet = document.getElementById('gc-light-theme');
  if (sheet) sheet.disabled = theme === 'dark';
})();
