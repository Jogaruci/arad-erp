// Service worker of the attendance app (/attend). It only makes the app installable and shows a short
// message when the phone is offline; check in / out always needs the server, nothing is cached or tracked.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', (event) => {
    if (event.request.mode !== 'navigate') return;
    event.respondWith(
        fetch(event.request).catch(
            () =>
                new Response(
                    '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:sans-serif;background:#0e7c86;color:#fff;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;text-align:center"><div><h2>No internet connection</h2><p>Check in / out needs a connection to the ERP.</p><button onclick="location.reload()" style="font-size:18px;padding:12px 24px;border-radius:12px;border:0">Try again</button></div>',
                    { headers: { 'Content-Type': 'text/html; charset=utf-8' } },
                ),
        ),
    );
});
