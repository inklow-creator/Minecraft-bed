(() => {
  const themeButton = document.querySelector('.gc-theme-toggle');
  const updateThemeButton = () => {
    const dark = document.documentElement.dataset.theme === 'dark';
    if (themeButton) { themeButton.textContent = dark ? 'Light theme' : 'Dark theme'; themeButton.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme'); themeButton.setAttribute('aria-pressed', String(dark)); }
  };
  updateThemeButton();
  themeButton?.addEventListener('click', () => {
    const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme;
    document.getElementById('gc-light-theme').disabled = theme === 'dark';
    try { localStorage.setItem('goldcraft-theme', theme); } catch (_) {}
    updateThemeButton();
  });
  document.getElementById('server-select')?.addEventListener('change', event => event.currentTarget.form.requestSubmit());
  const hub = document.querySelector('[data-server]');
  if (!hub) return;
  const server = hub.dataset.server;
  const note = document.querySelector('[data-live-note]');
  const set = (key, value) => document.querySelectorAll(`[data-live="${key}"]`).forEach(el => { el.textContent = value; });
  const bytes = n => n == null ? '—' : (n / 1048576).toFixed(1) + ' MiB';
  const consoleBox = document.querySelector('[data-console]');
  let sessionExpired = false;
  const expireSession = () => {
    if (sessionExpired) return;
    sessionExpired = true;
    set('state', 'Sign in required');
    ['cpu','memory','disk','network','uptime'].forEach(key => set(key,'—'));
    note.textContent = 'Your staff session expired. Sign in again before using server controls.';
    if (consoleBox) consoleBox.textContent = 'Your staff session expired. Sign in again to reconnect.';
    document.querySelectorAll('form[method="post"] button').forEach(button => { button.disabled = true; });
    const notice = document.createElement('div');
    notice.className = 'gc-notice gc-notice-error'; notice.setAttribute('role','alert');
    notice.append('Your staff session expired. ');
    const link = document.createElement('a'); link.href = 'login.php'; link.textContent = 'Sign in again →';
    notice.append(link); hub.before(notice);
    const connection = document.querySelector('[data-connection-label]');
    if (connection) { connection.textContent = 'Sign in required'; connection.closest('.gc-connection').classList.remove('is-connected'); }
  };
  async function poll(consoleOnly = false) {
    if (sessionExpired) return;
    if (document.hidden) { setTimeout(() => poll(consoleOnly), 5000); return; }
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 20000);
    try {
      const response = await fetch(`panel-live.php?server=${encodeURIComponent(server)}${consoleOnly ? '&console=1' : ''}`, {signal:controller.signal,cache:'no-store',credentials:'same-origin'});
      if (response.status === 401) { expireSession(); return; }
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Connection unavailable');
      if (consoleOnly) {
        const bottom = consoleBox.scrollHeight - consoleBox.scrollTop - consoleBox.clientHeight < 40;
        consoleBox.textContent = data.lines.length ? data.lines.map(line => line.replace(/\[(\d{2}):(\d{2}):(\d{2})\]/g, (_, h, m, sec) => `[${Number(h)%12 || 12}:${m}:${sec} ${Number(h)<12 ? 'AM' : 'PM'}]`)).join('\n') : 'Connected. No console output available yet.';
        if (bottom) consoleBox.scrollTop = consoleBox.scrollHeight;
      } else {
        const r = data.resources;
        set('state', {running:'Running',offline:'Offline',starting:'Starting',stopping:'Stopping'}[data.state]);
        hub.dataset.state = data.state;
        const connection = document.querySelector('[data-connection-label]');
        if (connection) { connection.textContent = 'Connected'; connection.closest('.gc-connection').classList.add('is-connected'); }
        set('cpu',r.cpu_absolute == null ? '—' : Number(r.cpu_absolute).toFixed(1)+'%');
        set('memory',bytes(r.memory_bytes)); set('disk',bytes(r.disk_bytes));
        set('network',bytes(r.network_rx_bytes)+' ↓ / '+bytes(r.network_tx_bytes)+' ↑');
        const sec = Math.floor((r.uptime || 0)/1000);
        set('uptime',`${Math.floor(sec/3600)}h ${Math.floor(sec%3600/60)}m ${sec%60}s`);
        note.textContent = `Live · ${new Date(data.checked_at).toLocaleTimeString('en-US', {timeZone:'Asia/Riyadh',hour:'numeric',minute:'2-digit',second:'2-digit',hour12:true})}${['starting','stopping'].includes(data.state) ? ((r.uptime || 0) > 120000 ? ' · Transition delayed: check the panel startup detection and stop command.' : ' · Waiting for Pterodactyl to confirm the transition.') : ''}`;
      }
    } catch (error) {
      if (sessionExpired) return;
      if (consoleOnly) consoleBox.textContent = 'Live console connection unavailable. Use Open Pterodactyl below to view server output.';
      else {set('state','Unavailable');['cpu','memory','disk','network','uptime'].forEach(k=>set(k,'—'));note.textContent='Live status unavailable. Retrying…';hub.dataset.state='unavailable';const connection=document.querySelector('[data-connection-label]');if(connection){connection.textContent='Unavailable';connection.closest('.gc-connection').classList.remove('is-connected');}}
    } finally { clearTimeout(timeout);if (!sessionExpired) setTimeout(()=>poll(consoleOnly),consoleOnly ? 12000 : 5000); }
  }
  poll(); if (consoleBox) poll(true);
})();
