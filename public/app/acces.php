<?php
/**
 * ASLF — Protection de l'espace de gestion (chantier 5 « Mieux protéger l'espace de gestion ») :
 *   - rôles distincts : administrateur (tout), trésorier (membres, cotisations, adhésion), rédacteur (articles, photos, agenda) ;
 *   - journal des actions (qui a fait quoi, quand) ;
 *   - code à usage unique à la connexion (application d'authentification, norme TOTP), avec codes de secours.
 * La déconnexion après inactivité est dans auth.php ; les articles limités aux images du site dans sanitize.php.
 */
declare(strict_types=1);

const ROLES = ['administrateur' => 'Administrateur', 'tresorier' => 'Trésorier', 'redacteur' => 'Rédacteur'];
const ROLE_DEFAUT = 'administrateur';

/** Parties de l'espace de gestion ouvertes à chaque rôle (l'administrateur a accès à tout). */
const ROLE_ACCES = [
    'tresorier' => ['membres', 'rapprochement', 'messages', 'reglages', 'compte', 'etat'],
    'redacteur' => ['articles', 'photos', 'documents', 'agenda', 'messages', 'compte', 'etat'],
];

/** Pages de l'espace de gestion ouvertes à chaque rôle. */
const ROLE_PAGES = [
    'tresorier' => ['membres.html', 'carte.html', 'messages.html', 'reglages.html'],
    'redacteur' => ['index.html', 'article.html', 'photos.html', 'agenda.html', 'messages.html', 'reglages.html'],
];

/** Réglages que le trésorier peut modifier : seulement ceux de l'adhésion en ligne. */
const REGLAGES_TRESORIER = ['ribTitulaire', 'ribIban', 'ribBic', 'ribBanque', 'cotisationMensuelle', 'numeroPrefixe', 'anneeSuivanteDes', 'rappelsActifs', 'adhesionActive'];

function role_of(?array $admin): string
{
    $r = (string) ($admin['role'] ?? ROLE_DEFAUT);
    return isset(ROLES[$r]) ? $r : ROLE_DEFAUT;
}

/** Partie de l'espace de gestion visée par une adresse /api/admin/… */
function admin_area(string $ap): string
{
    if (preg_match('~^/(articles|photos|documents|agenda|messages|membres|rapprochement|comptes|journal|securite|sauvegarde|alerte-test|etat|reglages)(/|$)~', $ap, $m)) return $m[1];
    if ($ap === '/mot-de-passe' || $ap === '/identifiant' || str_starts_with($ap, '/2fa/')) return 'compte';
    return 'autre';
}

function role_allows(string $role, string $ap): bool
{
    if ($role === 'administrateur') return true;
    return in_array(admin_area($ap), ROLE_ACCES[$role] ?? [], true);
}

function admin_page_allowed(string $role, string $page): bool
{
    if ($role === 'administrateur' || $page === 'connexion.html') return true;
    return in_array($page, ROLE_PAGES[$role] ?? [], true);
}

/** Page d'arrivée de chaque rôle dans l'espace de gestion. */
function role_home(string $role): string
{
    return $role === 'tresorier' ? '/admin/membres.html' : '/admin/';
}

function count_role(string $role): int
{
    admins_table();
    $st = db()->prepare("SELECT COUNT(*) FROM admins WHERE COALESCE(role, 'administrateur') = ?");
    $st->execute([$role]);
    return (int) $st->fetchColumn();
}

function clean_role(mixed $role): string
{
    $role = is_string($role) ? $role : '';
    if (!isset(ROLES[$role])) throw http_error(400, 'Choisissez le rôle : administrateur, trésorier ou rédacteur.');
    return $role;
}

function set_admin_role(int $id, string $role): void
{
    $role = clean_role($role);
    $a = admin_by_id($id);
    if (!$a) throw http_error(404, 'Compte introuvable.');
    if (role_of($a) === 'administrateur' && $role !== 'administrateur' && count_role('administrateur') <= 1) {
        throw http_error(400, 'Il doit toujours rester au moins un administrateur.');
    }
    db()->prepare('UPDATE admins SET role = ? WHERE id = ?')->execute([$role, $id]);
}

// ── Journal des actions ──────────────────────────────────────────────────────
function journal_table(): void
{
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS journal (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, admin_id INTEGER, login TEXT NOT NULL,
        action TEXT NOT NULL, objet TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '')");
    $done = true;
}

function journal_add(?array $admin, string $action, string $objet = ''): void
{
    try {
        journal_table();
        db()->prepare('INSERT INTO journal (at, admin_id, login, action, objet, ip) VALUES (?, ?, ?, ?, ?, ?)')->execute([
            now_iso(), $admin ? (int) $admin['id'] : null, (string) ($admin['login'] ?? '—'),
            mb_substr($action, 0, 200), mb_substr($objet, 0, 300), client_ip(),
        ]);
    } catch (Throwable $e) {
        log_error('journal : ' . $e->getMessage());
    }
}

function list_journal(int $limit = 300): array
{
    journal_table();
    $st = db()->prepare('SELECT at, login, action, objet, ip FROM journal ORDER BY id DESC LIMIT ?');
    $st->bindValue(1, $limit, PDO::PARAM_INT);
    $st->execute();
    return array_map(static fn ($r) => ['date' => $r['at'], 'compte' => $r['login'], 'action' => $r['action'], 'objet' => $r['objet'], 'ip' => $r['ip']], $st->fetchAll());
}

/** Libellé lisible d'une action de l'espace de gestion, et l'objet concerné (identifiant, adresse…). */
function action_label(string $m, string $ap): array
{
    $q = $_GET;
    $rules = [
        ['POST', '~^/articles$~', 'Article créé'],
        ['PUT', '~^/articles/([\w-]+)$~', 'Article modifié'],
        ['DELETE', '~^/articles/([\w-]+)$~', ($q['definitif'] ?? '') === '1' ? 'Article supprimé définitivement' : 'Article mis à la corbeille'],
        ['POST', '~^/articles/([\w-]+)/restaurer$~', 'Article restauré'],
        ['POST', '~^/photos$~', 'Photo envoyée'],
        ['DELETE', '~^/photos$~', 'Photo supprimée'],
        ['POST', '~^/documents$~', 'Document envoyé'],
        ['DELETE', '~^/documents$~', 'Document supprimé'],
        ['POST', '~^/agenda$~', 'Rendez-vous ajouté à l’agenda'],
        ['PUT', '~^/agenda/([\w-]+)$~', 'Rendez-vous modifié'],
        ['DELETE', '~^/agenda/([\w-]+)$~', 'Rendez-vous supprimé'],
        ['POST', '~^/membres$~', 'Membre ajouté'],
        ['PUT', '~^/membres/([\w-]+)$~', 'Fiche d’un membre modifiée'],
        ['DELETE', '~^/membres/([\w-]+)$~', 'Membre supprimé'],
        ['POST', '~^/membres/([\w-]+)/paiement$~', 'Paiement enregistré'],
        ['DELETE', '~^/membres/([\w-]+)/cotisations/\d{4}$~', 'Paiement annulé'],
        ['POST', '~^/membres/([\w-]+)/fusionner$~', 'Fiches de membres réunies'],
        ['POST', '~^/rapprochement$~', 'Relevé bancaire lu ou enregistré'],
        ['PUT', '~^/messages/([\w-]+)$~', 'Message marqué lu ou non lu'],
        ['DELETE', '~^/messages/([\w-]+)$~', 'Message supprimé'],
        ['POST', '~^/mot-de-passe$~', 'Mot de passe changé'],
        ['POST', '~^/identifiant$~', 'Identifiant changé'],
        ['POST', '~^/comptes$~', 'Compte d’accès créé'],
        ['PUT', '~^/comptes$~', 'Compte d’accès modifié'],
        ['DELETE', '~^/comptes$~', 'Compte d’accès supprimé'],
        ['PUT', '~^/reglages$~', 'Réglages modifiés'],
        ['POST', '~^/alerte-test$~', 'E-mail de test envoyé'],
        ['DELETE', '~^/securite$~', 'Adresse IP débloquée'],
        ['POST', '~^/2fa/activer$~', 'Code à usage unique activé'],
        ['POST', '~^/2fa/desactiver$~', 'Code à usage unique désactivé'],
    ];
    foreach ($rules as [$method, $re, $label]) {
        if ($method === $m && preg_match($re, $ap, $mm)) {
            $ref = $mm[1] ?? (string) ($q['id'] ?? $q['url'] ?? $q['ip'] ?? '');
            return [$label, mb_substr($ref, 0, 200)];
        }
    }
    return ['', ''];
}

// ── Code à usage unique (TOTP, RFC 6238 : 6 chiffres, toutes les 30 secondes) ─
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function b32_encode(string $bin): string
{
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= B32[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function b32_decode(string $s): string
{
    $s = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $s));
    $bits = '';
    foreach (str_split($s) as $c) {
        $v = strpos(B32, $c);
        if ($v !== false) $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_at(string $key, int $counter): string
{
    $h = hash_hmac('sha1', pack('J', $counter), $key, true);
    $o = ord($h[19]) & 0x0f;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Code à 6 chiffres valable (30 secondes de tolérance), jamais deux fois le même : renvoie le pas de temps accepté. */
function totp_match(string $secret, string $code, int $last): ?int
{
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) return null;
    $key = b32_decode($secret);
    $now = intdiv(time(), 30);
    for ($i = -1; $i <= 1; $i++) {
        $c = $now + $i;
        if ($c > $last && hash_equals(totp_at($key, $c), $code)) return $c;
    }
    return null;
}

/** Étape 1 : une clé est créée pour ce compte (pas encore active tant qu'un premier code n'a pas été vérifié). */
function totp_prepare(int $id): array
{
    $a = admin_by_id($id);
    if (!$a) throw http_error(404, 'Compte introuvable.');
    if (!empty($a['totp_secret'])) throw http_error(409, 'Le code à usage unique est déjà activé sur ce compte.');
    $secret = b32_encode(random_bytes(20));
    db()->prepare('UPDATE admins SET totp_pending = ? WHERE id = ?')->execute([$secret, $id]);
    $label = rawurlencode('ASLF:' . $a['login']);
    return ['cle' => trim(chunk_split($secret, 4, ' ')), 'lien' => "otpauth://totp/$label?secret=$secret&issuer=ASLF&digits=6&period=30"];
}

/** Étape 2 : le premier code de l'application confirme la clé ; dix codes de secours sont donnés, une seule fois. */
function totp_enable(int $id, string $code): array
{
    $a = admin_by_id($id);
    $pending = (string) ($a['totp_pending'] ?? '');
    if ($pending === '') throw http_error(400, 'Recommencez : cliquez d’abord sur « Activer le code à usage unique ».');
    $c = totp_match($pending, (string) preg_replace('/\s+/', '', $code), 0);
    if ($c === null) throw http_error(400, 'Ce code ne correspond pas. Vérifiez que l’heure du téléphone est juste, puis tapez le code affiché à cet instant.');
    $codes = [];
    $hashes = [];
    for ($i = 0; $i < 10; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(4)));
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4);
        $hashes[] = password_hash($raw, PASSWORD_DEFAULT);
    }
    db()->prepare('UPDATE admins SET totp_secret = ?, totp_pending = NULL, totp_last = ?, recovery = ? WHERE id = ?')
        ->execute([$pending, $c, json_encode($hashes), $id]);
    return ['codesSecours' => $codes];
}

function totp_disable(int $id): void
{
    db()->prepare('UPDATE admins SET totp_secret = NULL, totp_pending = NULL, totp_last = 0, recovery = NULL WHERE id = ?')->execute([$id]);
}

/** Second facteur à la connexion : code de l'application, ou code de secours (utilisable une seule fois). */
function second_factor_ok(array $a, string $code): ?string
{
    $code = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
    if (preg_match('/^\d{6}$/', $code)) {
        $c = totp_match((string) $a['totp_secret'], $code, (int) ($a['totp_last'] ?? 0));
        if ($c === null) return null;
        db()->prepare('UPDATE admins SET totp_last = ? WHERE id = ?')->execute([$c, (int) $a['id']]);
        return 'application';
    }
    if (preg_match('/^[0-9A-F]{8}$/', $code)) {
        $list = json_decode((string) ($a['recovery'] ?? '[]'), true) ?: [];
        foreach ($list as $i => $h) {
            if (is_string($h) && password_verify($code, $h)) {
                unset($list[$i]);
                db()->prepare('UPDATE admins SET recovery = ? WHERE id = ?')->execute([json_encode(array_values($list)), (int) $a['id']]);
                return 'secours';
            }
        }
    }
    return null;
}
