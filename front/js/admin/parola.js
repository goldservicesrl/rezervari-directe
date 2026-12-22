/* Contul de administrator din asistentul de instalare (UX-19, c): butonul „Arată” ține locul celei de-a doua introduceri a parolei.
   Cu JavaScript, câmpul de confirmare dispare, iar parola se poate citi înainte de trimitere; fără JavaScript, rămân ambele câmpuri. */
(function () {
  'use strict';
  var camp = document.querySelector('input[data-arata-parola]');
  if (!camp || !camp.parentNode) {
    return;
  }
  var arata = camp.getAttribute('data-arata-text') || 'Show';
  var ascunde = camp.getAttribute('data-ascunde-text') || 'Hide';
  var buton = document.createElement('button');
  buton.type = 'button';
  buton.className = 'pa-buton-secundar';
  buton.textContent = arata;
  buton.setAttribute('aria-pressed', 'false');
  camp.parentNode.insertBefore(buton, camp.nextSibling);
  var confirmare = document.querySelector('input[data-parola-confirmare]');
  if (confirmare) {
    confirmare.disabled = true;
    confirmare.required = false;
    var rand = confirmare.closest('p');
    if (rand) {
      rand.hidden = true;
    }
  }
  buton.addEventListener('click', function () {
    var vizibil = camp.type === 'text';
    camp.type = vizibil ? 'password' : 'text';
    buton.textContent = vizibil ? arata : ascunde;
    buton.setAttribute('aria-pressed', vizibil ? 'false' : 'true');
  });
}());
