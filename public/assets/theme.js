// Follows the device setting until the user picks a theme; the choice is kept in this browser.
(() => {
  const KEY = 'equinv.theme';
  const media = window.matchMedia('(prefers-color-scheme: dark)');
  const stored = () => { try { return localStorage.getItem(KEY); } catch (e) { return null; } };
  const apply = () => {
    const theme = stored() || (media.matches ? 'dark' : 'light');
    document.documentElement.setAttribute('data-bs-theme', theme);
    document.querySelectorAll('[data-theme-toggle]').forEach((b) => {
      b.textContent = theme === 'dark' ? 'Light mode' : 'Dark mode';
    });
  };
  apply();
  media.addEventListener('change', apply);
  document.addEventListener('DOMContentLoaded', apply);
  document.addEventListener('click', (e) => {
    if (!e.target.closest('[data-theme-toggle]')) return;
    const next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(KEY, next); } catch (err) { /* private mode */ }
    document.documentElement.setAttribute('data-bs-theme', next);
    e.target.closest('[data-theme-toggle]').textContent = next === 'dark' ? 'Light mode' : 'Dark mode';
  });
})();
