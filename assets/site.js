'use strict';
const SERVER_ADDRESS = '82.153.202.217:19132';
const toast = document.getElementById('toast');
let toastTimer;
document.querySelectorAll('[data-launch-game]').forEach(button => {
  button.addEventListener('click', () => {
    notify('Opening Minecraft Bedrock. If it does not open, copy the server address and add it in Minecraft.');
    try {
      window.location.assign(`minecraft://?addExternalServer=GoldCraft%7C${SERVER_ADDRESS}`);
    } catch {
      notify('Minecraft could not be opened. Copy the server address and add it in Minecraft Bedrock.');
    }
  });
});
function notify(message) {
  toast.textContent = message;
  toast.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { toast.hidden = true; }, 4500);
}
document.getElementById('copy-ip').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(SERVER_ADDRESS);
    notify('Server address copied. See you in GoldCraft!');
  } catch {
    notify(`Copy this address: ${SERVER_ADDRESS}`);
  }
});
let checking = false;
async function fetchServerStatus() {
  if (checking || document.hidden) return;
  checking = true;
  try {
    const response = await fetch(`https://api.mcstatus.io/v2/status/bedrock/${SERVER_ADDRESS}`, { signal: AbortSignal.timeout(10000) });
    if (!response.ok) throw new Error('Status service unavailable');
    const data = await response.json();
    if (typeof data.online !== 'boolean') throw new Error('Invalid status response');
    const online = data.online;
    const players = online && Number.isInteger(data.players?.online) && data.players.online >= 0 ? data.players.online : null;
    document.getElementById('server-status').textContent = online ? 'GOLDCRAFT NETWORK / ONLINE' : 'GOLDCRAFT NETWORK / OFFLINE';
    document.getElementById('status-dot').dataset.state = online ? 'online' : 'offline';
    document.getElementById('stat-state').textContent = online ? 'Online' : 'Offline';
    document.getElementById('stat-players').textContent = players ?? (online ? '—' : '0');
    document.getElementById('online-count').textContent = players ?? (online ? '—' : '0');
    document.getElementById('online-label').textContent = online ? (players === null ? 'PLAYER COUNT UNAVAILABLE' : 'PLAYERS ONLINE') : 'SERVER OFFLINE';
    document.getElementById('status-description').textContent = online ? 'Your adventure is one click away' : 'Check back soon for your next adventure';
  } catch {
    document.getElementById('server-status').textContent = 'GOLDCRAFT NETWORK / STATUS UNKNOWN';
    document.getElementById('status-dot').dataset.state = 'unknown';
    document.getElementById('stat-state').textContent = 'Unknown';
    document.getElementById('stat-players').textContent = '—';
    document.getElementById('online-count').textContent = '—';
    document.getElementById('online-label').textContent = 'PLAYER COUNT UNAVAILABLE';
    document.getElementById('status-description').textContent = 'Status service could not be reached';
  } finally { checking = false; }
}
fetchServerStatus();
setInterval(fetchServerStatus, 30000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) fetchServerStatus(); });
