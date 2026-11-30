/*
 * ASLF — Adhésion en ligne (page « Adhérer / Faire un don »).
 * La personne choisit 10 € par mois (virement permanent) ou 120 € par an (un seul virement).
 * Envoie le formulaire, puis affiche le numéro d'adhérent et les coordonnées du virement
 * renvoyées par le site (le RIB n'est jamais écrit dans la page avant l'inscription).
 */
(function () {
  'use strict';
  var form = document.getElementById('adhesion-form');
  if (!form) return;
  var out = document.getElementById('adhesion-resultat');
  var errBox = form.querySelector('.adh-erreur');
  var totalEl = form.querySelector('[data-total]');
  var mensuel = parseInt(form.getAttribute('data-mensuel'), 10) || 0;
  var annuel = parseInt(form.getAttribute('data-annuel'), 10) || 12 * mensuel;
  var annee = form.getAttribute('data-annee') || '';

  // Jeton propre à cette page : un double clic ou un renvoi ne crée jamais deux fiches
  var token = (function () {
    try { if (window.crypto && crypto.randomUUID) return crypto.randomUUID(); } catch (e) { /* navigateur ancien */ }
    var a = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  })();

  function val(n) { var f = form.elements[n]; return f && typeof f.value === 'string' ? f.value.trim() : ''; }
  function don() { var v = parseInt(val('don'), 10); return isFinite(v) && v > 0 ? v : 0; }
  function euros(n) { return Number(n || 0).toLocaleString('fr-FR') + ' €'; }
  function rythme() { var r = form.querySelector('input[name="rythme"]:checked'); return r ? r.value : 'mensuel'; }
  function updateTotal() {
    if (!totalEl) return;
    var monthly = rythme() === 'mensuel';
    totalEl.textContent = '';
    totalEl.appendChild(document.createTextNode(monthly ? 'Premier virement\u00a0: ' : 'À régler par virement\u00a0: '));
    var b = document.createElement('strong');
    b.textContent = euros((monthly ? mensuel : annuel) + don());
    totalEl.appendChild(b);
    totalEl.appendChild(document.createTextNode(monthly ? ', puis ' + euros(mensuel) + ' chaque mois' : ' (cotisation ' + annee + ')'));
  }
  if (form.elements.don) form.elements.don.addEventListener('input', updateTotal);
  Array.prototype.forEach.call(form.querySelectorAll('input[name="rythme"]'), function (r) { r.addEventListener('change', updateTotal); });
  updateTotal();

  function fail(msg, field) {
    errBox.textContent = msg;
    errBox.hidden = false;
    var f = field && form.elements[field];
    if (f) { f.setAttribute('aria-invalid', 'true'); f.focus(); }
  }
  form.addEventListener('input', function (e) { if (e.target && e.target.removeAttribute) e.target.removeAttribute('aria-invalid'); });

  function el(tag, attrs) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { if (k === 'class') n.className = attrs[k]; else n.setAttribute(k, attrs[k]); });
    for (var i = 2; i < arguments.length; i++) {
      var kid = arguments[i];
      if (kid !== null && kid !== undefined && kid !== false) n.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid);
    }
    return n;
  }

  function copy(text, btn) {
    function done() { var old = btn.textContent; btn.textContent = 'Copié ✓'; setTimeout(function () { btn.textContent = old; }, 1600); }
    function fallback() {
      var t = el('textarea', { readonly: '', style: 'position:fixed;left:-9999px' }, text);
      document.body.appendChild(t);
      t.select();
      try { document.execCommand('copy'); } catch (e) { /* rien */ }
      document.body.removeChild(t);
      done();
    }
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function row(label, value, copyValue) {
    var td = el('td', {}, el('code', {}, value || ''));
    if (copyValue) {
      var b = el('button', { type: 'button', class: 'adh-copier', 'aria-label': 'Copier : ' + label }, 'Copier');
      b.addEventListener('click', function () { copy(copyValue, b); });
      td.appendChild(b);
    }
    return el('tr', {}, el('th', { scope: 'row' }, label), td);
  }

  function show(j) {
    var rib = j.rib || {};
    var mail = j.emailEnvoye === false
      ? 'Nous n’avons pas pu vous envoyer l’e-mail récapitulatif : notez ces informations ou imprimez cette page.'
      : 'Ces informations vous sont aussi envoyées par e-mail à ' + j.email + ' (regardez dans les courriers indésirables si vous ne le voyez pas).';
    var printBtn = el('button', { type: 'button', class: 'btn-download adh-imprimer' }, 'Imprimer ou enregistrer en PDF');
    printBtn.addEventListener('click', function () { window.print(); });
    var monthly = j.rythme === 'mensuel';
    out.textContent = '';
    out.appendChild(el('div', { class: 'adh-ok' },
      el('h3', {}, 'Merci ' + j.prenom + ' !'),
      el('p', {}, 'Votre numéro d’adhérent :'),
      el('p', { class: 'adh-numero' }, j.numero),
      el('p', {}, monthly
        ? 'Pour finaliser votre adhésion, créez un virement permanent de ' + euros(j.mensuel) + ' par mois vers le compte de l’association (dans l’application ou sur le site de votre banque : « virement permanent » ou « virement programmé ») :'
        : 'Pour finaliser votre adhésion ' + j.annee + ', faites un virement de ' + euros(j.total) + ' sur le compte de l’association :')));
    out.appendChild(el('table', { class: 'adh-rib', 'aria-label': 'Coordonnées du virement' }, el('tbody', {},
      row('Titulaire du compte', rib.titulaire, rib.titulaire),
      row('IBAN', rib.iban, String(rib.iban || '').replace(/\s+/g, '')),
      rib.bic ? row('BIC', rib.bic, rib.bic) : null,
      rib.banque ? row('Banque', rib.banque) : null,
      row('Montant', monthly ? euros(j.mensuel) + ' par mois' : euros(j.total)),
      row('Référence du virement', j.reference, j.reference))));
    if (monthly && j.don > 0) out.appendChild(el('p', {}, 'Pour votre don de ' + euros(j.don) + ', ajoutez-le au premier virement (soit ' + euros(j.total) + ') ou faites un virement à part, avec la même référence.'));
    out.appendChild(el('p', { class: 'adh-attention' }, el('strong', {}, 'Indiquez bien la référence ' + j.reference),
      ' dans le motif du virement : c’est ainsi que nous reconnaissons votre paiement. Votre adhésion est confirmée dès que ' + (monthly ? 'le premier virement' : 'le virement') + ' nous parvient.'));
    out.appendChild(el('p', {}, mail));
    out.appendChild(el('p', {}, monthly
      ? 'Vous préférez régler l’année en une fois ? Faites un seul virement de ' + euros(j.annuel) + ' avec la même référence, ou envoyez un chèque de ' + euros(j.annuel) + ' à l’ordre de l’Association ASLF, avec votre numéro ' + j.numero + ' au dos, à : ' + j.adresse + '.'
      : 'Vous préférez le chèque ? Envoyez un chèque de ' + euros(j.total) + ' à l’ordre de l’Association ASLF, avec votre numéro ' + j.numero + ' au dos, à : ' + j.adresse + '.'));
    out.appendChild(el('div', { class: 'adh-actions' }, printBtn));
    form.hidden = true;
    out.hidden = false;
    out.focus();
    if (out.scrollIntoView) out.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    errBox.hidden = true;
    if (!val('prenom')) return fail('Indiquez votre prénom.', 'prenom');
    if (!val('nom')) return fail('Indiquez votre nom.', 'nom');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val('email'))) return fail('Indiquez une adresse e-mail valide : nous y envoyons votre numéro d’adhérent.', 'email');
    if (val('don') && !/^\d+$/.test(val('don'))) return fail('Le don doit être un nombre entier d’euros (ou laissez la case vide).', 'don');
    if (!form.elements.consentement.checked) return fail('Cochez la case pour confirmer votre adhésion.', 'consentement');
    var btn = form.querySelector('button[type=submit]');
    var label = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Envoi…';
    fetch('/api/adhesion', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'ASLF' },
      body: JSON.stringify({
        prenom: val('prenom'), nom: val('nom'), email: val('email'), telephone: val('telephone'), ville: val('ville'), rythme: rythme(),
        don: don(), message: val('message'), consentement: form.elements.consentement.checked, jeton: token, site: val('site'),
      }),
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok || !j.numero) throw new Error(j.error || 'L’envoi a échoué. Réessayez dans un instant.');
        show(j);
      });
    }).catch(function (err) {
      // TypeError : réseau coupé (le message du navigateur est en anglais)
      fail(err instanceof TypeError || !(err && err.message) ? 'L’envoi a échoué. Vérifiez votre connexion et réessayez.' : err.message);
    }).then(function () {
      btn.disabled = false;
      btn.textContent = label;
    });
  });
})();
