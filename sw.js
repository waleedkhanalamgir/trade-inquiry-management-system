/*
 * Service worker for desktop notifications.
 * The browser keeps this small script alive in the background, so it can
 * show a pop-up even when no IMS tab is open. It must sit in the IMS root
 * folder so it covers every IMS page.
 */
self.addEventListener('push', function (event) {
    var data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : '' }; }
    event.waitUntil(self.registration.showNotification(data.title || 'Trade IMS', {
        body: data.body || 'You have a new notification.',
        data: { url: data.url || './notifications.php' },
        requireInteraction: false
    }));
});

// Clicking the pop-up opens (or focuses) the related page.
self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = new URL(event.notification.data.url, self.registration.scope).href;
    event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
        for (var i = 0; i < list.length; i++) {
            if (list[i].url === url && 'focus' in list[i]) return list[i].focus();
        }
        return clients.openWindow(url);
    }));
});
