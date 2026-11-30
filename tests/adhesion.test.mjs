/**
 * ASLF — Adhésion en ligne, sans réseau : relevés des principales banques françaises,
 * montants et dates, IBAN, année de cotisation, cotisation de 10 € par mois ou 120 € par an,
 * passage en « En retard ».
 * Lance le code PHP du site en ligne de commande, sur une base de données temporaire
 * (test ignoré si PHP n'est pas installé sur l'ordinateur).
 * Usage : node --test "tests/*.test.mjs"
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const probe = spawnSync('php', ['-v'], { encoding: 'utf8' });
const skip = probe.error || probe.status !== 0 ? 'PHP absent de cet ordinateur' : false;
const bootstrap = fileURLToPath(new URL('../public/app/bootstrap.php', import.meta.url));

/** Exécute du PHP avec le code du site, sur une base vide, et renvoie ce qu'il affiche (JSON). */
function php(code, input = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'aslf-essai-'));
  try {
    const r = spawnSync('php', ['-r', `require ${JSON.stringify(bootstrap)}; $in = json_decode(base64_decode(getenv('ASLF_ENTREE')), true); ${code}`], {
      env: { ...process.env, ASLF_DATA_DIR: dir, ASLF_ENTREE: Buffer.from(JSON.stringify(input)).toString('base64') },
      encoding: 'utf8',
    });
    if (r.status !== 0) throw new Error(r.stderr || r.stdout);
    return JSON.parse(r.stdout);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

// Deux membres : Hodan Ali (ASLF-2026-0001, cotisation 2027 attendue) et Ahmed Yusuf (ASLF-2026-0002)
const MEMBRES = `
  $a = save_member(['prenom' => 'Hodan', 'nom' => 'Ali', 'email' => 'hodan@example.org', 'adhesion' => '2026-01-10']);
  $a['cotisations'] = [['annee' => 2027, 'montant' => 10, 'don' => 0, 'statut' => 'attendue', 'demandeLe' => now_iso(), 'source' => 'formulaire']];
  $a['cotisation'] = 'Paiement attendu';
  write_member(db(), $a, true);
  save_member(['prenom' => 'Ahmed', 'nom' => 'Yusuf', 'email' => 'ahmed@example.org', 'adhesion' => '2026-02-01']);
`;

const RELEVES = {
  'Crédit Agricole (Windows-1252, libellé sur plusieurs lignes)': {
    latin1: true,
    csv: 'Téléchargement du 28/11/2026;;;;\n;;;;\nCompte de Dépôt;;;;\nSolde au 28/11/2026 1 234,56 €;;;;\n;;;;\nDate;Libellé;Débit euros;Crédit euros;\n'
      + '25/11/2026;"VIREMENT EN VOTRE FAVEUR\n    MME HODAN ALI\n    ASLF-2026-0001";;10,00;\n24/11/2026;"PRELEVEMENT EDF";52,30;;\n',
  },
  'LCL (sans ligne d’en-tête)': {
    csv: '25/11/2026;10,00;Virement;;VIR SEPA HODAN ALI ASLF 2026 0001;;\n24/11/2026;-52,30;Prélèvement;;PRLV EDF;;\n26/11/2026;15,00;Virement;;VIR M AHMED YUSUF COTISATION;;\n',
  },
  'Société Générale': {
    csv: '="0001234567890";Compte Associations;\nDate de l\'opération;Libellé;Détail de l\'écriture;Montant de l\'opération;Devise\n'
      + '25/11/2026;VIR RECU    1234567;DE: MME HODAN ALI MOTIF: ASLF20260001 REF: 98765;10,00;EUR\n24/11/2026;PRELEVEMENT EUROPEEN;DE: EDF;-52,30;EUR\n',
  },
  'BNP Paribas': {
    csv: 'Date opération;Catégorie;Sous-catégorie;Libellé opération;Montant opération;Pointage opération\n'
      + '25/11/2026;Revenus;Virements reçus;VIR SEPA RECU /DE HODAN ALI /MOTIF ASLF-2026-0001;10,00;0\n24/11/2026;Logement;Énergie;PRLV SEPA EDF;-52,30;0\n',
  },
  'Boursorama': {
    csv: 'dateOp;dateVal;label;category;categoryParent;supplierFound;amount;comment;accountNum;accountLabel;accountbalance\n'
      + '2026-11-25;2026-11-25;"VIR SEPA HODAN ALI ASLF-2026-0001";"Virements reçus";"Virements";"";10,00;"";00012345678;"Compte Asso";1234,56\n',
  },
  'Qonto (virgules, montants à l’anglaise)': {
    csv: 'Settlement date (UTC),Operation date (UTC),Total amount (incl. VAT),Currency,Counterparty name,Payment method,Initiator,Reference\n'
      + '2026-11-25 10:12:00,2026-11-25 10:11:00,10.00,EUR,HODAN ALI,transfer,,ASLF-2026-0001\n2026-11-24 09:00:00,2026-11-24 09:00:00,-52.30,EUR,EDF,direct_debit,,FACTURE\n',
  },
  'La Banque Postale': {
    csv: 'Numéro Compte;0123456X020\nType;CCP\nDate;Solde (EUROS)\n28/11/2026;1234,56\nDate;Libellé;Montant(EUROS)\n25/11/2026;VIREMENT DE MME HODAN ALI ASLF-2026-0001;+10,00\n',
  },
  'Crédit Mutuel': {
    csv: 'Date;Date de valeur;Débit;Crédit;Libellé;Solde\n25/11/2026;25/11/2026;;10,00;VIR HODAN ALI ASLF-2026-0001;1234,56\n24/11/2026;24/11/2026;52,30;;PRLV EDF;1224,56\n',
  },
};

test('relevés bancaires : le virement de Hodan Ali est reconnu dans chaque format', { skip }, () => {
  const input = Object.fromEntries(Object.entries(RELEVES).map(([k, v]) => [k, Buffer.from(v.csv, v.latin1 ? 'latin1' : 'utf8').toString('base64')]));
  const out = php(`${MEMBRES}
    $res = [];
    foreach ($in as $name => $b64) {
      $r = bank_reconcile(['csv' => base64_decode($b64)]);
      $res[$name] = array_map(static fn ($l) => [$l['date'], $l['montant'], $l['etat'], $l['membre']['numero'] ?? null, $l['type']], $r['lignes']);
    }
    echo json_encode($res);`, input);
  for (const name of Object.keys(RELEVES)) {
    const hodan = out[name].find((l) => l[3] === 'ASLF-2026-0001');
    assert.ok(hodan, `${name} : virement non reconnu ${JSON.stringify(out[name])}`);
    assert.deepEqual(hodan, ['2026-11-25', 10, 'ok', 'ASLF-2026-0001', 'numero'], name);
    assert.ok(out[name].every((l) => l[1] > 0), `${name} : seuls les crédits`);
  }
  const lcl = out['LCL (sans ligne d’en-tête)'];
  assert.deepEqual(lcl.find((l) => l[3] === 'ASLF-2026-0002'), ['2026-11-26', 15, 'a-verifier', 'ASLF-2026-0002', 'nom'], 'reconnu par le nom : à vérifier');
});

test('rapprochement : montant trop faible, virement familial, jamais enregistré deux fois', { skip }, () => {
  const csv = 'Date;Libellé;Montant\n'
    + '20/11/2026;VIR HODAN ALI ASLF-2026-0001;5,00\n'
    + '21/11/2026;VIR FAMILLE ASLF-2026-0001 ASLF-2026-0002;20,00\n'
    + '22/11/2026;VIR HODAN ALI ASLF-2026-0001;12,00\n';
  const out = php(`${MEMBRES}
    $csv = $in['csv'];
    $p = bank_reconcile(['csv' => $csv]);
    $ok = array_values(array_filter($p['lignes'], static fn ($l) => $l['date'] === '2026-11-22'))[0];
    $applied = bank_reconcile(['csv' => $csv, 'appliquer' => true, 'lignes' => [$ok['empreinte']]]);
    $again = bank_reconcile(['csv' => $csv]);
    $m = array_values(array_filter(list_members(), static fn ($m) => $m['numero'] === 'ASLF-2026-0001'))[0];
    echo json_encode(['avant' => array_column($p['lignes'], 'etat'), 'notes' => array_column($p['lignes'], 'note'),
      'enregistres' => $applied['enregistres'], 'apres' => array_column($again['lignes'], 'etat'), 'membre' => $m]);`, { csv });
  assert.deepEqual(out.avant, ['a-verifier', 'a-verifier', 'ok']);
  assert.match(out.notes[0], /inférieur/);
  assert.match(out.notes[1], /ASLF-2026-0002/);
  assert.equal(out.enregistres, 1);
  assert.equal(out.apres[2], 'deja');
  assert.equal(out.membre.cotisation, 'À jour');
  const c = out.membre.cotisations[0];
  assert.equal(c.statut, 'reçue');
  assert.equal(c.recu, 12);
  assert.equal(c.don, 2, 'ce qui dépasse la cotisation compte comme un don');
  assert.equal(c.recueLe, '2026-11-22');
  assert.equal(out.membre.adhesion, '2026-01-10', 'date d’adhésion conservée');
});

test('montants, dates, IBAN et numéros', { skip }, () => {
  const out = php(`
    echo json_encode([
      'montants' => array_map('bank_amount', ['1 234,56', '+10,00 €', '10.5', '−5,00', '1,234', '12,00-', 'abc', '']),
      'dates' => array_map('bank_date', ['25/11/2026', '25/11/26', '2026-11-25 10:12:00', '31/02/2026', 'Solde au 28/11/2026']),
      'iban' => [iban_valid($in['bon']), iban_valid($in['mauvais']), iban_valid('FR76300060000112345678901'), iban_format($in['bon'])],
      'bic' => [bic_valid('AGRIFRPP'), bic_valid('CCOPFRPPXXX'), bic_valid('AGRI FRPP')],
      'ascii' => ascii_lower('Libellé de l’Opération Écrite'),
    ]);`, { bon: 'FR1420041010050500013M02606', mauvais: 'FR1420041010050500013M02607' });
  assert.deepEqual(out.montants, [1234.56, 10, 10.5, -5, 1234, -12, null, null]);
  assert.deepEqual(out.dates, ['2026-11-25', '2026-11-25', '2026-11-25', '', '']);
  assert.deepEqual(out.iban, [true, false, false, 'FR14 2004 1010 0505 0001 3M02 606']);
  assert.deepEqual(out.bic, [true, true, false]);
  assert.equal(out.ascii, 'libelle de l operation ecrite');
});

test('année de cotisation et passage en « En retard » au 1er février', { skip }, () => {
  const out = php(`
    $t = static fn ($d) => strtotime($d . ' 12:00:00');
    $years = [cotisation_year($t('2026-08-31')), cotisation_year($t('2026-09-01')), cotisation_year($t('2026-12-31'))];
    setting_set('annee_suivante_mois', '0');
    $years[] = cotisation_year($t('2026-12-31'));
    setting_set('annee_suivante_mois', '9');
    $paid = ['cotisation' => 'À jour', 'cotisations' => [['annee' => 2026, 'statut' => 'reçue']]];
    $status = [member_status($paid, $t('2026-12-31')), member_status($paid, $t('2027-01-20')), member_status($paid, $t('2027-02-01')),
      member_status(['cotisation' => 'À jour', 'cotisations' => []], $t('2027-02-01')),
      member_status(['cotisation' => 'En retard', 'cotisations' => [['annee' => 2026, 'statut' => 'reçue'], ['annee' => 2027, 'statut' => 'attendue']]], $t('2027-03-01')),
      member_status(['cotisation' => 'Non concerné', 'cotisations' => [['annee' => 2020, 'statut' => 'reçue']]], $t('2027-03-01'))];
    $m = save_member(['prenom' => 'Ancien', 'nom' => 'Payeur', 'cotisation' => 'À jour']);
    $m['cotisations'] = [['annee' => 2026, 'montant' => 10, 'don' => 0, 'statut' => 'reçue', 'recueLe' => '2026-03-01', 'mode' => 'chèque']];
    write_member(db(), $m, true);
    $legacy = save_member(['prenom' => 'Sans', 'nom' => 'Historique', 'cotisation' => 'À jour']);
    $jan = adhesion_maintenance($t('2027-01-15'));
    $feb = adhesion_maintenance($t('2027-02-02'));
    $feb2 = adhesion_maintenance($t('2027-02-03'));
    $after = array_column(list_members(), 'cotisation', 'nom');
    echo json_encode(compact('years', 'status', 'jan', 'feb', 'feb2', 'after'));`);
  assert.deepEqual(out.years, [2026, 2027, 2027, 2026]);
  assert.deepEqual(out.status, ['À jour', 'À jour', 'En retard', 'À jour', 'Paiement attendu', 'Non concerné']);
  assert.equal(out.jan.statuts, 0, 'rien en janvier');
  assert.equal(out.feb.statuts, 1, 'le 1er février : une seule fiche change');
  assert.equal(out.feb2.statuts, 0, 'une seule fois par mois');
  assert.equal(out.after.Payeur, 'En retard');
  assert.equal(out.after.Historique, 'À jour', 'fiche sans historique : laissée au bureau');
});

test('numéros d’adhérent : uniques, par année, jamais réutilisés', { skip }, () => {
  const out = php(`
    $n = [];
    foreach (['2026-03-01', '2026-05-01', '2025-01-01', ''] as $d) $n[] = save_member(['prenom' => 'X', 'nom' => 'Y' . $d, 'adhesion' => $d])['numero'];
    delete_member(array_values(array_filter(list_members(), static fn ($m) => $m['numero'] === $n[1]))[0]['id']);
    $n[] = save_member(['prenom' => 'Z', 'nom' => 'Apres suppression', 'adhesion' => '2026-06-01'])['numero'];
    setting_set('numero_prefixe', 'ASS');
    $n[] = save_member(['prenom' => 'Nouveau', 'nom' => 'Prefixe', 'adhesion' => '2026-07-01'])['numero'];
    echo json_encode($n);`);
  const y = new Date().getFullYear();
  assert.deepEqual(out, ['ASLF-2026-0001', 'ASLF-2026-0002', 'ASLF-2025-0001', `ASLF-${y}-${y === 2026 ? '0003' : '0001'}`, `ASLF-2026-${y === 2026 ? '0004' : '0003'}`, `ASS-2026-${y === 2026 ? '0005' : '0004'}`]);
});

test('cotisation de 10 € par mois ou 120 € par an : état mois par mois, report, annulation', { skip }, () => {
  const out = php(`
    $t = static fn ($d) => strtotime($d . ' 12:00:00');
    $tarifs = [cotisation_monthly(), cotisation_amount()];
    // Adhérente au mois depuis septembre 2026 : 4 mois à régler cette année-là (40 €)
    $m = save_member(['prenom' => 'Hodan', 'nom' => 'Mensuelle', 'rythme' => 'mensuel']);
    $m['cotisations'] = [new_cotisation(2026, 9, ['statut' => 'attendue', 'demandeLe' => '2026-09-02T10:00:00.000Z', 'source' => 'formulaire'])];
    $m['cotisation'] = 'Paiement attendu';
    $etats = ['attente' => member_status($m, $t('2026-09-20'))];
    $m = apply_payment($m, ['recu' => 10, 'date' => '2026-09-05', 'source' => 'banque', 'banque' => 'h1']);
    $c = $m['cotisations'][0];
    $etats['sept'] = member_status($m, $t('2026-09-20'));
    $etats['oct'] = member_status($m, $t('2026-10-15'));
    $etats['nov_sans'] = member_status($m, $t('2026-11-02'));
    $m = apply_payment($m, ['recu' => 10, 'date' => '2026-10-05']);
    $etats['nov'] = member_status($m, $t('2026-11-02'));
    $m = apply_payment($m, ['recu' => 30, 'date' => '2026-11-05']); // 20 € pour finir 2026, 10 € pour janvier 2027
    $apres = $m['cotisations'];
    $etats['fev27'] = member_status($m, $t('2027-02-10'));
    $etats['mars27'] = member_status($m, $t('2027-03-02'));
    write_member(db(), $m, true);
    $annule = cancel_payment($m['id'], 2026);
    // Adhérent à l'année qui règle en deux fois : 60 € puis 60 €
    $a = save_member(['prenom' => 'Ahmed', 'nom' => 'Annuel']);
    $a = apply_payment($a, ['annee' => 2026, 'recu' => 60, 'date' => '2026-03-01']);
    $mi = [$a['cotisations'][0]['statut'], member_status($a, $t('2026-06-15')), member_status($a, $t('2026-08-01'))];
    $a = apply_payment($a, ['annee' => 2026, 'recu' => 60, 'date' => '2026-07-01']);
    $mi[] = $a['cotisations'][0]['statut'];
    $mi[] = member_status($a, $t('2027-01-20'));
    $page = adhesion_placeholders('<!--COTISATION--> € par mois ou <!--COTISATION-AN--> € par an');
    echo json_encode(compact('tarifs', 'etats', 'c', 'apres', 'annule', 'mi', 'page'));`);
  assert.deepEqual(out.tarifs, [10, 120]);
  assert.equal(out.page, '10 € par mois ou 120 € par an');
  assert.equal(out.c.montant, 40, 'de septembre à décembre : 4 mois');
  assert.equal(out.c.statut, 'en cours');
  assert.equal(out.c.paye, 10);
  assert.deepEqual(out.etats, { attente: 'Paiement attendu', sept: 'À jour', oct: 'À jour', nov_sans: 'En retard', nov: 'À jour', fev27: 'À jour', mars27: 'En retard' });
  assert.equal(out.apres[0].statut, 'reçue');
  assert.equal(out.apres[1].annee, 2027);
  assert.equal(out.apres[1].paye, 10, '10 € reportés sur 2027');
  assert.equal(out.annule.cotisations.length, 1, 'le report est annulé avec le versement');
  assert.equal(out.annule.cotisations[0].paye, 20);
  assert.equal(out.annule.cotisations[0].statut, 'en cours');
  assert.deepEqual(out.mi, ['en cours', 'À jour', 'En retard', 'reçue', 'À jour']);
});

test('rapprochement : virement permanent de 10 € reconnu, 10 € d’un adhérent à l’année à vérifier, don du premier virement', { skip }, () => {
  const csv = 'Date;Libellé;Montant\n05/11/2026;VIR PERMANENT HODAN ALI ASLF-2026-0001;10,00\n06/11/2026;VIR AHMED YUSUF ASLF-2026-0002;10,00\n07/11/2026;VIR SAGAL OMAR ASLF-2026-0003;15,00\n';
  const out = php(`
    save_member(['prenom' => 'Hodan', 'nom' => 'Ali', 'adhesion' => '2026-01-10', 'rythme' => 'mensuel']);
    save_member(['prenom' => 'Ahmed', 'nom' => 'Yusuf', 'adhesion' => '2026-02-01']);
    // Inscrite au mois en novembre avec un don de 5 € : premier virement de 15 €
    $s = save_member(['prenom' => 'Sagal', 'nom' => 'Omar', 'adhesion' => '2026-11-03', 'rythme' => 'mensuel']);
    $s['cotisations'] = [new_cotisation(2026, 11, ['don' => 5, 'statut' => 'attendue', 'demandeLe' => '2026-11-03T10:00:00.000Z', 'source' => 'formulaire'])];
    $s['cotisation'] = 'Paiement attendu';
    write_member(db(), $s, true);
    $p = bank_reconcile(['csv' => $in['csv']]);
    bank_reconcile(['csv' => $in['csv'], 'appliquer' => true, 'lignes' => [$p['lignes'][0]['empreinte'], $p['lignes'][2]['empreinte']]]);
    $again = bank_reconcile(['csv' => $in['csv']]);
    $one = static fn ($n) => array_values(array_filter(list_members(), static fn ($m) => $m['numero'] === $n))[0];
    $m = $one('ASLF-2026-0001');
    $d = $one('ASLF-2026-0003');
    echo json_encode(['etats' => array_column($p['lignes'], 'etat'), 'notes' => array_column($p['lignes'], 'note'), 'attendus' => array_column($p['lignes'], 'attendu'),
      'annees' => array_column($p['lignes'], 'annee'), 'apres' => array_column($again['lignes'], 'etat'), 'm' => $m, 'd' => $d]);`, { csv });
  assert.deepEqual(out.etats, ['ok', 'a-verifier', 'ok']);
  assert.deepEqual(out.attendus, [10, 120, 15], 'premier virement : un mois et le don annoncé');
  const dc = out.d.cotisations[0];
  assert.deepEqual([dc.paye, dc.don, dc.statut, dc.versements[0].cotisation, dc.versements[0].don], [10, 5, 'en cours', 10, 5], 'le don ne compte pas comme un mois');
  assert.match(out.notes[1], /par mois/);
  assert.equal(out.annees[0], 2026);
  assert.equal(out.apres[0], 'deja', 'jamais enregistré deux fois');
  const c = out.m.cotisations[0];
  assert.deepEqual([c.annee, c.debut, c.montant, c.paye, c.statut], [2026, 11, 20, 10, 'en cours']);
  assert.equal(c.versements.length, 1);
});
