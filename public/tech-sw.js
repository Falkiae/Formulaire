/* Keepnew — service worker de l'app technicien (PWA).
 * Cache la coquille statique pour un démarrage rapide et un mode dégradé hors
 * ligne. Les données (planning, jobs) restent réseau-first : on ne sert pas de
 * données périmées sur le terrain. */
"use strict";

const CACHE = "kn-tech-v3";
const SHELL = ["/assets/design-tokens.css", "/assets/tech.css", "/assets/tech.js", "/assets/vendor/qrcode/qrcode.js", "/tech.webmanifest"];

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
