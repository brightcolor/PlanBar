// Terminauswahl: Tag und Monat im Kalender ohne Neuladen umschalten.
// Ohne JavaScript schicken dieselben Knöpfe das Formular ab und der Server zeigt den gewählten Tag.
(function () {
  'use strict';
  var wahl = document.querySelector('.terminwahl');
  if (!wahl) {
    return;
  }
  var schmal = window.matchMedia('(max-width: 620px)');

  function zeigeMonat(monat, fokus) {
    var neu = null;
    wahl.querySelectorAll('.monat').forEach(function (el) {
      el.hidden = el.dataset.monat !== monat;
      if (!el.hidden) {
        neu = el;
      }
    });
    // Fokus auf den gleichen Pfeil im neuen Monat, sonst geht er verloren
    if (neu && fokus) {
      var ziel = neu.querySelector('button.monat-nav.' + fokus) || neu.querySelector('button.monat-nav');
      if (ziel) {
        ziel.focus();
      }
    }
  }

  function waehleTag(tag) {
    wahl.querySelectorAll('.zeiten-tag').forEach(function (el) {
      el.hidden = el.dataset.tag !== tag;
    });
    wahl.querySelectorAll('.tag-knopf').forEach(function (b) {
      var an = b.value === tag;
      b.classList.toggle('ausgewaehlt', an);
      b.setAttribute('aria-pressed', an ? 'true' : 'false');
    });
    // Auf dem Handy stehen die Zeiten unter dem Kalender
    if (schmal.matches) {
      wahl.querySelector('.zeiten').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  wahl.addEventListener('click', function (e) {
    var b = e.target.closest('button[name="tag"], button[name="monat"]');
    if (!b) {
      return;
    }
    e.preventDefault();
    if (b.name === 'tag') {
      waehleTag(b.value);
    } else {
      zeigeMonat(b.value, b.classList.contains('vor') ? 'vor' : 'zurueck');
    }
  });
})();
