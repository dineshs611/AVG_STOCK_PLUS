/* AVG STOCK PLUS Firebase background notification worker - v20261108-2 */

importScripts('https://www.gstatic.com/firebasejs/11.10.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/11.10.0/firebase-messaging-compat.js');

firebase.initializeApp({
  apiKey: 'AIzaSyB1qAsVQATVlJtTvxIITSjEpejaKg3gU4U',
  authDomain: 'agilavetri-groups.firebaseapp.com',
  projectId: 'agilavetri-groups',
  storageBucket: 'agilavetri-groups.firebasestorage.app',
  messagingSenderId: '542813694355',
  appId: '1:542813694355:web:9009be9080c77135f52066',
  measurementId: 'G-VMM0FKQC82'
});

const messaging = firebase.messaging();

messaging.onBackgroundMessage(function(payload) {
  const n = payload.notification || {};
  const data = payload.data || {};

  const title = n.title || 'AVG STOCK PLUS';

  const options = {
    body: n.body || 'New approval request',
    icon: n.icon || '/collection/assets/agilavetri-logo.png',
    badge: '/collection/assets/agilavetri-logo.png',
    data: {
      url: data.url || data.click_action || '/collection/cash_approvals.php'
    },
    tag: 'agilavetri-approval',
    renotify: true
  };

  return self.registration.showNotification(title, options);
});

self.addEventListener('notificationclick', function(event) {
  event.notification.close();

  const url =
    event.notification &&
    event.notification.data &&
    event.notification.data.url
      ? event.notification.data.url
      : '/collection/cash_approvals.php';

  event.waitUntil(
    clients.matchAll({
      type: 'window',
      includeUncontrolled: true
    }).then(function(list) {
      for (const client of list) {
        if ('focus' in client) {
          try {
            client.navigate(url);
          } catch (e) {}

          return client.focus();
        }
      }

      return clients.openWindow(url);
    })
  );
});
