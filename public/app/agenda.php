<?php
/**
 * ASLF — Agenda (fiche 16) : rendez-vous saisis dans l'espace de gestion (titre, date, heure, lieu, lien d'inscription),
 * affichés sur l'accueil avec le 18 mai et le 26 juin, masqués une fois passés, et décrits pour Google (données Event).
 */
declare(strict_types=1);

const AGENDA_MAX = 200;

function agenda_table(): void
{
    static $done = false;
    if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS agenda (id TEXT PRIMARY KEY, date TEXT NOT NULL, data TEXT NOT NULL)');
    $done = true;
}

/** Contrôle d'un rendez-vous envoyé par l'espace de gestion. */
function agenda_clean(array $in, ?array $existing): array
{
    $titre = plain($in['titre'] ?? '', 150);
    $date = (string) ($in['date'] ?? '');
    $heure = (string) ($in['heure'] ?? '');
    $lieu = plain($in['lieu'] ?? '', 150);
    $lien = str_clean($in['lien'] ?? '', 500);
    if ($titre === '') throw http_error(400, 'Indiquez le titre du rendez-vous.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
        throw http_error(400, 'Indiquez la date du rendez-vous.');
    }
    if ($heure !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure)) throw http_error(400, 'L’heure doit être de la forme 14:30 (ou laissez vide).');
    if ($lieu === '') throw http_error(400, 'Indiquez le lieu du rendez-vous (par exemple : Maison des Fêtes et des Familles, Vaulx-en-Velin).');
    if ($lien !== '' && !preg_match('~^https://[^\s<>"]+$~i', $lien)) throw http_error(400, 'Le lien d’inscription doit commencer par https:// (ou laissez vide).');
    $now = now_iso();
    return [
        'id' => $existing['id'] ?? new_id('rdv'),
        'titre' => $titre, 'date' => $date, 'heure' => $heure, 'lieu' => $lieu, 'lien' => $lien,
        'createdAt' => $existing['createdAt'] ?? $now, 'updatedAt' => $now,
    ];
}

function list_agenda(): array
{
    agenda_table();
    $rows = db()->query('SELECT data FROM agenda ORDER BY date, id')->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map(static fn ($d) => json_decode((string) $d, true), $rows), 'is_array'));
}

function get_agenda(string $id): ?array
{
    agenda_table();
    $st = db()->prepare('SELECT data FROM agenda WHERE id = ?');
    $st->execute([$id]);
    $d = $st->fetchColumn();
    return $d === false ? null : (json_decode((string) $d, true) ?: null);
}

function save_agenda(array $in, ?string $id = null): array
{
    agenda_table();
    $existing = null;
    if ($id !== null) {
        $existing = get_agenda($id);
        if (!$existing) throw http_error(404, 'Rendez-vous introuvable.');
    } elseif ((int) db()->query('SELECT COUNT(*) FROM agenda')->fetchColumn() >= AGENDA_MAX) {
        throw http_error(400, 'L’agenda est plein : supprimez d’abord les anciens rendez-vous.');
    }
    $r = agenda_clean($in, $existing);
    $sql = $existing ? 'UPDATE agenda SET date = ?, data = ? WHERE id = ?' : 'INSERT INTO agenda (date, data, id) VALUES (?, ?, ?)';
    db()->prepare($sql)->execute([$r['date'], json_text($r), $r['id']]);
    return $r;
}

function delete_agenda(string $id): void
{
    agenda_table();
    db()->prepare('DELETE FROM agenda WHERE id = ?')->execute([$id]);
}

/** Rendez-vous à venir (ceux du jour restent affichés jusqu'au soir). */
function upcoming_agenda(): array
{
    $today = date('Y-m-d');
    return array_values(array_filter(list_agenda(), static fn ($r) => ($r['date'] ?? '') >= $today));
}

/** Données structurées schema.org « Event » des rendez-vous à venir (Google). */
function agenda_jsonld(array $list): string
{
    if (!$list) return '';
    $tz = new DateTimeZone('Europe/Paris');
    $events = [];
    foreach ($list as $r) {
        $start = $r['date'];
        if ($r['heure'] !== '') $start = (new DateTimeImmutable($r['date'] . ' ' . $r['heure'], $tz))->format('c');
        $events[] = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => $r['titre'],
            'startDate' => $start,
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => ['@type' => 'Place', 'name' => $r['lieu'], 'address' => $r['lieu']],
            'organizer' => ['@type' => 'Organization', 'name' => 'Association Somalilandaise de France', 'url' => absolute_url('/')],
            'url' => $r['lien'] !== '' ? $r['lien'] : absolute_url('/#rendez-vous'),
        ]);
    }
    return '<script type="application/ld+json">' . json_for_html(count($events) === 1 ? $events[0] : $events) . '</script>';
}
