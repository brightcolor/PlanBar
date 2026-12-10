// Admin-Bereich: Zeilen hinzufügen, Optionsfeld je nach Typ ein-/ausblenden, Rückfragen vor dem Löschen.
(function () {
  'use strict';
  var zaehler = 1000;

  function optionenUmschalten(karte) {
    var typ = karte.querySelector('[data-typ]');
    var optionen = karte.querySelector('[data-optionen]');
    if (!typ || !optionen) return;
    optionen.hidden = ['auswahl', 'optionen', 'mehrfach'].indexOf(typ.value) === -1;
  }

  document.addEventListener('click', function (ev) {
    var knopf = ev.target.closest('[data-hinzufuegen]');
    if (knopf) {
      var art = knopf.getAttribute('data-hinzufuegen');
      var vorlage = document.getElementById('vorlage-' + art);
      var ziel = document.querySelector('[data-zeilen="' + art + '"]');
      if (!vorlage || !ziel) return;
      var html = vorlage.innerHTML.replace(/__I__/g, String(zaehler++));
      ziel.insertAdjacentHTML('beforeend', html);
      var neu = ziel.lastElementChild;
      var erstes = neu && neu.querySelector('input:not([type=hidden]), select');
      if (erstes) erstes.focus();
      return;
    }
    var gefahr = ev.target.closest('[data-bestaetigen]');
    if (gefahr && !window.confirm(gefahr.getAttribute('data-bestaetigen'))) {
      ev.preventDefault();
    }
  });

  document.addEventListener('change', function (ev) {
    if (ev.target.matches('[data-typ]')) {
      optionenUmschalten(ev.target.closest('[data-feld]'));
    }
    // „Datum bis“ mit „Datum von“ vorbelegen
    if (ev.target.matches('input[name$="[datum_von]"]')) {
      var bis = ev.target.closest('tr').querySelector('input[name$="[datum_bis]"]');
      if (bis && (!bis.value || bis.value < ev.target.value)) bis.value = ev.target.value;
    }
  });

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-feld]').forEach(optionenUmschalten);
  });
})();
