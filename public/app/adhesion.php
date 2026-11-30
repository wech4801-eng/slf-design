<?php
/**
 * ASLF — Adhésion en ligne, numéro d'adhérent et paiement par virement.
 *
 *   - formulaire public sur la page « Adhérer / Faire un don » (bulletin-adhesion.html) ;
 *   - cotisation de 10 € par mois (virement permanent) ou de 120 € par an (en une fois),
 *     au choix de l'adhérent ; le montant mensuel se règle dans Réglages ;
 *   - numéro d'adhérent attribué automatiquement à chaque nouveau membre :
 *     PRÉFIXE-ANNÉE-NUMÉRO, par exemple ASLF-2026-0001. Il est unique et définitif :
 *     c'est aussi la référence à indiquer sur chaque virement, chaque année ;
 *   - paiement par virement sur le compte de l'association : le RIB (titulaire, IBAN, BIC)
 *     est saisi dans Réglages et n'est JAMAIS écrit dans le code (le dépôt est public).
 *     Il ne s'affiche qu'après l'inscription, avec le numéro à mettre en référence ;
 *   - suivi : « Paiement reçu » dans Membres, rapprochement automatique avec le relevé
 *     bancaire (fichier CSV de la banque), état « À jour » ou « En retard » recalculé chaque
 *     mois (un mois de délai), rappels par e-mail facultatifs.
 *
 * Tant que l'adhésion en ligne n'est pas activée avec un titulaire et un IBAN valide,
 * le site public ne change pas.
 */
declare(strict_types=1);

const COTISATION_MENSUELLE_PAR_DEFAUT = 10; // euros par mois, soit 120 € par an (montant voté en assemblée générale)
const RYTHMES = ['mensuel', 'annuel'];        // virement permanent chaque mois, ou un seul paiement pour l'année
const PREFIXE_PAR_DEFAUT = 'ASLF';
const DON_MAX = 10000;
const RELANCE_JOURS = 15;                  // rappel si le virement n'est pas arrivé après 15 jours
const RAPPELS_PAR_JOUR = 50;               // limite d'envoi d'e-mails automatiques par jour
const ADRESSE_POSTALE = '21 Robert Desnos, 69120 Vaulx-en-Velin'; // même adresse que la page Adhérer
const COTISATION_STATUTS = ['À jour', 'En retard', 'Paiement attendu', 'Non concerné'];
const MODES_PAIEMENT = ['virement', 'chèque', 'espèces', 'HelloAsso', 'autre'];
const IBAN_LONGUEURS = ['FR' => 27, 'MC' => 27, 'BE' => 16, 'LU' => 20, 'CH' => 21, 'DE' => 22, 'ES' => 24,
    'IT' => 27, 'NL' => 18, 'PT' => 25, 'AT' => 20, 'IE' => 22, 'GB' => 22];

// ── Réglages ─────────────────────────────────────────────────────────────────
function adhesion_settings(): array
{
    $iban = (string) setting_get('rib_iban', '');
    return [
        'adhesionActive' => setting_get('adhesion_active', '0') === '1',
        'adhesionOuverte' => adhesion_open(),
        'cotisationMensuelle' => cotisation_monthly(),
        'cotisationAnnuelle' => cotisation_amount(),
        'numeroPrefixe' => member_prefix(),
        'anneeSuivanteDes' => (int) setting_get('annee_suivante_mois', '9'),
        'rappelsActifs' => setting_get('rappels_actifs', '0') === '1',
        'ribTitulaire' => (string) setting_get('rib_titulaire', ''),
        'ribIban' => $iban === '' ? '' : iban_format($iban),
        'ribBic' => (string) setting_get('rib_bic', ''),
        'ribBanque' => (string) setting_get('rib_banque', ''),
        'anneeCotisation' => cotisation_year(),
    ];
}

/** Cotisation par mois (10 € par défaut). */
function cotisation_monthly(): int
{
    $n = (int) setting_get('cotisation_mensuelle', (string) COTISATION_MENSUELLE_PAR_DEFAUT);
    return $n >= 1 ? $n : COTISATION_MENSUELLE_PAR_DEFAUT;
}

/** Cotisation pour une année entière : douze mois (120 € pour 10 € par mois). */
function cotisation_amount(): int
{
    return 12 * cotisation_monthly();
}

/** « mensuel » (virement permanent) ou « annuel » (un seul paiement) ; les fiches anciennes sont annuelles. */
function member_rythme(array $m): string
{
    return ($m['rythme'] ?? '') === 'mensuel' ? 'mensuel' : 'annuel';
}

function member_prefix(?PDO $pdo = null): string
{
    $p = (string) setting_get('numero_prefixe', PREFIXE_PAR_DEFAUT, $pdo);
    return preg_match('/^[A-Z]{2,8}$/', $p) ? $p : PREFIXE_PAR_DEFAUT;
}

/** L'adhésion en ligne n'apparaît que si elle est activée ET que le RIB est complet. */
function adhesion_open(): bool
{
    return setting_get('adhesion_active', '0') === '1'
        && iban_valid((string) setting_get('rib_iban', ''))
        && trim((string) setting_get('rib_titulaire', '')) !== '';
}

function iban_normalize(mixed $v): string
{
    return strtoupper((string) preg_replace('/[\s\-.]+/u', '', str_clean($v, 64)));
}

/** Contrôle officiel de l'IBAN (clé « modulo 97 ») et longueur pour les pays les plus courants. */
function iban_valid(string $iban): bool
{
    if (!preg_match('/^([A-Z]{2})(\d{2})([A-Z0-9]{11,30})$/', $iban, $m)) return false;
    if (isset(IBAN_LONGUEURS[$m[1]]) && strlen($iban) !== IBAN_LONGUEURS[$m[1]]) return false;
    $digits = '';
    foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $c) {
        $digits .= ctype_digit($c) ? $c : (string) (ord($c) - 55);
    }
    $r = 0;
    foreach (str_split($digits, 7) as $chunk) $r = ((int) ($r . $chunk)) % 97;
    return $r === 1;
}

function iban_format(string $iban): string
{
    return trim(chunk_split($iban, 4, ' '));
}

function bic_valid(string $bic): bool
{
    return (bool) preg_match('/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic);
}

function save_adhesion_settings(array $in): void
{
    if (array_key_exists('ribIban', $in)) {
        $iban = iban_normalize($in['ribIban']);
        if ($iban !== '' && !iban_valid($iban)) {
            throw http_error(400, 'Cet IBAN n’est pas valide : recopiez-le depuis le RIB de l’association (27 caractères pour un compte français, en commençant par FR76).');
        }
        setting_set('rib_iban', $iban);
    }
    if (array_key_exists('ribBic', $in)) {
        $bic = iban_normalize($in['ribBic']);
        if ($bic !== '' && !bic_valid($bic)) throw http_error(400, 'Ce BIC n’est pas valide : il fait 8 ou 11 caractères (par exemple AGRIFRPP ou CCOPFRPPXXX).');
        setting_set('rib_bic', $bic);
    }
    if (array_key_exists('ribTitulaire', $in)) setting_set('rib_titulaire', plain($in['ribTitulaire'], 70));
    if (array_key_exists('ribBanque', $in)) setting_set('rib_banque', plain($in['ribBanque'], 80));
    if (array_key_exists('cotisationMensuelle', $in)) {
        $n = filter_var($in['cotisationMensuelle'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($n === false) throw http_error(400, 'La cotisation par mois doit être un nombre entier d’euros, entre 1 et 100.');
        setting_set('cotisation_mensuelle', (string) $n);
    }
    if (array_key_exists('numeroPrefixe', $in)) {
        $p = strtoupper(str_clean($in['numeroPrefixe'], 8));
        if (!preg_match('/^[A-Z]{2,8}$/', $p)) throw http_error(400, 'Le début des numéros d’adhérent doit faire de 2 à 8 lettres, sans accent ni espace (par exemple ASLF).');
        setting_set('numero_prefixe', $p);
    }
    if (array_key_exists('anneeSuivanteDes', $in)) {
        $mo = (int) $in['anneeSuivanteDes'];
        if (!in_array($mo, [0, 9, 10, 11, 12], true)) throw http_error(400, 'Mois de bascule vers l’année suivante non reconnu.');
        setting_set('annee_suivante_mois', (string) $mo);
    }
    if (array_key_exists('rappelsActifs', $in)) setting_set('rappels_actifs', !empty($in['rappelsActifs']) ? '1' : '0');
    if (array_key_exists('adhesionActive', $in)) {
        $on = !empty($in['adhesionActive']);
        if ($on && (!iban_valid((string) setting_get('rib_iban', '')) || trim((string) setting_get('rib_titulaire', '')) === '')) {
            throw http_error(400, 'Pour ouvrir l’adhésion en ligne, indiquez d’abord le titulaire du compte et l’IBAN de l’association, puis enregistrez.');
        }
        setting_set('adhesion_active', $on ? '1' : '0');
    }
}

/**
 * Année de cotisation d'une nouvelle adhésion payée pour l'année : l'année civile, ou l'année
 * suivante pour les adhésions faites à partir du mois choisi dans Réglages (septembre par défaut).
 * Le paiement mensuel, lui, commence le mois de l'adhésion.
 */
function cotisation_year(?int $t = null): int
{
    $t ??= time();
    $y = (int) date('Y', $t);
    $from = (int) setting_get('annee_suivante_mois', '9');
    return ($from >= 1 && (int) date('n', $t) >= $from) ? $y + 1 : $y;
}

// ── Numéro d'adhérent ────────────────────────────────────────────────────────
/** Exécute $fn dans une transaction qui verrouille l'écriture (deux inscriptions simultanées n'ont jamais le même numéro). */
function with_write_lock(callable $fn): mixed
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $r = $fn($pdo);
        $pdo->exec('COMMIT');
        return $r;
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
        throw $e;
    }
}

function sequence_next(PDO $pdo, string $name): int
{
    $up = $pdo->prepare('UPDATE sequences SET value = value + 1 WHERE name = ?');
    $up->execute([$name]);
    if ($up->rowCount() === 0) $pdo->prepare('INSERT INTO sequences (name, value) VALUES (?, 1)')->execute([$name]);
    $st = $pdo->prepare('SELECT value FROM sequences WHERE name = ?');
    $st->execute([$name]);
    return (int) $st->fetchColumn();
}

/** Prochain numéro libre pour l'année : ASLF-2026-0001, ASLF-2026-0002… (à appeler dans with_write_lock). */
function member_number(PDO $pdo, int $year, ?string $prefix = null): string
{
    $prefix ??= member_prefix($pdo);
    $year = max(1990, min(2999, $year));
    $chk = $pdo->prepare('SELECT 1 FROM members WHERE numero = ?');
    for ($i = 0; $i < 100; $i++) {
        $n = sprintf('%s-%04d-%04d', $prefix, $year, sequence_next($pdo, "adherent-$year"));
        $chk->execute([$n]);
        if (!$chk->fetchColumn()) return $n;
    }
    throw new RuntimeException('Numéro d’adhérent impossible à attribuer');
}

/** Année qui figure dans le numéro : celle de l'adhésion si elle est connue, sinon l'année en cours. */
function member_year(array $m): int
{
    $d = (string) ($m['adhesion'] ?? '');
    return preg_match('/^(\d{4})-/', $d, $mm) ? (int) $mm[1] : (int) date('Y');
}

/** Migration v3 : chaque membre déjà enregistré reçoit un numéro, dans l'ordre des adhésions. */
function number_existing_members(PDO $pdo): void
{
    $rows = $pdo->query('SELECT id, created_at, data FROM members WHERE numero IS NULL')->fetchAll();
    $list = [];
    foreach ($rows as $r) {
        $m = json_decode((string) $r['data'], true);
        if (!is_array($m)) continue;
        $m['id'] = $r['id'];
        $list[] = [(string) (($m['adhesion'] ?? '') ?: substr((string) $r['created_at'], 0, 10)), (string) $r['created_at'], $m];
    }
    usort($list, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    $year = (int) date('Y');
    $up = $pdo->prepare('UPDATE members SET numero = ?, email = ?, data = ? WHERE id = ?');
    foreach ($list as [$day, , $m]) {
        $m['numero'] = member_number($pdo, preg_match('/^(\d{4})/', $day, $mm) ? (int) $mm[1] : $year, PREFIXE_PAR_DEFAUT);
        // « À jour » au moment de la mise à jour : la cotisation de l'année est considérée comme payée
        if (($m['cotisation'] ?? '') === 'À jour' && empty($m['cotisations'])) {
            $m['cotisations'] = [['annee' => $year, 'montant' => cotisation_amount(), 'don' => 0, 'statut' => 'reçue', 'recueLe' => '', 'mode' => 'autre', 'source' => 'reprise']];
        }
        $up->execute([$m['numero'], mb_strtolower((string) ($m['email'] ?? '')), json_text($m), $m['id']]);
    }
}

// ── Fiches ───────────────────────────────────────────────────────────────────
function get_member(string $id, ?PDO $pdo = null): ?array
{
    $st = ($pdo ?? db())->prepare('SELECT data FROM members WHERE id = ?');
    $st->execute([$id]);
    $d = $st->fetchColumn();
    if ($d === false) return null;
    $m = json_decode((string) $d, true);
    return is_array($m) ? $m + ['id' => $id] : ['id' => $id];
}

function all_members_raw(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, data FROM members')->fetchAll() as $r) {
        $m = json_decode((string) $r['data'], true);
        if (is_array($m)) $out[] = $m + ['id' => $r['id']];
    }
    return $out;
}

function write_member(PDO $pdo, array $m, bool $update): void
{
    $params = [$m['nom'] ?? '', $m['prenom'] ?? '', $m['createdAt'], $m['updatedAt'], json_text($m),
        ($m['numero'] ?? '') !== '' ? $m['numero'] : null, mb_strtolower((string) ($m['email'] ?? '')), $m['id']];
    $sql = $update
        ? 'UPDATE members SET nom = ?, prenom = ?, created_at = ?, updated_at = ?, data = ?, numero = ?, email = ? WHERE id = ?'
        : 'INSERT INTO members (nom, prenom, created_at, updated_at, data, numero, email, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
    $pdo->prepare($sql)->execute($params);
}

// ── Cotisations : une ligne par année, réglée en une fois ou mois par mois ────
/**
 * Nouvelle cotisation pour une année : douze mois (120 €), ou seulement les mois restants
 * pour un paiement mensuel commencé en cours d'année (adhésion en octobre : 3 mois, 30 €).
 */
function new_cotisation(int $year, int $debut = 1, array $extra = []): array
{
    $mensuel = cotisation_monthly();
    $debut = max(1, min(12, $debut));
    return array_merge(['annee' => $year, 'debut' => $debut, 'mensuel' => $mensuel, 'montant' => $mensuel * (13 - $debut), 'paye' => 0, 'don' => 0], $extra);
}

/** Ce qui a été réglé sur la cotisation de l'année, sans le don. */
function cotisation_paid(array $c): float
{
    if (isset($c['paye'])) return (float) $c['paye'];
    // Lignes enregistrées avant le paiement mensuel : payée en entier ou pas du tout
    return ($c['statut'] ?? '') === 'reçue' ? (float) ($c['montant'] ?? 0) : 0.0;
}

/** Dernier mois de l'année couvert par les paiements (0 : aucun) : 10 € = un mois. */
function cotisation_covers(array $c): int
{
    if (($c['statut'] ?? '') === 'reçue') return 12;
    $debut = max(1, min(12, (int) ($c['debut'] ?? 1)));
    $mensuel = max(1, (int) ($c['mensuel'] ?? cotisation_monthly()));
    return max(0, min(12, $debut - 1 + (int) floor(cotisation_paid($c) / $mensuel + 1e-9)));
}

/** « reçue » (année réglée), « en cours » (mois par mois) ou « attendue » (rien reçu). */
function cotisation_state(array $c): string
{
    $paid = cotisation_paid($c);
    if ($paid > 0 && $paid + 0.001 >= (float) ($c['montant'] ?? 0)) return 'reçue';
    return $paid > 0 ? 'en cours' : 'attendue';
}

/**
 * État de la cotisation d'après les paiements : le mois précédent doit être réglé
 * (un mois de délai ; en janvier, la cotisation de l'année passée compte encore).
 * Paiement annuel : à jour jusqu'au 31 janvier de l'année suivante, comme avant.
 */
function member_status(array $m, ?int $t = null): string
{
    $cur = (string) ($m['cotisation'] ?? '');
    $list = $m['cotisations'] ?? [];
    if ($cur === 'Non concerné' || !is_array($list) || !$list) return $cur;
    $t ??= time();
    $y = (int) date('Y', $t);
    $mo = (int) date('n', $t);
    [$ty, $tm] = $mo === 1 ? [$y - 1, 12] : [$y, $mo - 1];
    $first = null;
    $rec = null;
    $pending = false;
    $paid = false;
    foreach ($list as $c) {
        $cy = (int) ($c['annee'] ?? 0);
        $start = $cy * 12 + max(1, min(12, (int) ($c['debut'] ?? 1)));
        if ($first === null || $start < $first) $first = $start;
        if ($cy === $ty) $rec = $c;
        if (($c['statut'] ?? '') === 'attendue') $pending = true;
        if (($c['statut'] ?? '') === 'reçue' || cotisation_paid($c) > 0) $paid = true;
    }
    if ($ty * 12 + $tm < $first) {
        // Rien n'était encore dû : nouvel adhérent, ou adhésion qui vaut pour l'année suivante
        return $paid ? 'À jour' : ($pending ? 'Paiement attendu' : $cur);
    }
    if ($rec !== null && cotisation_covers($rec) >= $tm) return 'À jour';
    return $pending ? 'Paiement attendu' : 'En retard';
}

function sort_cotisations(array $list): array
{
    usort($list, static fn ($a, $b) => (int) ($a['annee'] ?? 0) <=> (int) ($b['annee'] ?? 0));
    return array_values($list);
}

/**
 * Enregistre un paiement reçu sur une fiche.
 *   - paiement pour l'année : la cotisation attendue la plus ancienne (ou celle de l'année
 *     demandée), sinon celle de l'année en cours ; ce qui dépasse la cotisation compte comme un don ;
 *   - paiement mensuel : chaque versement s'ajoute à la cotisation de l'année où il est fait
 *     (10 € = un mois) ; ce qui dépasse l'année passe sur l'année suivante.
 * $p : annee?, recu? (euros reçus ; absent : la cotisation restant due), don?, date, mode, source, banque?, libelle?
 */
function apply_payment(array $m, array $p): array
{
    $monthly = member_rythme($m) === 'mensuel';
    $list = sort_cotisations(is_array($m['cotisations'] ?? null) ? $m['cotisations'] : []);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['date'] ?? '')) ? (string) $p['date'] : date('Y-m-d');
    $year = isset($p['annee']) ? (int) $p['annee'] : null;
    $idx = null;
    foreach ($list as $i => $c) {
        if (($c['statut'] ?? '') === 'attendue' && ($year === null || (int) $c['annee'] === $year)) { $idx = $i; break; }
    }
    if ($idx === null) {
        $year ??= $monthly ? (int) substr($date, 0, 4) : cotisation_year();
        foreach ($list as $i => $c) {
            if ((int) $c['annee'] !== $year) continue;
            if (!$monthly && ($c['statut'] ?? '') === 'reçue') throw http_error(409, "La cotisation $year de cette personne est déjà enregistrée comme payée.");
            $idx = $i;
        }
        if ($idx === null) {
            // Premier paiement mensuel d'une fiche : il compte à partir du mois où il est fait
            $list[] = new_cotisation($year, $monthly && !$list ? (int) substr($date, 5, 2) : 1, ['source' => $p['source'] ?? 'manuel']);
            $idx = array_key_last($list);
        }
    }
    $v = ['date' => $date, 'mode' => in_array($p['mode'] ?? '', MODES_PAIEMENT, true) ? $p['mode'] : 'virement', 'source' => (string) ($p['source'] ?? 'manuel')];
    foreach (['banque', 'libelle'] as $k) if (!empty($p[$k])) $v[$k] = $p[$k];
    $c = $list[$idx];
    $fresh = ($c['statut'] ?? '') === 'attendue';  // le don promis à l'inscription laisse place au don reçu
    $c['paye'] = cotisation_paid($c);
    $c += ['debut' => 1, 'mensuel' => cotisation_monthly(), 'montant' => cotisation_amount()];
    $left = max(0.0, (float) $c['montant'] - $c['paye']);
    $donIn = max(0, (int) ($p['don'] ?? 0));
    if (isset($p['recu'])) {
        $recu = round(max(0.0, (float) $p['recu']), 2);
        $cotis = max(0.0, $recu - $donIn);
        $part = min($cotis, $left);
        $extra = round($cotis - $part, 2);
    } else {
        $part = $left;
        $extra = 0.0;
        $recu = round($left + $donIn, 2);
    }
    $don = $donIn;
    if ($extra > 0.001) {
        if ($monthly) {
            // Au-delà de l'année : versé sur la cotisation de l'année suivante
            $ny = (int) $c['annee'] + 1;
            $j = null;
            foreach ($list as $i => $x) if ((int) $x['annee'] === $ny) $j = $i;
            if ($j === null) { $list[] = new_cotisation($ny, 1, ['source' => $v['source']]); $j = array_key_last($list); }
            $n = $list[$j];
            $n['paye'] = cotisation_paid($n);
            $n += ['debut' => 1, 'mensuel' => cotisation_monthly(), 'montant' => cotisation_amount()];
            $moved = round(min($extra, max(0.0, (float) $n['montant'] - $n['paye'])), 2);
            if ($moved > 0) {
                $n['paye'] = round($n['paye'] + $moved, 2);
                $n['versements'] = array_merge(is_array($n['versements'] ?? null) ? $n['versements'] : [],
                    [['date' => $date, 'recu' => 0, 'cotisation' => $moved, 'don' => 0, 'mode' => $v['mode'], 'source' => $v['source'], 'report' => (int) $c['annee']]]);
                $n['statut'] = cotisation_state($n);
                $n['recueLe'] = $date;
                $list[$j] = $n;
                $v['reportSur'] = $ny;
                $v['reportMontant'] = $moved;
            }
            $don += (int) floor($extra - $moved + 1e-9);
        } else {
            $don += (int) floor($extra + 1e-9);
        }
    }
    $c['paye'] = round($c['paye'] + $part, 2);
    $c['don'] = ($fresh ? 0 : (int) ($c['don'] ?? 0)) + $don;
    $c['recu'] = round(($fresh ? 0.0 : (float) ($c['recu'] ?? 0)) + $recu, 2);
    $c['versements'] = array_merge(is_array($c['versements'] ?? null) ? $c['versements'] : [], [$v + ['recu' => $recu, 'cotisation' => round($part, 2), 'don' => $don]]);
    $c['statut'] = cotisation_state($c);
    $c['recueLe'] = $date;
    $c['mode'] = $v['mode'];
    $list[$idx] = $c;
    $m['cotisations'] = sort_cotisations($list);
    if (($m['adhesion'] ?? '') === '') $m['adhesion'] = $date;
    if (($m['cotisation'] ?? '') === 'Non concerné') $m['cotisation'] = '';
    $m['cotisation'] = member_status($m);
    $m['updatedAt'] = now_iso();
    return $m;
}

/** « Paiement reçu » saisi à la main dans Membres. */
function record_payment(string $id, array $in): array
{
    $year = filter_var($in['annee'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1990, 'max_range' => 2999]]);
    $montant = ($in['montant'] ?? '') === '' || ($in['montant'] ?? null) === null ? null
        : filter_var($in['montant'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
    $recu = ($in['recu'] ?? '') === '' || ($in['recu'] ?? null) === null ? null
        : filter_var(str_replace(',', '.', (string) $in['recu']), FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
    $don = filter_var(($in['don'] ?? '') === '' ? 0 : $in['don'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => DON_MAX]]);
    $date = (string) ($in['date'] ?? '');
    if ($year === false) throw http_error(400, 'Indiquez l’année de la cotisation (par exemple ' . date('Y') . ').');
    if ($montant === false) throw http_error(400, 'La cotisation due doit être un nombre entier d’euros.');
    if ($recu === false) throw http_error(400, 'Le montant reçu doit être un nombre d’euros (par exemple 10 ou 120).');
    if ($don === false) throw http_error(400, 'Le don doit être un nombre entier d’euros.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) $date = date('Y-m-d');
    $mode = in_array($in['mode'] ?? '', MODES_PAIEMENT, true) ? (string) $in['mode'] : 'virement';
    return with_write_lock(static function (PDO $pdo) use ($id, $year, $montant, $recu, $don, $date, $mode): array {
        $m = get_member($id, $pdo);
        if (!$m) throw http_error(404, 'Membre introuvable.');
        $list = is_array($m['cotisations'] ?? null) ? $m['cotisations'] : [];
        // Cotisation de l'année corrigée à la main (cotisation réduite, famille…)
        if ($montant !== null) {
            $found = false;
            foreach ($list as &$c) if ((int) $c['annee'] === $year && ($c['statut'] ?? '') !== 'reçue') { $c['montant'] = $montant; $found = true; }
            unset($c);
            if (!$found && !array_filter($list, static fn ($c) => (int) $c['annee'] === $year)) {
                $list[] = new_cotisation($year, 1, ['montant' => $montant, 'source' => 'manuel']);
            }
            $m['cotisations'] = $list;
        }
        $p = ['annee' => $year, 'don' => $don, 'date' => $date, 'mode' => $mode, 'source' => 'manuel'];
        if ($recu !== null) $p['recu'] = $recu;
        $m = apply_payment($m, $p);
        write_member($pdo, $m, true);
        return $m;
    });
}

/**
 * Annule le dernier paiement enregistré pour une année (saisi par erreur). Une cotisation
 * venue du formulaire redevient « attendue » ; une cotisation attendue est retirée.
 */
function cancel_payment(string $id, int $year): array
{
    return with_write_lock(static function (PDO $pdo) use ($id, $year): array {
        $m = get_member($id, $pdo);
        if (!$m) throw http_error(404, 'Membre introuvable.');
        $list = array_values(is_array($m['cotisations'] ?? null) ? $m['cotisations'] : []);
        $i = null;
        foreach ($list as $k => $c) if ((int) ($c['annee'] ?? 0) === $year) $i = $k;
        if ($i === null) throw http_error(404, "Aucune cotisation $year sur cette fiche.");
        $c = $list[$i];
        $vs = array_values(is_array($c['versements'] ?? null) ? $c['versements'] : []);
        if ($vs && !empty($vs[count($vs) - 1]['report'])) {
            $from = (int) $vs[count($vs) - 1]['report'];
            throw http_error(409, "Ce montant vient d’un versement fait pour $from : annulez-le sur la cotisation $from.");
        }
        $back = static function (array $c): ?array {
            if (empty($c['demandeLe'])) return null;
            foreach (['recueLe', 'recu', 'mode', 'banque', 'libelle', 'versements'] as $k) unset($c[$k]);
            $c['paye'] = 0;
            $c['statut'] = 'attendue';
            return $c;
        };
        if ($vs) {
            $v = array_pop($vs);
            $c['paye'] = round(max(0.0, cotisation_paid($c) - (float) ($v['cotisation'] ?? 0)), 2);
            $c['don'] = max(0, (int) ($c['don'] ?? 0) - (int) ($v['don'] ?? 0));
            $c['recu'] = round(max(0.0, (float) ($c['recu'] ?? 0) - (float) ($v['recu'] ?? 0)), 2);
            $c['versements'] = $vs;
            if (!empty($v['reportSur'])) {
                // La part versée sur l'année suivante est retirée elle aussi
                foreach ($list as $k => $n) {
                    if ((int) ($n['annee'] ?? 0) !== (int) $v['reportSur']) continue;
                    $nv = array_values(is_array($n['versements'] ?? null) ? $n['versements'] : []);
                    for ($q = count($nv) - 1; $q >= 0; $q--) if ((int) ($nv[$q]['report'] ?? 0) === $year) { array_splice($nv, $q, 1); break; }
                    $n['versements'] = $nv;
                    $n['paye'] = round(max(0.0, cotisation_paid($n) - (float) ($v['reportMontant'] ?? 0)), 2);
                    $n['statut'] = cotisation_state($n);
                    $list[$k] = ($nv || $n['paye'] > 0) ? $n : $back($n);
                }
            }
            if ($vs) {
                $last = $vs[count($vs) - 1];
                $c['statut'] = cotisation_state($c);
                $c['recueLe'] = (string) ($last['date'] ?? '');
                $c['mode'] = (string) ($last['mode'] ?? '');
                $list[$i] = $c;
            } else {
                $list[$i] = $back($c);
            }
        } else {
            // Ligne sans détail des versements : on l'annule en entier
            $list[$i] = ($c['statut'] ?? '') === 'reçue' ? $back($c) : null;
        }
        $list = array_values(array_filter($list, static fn ($x) => $x !== null));
        $m['cotisations'] = $list;
        $m['cotisation'] = $list ? member_status($m) : 'En retard';
        $m['updatedAt'] = now_iso();
        write_member($pdo, $m, true);
        return $m;
    });
}

/**
 * Fusion de deux fiches de la même personne (inscrite deux fois) : on garde la plus
 * ancienne (son numéro), on y ajoute les cotisations et les coordonnées manquantes.
 */
function merge_members(string $id, string $otherId): array
{
    if ($otherId === '' || $otherId === $id) throw http_error(400, 'Choisissez la fiche à réunir avec celle-ci.');
    return with_write_lock(static function (PDO $pdo) use ($id, $otherId): array {
        $a = get_member($id, $pdo);
        $b = get_member($otherId, $pdo);
        if (!$a || !$b) throw http_error(404, 'Membre introuvable.');
        [$keep, $drop] = strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? '')) <= 0 ? [$a, $b] : [$b, $a];
        foreach (['prenom', 'nom', 'email', 'telephone', 'ville', 'adhesion', 'rythme'] as $k) {
            if (trim((string) ($keep[$k] ?? '')) === '' && trim((string) ($drop[$k] ?? '')) !== '') $keep[$k] = $drop[$k];
        }
        $years = [];
        $list = [];
        foreach ([$keep['cotisations'] ?? [], $drop['cotisations'] ?? []] as $src) {
            foreach (is_array($src) ? $src : [] as $c) {
                $y = (int) ($c['annee'] ?? 0);
                if (isset($years[$y])) {
                    // Même année sur les deux fiches : on garde celle où le plus a été payé
                    if (cotisation_paid($c) > cotisation_paid($list[$years[$y]])) $list[$years[$y]] = $c;
                    continue;
                }
                $years[$y] = count($list);
                $list[] = $c;
            }
        }
        $keep['cotisations'] = sort_cotisations($list);
        $note = 'Fiche ' . ($drop['numero'] ?? '') . ' réunie avec celle-ci le ' . date('d/m/Y') . '.';
        $keep['notes'] = mb_substr(trim(trim((string) ($keep['notes'] ?? '')) . "\n" . trim((string) ($drop['notes'] ?? '')) . "\n" . $note), 0, 2000);
        unset($keep['doublon']);
        $keep['cotisation'] = member_status($keep);
        $keep['updatedAt'] = now_iso();
        $pdo->prepare('DELETE FROM members WHERE id = ?')->execute([$drop['id']]);
        write_member($pdo, $keep, true);
        return $keep;
    });
}

// ── Inscription en ligne (public) ────────────────────────────────────────────
function member_by_token(string $token): ?array
{
    $st = db()->prepare('SELECT data FROM members WHERE data LIKE ?');
    $st->execute(['%"jeton":"' . $token . '"%']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) {
        $m = json_decode((string) $d, true);
        if (is_array($m) && ($m['jeton'] ?? '') === $token) return $m;
    }
    return null;
}

function pending_cotisation(array $m): ?array
{
    foreach (sort_cotisations(is_array($m['cotisations'] ?? null) ? $m['cotisations'] : []) as $c) {
        if (($c['statut'] ?? '') === 'attendue') return $c;
    }
    return null;
}

/** Ce que voit la personne juste après son inscription (et qu'elle reçoit par e-mail). */
function registration_result(array $m, ?bool $mailOk = null): array
{
    $c = pending_cotisation($m) ?? (sort_cotisations($m['cotisations'] ?? [])[0] ?? new_cotisation(cotisation_year()));
    $s = adhesion_settings();
    $monthly = member_rythme($m) === 'mensuel';
    $mensuel = (int) ($c['mensuel'] ?? cotisation_monthly());
    $don = (int) ($c['don'] ?? 0);
    return [
        'numero' => $m['numero'],
        'prenom' => $m['prenom'],
        'email' => $m['email'],
        'rythme' => $monthly ? 'mensuel' : 'annuel',
        'annee' => (int) $c['annee'],
        'mensuel' => $mensuel,
        'annuel' => 12 * $mensuel,
        'montant' => (int) $c['montant'],
        'don' => $don,
        // Montant du virement à faire maintenant : le premier mois, ou l'année entière (don compris)
        'total' => ($monthly ? $mensuel : (int) $c['montant']) + $don,
        'reference' => $m['numero'],
        'rib' => ['titulaire' => $s['ribTitulaire'], 'iban' => $s['ribIban'], 'bic' => $s['ribBic'], 'banque' => $s['ribBanque']],
        'adresse' => ADRESSE_POSTALE,
        'emailEnvoye' => $mailOk,
    ];
}

/** @return array{0: array, 1: bool} résultat, et true si une nouvelle fiche a été créée */
function register_member(array $in): array
{
    if (!adhesion_open()) throw http_error(409, 'L’adhésion en ligne n’est pas ouverte pour le moment : utilisez le bulletin d’adhésion ou écrivez-nous.');
    $token = is_string($in['jeton'] ?? null) && preg_match('/^[A-Za-z0-9-]{16,64}$/', $in['jeton']) ? $in['jeton'] : '';
    if ($token !== '' && ($done = member_by_token($token))) return [registration_result($done), false];

    $prenom = plain($in['prenom'] ?? '', 80);
    $nom = plain($in['nom'] ?? '', 80);
    $email = str_clean($in['email'] ?? '', 160);
    $tel = str_clean($in['telephone'] ?? '', 40);
    $ville = plain($in['ville'] ?? '', 80);
    $message = str_clean($in['message'] ?? '', 1000);
    $rythme = in_array($in['rythme'] ?? '', RYTHMES, true) ? (string) $in['rythme'] : 'annuel';
    $rawDon = $in['don'] ?? 0;
    $don = ($rawDon === '' || $rawDon === null) ? 0 : filter_var($rawDon, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => DON_MAX]]);
    if ($prenom === '' || $nom === '') throw http_error(400, 'Indiquez votre prénom et votre nom.');
    if (!preg_match(EMAIL_RE, $email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw http_error(400, 'Indiquez une adresse e-mail valide : nous y envoyons votre numéro d’adhérent.');
    if ($tel !== '' && !preg_match('/^[0-9+().\s\-]{6,40}$/', $tel)) throw http_error(400, 'Le numéro de téléphone ne semble pas correct.');
    if ($don === false) throw http_error(400, 'Le don doit être un nombre entier d’euros (ou laissez la case vide).');
    if (empty($in['consentement'])) throw http_error(400, 'Cochez la case pour confirmer votre adhésion et l’enregistrement de vos informations.');

    $now = now_iso();
    $m = with_write_lock(static function (PDO $pdo) use ($prenom, $nom, $email, $tel, $ville, $message, $don, $token, $now, $rythme): array {
        // Même adresse e-mail déjà enregistrée : on ne révèle rien au visiteur, le bureau est prévenu
        $st = $pdo->prepare('SELECT numero FROM members WHERE email = ? AND numero IS NOT NULL ORDER BY numero');
        $st->execute([mb_strtolower($email)]);
        $twins = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN)));
        $m = [
            'id' => new_id('mbr'),
            'prenom' => $prenom, 'nom' => $nom, 'email' => $email, 'telephone' => $tel, 'ville' => $ville,
            'statut' => 'Membre', 'cotisation' => 'Paiement attendu', 'adhesion' => '', 'rythme' => $rythme,
            'notes' => $message !== '' ? 'Message lors de l’inscription : ' . $message : '',
            'source' => 'formulaire', 'inscritLe' => $now, 'jeton' => $token,
            // Paiement mensuel : à partir du mois de l'adhésion ; paiement annuel : l'année de cotisation
            'cotisations' => [$rythme === 'mensuel'
                ? new_cotisation((int) date('Y'), (int) date('n'), ['don' => (int) $don, 'statut' => 'attendue', 'demandeLe' => $now, 'source' => 'formulaire'])
                : new_cotisation(cotisation_year(), 1, ['don' => (int) $don, 'statut' => 'attendue', 'demandeLe' => $now, 'source' => 'formulaire'])],
            'createdAt' => $now, 'updatedAt' => $now,
        ];
        if ($twins) $m['doublon'] = $twins;
        $m['numero'] = member_number($pdo, (int) date('Y'));
        write_member($pdo, $m, false);
        return $m;
    });
    $mailOk = mail_allowed($m['email']) ? send_mail($m['email'], 'Votre adhésion à l’ASLF — numéro ' . $m['numero'], welcome_text($m), alert_address(), 'Association Somalilandaise de France') : null;
    notify_new_member($m);
    return [registration_result($m, $mailOk), true];
}

// ── E-mails ──────────────────────────────────────────────────────────────────
/** Pas d'e-mail vers les adresses réservées aux essais (tests automatiques). */
function mail_allowed(string $to): bool
{
    // filter_var : une seule adresse, sans virgule ni guillemet (rien d'autre ne peut s'ajouter aux destinataires)
    return filter_var($to, FILTER_VALIDATE_EMAIL) !== false && preg_match(EMAIL_RE, $to)
        && !preg_match('/@((.+\.)?example\.(org|com|net)|.+\.(test|invalid|example|localhost))$/i', $to);
}

function alert_address(): string
{
    $a = (string) setting_get('alerte_email', DEFAULT_ALERT_EMAIL);
    return preg_match(EMAIL_RE, $a) ? $a : DEFAULT_ALERT_EMAIL;
}

function rib_lines(): string
{
    $s = adhesion_settings();
    return "  Titulaire du compte : {$s['ribTitulaire']}\n  IBAN : {$s['ribIban']}\n"
        . ($s['ribBic'] !== '' ? "  BIC : {$s['ribBic']}\n" : '')
        . ($s['ribBanque'] !== '' ? "  Banque : {$s['ribBanque']}\n" : '');
}

function mail_footer(): string
{
    return "\nUne question ? Répondez simplement à cet e-mail.\n\n"
        . "Association Somalilandaise de France (ASLF)\n" . site_url() . "\n\n"
        . 'Vos informations servent uniquement à la gestion de votre adhésion : ' . site_url() . "/mentions-legales.html#donnees\n";
}

function welcome_text(array $m): string
{
    $r = registration_result($m);
    $hello = "Bonjour {$m['prenom']},\n\n"
        . "Merci pour votre adhésion à l’Association Somalilandaise de France !\n\n"
        . "Votre numéro d’adhérent : {$m['numero']}\n\n";
    $ref = "Indiquez bien la référence {$m['numero']} : c’est ainsi que nous reconnaissons votre paiement. ";
    if ($r['rythme'] === 'mensuel') {
        return $hello
            . "Vous avez choisi de régler votre cotisation chaque mois : {$r['mensuel']} € par mois.\n"
            . "Dans l’application ou sur le site de votre banque, créez un virement permanent (on dit aussi « virement programmé ») :\n"
            . rib_lines()
            . "  Montant : {$r['mensuel']} € par mois\n"
            . "  Référence (motif du virement) : {$m['numero']}\n\n"
            . ($r['don'] > 0 ? "Pour votre don de {$r['don']} €, ajoutez-le au premier virement (soit {$r['total']} €) ou faites un virement à part, avec la même référence.\n\n" : '')
            . $ref . "Votre adhésion est confirmée dès que le premier virement nous parvient.\n\n"
            . "Vous préférez régler l’année en une fois ? Faites un seul virement de {$r['annuel']} € avec la même référence, "
            . "ou envoyez un chèque de {$r['annuel']} € à l’ordre de l’Association ASLF, avec votre numéro {$m['numero']} au dos, à : " . ADRESSE_POSTALE . ".\n"
            . mail_footer();
    }
    $don = $r['don'] > 0 ? " + {$r['don']} € de don" : '';
    return $hello
        . "Pour régler votre cotisation {$r['annee']} ({$r['montant']} €$don), faites un virement :\n"
        . rib_lines()
        . "  Montant : {$r['total']} €\n"
        . "  Référence (motif du virement) : {$m['numero']}\n\n"
        . $ref . "Votre adhésion est confirmée dès que le virement nous parvient.\n\n"
        . "Vous préférez payer par chèque ? Envoyez un chèque de {$r['total']} € à l’ordre de l’Association ASLF, "
        . "avec votre numéro {$m['numero']} au dos, à : " . ADRESSE_POSTALE . ".\n\n"
        . "Les années suivantes, il suffit de refaire un virement avec la même référence. "
        . "Vous pouvez aussi régler {$r['mensuel']} € par mois, par virement permanent.\n"
        . mail_footer();
}

function notify_new_member(array $m): void
{
    if (!mail_allowed((string) $m['email'])) return;
    $c = pending_cotisation($m);
    $body = "Nouvelle adhésion en ligne sur le site.\n\n"
        . "Numéro d’adhérent : {$m['numero']}\n"
        . "Nom : {$m['prenom']} {$m['nom']}\nE-mail : {$m['email']}\n"
        . ($m['telephone'] !== '' ? "Téléphone : {$m['telephone']}\n" : '')
        . ($m['ville'] !== '' ? "Ville : {$m['ville']}\n" : '')
        . ($c ? (member_rythme($m) === 'mensuel'
            ? 'Cotisation : ' . (int) ($c['mensuel'] ?? cotisation_monthly()) . ' € par mois, par virement permanent' . ((int) $c['don'] > 0 ? " (+ don de {$c['don']} €)" : '') . " — premier virement attendu avec la référence {$m['numero']}\n"
            : "Cotisation {$c['annee']} : {$c['montant']} € pour l’année" . ((int) $c['don'] > 0 ? " + don de {$c['don']} €" : '') . " — virement attendu avec la référence {$m['numero']}\n") : '')
        . (!empty($m['doublon']) ? "\nATTENTION : même adresse e-mail que " . implode(', ', $m['doublon']) . " (inscription en double ? Vous pouvez réunir les deux fiches dans Membres).\n" : '')
        . ($m['notes'] !== '' ? "\n{$m['notes']}\n" : '')
        . "\nFiche du membre : " . site_url() . "/admin/membres.html\n";
    send_alert("Nouvelle adhésion : {$m['prenom']} {$m['nom']} ({$m['numero']})", $body, (string) $m['email']);
}

function reminder_text(array $m, array $c): string
{
    if (member_rythme($m) === 'mensuel') {
        $mensuel = (int) ($c['mensuel'] ?? cotisation_monthly());
        return "Bonjour {$m['prenom']},\n\n"
            . "Vous vous êtes inscrit(e) à l’ASLF il y a quelques jours (numéro d’adhérent {$m['numero']}), "
            . "mais nous n’avons pas encore reçu votre premier virement mensuel.\n\n"
            . "Si vous avez déjà créé le virement permanent, merci et ne tenez pas compte de ce message. Sinon, voici les coordonnées :\n"
            . rib_lines() . "  Montant : $mensuel € par mois (virement permanent)\n  Référence (motif du virement) : {$m['numero']}\n" . mail_footer();
    }
    $total = (int) $c['montant'] + (int) ($c['don'] ?? 0);
    return "Bonjour {$m['prenom']},\n\n"
        . "Vous vous êtes inscrit(e) à l’ASLF il y a quelques jours (numéro d’adhérent {$m['numero']}), "
        . "mais nous n’avons pas encore reçu votre cotisation {$c['annee']}.\n\n"
        . "Si vous avez déjà fait le virement, merci et ne tenez pas compte de ce message. Sinon, voici les coordonnées :\n"
        . rib_lines() . "  Montant : $total €\n  Référence (motif du virement) : {$m['numero']}\n" . mail_footer();
}

function renewal_text(array $m, int $year): string
{
    $amount = cotisation_amount();
    $mensuel = cotisation_monthly();
    return "Bonjour {$m['prenom']},\n\n"
        . "Merci pour votre soutien à l’Association Somalilandaise de France ! La cotisation $year ($amount € pour l’année) est ouverte.\n\n"
        . "Pour renouveler votre adhésion, faites un virement :\n"
        . rib_lines() . "  Montant : $amount €\n  Référence (motif du virement) : {$m['numero']}\n\n"
        . "Vous pouvez aussi régler $mensuel € par mois : créez un virement permanent avec la même référence, et votre adhésion se renouvelle toute seule.\n"
        . "Gardez la même référence chaque année : votre paiement est alors reconnu automatiquement.\n" . mail_footer();
}

// ── Entretien quotidien ──────────────────────────────────────────────────────
/**
 * Appelé une fois par jour (daily_maintenance) :
 *   - une fois par mois : l'état de la cotisation de chaque membre qui a un historique de
 *     paiements est recalculé (« En retard » si le mois précédent n'est pas réglé ; pour le
 *     paiement annuel, cela arrive au 1er février si l'année n'est pas payée) ;
 *   - si les rappels sont activés : un rappel 15 jours après une inscription sans virement,
 *     et, à partir du 10 janvier, une invitation à renouveler pour ceux qui avaient payé
 *     l'année passée en une fois (le virement permanent, lui, continue tout seul).
 */
function adhesion_maintenance(?int $t = null): array
{
    $t ??= time();
    $y = (int) date('Y', $t);
    $done = ['statuts' => 0, 'relances' => 0, 'renouvellements' => 0];
    $month = date('Y-m', $t);
    if (setting_get('cotisations_bascule', '') !== $month) {
        $done['statuts'] = with_write_lock(static function (PDO $pdo) use ($t, $month): int {
            $n = 0;
            foreach (all_members_raw($pdo) as $m) {
                if (empty($m['cotisations'])) continue;
                $s = member_status($m, $t);
                if ($s === ($m['cotisation'] ?? '')) continue;
                $m['cotisation'] = $s;
                $m['updatedAt'] = now_iso();
                write_member($pdo, $m, true);
                $n++;
            }
            setting_set('cotisations_bascule', $month, $pdo);
            return $n;
        });
    }
    if (setting_get('rappels_actifs', '0') !== '1' || !adhesion_open()) return $done;
    @set_time_limit(300);
    $budget = RAPPELS_PAR_JOUR;
    $today = date('Y-m-d', $t);
    $renew = (int) date('n', $t) === 1 && (int) date('j', $t) >= 10 && setting_get('renouvellement_envoye', '') !== (string) $y;
    $renewLeft = false;
    foreach (all_members_raw(db()) as $m) {
        if ($budget <= 0) { $renewLeft = true; break; }
        if (!mail_allowed((string) ($m['email'] ?? '')) || ($m['cotisation'] ?? '') === 'Non concerné' || ($m['statut'] ?? '') === 'Ancien membre') continue;
        $list = is_array($m['cotisations'] ?? null) ? $m['cotisations'] : [];
        $changed = false;
        foreach ($list as &$c) {
            if (($c['statut'] ?? '') !== 'attendue' || !empty($c['relanceLe']) || empty($c['demandeLe'])) continue;
            if (ts($c['demandeLe']) > $t - RELANCE_JOURS * 86400) continue;
            if (send_mail((string) $m['email'], "Votre cotisation ASLF {$c['annee']} — numéro {$m['numero']}", reminder_text($m, $c), alert_address(), 'Association Somalilandaise de France')) {
                $c['relanceLe'] = $today;
                $changed = true;
                $done['relances']++;
                $budget--;
            }
        }
        unset($c);
        if ($renew && member_rythme($m) === 'annuel' && empty($m['rappels'][(string) $y])) {
            $paid = 0;
            $hasYear = false;
            foreach ($list as $c) {
                if (($c['statut'] ?? '') === 'reçue') $paid = max($paid, (int) $c['annee']);
                if ((int) ($c['annee'] ?? 0) === $y) $hasYear = true;
            }
            if ($paid === $y - 1 && !$hasYear && send_mail((string) $m['email'], "Cotisation ASLF $y — votre référence {$m['numero']}", renewal_text($m, $y), alert_address(), 'Association Somalilandaise de France')) {
                $m['rappels'] = (is_array($m['rappels'] ?? null) ? $m['rappels'] : []) + [(string) $y => $today];
                $changed = true;
                $done['renouvellements']++;
                $budget--;
            }
        }
        if ($changed) {
            $m['cotisations'] = $list;
            $id = $m['id'];
            with_write_lock(static function (PDO $pdo) use ($id, $m): void {
                // Relire la fiche : elle a pu être modifiée entre-temps
                $fresh = get_member($id, $pdo);
                if (!$fresh) return;
                $fresh['cotisations'] = $m['cotisations'];
                if (isset($m['rappels'])) $fresh['rappels'] = $m['rappels'];
                write_member($pdo, $fresh, true);
            });
        }
    }
    if ($renew && !$renewLeft) setting_set('renouvellement_envoye', (string) $y);
    return $done;
}

// ── Rapprochement avec le relevé bancaire (fichier CSV) ──────────────────────
function ascii_lower(string $s): string
{
    $s = strtr(mb_strtolower($s), ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae']);
    $t = class_exists('Normalizer') ? (string) Normalizer::normalize($s, Normalizer::FORM_D) : $s;
    $t = (string) preg_replace('/\p{Mn}+/u', '', $t);
    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $t));
}

/** Lignes du fichier CSV, quel que soit le format de la banque (séparateur, encodage, lignes d'en-tête). */
function bank_csv_rows(string $raw): array
{
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $sample = array_slice(array_filter(explode("\n", $raw), static fn ($l) => trim($l) !== ''), 0, 40);
    $best = ';';
    $bestScore = -1;
    foreach ([';', ',', "\t", '|'] as $d) {
        $score = 0;
        foreach ($sample as $l) if (count(str_getcsv($l, $d, '"', '')) >= 3) $score++;
        if ($score > $bestScore) { $best = $d; $bestScore = $score; }
    }
    // fgetcsv lit aussi les libellés sur plusieurs lignes (entre guillemets), fréquents au Crédit Agricole
    $h = fopen('php://memory', 'r+');
    fwrite($h, $raw);
    rewind($h);
    $rows = [];
    while (($r = fgetcsv($h, 0, $best, '"', '')) !== false) {
        $r = array_map(static fn ($c) => trim((string) preg_replace('/\s+/u', ' ', (string) $c)), $r);
        // Excel : ="0123" pour garder les zéros
        $r = array_map(static fn ($c) => preg_match('/^="(.*)"$/', $c, $m) ? $m[1] : $c, $r);
        if (implode('', $r) !== '') $rows[] = $r;
    }
    fclose($h);
    return $rows;
}

function bank_date(string $s): string
{
    $s = trim($s);
    if (preg_match('~^(\d{4})-(\d{2})-(\d{2})~', $s, $m)) return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "$m[1]-$m[2]-$m[3]" : '';
    if (preg_match('~^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2}|\d{4})\b~', $s, $m)) {
        $y = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
        return checkdate((int) $m[2], (int) $m[1], $y) ? sprintf('%04d-%02d-%02d', $y, (int) $m[2], (int) $m[1]) : '';
    }
    return '';
}

/** Montant écrit à la française ou à l'anglaise : « 1 234,56 », « +10,00 € », « 10.00 », « −5,00 ». */
function bank_amount(string $s): ?float
{
    $s = str_replace(["\u{00A0}", "\u{202F}", ' ', '€', 'EUR', 'eur'], '', trim($s));
    $s = str_replace("\u{2212}", '-', $s);
    if ($s === '' || !preg_match('/^[+-]?[\d.,]*\d[\d.,]*-?$/', $s)) return null;
    $neg = str_starts_with($s, '-') || str_ends_with($s, '-');
    $s = trim($s, '+-');
    if (preg_match('/^(.*?)[.,](\d{1,2})$/', $s, $m)) $v = (float) (((string) preg_replace('/\D/', '', $m[1]) ?: '0') . '.' . $m[2]);
    else $v = (float) preg_replace('/\D/', '', $s);
    return $neg ? -$v : $v;
}

/** Repère la ligne d'en-tête (Date, Libellé, Montant ou Crédit…) ; sinon devine les colonnes. */
function bank_columns(array $rows): ?array
{
    foreach (array_slice($rows, 0, 40, true) as $i => $r) {
        $date = $credit = $debit = $amount = null;
        $labels = [];
        foreach ($r as $j => $cell) {
            $c = ascii_lower($cell);
            if ($c === '') continue;
            if ($date === null && str_contains($c, 'date') && !str_contains($c, 'valeur')) $date = $j;
            elseif (preg_match('/\b(credit|encaissement|recette)s?\b/', $c)) $credit ??= $j;
            elseif (preg_match('/\b(debit|decaissement|depense)s?\b/', $c)) $debit ??= $j;
            elseif (preg_match('/\b(montant|amount|somme)\b/', $c)) $amount ??= $j;
            elseif (preg_match('/libelle|operation|detail|description|communication|reference|motif|information|nom|name|beneficiaire|emetteur|tiers|intitule|label|memo|comment|counterparty|payer|payee/', $c)) $labels[] = $j;
        }
        if ($date === null) foreach ($r as $j => $cell) if (str_contains(ascii_lower($cell), 'date')) { $date = $j; break; }
        if ($date !== null && ($credit !== null || $amount !== null) && $labels) {
            return ['ligne' => $i, 'date' => $date, 'credit' => $credit, 'debit' => $debit, 'montant' => $amount, 'libelles' => $labels];
        }
    }
    // Fichier sans en-tête : la colonne des dates, la dernière colonne de montants, les colonnes de texte
    $data = array_slice($rows, 0, 30);
    if (!$data) return null;
    $width = max(array_map('count', $data));
    $total = count($data);
    $dateCol = null;
    $amountCol = null;
    $bestMoney = 0;
    $labels = [];
    for ($j = 0; $j < $width; $j++) {
        $vals = array_filter(array_map(static fn ($r) => (string) ($r[$j] ?? ''), $data), static fn ($v) => $v !== '');
        if (!$vals) continue;
        $n = count($vals);
        $dates = count(array_filter($vals, static fn ($v) => bank_date($v) !== ''));
        // Montants : nombres avec deux décimales, présents sur la plupart des lignes
        $money = count(array_filter($vals, static fn ($v) => bank_amount($v) !== null && preg_match('/[.,]\d{2}\s*(€|EUR)?$/u', $v)));
        $texts = count(array_filter($vals, static fn ($v) => preg_match('/\p{L}{3}/u', $v)));
        if ($dateCol === null && $dates >= $n * 0.6) $dateCol = $j;
        elseif ($money >= $total * 0.6 && $money > $bestMoney) { $amountCol = $j; $bestMoney = $money; }
        elseif ($texts >= $n * 0.5) $labels[] = $j;
    }
    return $dateCol !== null && $amountCol !== null && $labels
        ? ['ligne' => -1, 'date' => $dateCol, 'credit' => null, 'debit' => null, 'montant' => $amountCol, 'libelles' => $labels]
        : null;
}

/** Les virements reçus (crédits) du relevé, chacun avec une empreinte stable pour ne jamais l'enregistrer deux fois. */
function bank_credits(string $raw): array
{
    $rows = bank_csv_rows($raw);
    $cols = bank_columns($rows);
    if (!$cols) throw http_error(400, 'Fichier non reconnu : il faut le relevé au format CSV (colonnes Date, Libellé et Montant ou Crédit), tel que la banque le propose au téléchargement.');
    $out = [];
    $seen = [];
    foreach ($rows as $i => $r) {
        if ($i <= $cols['ligne']) continue;
        $date = bank_date((string) ($r[$cols['date']] ?? ''));
        if ($date === '') continue;
        $v = $cols['credit'] !== null ? bank_amount((string) ($r[$cols['credit']] ?? '')) : null;
        if ($v === null && $cols['montant'] !== null) $v = bank_amount((string) ($r[$cols['montant']] ?? ''));
        if ($v === null || $v <= 0) continue;
        $label = trim(implode(' ', array_filter(array_map(static fn ($j) => (string) ($r[$j] ?? ''), $cols['libelles']), static fn ($s) => $s !== '')));
        $label = mb_substr((string) preg_replace('/\s+/u', ' ', $label), 0, 300);
        $key = $date . '|' . number_format($v, 2, '.', '') . '|' . ascii_lower($label);
        $seen[$key] = ($seen[$key] ?? 0) + 1;
        $out[] = ['empreinte' => substr(hash('sha256', $key . '|' . $seen[$key]), 0, 24), 'date' => $date, 'montant' => round($v, 2), 'libelle' => $label];
    }
    return $out;
}

/** Retrouve l'adhérent d'un virement : par son numéro dans le libellé, sinon par son nom (à vérifier). */
function bank_match(array $line, array $members, array $byNumber): array
{
    $label = strtoupper((string) $line['libelle']);
    $prefixes = array_unique([member_prefix(), PREFIXE_PAR_DEFAUT]);
    $re = '/(?<![A-Z])(' . implode('|', array_map(static fn ($p) => preg_quote($p, '/'), $prefixes)) . ')\W{0,3}(\d{4})\W{0,3}(\d{1,6})(?!\d)/';
    if (preg_match_all($re, $label, $all, PREG_SET_ORDER)) {
        $hits = [];
        foreach ($all as $mm) {
            foreach ($prefixes as $p) {
                $num = sprintf('%s-%s-%04d', $p, $mm[2], (int) $mm[3]);
                if (isset($byNumber[$num])) { $hits[$num] = $byNumber[$num]; break; }
            }
        }
        // Plusieurs numéros dans un même virement (une famille qui paie ensemble) : à vérifier
        if ($hits) return [reset($hits), 'numero', array_slice(array_keys($hits), 1)];
    }
    $words = ' ' . ascii_lower($label) . ' ';
    $found = [];
    foreach ($members as $m) {
        $nom = ascii_lower((string) ($m['nom'] ?? ''));
        $prenom = explode(' ', ascii_lower((string) ($m['prenom'] ?? '')))[0] ?? '';
        if (mb_strlen($nom) < 2 || mb_strlen($prenom) < 2) continue;
        if (str_contains($words, " $nom ") && str_contains($words, " $prenom ")) $found[] = $m;
    }
    if (count($found) > 1) {
        $pending = array_values(array_filter($found, static fn ($m) => pending_cotisation($m) !== null));
        if (count($pending) === 1) $found = $pending;
    }
    return count($found) === 1 ? [$found[0], 'nom', []] : [null, count($found) > 1 ? 'plusieurs' : null, []];
}

/**
 * Aperçu (appliquer = false) puis enregistrement des lignes cochées (appliquer = true, lignes = [empreintes]).
 */
function bank_reconcile(array $in): array
{
    $raw = is_string($in['csv'] ?? null) ? $in['csv'] : '';
    if (trim($raw) === '') throw http_error(400, 'Choisissez le fichier CSV du relevé bancaire.');
    $credits = bank_credits($raw);
    $apply = !empty($in['appliquer']);
    $wanted = $apply ? array_flip(array_filter(is_array($in['lignes'] ?? null) ? $in['lignes'] : [], 'is_string')) : [];
    $run = static function (PDO $pdo) use ($credits, $apply, $wanted): array {
        $members = all_members_raw($pdo);
        $byNumber = [];
        $usedHashes = [];
        foreach ($members as $k => $m) {
            if (!empty($m['numero'])) $byNumber[$m['numero']] = $m;
            foreach (is_array($m['cotisations'] ?? null) ? $m['cotisations'] : [] as $c) {
                if (!empty($c['banque'])) $usedHashes[$c['banque']] = true;
                foreach (is_array($c['versements'] ?? null) ? $c['versements'] : [] as $v) if (!empty($v['banque'])) $usedHashes[$v['banque']] = true;
            }
        }
        $lines = [];
        $saved = 0;
        foreach ($credits as $l) {
            [$m, $how, $others] = bank_match($l, $members, $byNumber);
            if ($m && isset($byNumber[$m['numero'] ?? ''])) $m = $byNumber[$m['numero']]; // version la plus récente
            $row = $l + ['membre' => null, 'type' => $how, 'etat' => 'inconnu', 'note' => '', 'annee' => null, 'attendu' => null];
            if (isset($usedHashes[$l['empreinte']])) {
                $row['etat'] = 'deja';
                $row['note'] = 'Déjà enregistré lors d’un rapprochement précédent.';
            } elseif ($m) {
                $c = pending_cotisation($m);
                $monthly = member_rythme($m) === 'mensuel';
                $pledged = 0;
                if ($monthly) {
                    // Virement permanent : chaque virement compte pour l'année où il est fait ; le premier
                    // peut contenir le don annoncé à l'inscription (10 € + 5 € de don = 15 €)
                    $year = $c ? (int) $c['annee'] : (int) substr($l['date'], 0, 4);
                    $min = (int) ($c['mensuel'] ?? cotisation_monthly());
                    $pledged = $c ? (int) ($c['don'] ?? 0) : 0;
                    $expected = $min + $pledged;
                    $already = false;
                } else {
                    $year = $c ? (int) $c['annee'] : cotisation_year();
                    $rec = null;
                    foreach (is_array($m['cotisations'] ?? null) ? $m['cotisations'] : [] as $x) if ((int) ($x['annee'] ?? 0) === $year) $rec = $x;
                    $already = !$c && $rec !== null && ($rec['statut'] ?? '') === 'reçue';
                    $left = $rec !== null ? (int) ceil(max(0.0, (float) ($rec['montant'] ?? 0) - cotisation_paid($rec))) : cotisation_amount();
                    $expected = $c ? (int) $c['montant'] + (int) ($c['don'] ?? 0) : $left;
                    $min = $c ? (int) $c['montant'] : $left;
                }
                $row['membre'] = ['id' => $m['id'], 'numero' => $m['numero'] ?? '', 'nom' => trim(($m['prenom'] ?? '') . ' ' . ($m['nom'] ?? ''))];
                $row['annee'] = $year;
                $row['attendu'] = $expected;
                if ($already) { $row['etat'] = 'deja'; $row['note'] = "Cotisation $year déjà payée : s’agit-il d’un don ? Enregistrez-le à la main si besoin."; }
                elseif ($l['montant'] + 0.001 < $min) {
                    $row['etat'] = 'a-verifier';
                    $row['note'] = $monthly ? "Montant inférieur à la cotisation du mois ($min € attendus)."
                        : "Montant inférieur à la cotisation ($min € attendus pour l’année)" . ($l['montant'] + 0.001 >= cotisation_monthly() ? ' : paie-t-il au mois ? Choisissez « par mois » sur sa fiche.' : '.');
                }
                elseif ($how === 'nom') { $row['etat'] = 'a-verifier'; $row['note'] = 'Reconnu par le nom (pas de numéro d’adhérent dans le libellé) : vérifiez.'; }
                elseif ($others) { $row['etat'] = 'a-verifier'; $row['note'] = 'Ce virement cite aussi ' . implode(', ', $others) . ' : il sera compté pour ' . ($m['numero'] ?? '') . ' seulement ; enregistrez les autres cotisations à la main.'; }
                else $row['etat'] = 'ok';
                if ($apply && isset($wanted[$l['empreinte']]) && in_array($row['etat'], ['ok', 'a-verifier'], true)) {
                    $pay = ['annee' => $year, 'recu' => $others ? min($l['montant'], $expected) : $l['montant'], 'date' => $l['date'], 'mode' => 'virement',
                        'source' => 'banque', 'banque' => $l['empreinte'], 'libelle' => mb_substr($l['libelle'], 0, 140)];
                    // Premier virement mensuel avec le don promis : le don n'est pas compté comme des mois payés
                    if ($pledged > 0 && $pay['recu'] + 0.001 >= $expected) $pay['don'] = $pledged;
                    $m = apply_payment($m, $pay);
                    write_member($pdo, $m, true);
                    $byNumber[$m['numero']] = $m;
                    foreach ($members as $k => $x) if ($x['id'] === $m['id']) $members[$k] = $m;
                    $usedHashes[$l['empreinte']] = true;
                    $row['etat'] = 'enregistre';
                    $saved++;
                }
            } elseif ($how === 'plusieurs') {
                $row['note'] = 'Plusieurs adhérents portent ce nom : enregistrez le paiement à la main sur la bonne fiche.';
            }
            $lines[] = $row;
        }
        return ['lignes' => $lines, 'enregistres' => $saved, 'credits' => count($lines),
            'reconnus' => count(array_filter($lines, static fn ($r) => $r['membre'] !== null))];
    };
    return $apply ? with_write_lock($run) : $run(db());
}

// ── Page publique ────────────────────────────────────────────────────────────
function adhesion_form_block(): string
{
    if (!adhesion_open()) return '';
    $year = cotisation_year();
    $mensuel = cotisation_monthly();
    $annuel = cotisation_amount();
    return <<<HTML
<div class="content-card adh-card" id="adherer-en-ligne">
      <h2 class="adh-titre">Adhérer en ligne</h2>
      <p>Remplissez ce formulaire : votre <strong>numéro d’adhérent</strong> s’affiche aussitôt, avec les coordonnées bancaires de l’association. La cotisation est de <strong>$mensuel € par mois</strong>, par virement permanent, ou de <strong>$annuel € par an</strong>, en une seule fois.</p>
      <p class="adh-note">Déjà adhérent&nbsp;? Inutile de remplir le formulaire&nbsp;: faites votre virement en indiquant votre numéro d’adhérent comme référence.</p>
      <form id="adhesion-form" novalidate data-mensuel="$mensuel" data-annuel="$annuel" data-annee="$year">
        <input type="text" name="site" tabindex="-1" autocomplete="off" aria-hidden="true" class="adh-piege" />
        <fieldset class="adh-rythme">
          <legend>Ma cotisation</legend>
          <label class="adh-option"><input type="radio" name="rythme" value="mensuel" checked /><span><strong>$mensuel € par mois</strong><small>par virement permanent : rien à refaire chaque année</small></span></label>
          <label class="adh-option"><input type="radio" name="rythme" value="annuel" /><span><strong>$annuel € par an</strong><small>en un seul virement, valable jusqu’au 31 décembre $year</small></span></label>
        </fieldset>
        <div class="adh-grille">
          <label>Prénom <span class="adh-requis" aria-hidden="true">*</span><input name="prenom" required maxlength="80" autocomplete="given-name" /></label>
          <label>Nom <span class="adh-requis" aria-hidden="true">*</span><input name="nom" required maxlength="80" autocomplete="family-name" /></label>
          <label>Adresse e-mail <span class="adh-requis" aria-hidden="true">*</span><input name="email" type="email" required maxlength="160" autocomplete="email" /></label>
          <label>Téléphone <small>(facultatif)</small><input name="telephone" type="tel" maxlength="40" autocomplete="tel" /></label>
          <label>Ville <small>(facultatif)</small><input name="ville" maxlength="80" autocomplete="address-level2" /></label>
          <label>Don ponctuel en plus <small>(facultatif, en euros)</small><input name="don" type="number" min="0" max="10000" step="1" inputmode="numeric" placeholder="0" /></label>
        </div>
        <label class="adh-large">Un mot pour le bureau <small>(facultatif)</small><textarea name="message" rows="3" maxlength="1000"></textarea></label>
        <label class="adh-coche"><input type="checkbox" name="consentement" required /> <span>Je souhaite adhérer à l’Association Somalilandaise de France. J’accepte que ces informations soient enregistrées pour gérer mon adhésion&nbsp;; elles ne sont jamais publiées ni transmises à des tiers (voir <a href="mentions-legales.html#donnees">données personnelles</a>).</span></label>
        <p class="adh-total" aria-live="polite" data-total>Premier virement&nbsp;: <strong>$mensuel €</strong>, puis $mensuel € chaque mois</p>
        <div class="adh-erreur" role="alert" hidden></div>
        <button type="submit" class="btn-download adh-valider">Valider mon adhésion</button>
      </form>
      <div id="adhesion-resultat" class="adh-resultat" hidden tabindex="-1"></div>
      <noscript><p class="adh-note">Le formulaire a besoin de JavaScript. Vous pouvez aussi adhérer par courrier, ci-dessous.</p></noscript>
    </div>
    <script src="assets/adhesion.js?v=1" defer></script>
HTML;
}

/** Remplace les repères des pages (formulaire en ligne, titre de la partie courrier, montants par mois et par an). */
function adhesion_placeholders(string $html): string
{
    $open = adhesion_open();
    return str_replace(
        ['<!--ADHESION-FORMULAIRE-->', '<!--ADHESION-COURRIER-->', '<!--COTISATION-->', '<!--COTISATION-AN-->'],
        [adhesion_form_block(), $open ? 'Adhérer par courrier' : 'Comment adhérer ?', (string) cotisation_monthly(), (string) cotisation_amount()],
        $html
    );
}
