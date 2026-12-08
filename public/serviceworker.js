// GAIS tidak lagi dipasang sebagai PWA. Berkas ini sengaja dipertahankan supaya
// browser yang dulu sudah mendaftarkan service worker mengambil versi ini,
// menghapus cache lamanya, lalu melepas pendaftarannya sendiri.
self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names.filter((name) => name.startsWith('pwa-')).map((name) => caches.delete(name))))
            .then(() => self.registration.unregister())
    );
});
