/**
 * ASLF — Tests de bout en bout du site déployé (Hostinger, PHP + SQLite).
 *
 * Usage (PowerShell) :
 *   $env:ASLF_URL = "https://www.asso-slf.org"; $env:ASLF_MOT_DE_PASSE = "…"; node --test "tests/*.test.mjs"
 * Sans ASLF_MOT_DE_PASSE, seuls les tests publics et de sécurité sont lancés.
 * Les éléments créés pendant les tests (article, membre, message, photo) sont supprimés à la fin.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';

const BASE = (process.env.ASLF_URL || '').replace(/\/+$/, '');
const PASSWORD = process.env.ASLF_MOT_DE_PASSE || '';
const LOGIN = process.env.ASLF_IDENTIFIANT || 'admin';
const skip = !BASE && 'ASLF_URL non défini';

let cookie = '';
async function req(method, path, { body, json = true, headers = {}, raw } = {}) {
  const h = { ...headers };
  if (cookie) h.Cookie = cookie;
  let payload = raw;
  if (body !== undefined) { h['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  if (method !== 'GET') { h['X-Requested-With'] ??= 'ASLF'; h.Origin ??= BASE; }
  const res = await fetch(BASE + path, { method, headers: h, body: payload, redirect: 'manual' });
  const set = res.headers.get('set-cookie');
  if (set && set.startsWith('aslf_session=')) {
    const pair = set.split(';')[0];
    cookie = /=(deleted)?$/.test(pair) || /max-age=0\b/i.test(set) ? '' : pair;
  }
  const type = res.headers.get('content-type') || '';
  const data = json && type.includes('json') ? await res.json() : await res.text();
  return { status: res.status, headers: res.headers, data };
}
const pageData = (html) => JSON.parse(/<script id="aslf-data" type="application\/json">([\s\S]*?)<\/script>/.exec(html)[1]);

// Petite image PNG 16×16 valide
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGNk+M9AEmAiTfmohlENQ0kDAOIoAR+8DdRoAAAAAElFTkSuQmCC', 'base64');

test('public : santé, accueil, actualités', { skip }, async () => {
  assert.equal((await req('GET', '/api/health')).data.ok, true);
  const home = await req('GET', '/');
  assert.equal(home.status, 200);
  const d = pageData(home.data);
  assert.ok(d.total >= 1, 'des articles publiés');
  assert.ok(d.articles.length <= 6);
  assert.ok(!home.data.includes('aslf-france.org'));
  const news = await req('GET', '/news.html');
  assert.equal(pageData(news.data).articles.length, Math.min(24, d.total));
  const api = await req('GET', '/api/articles?limit=2');
  assert.equal(api.data.articles.length, Math.min(2, d.total));
});

test('public : page article, métadonnées, 404', { skip }, async () => {
  const first = (await req('GET', '/api/articles?limit=1')).data.articles[0];
  const page = await req('GET', '/article.html?id=' + encodeURIComponent(first.slug));
  assert.equal(page.status, 200);
  assert.equal(pageData(page.data).article.id, first.id);
  assert.match(page.data, new RegExp(`<meta property="og:url" content="[^"]*${first.slug}`));
  assert.equal((await req('GET', '/article.html?id=nexiste-pas-du-tout')).status, 404);
  assert.equal((await req('GET', '/page-inconnue')).status, 404);
  assert.equal((await req('GET', '/contact')).status, 200, 'adresse sans .html');
  assert.equal((await req('GET', '/diplomatie.html')).status, 200);
  assert.equal((await req('GET', '/mentions-legales.html')).status, 200);
  const sitemap = await req('GET', '/sitemap.xml');
  assert.match(sitemap.data, /<urlset/);
  assert.ok(sitemap.data.includes(first.slug));
});

test('sécurité : code serveur et données jamais servis', { skip }, async () => {
  for (const p of ['/app/bootstrap.php', '/app/mot-de-passe-initial.php', '/app/', '/seed-articles.json', '/app/.debug']) {
    const r = await req('GET', p);
    assert.ok([403, 404].includes(r.status), `${p} → ${r.status}`);
    assert.ok(!String(r.data).includes('sha256'), `${p} ne doit rien révéler`);
  }
  const admin = await req('GET', '/admin/');
  assert.equal(admin.status, 302);
  assert.match(admin.headers.get('location'), /connexion\.html/);
  assert.equal((await req('GET', '/api/admin/articles')).status, 401);
  assert.equal((await req('POST', '/api/login', { body: { password: 'x' }, headers: { 'X-Requested-With': 'autre' } })).status, 403);
  assert.equal((await req('POST', '/api/login', { body: { password: 'x' }, headers: { Origin: 'https://pirate.example' } })).status, 403);
  const home = await req('GET', '/');
  assert.match(home.headers.get('content-security-policy') || '', /default-src 'self'/);
  assert.equal(home.headers.get('x-content-type-options'), 'nosniff');
});

// Recette du brief « Intégration des photos et vidéos » (livraison du 31/10/2026)
test('contenus livrés : galerie, films, actualités, livre', { skip }, async () => {
  const page = (await req('GET', '/en-images.html')).data;
  const base = /id="aslf-galerie"[^>]*data-base="([^"]+)"/.exec(page)[1];
  const files = [...page.matchAll(/"(?:fichier|miniature|apercu)": "([^"]+)"/g)].map((m) => m[1]);
  const count = (re) => files.filter((f) => re.test(f)).length;
  assert.equal(count(/\/videos\/film-/), 6, '6 films');
  assert.equal(count(/\/photos\//), 84, '84 photos');
  assert.equal(count(/\/videos\/(?!film-)/), 28, '28 vidéos');
  assert.ok(!/recu_sur_whatsapp/.test(page), 'date de réception WhatsApp jamais affichée');
  const missing = [];
  for (let i = 0; i < files.length; i += 12) {
    await Promise.all(files.slice(i, i + 12).map(async (f) => {
      const r = await fetch(BASE + base + f, { method: 'HEAD' });
      if (r.status !== 200) missing.push(`${r.status} ${f}`);
    }));
  }
  assert.deepEqual(missing, [], 'tous les médias sont en ligne');
  const film = files.find((f) => f.endsWith('film-fete-nationale-somaliland.mp4'));
  const part = await fetch(BASE + base + film, { headers: { Range: 'bytes=0-1023' } });
  assert.equal(part.status, 206, 'lecture par morceaux (avance rapide, iPhone)');
  assert.equal(part.headers.get('content-type'), 'video/mp4');

  const home = (await req('GET', '/')).data;
  assert.match(home, /film-fete-nationale-somaliland\.mp4/, 'film souvenir en vidéo d’accueil');
  for (const html of [home, page]) {
    for (const tag of html.match(/<video[^>]*>/g) || []) {
      assert.match(tag, /preload="none"/, 'aucune vidéo téléchargée avant le clic');
      assert.ok(!/autoplay/.test(tag), 'pas de lecture automatique');
    }
  }
  const news = (await req('GET', '/news.html')).data;
  assert.match(news, /id="slf-actus"/);
  assert.equal((news.match(/<article data-cat=/g) || []).length, 24, '24 actualités du Somaliland (15 + 9 brèves de novembre 2026)');
  const histoire = (await req('GET', '/connaitre-somaliland.html')).data;
  assert.match(histoire, /documents\/somaliland-histoire-et-memoire\.pdf/);
  const pdf = await fetch(BASE + '/documents/somaliland-histoire-et-memoire.pdf', { method: 'HEAD' });
  assert.equal(pdf.status, 200);
  assert.equal(pdf.headers.get('content-type'), 'application/pdf');
});

test('administration : cycle complet', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  const bad = await req('POST', '/api/login', { body: { identifiant: LOGIN, password: 'mauvais-mot-de-passe' } });
  assert.equal(bad.status, 401);
  assert.equal((await req('POST', '/api/login', { body: { password: PASSWORD } })).status, 401, 'mot de passe seul : refusé');
  assert.equal((await req('POST', '/api/login', { body: { identifiant: 'pas-le-bon', password: PASSWORD } })).status, 401, 'mauvais identifiant : refusé');
  const login = await req('POST', '/api/login', { body: { identifiant: LOGIN.toUpperCase(), password: PASSWORD } });
  assert.equal(login.status, 200, JSON.stringify(login.data));
  assert.ok(cookie, 'cookie de session reçu');
  assert.equal((await req('GET', '/api/session')).data.connected, true);
  assert.equal((await req('GET', '/admin/')).status, 200);

  // Photo
  const up = await req('POST', '/api/admin/photos', { raw: PNG, headers: { 'Content-Type': 'image/png' } });
  assert.equal(up.status, 201, JSON.stringify(up.data));
  assert.match(up.data.url, /^\/uploads\/\d{4}\/\d{2}\/[\w-]+\.png$/);
  const img = await fetch(BASE + up.data.url);
  assert.equal(img.status, 200);
  assert.equal(img.headers.get('content-type'), 'image/png');
  assert.equal((await req('POST', '/api/admin/photos', { raw: Buffer.from('<?php echo 1; ?>'), headers: { 'Content-Type': 'image/png' } })).status, 415);

  // Documents joints : vrai PDF accepté, faux PDF et format interdit refusés
  const PDF = Buffer.from(['%PDF-1.4', '1 0 obj<<>>endobj', 'trailer<<>>', '%%EOF', ''].join(String.fromCharCode(10)));
  const doc = await req('POST', '/api/admin/documents', { raw: PDF, headers: { 'Content-Type': 'application/pdf', 'X-Nom-Fichier': encodeURIComponent('Compte rendu AG 2026.pdf') } });
  assert.equal(doc.status, 201, JSON.stringify(doc.data));
  assert.equal(doc.data.name, 'Compte rendu AG 2026.pdf');
  assert.equal((await req('POST', '/api/admin/documents', { raw: Buffer.from('<?php echo 1;'), headers: { 'X-Nom-Fichier': 'faux.pdf' } })).status, 415);
  assert.equal((await req('POST', '/api/admin/documents', { raw: PDF, headers: { 'X-Nom-Fichier': 'virus.exe' } })).status, 415);

  // Article : brouillon nettoyé, invisible du public
  const created = await req('POST', '/api/admin/articles', { body: {
    attachments: [{ url: doc.data.url }, { url: '/fichiers/2026/01/inexistant1234.pdf' }],
    title: 'Test automatique <b>ASLF</b>', status: 'brouillon', section: 'diplomatie', categoryKey: 'diplomatie',
    content: '<p>Bonjour&nbsp;! <script>alert(1)</script><a href="javascript:alert(1)">lien</a><img src="x" onerror="alert(1)"></p><h1>Titre</h1>',
    coverImage: up.data.url, tags: ['test'], videos: ['https://youtu.be/dQw4w9WgXcQ'],
  } });
  assert.equal(created.status, 201, JSON.stringify(created.data));
  const a = created.data;
  assert.equal(a.title, 'Test automatique ASLF');
  assert.ok(!/script|javascript|onerror/i.test(a.content), a.content);
  assert.match(a.content, /<h2>Titre<\/h2>/);
  assert.equal(a.videos[0].url, 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
  assert.equal(a.isPublic, false);
  assert.equal(a.attachments.length, 1, 'seul le vrai document est gardé');
  const savedCookie = cookie;
  cookie = '';
  assert.equal((await req('GET', '/api/articles/' + a.id)).status, 404);
  assert.equal((await req('GET', '/article.html?id=' + a.slug)).status, 404);
  cookie = savedCookie;
  const draftPage = await req('GET', '/article.html?id=' + a.slug);
  assert.equal(draftPage.status, 200);
  assert.equal(pageData(draftPage.data).draft, true);

  // Publication
  const pub = await req('PUT', '/api/admin/articles/' + a.id, { body: { ...a, status: 'publié' } });
  assert.equal(pub.status, 200);
  assert.equal(pub.data.isPublic, true);
  cookie = '';
  assert.equal((await req('GET', '/api/articles/' + a.slug)).status, 200);
  const view = await req('POST', '/api/articles/' + a.id + '/vue');
  assert.equal(view.data.views, 1);
  assert.equal((await req('POST', '/api/articles/' + a.id + '/vue')).data.views, 1, 'une vue par visiteur');
  cookie = savedCookie;

  // Document visible sur la page publique, téléchargeable, protégé tant qu'il est utilisé
  assert.equal(pageData((await req('GET', '/article.html?id=' + a.slug)).data).article.attachments[0].name, 'Compte rendu AG 2026.pdf');
  const dl = await fetch(BASE + doc.data.url);
  assert.equal(dl.status, 200);
  assert.equal(dl.headers.get('content-type'), 'application/pdf');
  assert.match(dl.headers.get('content-disposition') || '', /Compte%20rendu%20AG%202026\.pdf/);
  assert.match(dl.headers.get('content-security-policy') || '', /sandbox/);
  assert.equal((await req('DELETE', '/api/admin/documents?url=' + encodeURIComponent(doc.data.url))).status, 409);

  // Photo utilisée : suppression refusée
  assert.equal((await req('DELETE', '/api/admin/photos?url=' + encodeURIComponent(up.data.url))).status, 409);

  // Corbeille, restauration, suppression définitive
  assert.equal((await req('DELETE', '/api/admin/articles/' + a.id)).status, 200);
  assert.ok((await req('GET', '/api/admin/articles')).data.find((x) => x.id === a.id).deletedAt);
  assert.equal((await req('POST', '/api/admin/articles/' + a.id + '/restaurer')).status, 200);
  assert.equal((await req('DELETE', '/api/admin/articles/' + a.id + '?definitif=1')).status, 200);
  assert.equal((await req('GET', '/api/admin/articles/' + a.id)).status, 404);
  assert.equal((await req('DELETE', '/api/admin/photos?url=' + encodeURIComponent(up.data.url))).status, 200);
  assert.equal((await req('DELETE', '/api/admin/documents?url=' + encodeURIComponent(doc.data.url))).status, 200);
  assert.equal((await fetch(BASE + doc.data.url)).status, 404, 'document supprimé');

  // Membres
  const m = await req('POST', '/api/admin/membres', { body: { prenom: 'Test', nom: 'Automatique', email: 'test@example.org' } });
  assert.equal(m.status, 201);
  assert.equal((await req('PUT', '/api/admin/membres/' + m.data.id, { body: { ...m.data, ville: 'Lyon' } })).data.ville, 'Lyon');
  assert.equal((await req('POST', '/api/admin/membres', { body: { nom: 'X', email: 'pas-un-email' } })).status, 400);
  assert.equal((await req('DELETE', '/api/admin/membres/' + m.data.id)).status, 200);

  // Formulaire de contact → messages
  const savedCookie2 = cookie;
  cookie = '';
  const sent = await req('POST', '/api/contact', { body: { nom: 'Test automatique', email: 'test@example.org', sujet: 'information', message: 'Message de test automatique.' } });
  cookie = savedCookie2;
  if (sent.status === 429) {
    // Anti-spam : 5 messages par heure et par adresse IP (tests lancés plusieurs fois de suite)
    assert.match(sent.data.error, /plusieurs messages/);
  } else {
    assert.equal(sent.status, 201, JSON.stringify(sent.data));
    const msgs = (await req('GET', '/api/admin/messages')).data;
    const msg = msgs.find((x) => x.nom === 'Test automatique');
    assert.ok(msg && msg.lu === false && msg.sujetLabel === 'Demande d’information');
    assert.equal((await req('PUT', '/api/admin/messages/' + msg.id, { body: { lu: true } })).status, 200);
    assert.equal((await req('DELETE', '/api/admin/messages/' + msg.id)).status, 200);
  }

  // État, sauvegarde, mot de passe
  const etat = (await req('GET', '/api/admin/etat')).data;
  assert.ok(etat.articles.enLigne >= 1 && etat.version);
  assert.equal(etat.identifiant, LOGIN);
  assert.equal((await req('POST', '/api/admin/identifiant', { body: { current: 'faux', next: 'autre' } })).status, 400);
  assert.equal((await req('POST', '/api/admin/identifiant', { body: { current: PASSWORD, next: 'avec espace' } })).status, 400);
  const zip = await fetch(BASE + '/api/admin/sauvegarde', { headers: { Cookie: cookie } });
  assert.equal(zip.status, 200);
  const buf = Buffer.from(await zip.arrayBuffer());
  assert.equal(buf.subarray(0, 2).toString(), 'PK', 'fichier ZIP');
  assert.equal((await req('POST', '/api/admin/mot-de-passe', { body: { current: 'faux', next: 'nouveau-mot-de-passe-long' } })).status, 400);

  assert.equal((await req('POST', '/api/logout')).status, 200);
  assert.equal(cookie, '');
  assert.equal((await req('GET', '/api/admin/articles')).status, 401);
});

// Pare-feu : blocages temporaires, levés ensuite grâce à la session admin (jamais bloquée)
test('pare-feu : scanneurs et force brute bloqués, déblocage par l’admin', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  cookie = '';
  const login = await req('POST', '/api/login', { body: { identifiant: LOGIN, password: PASSWORD } });
  assert.equal(login.status, 200, 'connexion admin préalable');
  const admin = cookie;
  const anon = async (method, path, body) => { cookie = ''; const r = await req(method, path, body ? { body } : {}); cookie = admin; return r; };
  // Débloque et remet à zéro les compteurs de cette machine (adresse vue par le serveur)
  const myIp = (await req('GET', '/api/admin/etat')).data.reseau.ip;
  const unban = async () => {
    for (const b of (await req('GET', '/api/admin/securite')).data) await req('DELETE', '/api/admin/securite?ip=' + encodeURIComponent(b.ip));
    await req('DELETE', '/api/admin/securite?ip=' + encodeURIComponent(myIp));
  };
  await unban();

  // 1. Robot scanneur : 3 chemins piégés → bloqué
  assert.ok([403, 404].includes((await anon('GET', '/.env')).status), '/.env refusé (souvent dès le serveur Hostinger)');
  for (const p of ['/wp-login.php', '/xmlrpc.php', '/phpmyadmin/']) assert.equal((await anon('GET', p)).status, 404, p);
  const blocked = await anon('GET', '/');
  assert.equal(blocked.status, 429, 'adresse bloquée après 3 tentatives de robot');
  assert.match(blocked.data, /temporairement bloqué/);
  assert.ok(+blocked.headers.get('retry-after') <= 3600, 'blocage d’une heure au plus');
  const bans = (await req('GET', '/api/admin/securite')).data;
  assert.equal(bans[0].raison, 'Robot qui cherche des failles');
  assert.equal((await req('GET', '/api/admin/etat')).status, 200, 'l’admin connecté n’est pas bloqué');
  await unban();
  assert.equal((await anon('GET', '/')).status, 200, 'débloqué par l’admin');

  // 2. Force brute : 5 mots de passe faux → bloqué au 5e
  let last;
  for (let i = 1; i <= 5; i++) last = await anon('POST', '/api/login', { identifiant: LOGIN, password: 'essai-faux-' + i });
  assert.equal(last.status, 429, '5e essai raté : adresse bloquée');
  assert.equal((await anon('POST', '/api/login', { identifiant: LOGIN, password: PASSWORD })).status, 429, 'même le bon mot de passe est refusé pendant le blocage');
  assert.equal((await req('GET', '/api/admin/securite')).data[0].raison, 'Trop d’essais de connexion ratés');
  await unban();
  assert.equal((await anon('GET', '/api/health')).status, 200, 'débloqué');
  await req('POST', '/api/logout');
  cookie = '';
});

// Demandes du PDF « Ce qu'il faut retirer et améliorer » (26/11/2026)
test('PDF du 26/11 : retraits, textes, menu, Google', { skip }, async () => {
  const home = (await req('GET', '/')).data;
  assert.ok(!/Livret de bienvenue|livret\//i.test(home), 'plus de livret sur l’accueil');
  assert.ok(!/plus de 30 ans|30\+/.test(home), 'plus de « 30 ans »');
  assert.match(home, /reconnue par Israël depuis le 26 décembre 2025/);
  assert.match(home, /Israël a été le premier État à la lui accorder/);
  assert.match(home, /id="rendez-vous"[\s\S]*?class="rdv"/, 'prochains rendez-vous');
  assert.match(home, /application\/ld\+json/, 'fiche Organisation pour Google');
  assert.ok(home.slice(0, home.indexOf('</header>')).includes('href="admin/" class="btn-gestion"'), 'bouton Espace de gestion dans l’en-tête');
  assert.match(home, /href="admin\/"[^>]*>Espace de gestion/, 'admin dans le pied de page');
  const nav = /<nav class="nav-desktop"[\s\S]*?<\/nav>/.exec(home)[0];
  assert.equal((nav.match(/class="nav-drop-trigger|<a href="(\.\/|contact\.html)"/g) || []).length, 6, '6 entrées + le bouton Adhérer = 7');
  assert.match(home, /class="btn-adherer"/);
  assert.match(home, /page-maj">Page mise à jour le \d+ \w+/);
  assert.match(home, /og:image" content="[^"]*partage-aslf\.jpg/);
  const art = pageData(home).articles;
  assert.ok(!art.some((a) => /livret/.test(a.id)), 'plus d’article du livret');

  const connaitre = (await req('GET', '/connaitre-somaliland.html')).data;
  assert.ok(!/aucun État|absence de reconnaissance|Seule l'Éthiopie|quatre présidents/.test(connaitre));
  assert.match(connaitre, /six présidents se sont succédé, dont quatre élus au suffrage universel \(2003, 2010, 2017, 2024\)/);
  assert.match(connaitre, /id="livre"/);
  // Chaque page qui a un menu mobile et un pied de page en a aussi les styles (sinon menu ouvert en permanence sur ordinateur)
  for (const p of ['/', '/news.html', '/article.html?id=les-mots-du-president-mr-egal-omar', '/actions-realisees.html', '/mentions-legales.html']) {
    const page = (await req('GET', p)).data;
    if (/id="mobileMenu"/.test(page)) assert.match(page, /\.mobile-menu\s*\{[^}]*display:\s*none/, p + ' : menu mobile fermé par défaut');
    if (/class="footer-top"/.test(page)) assert.match(page, /\.footer-top\s*\{[^}]*display:\s*grid/, p + ' : pied de page en colonnes');
    if (/class="nav-drop-trigger"/.test(page)) assert.match(page, /\.nav-drop-trigger svg\s*\{[^}]*width/, p + ' : flèches du menu');
  }
  const commun = (await req('GET', '/assets/commun.css')).data;
  assert.match(commun, /max-width:\s*1099px[\s\S]*\.hamburger\s*\{\s*display:\s*flex/, 'menu ☰ sur tablette (en-tête trop large sous 1100 px)');
  assert.ok(commun.includes('.why-grid { grid-template-columns: 1fr !important'), 'cartes « Pourquoi cotiser ? » l’une sous l’autre sur téléphone');
  assert.ok(commun.includes('.breadcrumb > * { white-space: nowrap; }'), 'fil d’Ariane sans colonnes de 2 mots sur téléphone');
  const artPage = (await req('GET', '/article.html?id=les-mots-du-president-mr-egal-omar')).data;
  assert.ok(!artPage.includes('art-views') && !/\d+ vues?</.test(artPage), 'pas de nombre de vues sur les articles');
  const contact = (await req('GET', '/contact.html')).data;
  assert.ok(!/facebook\.com|twitter\.com|youtube\.com|Lundi|48 h/.test(contact), 'contact nettoyé');
  const bulletin = (await req('GET', '/bulletin-adhesion.html')).data;
  const lien = /<a href="(\/fichiers\/[^"]+\.pdf)" class="btn-download"[^>]*>[\s\S]*?Télécharger le bulletin/.exec(bulletin);
  if (lien) {
    const pdf = await fetch(BASE + lien[1]);
    assert.equal(pdf.status, 200, 'bulletin PDF téléchargeable');
    assert.match(pdf.headers.get('content-type') || '', /application\/pdf/);
    assert.equal(Buffer.from(await pdf.arrayBuffer()).subarray(0, 4).toString(), '%PDF');
    assert.match(bulletin, /Téléchargez le bulletin/);
  } else assert.match(bulletin, /href="contact\.html" class="btn-download"/, 'sans bulletin : nous écrire');
  assert.equal((bulletin.match(/Télécharger le bulletin/g) || []).length, lien ? 1 : 0, 'un seul bouton bulletin');
  assert.ok(!/06 61 64 39 46|33661643946/.test(contact), 'un seul numéro');
  assert.match(contact, /wa\.me\/33664157658/, 'WhatsApp sur le 06 64 15 76 58');
  assert.match(home, /6,2 M/); assert.match(connaitre, /6,2 M/); assert.match(connaitre, /176 120/);
  assert.match((await req('GET', '/mentions-legales.html')).data, /Directeur de la publication : M\. Omar Egal/);
  assert.match(bulletin, /Pourquoi cotiser/);
  const news = (await req('GET', '/news.html')).data;
  assert.ok(!/lemonde\.fr\/blog\/somaliland\/2013|jeuneafrique\.com\/111432/.test(news), 'plus d’articles de 2013');
  assert.ok(news.indexOf('id="slf-actus"') < news.indexOf('id="articles-aslf"'), 'actualités du Somaliland en tête');
  assert.ok(!/<h1 class="page-title">News/.test(news));
  assert.ok(!/Djibouti/.test((await req('GET', '/diplomatie.html')).data), 'plus d’articles de 2008');
  const liens = (await req('GET', '/liens-utiles.html')).data;
  assert.ok(!/moh\.gov\.so|seura\.fi|havoyoco|somalilandiuppsala|somalilandgov\.com|walessomaliland/.test(liens), 'liens morts retirés');
  const videos = (await req('GET', '/videos.html')).data;
  assert.ok(!/<iframe/.test(videos) && /yt-facade/.test(videos), 'YouTube chargé au clic');
  for (const p of ['/qui-sommes-nous.html', '/notre-but.html', '/appel-cotisation.html', '/radios.html', '/index.php?option=com_content&view=article&id=12&Itemid=5', '/index.php/contact']) {
    const r = await req('GET', p);
    assert.equal(r.status, 301, p);
  }
  assert.match((await req('GET', '/index.php/contact')).headers.get('location'), /contact\.html/);
  for (const p of ['/', '/news.html', '/connaitre-somaliland.html', '/liens-utiles.html', '/medias.html', '/videos.html', '/association.html', '/contact.html']) {
    const d = /<meta name="description" content="([^"]*)"/.exec((await req('GET', p)).data)[1];
    assert.ok(d.length >= 120 && d.length <= 160, `${p} : description de ${d.length} caractères`);
  }
  const film = await fetch(BASE + '/medias/ASLF-medias/00-film-souvenir/videos/mobile/film-fete-nationale-somaliland.mp4', { method: 'HEAD' });
  assert.equal(film.status, 200, 'film léger pour téléphone');
  assert.ok(+film.headers.get('content-length') < 3 * 1024 * 1024);
});

test('comptes multiples et réglages d’adhésion', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  cookie = '';
  assert.equal((await req('POST', '/api/login', { body: { identifiant: LOGIN, password: PASSWORD } })).status, 200);
  const admin = cookie;
  const comptes = (await req('GET', '/api/admin/comptes')).data;
  assert.ok(comptes.some((c) => c.moi && c.identifiant === LOGIN));
  const login2 = 'test-auto-' + Date.now().toString(36);
  const pw2 = 'Mot-de-passe-test-' + Date.now();
  assert.equal((await req('POST', '/api/admin/comptes', { body: { identifiant: login2, password: pw2, current: 'faux' } })).status, 400);
  const c = await req('POST', '/api/admin/comptes', { body: { identifiant: login2, password: pw2, current: PASSWORD } });
  assert.equal(c.status, 201, JSON.stringify(c.data));
  assert.equal((await req('POST', '/api/admin/comptes', { body: { identifiant: login2, password: pw2, current: PASSWORD } })).status, 409, 'identifiant unique');
  cookie = '';
  assert.equal((await req('POST', '/api/login', { body: { identifiant: login2, password: pw2 } })).status, 200, 'le 2e compte se connecte');
  assert.equal((await req('GET', '/api/admin/etat')).data.identifiant, login2);
  await req('POST', '/api/logout');
  cookie = admin;
  assert.equal((await req('DELETE', '/api/admin/comptes?id=' + c.data.id)).status, 200);
  cookie = '';
  assert.equal((await req('POST', '/api/login', { body: { identifiant: login2, password: pw2 } })).status, 401, 'compte supprimé');
  cookie = admin;

  const before = (await req('GET', '/api/admin/reglages')).data;
  assert.equal(typeof before.alerteActive, 'boolean');
  assert.equal((await req('PUT', '/api/admin/reglages', { body: { helloassoDon: 'https://pirate.example/don' } })).status, 400, 'lien HelloAsso seulement');
  assert.equal((await req('PUT', '/api/admin/reglages', { body: { helloassoDon: 'https://www.helloasso.com/associations/test/formulaires/1' } })).status, 200);
  assert.match((await req('GET', '/bulletin-adhesion.html')).data, /Faire un don en ligne \(HelloAsso\)/, 'bouton HelloAsso affiché');
  assert.equal((await req('PUT', '/api/admin/reglages', { body: { helloassoDon: before.helloassoDon || '' } })).status, 200);
  assert.ok(!/Faire un don en ligne \(HelloAsso\)/.test((await req('GET', '/bulletin-adhesion.html')).data), 'retiré si vide');
  await req('POST', '/api/logout');
  cookie = '';
});

// IBAN d'essai : clé de contrôle exacte, mais banque inexistante (« 00000 ») : aucun virement possible
function ibanEssai() {
  const bban = '0000000000TESTAUTO00000';
  const digits = (bban + 'FR00').replace(/[A-Z]/g, (c) => String(c.charCodeAt(0) - 55));
  let r = 0;
  for (let i = 0; i < digits.length; i += 7) r = Number(String(r) + digits.slice(i, i + 7)) % 97;
  return 'FR' + String(98 - r).padStart(2, '0') + bban;
}
const jourFr = () => { const d = new Date(); return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`; };

test('adhésion en ligne : numéro automatique, RIB, paiement, relevé bancaire', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  cookie = '';
  assert.equal((await req('POST', '/api/login', { body: { identifiant: LOGIN, password: PASSWORD } })).status, 200);
  const before = (await req('GET', '/api/admin/reglages')).data;
  const created = [];
  try {
    assert.equal((await req('PUT', '/api/admin/reglages', { body: { ribIban: 'FR76 1234 5678 9012 3456 7890 123' } })).status, 400, 'IBAN à la clé fausse refusé');
    assert.equal((await req('PUT', '/api/admin/reglages', { body: { numeroPrefixe: 'aslf 2' } })).status, 400, 'début de numéro : lettres seulement');
    if (!before.adhesionOuverte) {
      // Adhésion fermée avant le test : RIB d'essai le temps du test, remis comme avant à la fin
      const r = await req('PUT', '/api/admin/reglages', { body: { ribTitulaire: 'TEST AUTOMATIQUE NE PAS PAYER', ribIban: ibanEssai(), ribBic: 'ZZZZFRPPXXX', adhesionActive: true } });
      assert.equal(r.status, 200, JSON.stringify(r.data));
      assert.equal(r.data.adhesionOuverte, true);
    }
    const s = (await req('GET', '/api/admin/reglages')).data;
    const page = (await req('GET', '/bulletin-adhesion.html')).data;
    assert.match(page, /id="adhesion-form"/, 'formulaire affiché');
    assert.match(page, /href="#adherer-en-ligne" class="btn-download btn-en-ligne"/, 'bouton « Adhérer en ligne »');
    assert.match(page, /<script src="assets\/adhesion\.js\?v=\w+" defer>/);
    assert.ok(!page.includes(s.ribIban) && !page.includes(s.ribIban.replace(/\s/g, '')), 'IBAN jamais écrit dans la page');
    assert.match(page, new RegExp(`<div class="price">${s.cotisationMensuelle} <span>€ / mois`));
    assert.match(page, new RegExp(`ou ${s.cotisationAnnuelle} € par an`));
    assert.match(page, /name="rythme" value="mensuel" checked/, 'choix : par mois ou à l’année');
    assert.match(page, /<h2[^>]*>Adhérer par courrier<\/h2>/);

    const jeton = 'essai-' + Date.now().toString(36) + '-abcdefghij';
    const base = { prenom: 'Test', nom: 'Adhésion automatique', email: 'adhesion@example.org', ville: 'Lyon', don: 5, consentement: true, jeton };
    assert.equal((await req('POST', '/api/adhesion', { body: { ...base, consentement: false } })).status, 400, 'case à cocher obligatoire');
    assert.equal((await req('POST', '/api/adhesion', { body: { ...base, email: 'pas-un-email' } })).status, 400);
    assert.equal((await req('POST', '/api/adhesion', { body: base, headers: { 'X-Requested-With': '' } })).status, 403, 'protection CSRF');
    const piege = await req('POST', '/api/adhesion', { body: { ...base, jeton: jeton + '-robot', site: 'http://spam.example' } });
    assert.equal(piege.status, 200);
    assert.equal(piege.data.numero, undefined, 'robot : aucune fiche');

    const a = await req('POST', '/api/adhesion', { body: base });
    assert.equal(a.status, 201, JSON.stringify(a.data));
    assert.match(a.data.numero, new RegExp(`^${s.numeroPrefixe}-\\d{4}-\\d{4,}$`));
    assert.equal(a.data.reference, a.data.numero, 'le numéro sert de référence de virement');
    assert.equal(a.data.rythme, 'annuel');
    assert.equal(a.data.total, s.cotisationAnnuelle + 5);
    assert.equal(a.data.rib.iban, s.ribIban);
    const again = await req('POST', '/api/adhesion', { body: base });
    assert.equal(again.status, 200, 'formulaire renvoyé : même fiche');
    assert.equal(again.data.numero, a.data.numero);
    const b = await req('POST', '/api/adhesion', { body: { ...base, prenom: 'Second', jeton: jeton + '-2', don: '' } });
    assert.equal(b.status, 201, JSON.stringify(b.data));
    assert.notEqual(b.data.numero, a.data.numero);
    let list = (await req('GET', '/api/admin/membres')).data;
    const ma = list.find((m) => m.numero === a.data.numero);
    const mb = list.find((m) => m.numero === b.data.numero);
    created.push(ma.id, mb.id);
    assert.equal(ma.cotisation, 'Paiement attendu');
    assert.equal(ma.cotisations[0].statut, 'attendue');
    assert.equal(ma.source, 'formulaire');
    assert.ok((mb.doublon || []).includes(a.data.numero), 'même e-mail : signalé au bureau');

    // Cotisation par mois : premier virement d'un mois, puis virement permanent
    const mo = await req('POST', '/api/adhesion', { body: { ...base, prenom: 'Mensuel', email: 'adhesion-mois@example.org', jeton: jeton + '-mois', rythme: 'mensuel', don: '' } });
    assert.equal(mo.status, 201, JSON.stringify(mo.data));
    assert.equal(mo.data.rythme, 'mensuel');
    assert.equal(mo.data.total, s.cotisationMensuelle, 'premier virement : un mois');
    assert.equal(mo.data.annuel, s.cotisationAnnuelle);
    const mm = (await req('GET', '/api/admin/membres')).data.find((m) => m.numero === mo.data.numero);
    created.push(mm.id);
    assert.equal(mm.rythme, 'mensuel');

    // Relevé bancaire (format Crédit Agricole) : reconnu par le numéro, enregistré une seule fois
    const csv = ['Compte de dépôt;Association;', '', 'Date;Libellé;Débit euros;Crédit euros;',
      `${jourFr()};"VIR SEPA RECU /DE TEST ADHESION /MOTIF ${a.data.numero.replace(/-/g, ' ')}";;${a.data.total},00;`,
      `${jourFr()};PRLV SEPA EDF;45,10;;`, `${jourFr()};VIR INCONNU XYZ;;20,00;`,
      `${jourFr()};"VIR PERMANENT /MOTIF ${mo.data.numero}";;${s.cotisationMensuelle},00;`].join('\r\n');
    const prev = await req('POST', '/api/admin/rapprochement', { body: { csv } });
    assert.equal(prev.status, 200, JSON.stringify(prev.data));
    assert.equal(prev.data.credits, 3, 'seuls les virements reçus');
    const monthLine = prev.data.lignes.find((l) => l.membre && l.membre.numero === mo.data.numero);
    assert.equal(monthLine.etat, 'ok', 'mensualité reconnue');
    const line = prev.data.lignes.find((l) => l.membre && l.membre.numero === a.data.numero);
    assert.equal(line.etat, 'ok', JSON.stringify(line));
    assert.equal(prev.data.lignes.find((l) => /INCONNU/.test(l.libelle)).etat, 'inconnu');
    const ap = await req('POST', '/api/admin/rapprochement', { body: { csv, appliquer: true, lignes: [line.empreinte, monthLine.empreinte] } });
    assert.equal(ap.data.enregistres, 2);
    const monthPaid = (await req('GET', '/api/admin/membres')).data.find((m) => m.id === mm.id);
    assert.equal(monthPaid.cotisation, 'À jour', 'premier mois réglé');
    // Au mois, la cotisation de l'année va du mois d'inscription à décembre : un seul virement la solde en décembre
    const c0 = monthPaid.cotisations[0];
    assert.equal(c0.statut, c0.montant > s.cotisationMensuelle ? 'en cours' : 'reçue');
    const re = await req('POST', '/api/admin/rapprochement', { body: { csv } });
    assert.equal(re.data.lignes.find((l) => l.empreinte === line.empreinte).etat, 'deja', 'jamais enregistré deux fois');
    list = (await req('GET', '/api/admin/membres')).data;
    const paid = list.find((m) => m.id === ma.id);
    assert.equal(paid.cotisation, 'À jour');
    assert.equal(paid.cotisations[0].mode, 'virement');

    // Annulation, puis paiement saisi à la main
    const year = paid.cotisations[0].annee;
    const undo = await req('DELETE', `/api/admin/membres/${ma.id}/cotisations/${year}`);
    assert.equal(undo.status, 200, JSON.stringify(undo.data));
    assert.equal(undo.data.cotisation, 'Paiement attendu');
    const pay = await req('POST', `/api/admin/membres/${ma.id}/paiement`, { body: { annee: year, date: '2026-11-28', mode: 'chèque', don: 5 } });
    assert.equal(pay.status, 200, JSON.stringify(pay.data));
    assert.equal(pay.data.cotisation, 'À jour');
    assert.equal((await req('POST', `/api/admin/membres/${ma.id}/paiement`, { body: { annee: year } })).status, 409, 'cotisation déjà payée');

    // Fiche modifiée : le numéro et l'historique ne bougent pas
    const edit = await req('PUT', `/api/admin/membres/${ma.id}`, { body: { ...pay.data, ville: 'Vaulx-en-Velin', numero: 'AUTRE-1', cotisations: [] } });
    assert.equal(edit.data.numero, a.data.numero);
    assert.equal(edit.data.cotisations.length, 1);
    assert.equal(edit.data.ville, 'Vaulx-en-Velin');

    // Inscrit deux fois : les fiches sont réunies sous le plus ancien numéro
    const merged = await req('POST', `/api/admin/membres/${mb.id}/fusionner`, { body: { avec: ma.id } });
    assert.equal(merged.status, 200, JSON.stringify(merged.data));
    assert.equal(merged.data.numero, a.data.numero);
    created.splice(created.indexOf(mb.id), 1);
    assert.ok(!(await req('GET', '/api/admin/membres')).data.some((m) => m.id === mb.id));

    // Membre ajouté à la main par le bureau : numéro automatique lui aussi
    const manual = await req('POST', '/api/admin/membres', { body: { prenom: 'Test', nom: 'Saisie manuelle', cotisation: 'À jour' } });
    assert.equal(manual.status, 201);
    created.push(manual.data.id);
    assert.match(manual.data.numero, /^[A-Z]{2,8}-\d{4}-\d{4,}$/);
  } finally {
    for (const id of created) await req('DELETE', `/api/admin/membres/${id}`);
    await req('PUT', '/api/admin/reglages', { body: { adhesionActive: false, ribTitulaire: before.ribTitulaire || '', ribIban: before.ribIban || '', ribBic: before.ribBic || '' } });
    if (before.adhesionActive) await req('PUT', '/api/admin/reglages', { body: { adhesionActive: true } });
    await req('POST', '/api/logout');
    cookie = '';
  }
  if (!before.adhesionOuverte) assert.ok(!/id="adhesion-form"/.test((await req('GET', '/bulletin-adhesion.html')).data), 'formulaire retiré après le test');
});

test('mettre en avant l’association : actions, presse, pied de page, plan du site', { skip }, async () => {
  const actions = (await req('GET', '/actions-realisees.html')).data;
  assert.match(actions, /<ol class="frise">/, 'frise des actions');
  for (const album of ['reconnaissance', 'geneve', 'tournoi', 'soiree', 'paris']) assert.ok(actions.includes(`en-images.html#album-${album}`), 'lien vers l’album ' + album);
  assert.match(actions, /id="articles-rubrique"/, 'emplacement des articles de la rubrique');
  assert.ok(!actions.includes('<!--COTISATION-->'), 'montant de la cotisation rempli');
  assert.match(actions, /Adhérer : \d+ € par mois/);

  const presse = await req('GET', '/presse.html');
  assert.equal(presse.status, 200);
  assert.match(presse.data, /<h1 class="page-title">Espace presse<\/h1>/);
  assert.match(presse.data, /somalilande\.france@gmail\.com/);
  assert.match(presse.data, /<ul class="rdv-list"/, 'prochains rendez-vous calculés');
  assert.match(presse.data, /<link rel="canonical" href="[^"]*\/presse\.html"/);
  const kit = await fetch(BASE + '/documents/ASLF-dossier-de-presse.pdf');
  assert.equal(kit.status, 200, 'dossier de presse en ligne');
  assert.match(kit.headers.get('content-type') || '', /pdf/);

  const asso = (await req('GET', '/association.html')).data;
  assert.match(asso, /id="association-francaise"/);
  assert.match(asso, /id="reseau"[\s\S]*Île-de-France[\s\S]*Franche-Comté[\s\S]*Bourgogne[\s\S]*Occitanie/, 'réseau des associations partenaires');
  assert.match(presse.data, /<dt>Réseau<\/dt>/);
  assert.match(asso, /M\. Omar Egal/);
  assert.ok(asso.includes('href="presse.html"'));
  assert.ok((await req('GET', '/')).data.includes('href="actions-realisees.html" class="cta-ghost"'), 'bouton « Nos actions » en haut de l’accueil');

  for (const p of ['/', '/news.html', '/diplomatie.html', '/actions-realisees.html', '/association.html', '/connaitre-somaliland.html', '/en-images.html', '/videos.html', '/medias.html', '/bulletin-adhesion.html', '/liens-utiles.html', '/contact.html', '/mentions-legales.html', '/presse.html']) {
    const html = (await req('GET', p)).data;
    assert.match(html, /<li><a href="presse\.html">Espace presse<\/a><\/li>/, p + ' : Espace presse dans le pied de page');
    assert.match(html, /<div class="nav-dropdown"><a href="association\.html"[^>]*>L’association<\/a><a href="actions-realisees\.html"[^>]*>Actions réalisées<\/a><a href="presse\.html"/, p + ' : Espace presse dans le menu');
  }
  assert.match((await req('GET', '/sitemap.xml')).data, /\/presse\.html<\/loc>/);
});

test('date de l’événement d’un article et carte d’adhérent', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  cookie = '';
  const before = await req('GET', '/admin/carte.html?id=x');
  assert.equal(before.status, 302, 'carte réservée à l’espace de gestion');
  assert.match(before.headers.get('location') || '', /connexion\.html\?suite=carte\.html/);
  assert.equal((await req('POST', '/api/login', { body: { identifiant: LOGIN, password: PASSWORD } })).status, 200);
  const ids = [];
  try {
    const a = await req('POST', '/api/admin/articles', { body: { title: 'Test automatique : date d’événement', status: 'publié', section: 'actions-realisees', categoryKey: 'evenement', content: '<p>Test.</p>', eventDate: '2025-05-31' } });
    assert.equal(a.status, 201, JSON.stringify(a.data));
    ids.push(a.data.id);
    assert.equal(a.data.eventDate, '2025-05-31');
    assert.equal(a.data.date, '2025-05-31T12:00:00.000Z', 'la date affichée est celle de l’événement');
    assert.ok(Date.now() - Date.parse(a.data.published) < 600000, 'la date de publication reste celle du jour');
    const pub = (await req('GET', '/api/articles/' + a.data.slug)).data;
    assert.equal((pub.article || pub).date, '2025-05-31T12:00:00.000Z');
    const bad = await req('PUT', '/api/admin/articles/' + a.data.id, { body: { ...a.data, eventDate: '2025-02-30' } });
    assert.equal(bad.status, 200, JSON.stringify(bad.data));
    assert.equal(bad.data.eventDate, '', 'date impossible ignorée');
    assert.notEqual(bad.data.date, '2025-05-31T12:00:00.000Z');

    const m = await req('POST', '/api/admin/membres', { body: { prenom: 'Test', nom: 'Carte automatique', cotisation: 'À jour' } });
    assert.equal(m.status, 201);
    const page = await req('GET', '/admin/carte.html?id=' + m.data.id);
    assert.equal(page.status, 200);
    assert.match(page.data, /class="planche"/);
    assert.match(page.data, /@page \{ size: A4 portrait/);
    await req('DELETE', '/api/admin/membres/' + m.data.id);
    assert.match((await req('GET', '/admin/membres.html')).data, /carte\.html\?tous=a-jour/);
  } finally {
    for (const id of ids) {
      await req('DELETE', '/api/admin/articles/' + id);
      await req('DELETE', '/api/admin/articles/' + id + '?definitif=1');
    }
    await req('POST', '/api/logout');
    cookie = '';
  }
});

test('contenus du 30/11 : nouvelles pages, menu, brèves, mentions, bulletin, mot du Président', { skip }, async () => {
  for (const [p, txt] of [['/france-somaliland.html', 'Laas Geel, une découverte française'], ['/memoire.html', 'Rapport Gersony'.toLowerCase()],
    ['/revue-de-presse.html', 'La presse francophone sur le Somaliland'], ['/en.html', '€10 a month'], ['/so.html', '10 yuuro bishii']]) {
    const r = await req('GET', p);
    assert.equal(r.status, 200, p);
    assert.ok(r.data.toLowerCase().includes(txt.toLowerCase()), p + ' : ' + txt);
  }
  const home = (await req('GET', '/')).data;
  for (const href of ['france-somaliland.html', 'memoire.html', 'revue-de-presse.html', 'en.html', 'so.html']) assert.ok(home.includes('href="' + href + '"'), 'lien ' + href);
  assert.ok(home.includes('"telephone": "+33 6 64 15 76 58"') && home.includes('"streetAddress": "21 Robert Desnos"'), 'fiche Google complète');
  assert.ok(home.includes('Une année historique pour notre communauté'), 'extrait du mot du Président');
  const news = (await req('GET', '/news.html')).data;
  assert.ok(news.includes('mise à jour le 30 novembre 2026') && news.includes('Un rapport au Congrès américain maintient la position officielle'), 'brèves de novembre');
  const diplo = (await req('GET', '/diplomatie.html')).data;
  assert.ok(diplo.includes('Les grandes dates, de 1960 à 2026') && !diplo.includes('Rapport de l\'Union Africaine'), 'Diplomatie refaite, rapport attribué à Crisis Group');
  const connaitre = (await req('GET', '/connaitre-somaliland.html')).data;
  assert.ok(!connaitre.includes('autoproclam') && !connaitre.includes('30 % du chemin') && connaitre.includes('424,5 millions'), 'Connaître à jour');
  const mentions = (await req('GET', '/mentions-legales.html')).data;
  assert.ok(mentions.includes('+370 645 03378') && mentions.includes('id="photos"') && mentions.includes('id="donnees"'), 'mentions légales complètes');
  const liens = (await req('GET', '/liens-utiles.html')).data;
  assert.ok(liens.includes('slnec.net') && liens.includes('vérifiés le 30 novembre 2026'), 'liens utiles');
  const adh = (await req('GET', '/bulletin-adhesion.html')).data;
  const lien = /href="(\/fichiers\/[^"]+\.pdf)"/.exec(adh);
  assert.ok(lien, 'bulletin en ligne');
  const pdf = Buffer.from(await (await fetch(BASE + lien[1])).arrayBuffer());
  assert.ok(pdf.length > 250000 && pdf.length < 320000, 'nouveau bulletin (10 € par mois ou 120 € par an)');
  const prez = (await req('GET', '/api/articles/les-mots-du-president-mr-egal-omar')).data;
  assert.ok(prez.content.includes('Il y a trente-cinq ans') && !prez.content.includes('2020 à 2024'), 'mot du Président 2026');
  const sitemap = (await req('GET', '/sitemap.xml')).data;
  assert.ok(sitemap.includes('/memoire.html') && sitemap.includes('/revue-de-presse.html'), 'plan du site');
});

test('agenda : rendez-vous sur l’accueil, masqué une fois passé, décrit pour Google (fiche 16)', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  cookie = '';
  assert.equal((await req('POST', '/api/login', { body: { identifiant: LOGIN, password: PASSWORD } })).status, 200);
  const iso = (d) => d.toISOString().slice(0, 10);
  const futur = new Date(Date.now() + 40 * 86400000), passe = new Date(Date.now() - 3 * 86400000);
  const titre = 'Essai automatique agenda ' + Date.now().toString(36);
  assert.equal((await req('POST', '/api/admin/agenda', { body: { titre, date: iso(futur), lieu: '' } })).status, 400, 'lieu obligatoire');
  assert.equal((await req('POST', '/api/admin/agenda', { body: { titre, date: iso(futur), lieu: 'Vaulx-en-Velin', lien: 'javascript:alert(1)' } })).status, 400, 'lien https seulement');
  const a = await req('POST', '/api/admin/agenda', { body: { titre, date: iso(futur), heure: '14:30', lieu: 'Vaulx-en-Velin', lien: 'https://www.example.org/inscription' } });
  const b = await req('POST', '/api/admin/agenda', { body: { titre: titre + ' passé', date: iso(passe), lieu: 'Lyon' } });
  try {
    assert.equal(a.status, 201, JSON.stringify(a.data));
    const home = (await req('GET', '/')).data;
    assert.ok(home.includes(titre) && home.includes('à 14 h 30 · Vaulx-en-Velin'), 'rendez-vous affiché');
    assert.ok(!home.includes(titre + ' passé'), 'rendez-vous passé masqué');
    assert.ok(home.includes('"@type":"Event"') && home.includes('"name":"' + titre + '"'), 'données Event pour Google');
  } finally {
    for (const r of [a, b]) if (r.data && r.data.id) await req('DELETE', '/api/admin/agenda/' + r.data.id);
    await req('POST', '/api/logout');
    cookie = '';
  }
  assert.ok(!(await req('GET', '/')).data.includes(titre), 'rendez-vous supprimé');
});

// Code à 6 chiffres (TOTP, RFC 6238) calculé comme le ferait l'application du téléphone
function totpCode(cle, decalage = 0) {
  const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const ch of cle.toUpperCase()) { const v = A.indexOf(ch); if (v >= 0) bits += v.toString(2).padStart(5, '0'); }
  const bytes = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 1000 / 30) + decalage));
  const h = createHmac('sha1', Buffer.from(bytes)).update(counter).digest();
  const o = h[19] & 15;
  return String((((h[o] & 127) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3]) % 1000000).padStart(6, '0');
}

test('espace de gestion protégé : rôles, journal, code à usage unique, inactivité (chantier 5)', { skip: skip || (!PASSWORD && 'ASLF_MOT_DE_PASSE non défini') }, async () => {
  const login = async (identifiant, password, code) => { cookie = ''; return req('POST', '/api/login', { body: { identifiant, password, code } }); };
  assert.equal((await login(LOGIN, PASSWORD)).status, 200);
  const admin = cookie;
  const s0 = (await req('GET', '/api/session')).data;
  assert.equal(s0.role, 'administrateur');
  assert.equal(s0.inactivite, 30, 'déconnexion après 30 minutes sans activité');
  const suffixe = Date.now().toString(36);
  const red = { identifiant: 'test-redacteur-' + suffixe, password: 'Redacteur-essai-' + suffixe };
  const tres = { identifiant: 'test-tresorier-' + suffixe, password: 'Tresorier-essai-' + suffixe };
  const a = await req('POST', '/api/admin/comptes', { body: { ...red, role: 'redacteur', current: PASSWORD } });
  const b = await req('POST', '/api/admin/comptes', { body: { ...tres, role: 'tresorier', current: PASSWORD } });
  try {
    assert.equal(a.status, 201, JSON.stringify(a.data));
    assert.equal(a.data.role, 'redacteur');
    assert.equal(b.data.role, 'tresorier');
    const moi = (await req('GET', '/api/admin/comptes')).data.find((c) => c.moi);
    if ((await req('GET', '/api/admin/comptes')).data.filter((c) => c.role === 'administrateur').length === 1) {
      assert.equal((await req('PUT', '/api/admin/comptes?id=' + moi.id, { body: { role: 'redacteur' } })).status, 400, 'le dernier administrateur reste administrateur');
    }

    // Rédacteur : articles, pas les membres ni les réglages
    assert.equal((await login(red.identifiant, red.password)).status, 200);
    assert.equal((await req('GET', '/api/admin/articles')).status, 200);
    assert.equal((await req('GET', '/api/admin/agenda')).status, 200);
    for (const p of ['/api/admin/membres', '/api/admin/reglages', '/api/admin/comptes', '/api/admin/journal', '/api/admin/sauvegarde']) {
      assert.equal((await req('GET', p)).status, 403, 'rédacteur : ' + p);
    }
    assert.match((await req('GET', '/admin/membres.html')).headers.get('location') || '', /\/admin\/$/, 'page Membres fermée au rédacteur');

    // Code à usage unique : activation, connexion en deux étapes, code de secours, désactivation
    const k = (await req('POST', '/api/admin/2fa/preparer')).data;
    const cle = k.cle.replace(/ /g, '');
    assert.match(k.lien, /^otpauth:\/\/totp\//);
    const on = await req('POST', '/api/admin/2fa/activer', { body: { code: totpCode(cle) } });
    assert.equal(on.status, 200, JSON.stringify(on.data));
    assert.equal(on.data.codesSecours.length, 10);
    await req('POST', '/api/logout');
    const etape1 = await login(red.identifiant, red.password);
    assert.equal(etape1.data.code, true, 'le code est demandé après le mot de passe');
    assert.equal((await req('GET', '/api/session')).data.connected, false, 'pas de session sans le code');
    assert.equal((await login(red.identifiant, red.password, on.data.codesSecours[0])).status, 200, 'code de secours accepté');
    assert.equal((await login(red.identifiant, red.password, on.data.codesSecours[0])).status, 401, 'un code de secours ne sert qu’une fois');
    assert.equal((await login(red.identifiant, red.password, on.data.codesSecours[1])).status, 200);
    assert.equal((await req('POST', '/api/admin/2fa/desactiver', { body: { current: red.password } })).status, 200);
    await req('POST', '/api/logout');

    // Trésorier : membres et adhésion ; les autres réglages ne bougent pas
    assert.equal((await login(tres.identifiant, tres.password)).status, 200);
    assert.equal((await req('GET', '/api/admin/membres')).status, 200);
    assert.equal((await req('GET', '/api/admin/articles')).status, 403);
    const avant = (await req('GET', '/api/admin/reglages')).data;
    await req('PUT', '/api/admin/reglages', { body: { alerteEmail: 'pirate@example.org' } });
    assert.equal((await req('GET', '/api/admin/reglages')).data.alerteEmail, avant.alerteEmail, 'le trésorier ne change pas l’adresse des alertes');
    assert.match((await req('GET', '/admin/')).headers.get('location') || '', /membres\.html$/, 'le trésorier arrive sur Membres');
    await req('POST', '/api/logout');

    // Journal des actions
    cookie = admin;
    const journal = (await req('GET', '/api/admin/journal')).data;
    assert.ok(journal.some((j) => j.compte === red.identifiant && j.action === 'Connexion avec un code de secours'), 'connexion notée');
    assert.ok(journal.some((j) => j.compte === LOGIN && j.action === 'Compte d’accès créé'), 'création de compte notée');
    assert.ok(journal.some((j) => j.compte === red.identifiant && j.action === 'Code à usage unique activé'));
  } finally {
    cookie = admin;
    for (const r of [a, b]) if (r.data && r.data.id) await req('DELETE', '/api/admin/comptes?id=' + r.data.id);
    await req('POST', '/api/logout');
    cookie = '';
  }
});
