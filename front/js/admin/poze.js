/* Încărcarea pozelor (UX-08): înainte de trimitere, fiecare poză se micșorează în browser (canvas: latura mare cel mult
   data-poze-latura px, JPEG cu calitate bună) ca să încapă în limita găzduirii (data-poze-limita MB), ale cărei valori
   mici (2 MB) le depășește o poză de telefon. Fără JavaScript sau într-un browser vechi, formularul trimite fișierele
   alese întocmai, ca până acum. Nicio poză nu iese din browser decât prin formular. */
(function () {
  'use strict';
  if (window.__cazoPozeAdmin) {
    return;
  }
  window.__cazoPozeAdmin = true;
  if (!window.createImageBitmap || !window.DataTransfer || !window.File || !HTMLCanvasElement.prototype.toBlob) {
    return;
  }
  var TIPURI = ['image/jpeg', 'image/png', 'image/webp'];

  function numeJpeg(nume) {
    var baza = (nume || 'poza').replace(/\.[A-Za-z0-9]{1,5}$/, '');
    return (baza || 'poza') + '.jpg';
  }

  function canvasBlob(canvas, calitate) {
    return new Promise(function (rezolva) {
      canvas.toBlob(function (b) { rezolva(b); }, 'image/jpeg', calitate);
    });
  }

  /* O poză micșorată: întoarce fișierul nou, sau pe cel dat când micșorarea nu ajută sau browserul nu poate. */
  function micsoreaza(fisier, latura, limita) {
    if (TIPURI.indexOf(fisier.type) === -1) {
      return Promise.resolve(fisier);
    }
    return createImageBitmap(fisier, { imageOrientation: 'from-image' }).then(function (img) {
      var mare = Math.max(img.width, img.height);
      var scara = Math.min(1, latura / mare);
      // Poza deja mică și în limită rămâne neatinsă (fără o a doua codare).
      if (scara === 1 && (!limita || fisier.size <= limita)) {
        if (img.close) { img.close(); }
        return fisier;
      }
      var calitati = [0.86, 0.78, 0.7, 0.62];
      var incercare = function (s, i) {
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(img.width * s));
        canvas.height = Math.max(1, Math.round(img.height * s));
        var ctx = canvas.getContext('2d');
        // Fundal alb: un PNG cu transparență nu devine negru în JPEG.
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        return canvasBlob(canvas, calitati[i]).then(function (blob) {
          if (!blob) {
            return null;
          }
          if (limita && blob.size > limita * 0.95) {
            if (i + 1 < calitati.length) {
              return incercare(s, i + 1);
            }
            if (s > 0.4) {
              return incercare(s * 0.8, 1);
            }
          }
          return blob;
        });
      };
      return incercare(scara, 0).then(function (blob) {
        if (img.close) { img.close(); }
        if (!blob || (scara === 1 && blob.size >= fisier.size)) {
          return fisier;
        }
        return new File([blob], numeJpeg(fisier.name), { type: 'image/jpeg', lastModified: Date.now() });
      });
    }).catch(function () {
      return fisier;
    });
  }

  function stare(form, text) {
    var loc = form.querySelector('[data-poze-stare]');
    if (!loc) {
      loc = document.createElement('p');
      loc.className = 'pa-ajutor';
      loc.setAttribute('data-poze-stare', '');
      loc.setAttribute('role', 'status');
      var buton = form.querySelector('button[type="submit"]');
      form.insertBefore(loc, buton);
    }
    loc.textContent = text;
  }

  document.addEventListener('change', function (ev) {
    var camp = ev.target;
    if (!camp || camp.type !== 'file' || !camp.form || !camp.form.hasAttribute('data-poze-latura') || !camp.files || camp.files.length === 0) {
      return;
    }
    var form = camp.form;
    var latura = parseInt(form.getAttribute('data-poze-latura'), 10) || 2000;
    var limita = Math.round((parseFloat((form.getAttribute('data-poze-limita') || '0').replace(',', '.')) || 0) * 1048576);
    var fisiere = Array.prototype.slice.call(camp.files);
    var token = String(Date.now()) + Math.random();
    form.setAttribute('data-poze-lucru', token);
    stare(form, form.getAttribute('data-poze-text-lucru') || '');
    var rezultate = [];
    fisiere.reduce(function (lant, f) {
      return lant.then(function () {
        return micsoreaza(f, latura, limita).then(function (x) { rezultate.push(x); });
      });
    }, Promise.resolve()).then(function () {
      if (form.getAttribute('data-poze-lucru') !== token) {
        return;
      }
      var dt = new DataTransfer();
      rezultate.forEach(function (x) { dt.items.add(x); });
      camp.files = dt.files;
      form.removeAttribute('data-poze-lucru');
      stare(form, form.getAttribute('data-poze-text-gata') || '');
      if (form.getAttribute('data-poze-trimite') === '1') {
        form.removeAttribute('data-poze-trimite');
        if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
      }
    }).catch(function () {
      form.removeAttribute('data-poze-lucru');
      stare(form, '');
    });
  });

  /* Butonul apăsat cât pozele se pregătesc: trimiterea așteaptă sfârșitul micșorării. */
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form && form.getAttribute && form.getAttribute('data-poze-lucru')) {
      ev.preventDefault();
      form.setAttribute('data-poze-trimite', '1');
    }
  }, true);
}());
