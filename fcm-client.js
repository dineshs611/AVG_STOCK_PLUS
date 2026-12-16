(function () {
  'use strict';

  const FIREBASE_CONFIG = {
    apiKey: 'AIzaSyB1qAsVQATVlJtTvxIITSjEpejaKg3gU4U',
    authDomain: 'agilavetri-groups.firebaseapp.com',
    projectId: 'agilavetri-groups',
    storageBucket: 'agilavetri-groups.firebasestorage.app',
    messagingSenderId: '542813694355',
    appId: '1:542813694355:web:9009be9080c77135f52066',
    measurementId: 'G-VMM0FKQC82'
  };

  const VAPID_KEY = window.AGILAVETRI_FCM_VAPID_KEY || '';
  const SW_URL = '/collection/firebase-messaging-sw.js?v=20261108-2';
  const SW_SCOPE = '/collection/';

  function setStatus(text) {
    const el = document.getElementById('notification-enable');
    if (el) {
      el.title = text;
      el.setAttribute('aria-label', text);
    }
  }

  function importScript(src) {
    return new Promise(function (resolve, reject) {
      const existing = document.querySelector('script[src="' + src + '"]');
      if (existing) {
        if (existing.dataset && existing.dataset.loaded === 'true') {
          resolve();
          return;
        }
        existing.addEventListener('load', resolve, { once: true });
        existing.addEventListener('error', reject, { once: true });
        return;
      }

      const s = document.createElement('script');
      s.src = src;
      s.dataset.loaded = 'false';
      s.onload = function () {
        s.dataset.loaded = 'true';
        resolve();
      };
      s.onerror = function () {
        reject(new Error('Could not load Firebase SDK: ' + src));
      };
      document.head.appendChild(s);
    });
  }

  async function waitForActive(registration) {
    if (registration.active) return registration;

    const worker = registration.installing || registration.waiting;
    if (!worker) {
      throw new Error('Service Worker registered but no active/installing worker was found.');
    }

    await new Promise(function (resolve, reject) {
      const timeout = setTimeout(function () {
        reject(new Error('Service Worker did not become active. Check /collection/firebase-messaging-sw.js.'));
      }, 15000);

      function check() {
        if (registration.active) {
          clearTimeout(timeout);
          resolve();
        }
      }

      worker.addEventListener('statechange', check);
      check();
    });

    return registration;
  }

  async function enableNotifications() {
    if (!window.isSecureContext) {
      alert('Notifications require HTTPS. Please open https://collection.vjtravels.online/');
      return;
    }

    if (!('Notification' in window) || !('serviceWorker' in navigator) || !('PushManager' in window)) {
      alert('This browser does not support web push notifications. Please use Chrome on Android.');
      return;
    }

    if (!VAPID_KEY) {
      alert('Firebase Web Push VAPID key is not configured. Please check config.php.');
      return;
    }

    try {
      setStatus('Requesting notification permission...');

      const permission = await Notification.requestPermission();
      if (permission !== 'granted') {
        setStatus('Notification permission was not granted.');
        return;
      }

      await Promise.all([
        importScript('https://www.gstatic.com/firebasejs/11.10.0/firebase-app-compat.js'),
        importScript('https://www.gstatic.com/firebasejs/11.10.0/firebase-messaging-compat.js')
      ]);

      if (!window.firebase.apps.length) {
        window.firebase.initializeApp(FIREBASE_CONFIG);
      }

      /*
       * The PHP project is inside /collection/. Remove an older Firebase
       * worker from the domain root if one was installed by an earlier build.
       * The old worker/app registration can cause Android PushManager
       * subscription failures after a Firebase Web App/VAPID key change.
       */
      const registrations = await navigator.serviceWorker.getRegistrations();
      await Promise.all(registrations.map(function (r) {
        const script = r && r.active && r.active.scriptURL ? r.active.scriptURL : '';
        if (script.indexOf('/firebase-messaging-sw.js') !== -1 && r.scope !== location.origin + '/collection/') {
          return r.unregister();
        }
        return Promise.resolve(false);
      }));

      const registration = await navigator.serviceWorker.register(SW_URL, {
        scope: SW_SCOPE,
        updateViaCache: 'none'
      });

      await registration.update();
      await waitForActive(registration);

      if (!registration.active) {
        throw new Error('No active Service Worker after registration.');
      }

      const messaging = window.firebase.messaging();

      // If Android Chrome still has a PushSubscription created with the old
      // VAPID key, remove it once and let Firebase create a fresh subscription.
      try {
        const pushManager = registration.pushManager;
        if (pushManager) {
          const existingSubscription = await pushManager.getSubscription();
          if (existingSubscription) {
            await existingSubscription.unsubscribe();
          }
        }
      } catch (subscriptionError) {
        console.warn('[AVG STOCK PLUS FCM] Existing push subscription cleanup skipped:', subscriptionError);
      }

      const token = await messaging.getToken({
        vapidKey: VAPID_KEY,
        serviceWorkerRegistration: registration
      });

      if (!token) {
        throw new Error('Firebase did not return a device token.');
      }

      const body = new URLSearchParams();
      body.set('token', token);

      const response = await fetch('fcm_register.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded'
        },
        body: body.toString(),
        credentials: 'same-origin'
      });

      const result = await response.json();

      if (!result.ok) {
        throw new Error(result.error || 'Could not save notification device.');
      }

      setStatus('Phone notifications are enabled.');

      const btn = document.getElementById('notification-enable');
      if (btn) btn.classList.add('notification-enabled');

      if (window.firebase.messaging.isSupported && window.firebase.messaging.isSupported()) {
        messaging.onMessage(function (payload) {
          const n = payload.notification || {};
          const data = payload.data || {};

          if (Notification.permission === 'granted') {
            const note = new Notification(
              n.title || 'AVG STOCK PLUS',
              {
                body: n.body || 'New approval request',
                icon: n.icon || '/collection/assets/agilavetri-logo.png',
                tag: 'agilavetri-approval'
              }
            );

            note.onclick = function () {
              window.focus();
              window.location.href =
                data.url ||
                data.click_action ||
                '/collection/cash_approvals.php';
            };
          }
        });
      }

    } catch (error) {
      console.error('[AVG STOCK PLUS FCM]', error);
      setStatus('Notification setup failed.');
      const message = error && error.message ? error.message : String(error);
      const lower = message.toLowerCase();
      if (lower.indexOf('pushmanager') !== -1 || lower.indexOf('subscription') !== -1) {
        alert('Notification setup failed on this phone. Please reload Chrome, open the site again, tap the bell, and allow notifications. If it still fails, clear site data for collection.vjtravels.online and try once more.\n\n' + message);
      } else {
        alert('Notification setup failed: ' + message);
      }
    }
  }

  window.agilavetriEnableNotifications = enableNotifications;

  document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('notification-enable');
    if (!btn) return;

    if (
      'Notification' in window &&
      Notification.permission === 'granted'
    ) {
      btn.classList.add('notification-enabled');
    }
  });
})();
