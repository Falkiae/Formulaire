/* Finances → Recettes : « Copier », et « Voir les tickets » qui ouvre le jour. */
(function () {
  "use strict";

  document.addEventListener("click", function (e) {
    var btn = e.target.closest("[data-copy]");
    if (btn) { copy(btn); return; }
    var link = e.target.closest("[data-day]");
    if (link && open(link.getAttribute("data-day"))) e.preventDefault();
  });

  function copy(btn) {
    var text = btn.getAttribute("data-copy"), label = btn.querySelector("span");
    function done() {
      label.textContent = "Copié";
      btn.classList.add("is-done");
    }
    function old() {
      var f = document.createElement("textarea");
      f.value = text;
      f.style.cssText = "position:fixed;top:0;opacity:0";
      document.body.appendChild(f);
      f.select();
      try { if (document.execCommand("copy")) done(); } catch (err) { /* à recopier à la main */ }
      f.remove();
      btn.focus();
    }
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, old);
    else old();
  }

  function open(id) {
    var day = id && document.getElementById(id);
    if (!day) return false;
    day.open = true;
    day.scrollIntoView({ block: "nearest" });
    day.querySelector("summary").focus({ preventScroll: true });
    return true;
  }

  if (location.hash.indexOf("#jour-") === 0) open(location.hash.slice(1));
})();
