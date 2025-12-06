// Service Worker для Firebase Cloud Messaging
importScripts('https://www.gstatic.com/firebasejs/12.6.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/12.6.0/firebase-messaging-compat.js');

const firebaseConfig = {
    apiKey: "AIzaSyBuhEHCX044U8IGNA7dtQG9YTP4A6fmE5E",
    authDomain: "counter-191bc.firebaseapp.com",
    projectId: "counter-191bc",
    storageBucket: "counter-191bc.firebasestorage.app",
    messagingSenderId: "940422977734",
    appId: "1:940422977734:web:47b6b19058eef9bd4c5fc7"
};

firebase.initializeApp(firebaseConfig);

const messaging = firebase.messaging();

// Обработка фоновых сообщений
messaging.onBackgroundMessage((payload) => {
    console.log('[firebase-messaging-sw.js] Received background message ', payload);
    
    const notificationTitle = payload.notification.title || 'Учет 19';
    const notificationOptions = {
        body: payload.notification.body || 'Новое уведомление',
        icon: payload.notification.icon || '/favicon.svg',
        badge: '/favicon.svg',
        tag: 'fcm-notification',
        requireInteraction: false
    };

    return self.registration.showNotification(notificationTitle, notificationOptions);
});

