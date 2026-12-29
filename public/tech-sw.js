/* Keepnew — service worker de l'app technicien (PWA) et des notifications
 * (app et bureau).
 * Cache la coquille statique pour un démarrage rapide et un mode dégradé hors
 * ligne. Les données (planning, jobs) restent réseau-first : on ne sert pas de
 * données périmées sur le terrain. */
"use strict";

const CACHE = "kn-tech-v6";
const SHELL = ["/assets/design-tokens.css", "/assets/tech.css", "/assets/tech.js", "/assets/push.css", "/assets/cloche.css", "/assets/push.js", "/assets/vendor/qrcode/qrcode.js", "/tech.webmanifest"];

self.addEventListener("install", function (event) {
  event.waitUntil(caches.open(CACHE).then(function (c) { return c.addAll(SHELL); }));
  self.skipWaiting();
});

self.addEventListener("activate", function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    })
  );
  self.clients.claim();
});

self.addEventListener("fetch", function (event) {
  const url = new URL(event.request.url);
  // Coquille statique : réseau d'abord (une mise à jour du style arrive tout
  // de suite), copie en cache pour le mode hors ligne.
  if (SHELL.indexOf(url.pathname) >= 0) {
    event.respondWith(
      fetch(event.request).then(function (r) {
        if (r.ok) { const copy = r.clone(); caches.open(CACHE).then(function (c) { c.put(event.request, copy); }); }
        return r;
      }).catch(function () { return caches.match(event.request, { ignoreSearch: true }); })
    );
    return;
  }
  // Pages/données : réseau d'abord, repli cache si hors ligne.
  if (event.request.method === "GET") {
    event.respondWith(
      fetch(event.request).catch(function () { return caches.match(event.request); })
    );
  }
});

// ---- Notifications --------------------------------------------------------
// Chaque message reçu doit en afficher une : sans cela, l'iPhone retire
// l'autorisation.
self.addEventListener("push", function (event) {
  let m = {};
  try { m = event.data ? event.data.json() : {}; } catch (e) { /* message illisible : texte par défaut */ }
  const jobs = [self.registration.showNotification(m.title || "Keepnew", {
    body: m.body || "Du nouveau dans votre planning.",
    tag: m.tag || "keepnew",
    renotify: true,
    lang: "fr",
    icon: "/assets/app-192.png",
    badge: "/assets/app-badge.png",
    data: { url: m.url || "/tech" },
  })];
  // Le chiffre sur l'icône de l'app, et sur la cloche d'une page ouverte.
  if (typeof m.count === "number" && self.navigator.setAppBadge) jobs.push(self.navigator.setAppBadge(m.count).catch(function () {}));
  jobs.push(self.clients.matchAll({ type: "window", includeUncontrolled: true }).then(function (list) {
    list.forEach(function (c) { c.postMessage("cloche"); });
  }));
  event.waitUntil(Promise.all(jobs));
});

self.addEventListener("notificationclick", function (event) {
  event.notification.close();
  const url = new URL((event.notification.data || {}).url || "/tech", self.location.origin).href;
  const phone = /iPhone|iPad|Android/.test(self.navigator.userAgent);
  event.waitUntil(self.clients.matchAll({ type: "window", includeUncontrolled: true }).then(function (list) {
    const same = list.find(function (c) { return c.url === url; });
    if (same) return same.focus();
    // Au bureau, un nouvel onglet : la page ouverte peut être en cours de
    // saisie. Sur un téléphone, l'app n'a qu'une fenêtre.
    if (phone && list.length > 0 && list[0].navigate) {
      return list[0].focus().then(function (c) { return (c || list[0]).navigate(url); })
        .catch(function () { return self.clients.openWindow(url); });
    }
    return self.clients.openWindow(url);
  }));
});
