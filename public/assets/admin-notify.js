/*
 * Interrupteur « Notifications au client » d'un formulaire : son texte dit ce
 * que le client reçoit, ou pas. L'événement « kn:notify » prévient le reste de
 * la page (aperçu des dates, nouvelle prestation).
 */
(function () {
  "use strict";

  document.querySelectorAll("[data-kn-notify]").forEach(function (box) {
    var input = box.querySelector('input[type="checkbox"]');
    var text = box.querySelector("[data-ntf-text]");
    function sync() {
      box.classList.toggle("is-off", !input.checked);
      text.textContent = box.getAttribute(input.checked ? "data-on" : "data-off");
      document.dispatchEvent(new CustomEvent("kn:notify", { detail: { on: input.checked } }));
    }
    input.addEventListener("change", sync);
    box.addEventListener("kn:notify-sync", sync);
    sync();
  });
})();
