(function () {
  "use strict";

  var done = false;

  // Carte des rendez-vous du jour. Avec data-lazy, elle n'est dessinée qu'à
  // l'ouverture (bouton « Carte ») : Leaflet a besoin d'un conteneur visible
  // pour calculer sa taille.
  function init() {
    if (done) return;
    var el = document.getElementById("kn-schedule-map");
    if (!el || !window.L || el.offsetParent === null) return;
    var jobs = [];
    try {
      jobs = JSON.parse(el.getAttribute("data-jobs") || "[]");
    } catch (e) {
      return;
    }
    if (jobs.length === 0) return;
    done = true;

    var map = window.L.map(el);
    window.L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      attribution: "&copy; OpenStreetMap",
      maxZoom: 19,
    }).addTo(map);

    var markers = jobs.map(function (j) {
      return window.L.marker([j.lat, j.lng]).bindPopup(j.label).addTo(map);
    });

    if (markers.length === 1) {
      map.setView([jobs[0].lat, jobs[0].lng], 14);
    } else {
      map.fitBounds(window.L.featureGroup(markers).getBounds(), { padding: [24, 24] });
    }
  }

  window.KeepnewScheduleMap = { init: init };

  document.addEventListener("DOMContentLoaded", function () {
    var el = document.getElementById("kn-schedule-map");
    if (el && !el.hasAttribute("data-lazy")) init();
  });
})();
