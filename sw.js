// sw.js — WorkBoard AMS Service Worker
// Versi: 2.0 (Work-Break Alarm Push Notification support)
//
// Sengaja TIDAK cache index.html — app berbasis Supabase realtime,
// harus selalu ambil versi terbaru. Cache hanya bikin nyangkut di kode lama.
//
// Yang ditambahkan di v2: kemampuan tampilkan notifikasi sistem
// dari Work-Break Alarm, bahkan saat tab WorkBoard tidak aktif.

self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  event.respondWith(fetch(event.request));
});

// ── Work-Break Alarm: terima pesan dari tab, tampilkan notifikasi sistem ──
self.addEventListener('message', (event) => {
  const data = event.data;
  if (!data || data.type !== 'WBA_NOTIFY') return;

  const title = data.title || '⏰ WorkBoard Alarm';
  const body  = data.body  || '';
  const tag   = data.tag   || 'wba-alarm'; // tag sama = replace notif lama, tidak numpuk

  // Tampilkan notifikasi sistem
  event.waitUntil(
    self.registration.showNotification(title, {
      body,
      icon:  'icon-192.png',
      badge: 'icon-192.png',
      tag,
      renotify: true,          // bunyikan lagi meski tag sama
      requireInteraction: false,
    })
  );
});

// ── Push from server (To Do assigned / Work Talk message) ──
self.addEventListener('push', (event) => {
  let d = {};
  try { d = event.data ? event.data.json() : {}; } catch (e) { d = { title: 'WorkBoard', body: event.data ? event.data.text() : '' }; }
  event.waitUntil(
    self.registration.showNotification(d.title || 'WorkBoard', {
      body: d.body || '',
      icon: 'icon-192.png',
      badge: 'icon-192.png',
      tag: d.tag || 'wb-push',
      renotify: true,
      data: { url: d.url || '/' },
    })
  );
});

// Notification click → focus WorkBoard (or open it) at the right page
self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = new URL((event.notification.data && event.notification.data.url) || '/', self.registration.scope).href;
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
      for (const client of clientList) {
        if (client.url.startsWith(self.registration.scope) && 'focus' in client) {
          client.postMessage({ type: 'WB_OPEN', url: target });
          return client.focus();
        }
      }
      if (self.clients.openWindow) return self.clients.openWindow(target);
    })
  );
});
