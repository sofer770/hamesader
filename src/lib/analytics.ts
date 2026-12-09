/**
 * Anonymous usage counter for the admin page (admin.php on the site).
 * Sends: one "visit" per device per day (the first one carries where the person came from), one "install" per device,
 * one "register" per device (entered a name on the welcome screen) and one "open" per app launch.
 * Only a random device id is sent - no names, phone numbers or saved content.
 * The admin's own devices (marked when logging in to admin.php) are not counted.
 */
const SITE = (import.meta.env.VITE_SITE_URL as string | undefined)?.replace(/\/$/, '');
const KEY = 'hamesader.stats.v1';
const ADMIN_KEY = 'hamesader.stats.admin';

type Ev = 'visit' | 'install' | 'open' | 'register';

type Mode = 'web' | 'pwa' | 'android';

const isNativeApp = () => !!(window as unknown as { Capacitor?: { isNativePlatform?: () => boolean } }).Capacitor?.isNativePlatform?.();

function mode(): Mode {
  if (isNativeApp()) return 'android';
  try {
    if (window.matchMedia('(display-mode: standalone)').matches || (navigator as unknown as { standalone?: boolean }).standalone) return 'pwa';
  } catch {
    /* ignore */
  }
  return 'web';
}

function state(): { id: string; visit?: string; installed?: boolean; registered?: boolean } {
  try {
    const s = JSON.parse(localStorage.getItem(KEY) ?? 'null');
    if (s?.id) return s;
  } catch {
    /* ignore */
  }
  const id = Array.from(crypto.getRandomValues(new Uint8Array(12)), (b) => b.toString(16).padStart(2, '0')).join('');
  return { id };
}
function save(s: ReturnType<typeof state>) {
  try {
    localStorage.setItem(KEY, JSON.stringify(s));
  } catch {
    /* ignore */
  }
}

function isAdminDevice() {
  try {
    return localStorage.getItem(ADMIN_KEY) === '1';
  } catch {
    return false;
  }
}

/** Where a brand-new visitor came from: ?src= tag, the referring site, or a direct link (WhatsApp, a message, bookmarks). */
function source(m: Mode): string {
  try {
    const q = new URLSearchParams(location.search);
    const tag = (q.get('src') || q.get('utm_source') || '').toLowerCase().replace(/[^a-z0-9._-]/g, '').slice(0, 30);
    if (tag) return tag;
    if (m === 'android') return 'android';
    const ref = document.referrer ? new URL(document.referrer).hostname.replace(/^www\./, '') : '';
    if (ref && ref !== location.hostname.replace(/^www\./, '')) return ref.slice(0, 40);
    if (ref) return 'el-habriut.co.il';
  } catch {
    /* ignore */
  }
  return 'direct';
}

function endpoint(): string | null {
  if (isAdminDevice()) return null;
  if (isNativeApp()) return SITE ? `${SITE}/api/track.php` : null;
  // Count only on the real site, not in previews, local testing or the GitHub backup
  if (location.hostname !== 'el-habriut.co.il' && location.hostname !== 'www.el-habriut.co.il') return null;
  try {
    if (window.self !== window.top) return null;
  } catch {
    return null;
  }
  return `${location.origin}${import.meta.env.BASE_URL}api/track.php`;
}

function send(e: Ev, m: Mode, id: string, src?: string) {
  const url = endpoint();
  if (!url) return;
  const body = JSON.stringify(src ? { e, m, id, s: src } : { e, m, id });
  try {
    // text/plain keeps it a "simple" request (no CORS preflight from the Android app)
    if (navigator.sendBeacon?.(url, new Blob([body], { type: 'text/plain' }))) return;
  } catch {
    /* fall through */
  }
  fetch(url, { method: 'POST', body, headers: { 'Content-Type': 'text/plain' }, keepalive: true, mode: 'no-cors' }).catch(() => {});
}

export function initAnalytics() {
  if (!endpoint()) return;
  const today = new Date().toLocaleDateString('en-CA');
  const s = state();
  const m = mode();
  if (s.visit !== today) {
    // The very first visit of this device says where it came from
    send('visit', m, s.id, s.visit ? undefined : source(m));
    s.visit = today;
  }
  if (m !== 'web' && !s.installed) {
    send('install', m, s.id);
    s.installed = true;
  }
  send('open', m, s.id);
  save(s);
  // Installed from the browser's install prompt (counted right away, before the first launch)
  window.addEventListener('appinstalled', () => {
    const st = state();
    if (st.installed) return;
    send('install', 'pwa', st.id);
    st.installed = true;
    save(st);
  });
}

/** Counted once per device, when the person enters a name on the welcome screen. */
export function trackRegister() {
  if (!endpoint()) return;
  const s = state();
  if (s.registered) return;
  send('register', mode(), s.id);
  s.registered = true;
  save(s);
}
