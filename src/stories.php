<?php
declare(strict_types=1);

/*
 * Histoires qui avancent : les fils de la vie du persona qui durent plusieurs jours
 * (une exposition qui se prépare, un déménagement, une brouille avec une amie…).
 *
 * Elles avancent avec sa journée (src/life.php), dans le même appel au modèle : chaque
 * histoire a une prochaine étape attendue à une date ; ce jour-là, un des événements de la
 * journée lui donne une suite, jusqu'à un dénouement (au plus STORY_MAX_STEPS étapes).
 * Le persona en parle dans ses réponses et ses messages spontanés ; l'utilisateur peut
 * lui en lancer une ou en clore une depuis le volet Personnage.
 */

const STORY_MAX_OPEN = 2;   // histoires en cours en même temps
const STORY_MAX_STEPS = 5;  // étapes avant dénouement obligé
const STORY_NEW_EVERY = 3;  // jours au moins entre deux nouvelles histoires inventées
const STORY_KEEP_DAYS = 30; // histoires terminées gardées (puis effacées)

/** @return list<array> histoires en cours, les plus anciennes d'abord */
function story_open(int $pid): array
{
    $stmt = db()->prepare('SELECT * FROM persona_stories WHERE persona_id = ? AND closed = 0 ORDER BY id');
    $stmt->execute([$pid]);
    return $stmt->fetchAll();
}

/** @return list<array> histoires terminées depuis peu (pour en parler encore un peu) */
function story_recently_closed(int $pid, string $day, int $days = 2): array
{
    $stmt = db()->prepare("SELECT * FROM persona_stories WHERE persona_id = ? AND closed = 1 AND ending <> ''
                           AND date(updated_at) >= date(?, ?) ORDER BY updated_at DESC LIMIT 2");
    $stmt->execute([$pid, $day, '-' . $days . ' days']);
    return $stmt->fetchAll();
}

/** @return list<array> histoires du volet Personnage : en cours puis terminées récemment */
function story_list(int $pid): array
{
    $stmt = db()->prepare("SELECT * FROM persona_stories WHERE persona_id = ?
                           AND (closed = 0 OR date(updated_at) >= date('now', '-7 days'))
                           ORDER BY closed, id DESC LIMIT 6");
    $stmt->execute([$pid]);
    return $stmt->fetchAll();
}

function story_get(int $pid, int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM persona_stories WHERE id = ? AND persona_id = ?');
    $stmt->execute([$id, $pid]);
    return $stmt->fetch() ?: null;
}

/** « aujourd'hui », « demain », « jeudi », « le 12/03 » pour une échéance. */
function story_due_label(string $due, string $today): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $due);
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$d || !$t) {
        return '';
    }
    $diff = (int) $t->diff($d)->format('%r%a');
    if ($diff <= 0) {
        return t('chat.story.today');
    }
    if ($diff === 1) {
        return t('chat.story.tomorrow');
    }
    $days = [t('chat.story.weekday.0'), t('chat.story.weekday.1'), t('chat.story.weekday.2'), t('chat.story.weekday.3'),
        t('chat.story.weekday.4'), t('chat.story.weekday.5'), t('chat.story.weekday.6')];
    return $diff < 7 ? $days[(int) $d->format('w')] : $d->format('d/m');
}

/** Pour life_context : les histoires en cours ('' sans histoire). */
function story_context(int $pid, string $day): string
{
    $lines = [];
    foreach (story_open($pid) as $s) {
        if ((int) $s['steps'] === 0) {
            continue; // lancée par l'utilisateur, pas encore commencée : le persona n'en sait rien
        }
        $next = trim((string) $s['next']);
        $lines[] = '- « ' . trim((string) $s['title']) . ' » : ' . trim((string) $s['state'])
            . ($next !== '' ? ' (prochaine étape attendue, ' . story_due_label((string) $s['due_on'], $day) . ' : ' . $next . ')' : '');
    }
    foreach (story_recently_closed($pid, $day) as $s) {
        $lines[] = '- « ' . trim((string) $s['title']) . ' », terminée : ' . trim((string) $s['ending']);
    }
    if (!$lines) {
        return '';
    }
    return "Tes histoires en cours (ta vie continue d'un jour à l'autre : donnes-en des nouvelles quand ça vient "
        . "naturellement, sans inventer d'étape qui n'a pas encore eu lieu) :\n" . implode("\n", $lines);
}

/** Bloc de la consigne de journée (src/life.php) : histoires à faire avancer, dénouer ou ouvrir. */
function story_prompt_block(int $pid, string $day): string
{
    $open = story_open($pid);
    $lines = [];
    foreach ($open as $s) {
        $due = (string) $s['due_on'] <= $day;
        $last = (int) $s['steps'] + 1 >= STORY_MAX_STEPS;
        $lines[] = '- histoire ' . (int) $s['id'] . ' « ' . trim((string) $s['title']) . ' » — où on en est : '
            . (trim((string) $s['state']) !== '' ? trim((string) $s['state']) : 'tout juste une idée, rien n\'a commencé')
            . (trim((string) $s['next']) !== '' ? ((int) $s['steps'] === 0 ? ' ; point de départ voulu par l\'utilisateur : '
                : ' ; étape attendue : ') . trim((string) $s['next']) : '')
            . ($due ? ($last ? ' → AUJOURD\'HUI, DÉNOUEMENT : elle se termine' : ' → avance AUJOURD\'HUI')
                : ' → pas aujourd\'hui (étape prévue ' . story_due_label((string) $s['due_on'], $day) . ')');
    }
    $mayOpen = count($open) < STORY_MAX_OPEN && story_may_open($pid, $day);
    if (!$lines && !$mayOpen) {
        return '';
    }
    return "\n\nSes histoires en cours (des fils qui durent plusieurs jours) :\n" . ($lines ? implode("\n", $lines) : '- aucune')
        . "\nPour chaque histoire qui avance aujourd'hui, l'un des événements en est la suite : mets son numéro dans "
        . "« histoire ». Les étapes restent crédibles et à taille humaine (une attente, une réponse, un imprévu, un "
        . "progrès), jamais un drame. Dans « histoires », pour chacune de celles-ci : « id », « etat » (où on en est "
        . "après aujourd'hui, une phrase), « prochaine » (la prochaine étape attendue, ou vide si elle se termine), "
        . "« dans » (jours avant cette étape, de 1 à 4) et « fin » (true si elle se termine aujourd'hui, avec son "
        . "dénouement dans « etat »)."
        . ($mayOpen
            ? "\nTu peux aussi ouvrir une nouvelle histoire, tirée de sa fiche ou d'un « à suivre » (un projet, une "
                . "démarche, une relation, un petit souci qui va durer) : « nouvelle » avec « titre » (3 à 6 mots), "
                . "« etat », « prochaine » et « dans » ; son premier événement a « histoire » : \"nouvelle\". "
                . "Sinon « nouvelle » vaut null."
            : "\n« nouvelle » vaut null.");
}

/** Une nouvelle histoire inventée au plus tous les STORY_NEW_EVERY jours. */
function story_may_open(int $pid, string $day): bool
{
    $stmt = db()->prepare("SELECT 1 FROM persona_stories WHERE persona_id = ? AND source = 'auto'
                           AND date(created_at) > date(?, ?) LIMIT 1");
    $stmt->execute([$pid, $day, '-' . STORY_NEW_EVERY . ' days']);
    return !$stmt->fetchColumn();
}

/** Date + $days jours (1 à 4), au format Y-m-d. */
function story_due(string $day, mixed $days): string
{
    $n = max(1, min(4, (int) $days ?: 2));
    return (new DateTimeImmutable($day))->modify('+' . $n . ' days')->format('Y-m-d');
}

/**
 * Applique la réponse du modèle (dans la transaction de la journée).
 * @param array<int,int|string> $eventStory index d'événement → id d'histoire ou 'nouvelle'
 * @param list<int> $eventIds ids des événements insérés, dans l'ordre
 */
function story_apply(PDO $pdo, int $pid, string $day, array $data, array $eventStory, array $eventIds): void
{
    $open = [];
    foreach (story_open($pid) as $s) {
        $open[(int) $s['id']] = $s;
    }
    $advanced = [];
    foreach (is_array($data['histoires'] ?? null) ? $data['histoires'] : [] as $h) {
        $id = is_array($h) ? (int) ($h['id'] ?? 0) : 0;
        if (!isset($open[$id]) || isset($advanced[$id])) {
            continue;
        }
        $state = mb_substr(trim((string) ($h['etat'] ?? '')), 0, 300);
        if ($state === '') {
            continue;
        }
        $steps = (int) $open[$id]['steps'] + 1;
        $end = filter_var($h['fin'] ?? false, FILTER_VALIDATE_BOOLEAN) || $steps >= STORY_MAX_STEPS;
        $next = $end ? '' : mb_substr(trim((string) ($h['prochaine'] ?? '')), 0, 200);
        $pdo->prepare("UPDATE persona_stories SET state = ?, next = ?, due_on = ?, steps = ?, closed = ?, ending = ?,
                       updated_at = datetime('now') WHERE id = ?")
            ->execute([$end ? $open[$id]['state'] : $state, $next, story_due($day, $h['dans'] ?? 2), $steps,
                $end ? 1 : 0, $end ? $state : '', $id]);
        $advanced[$id] = true;
    }
    $new = is_array($data['nouvelle'] ?? null) ? $data['nouvelle'] : null;
    $newId = 0;
    $title = $new ? mb_substr(trim((string) ($new['titre'] ?? '')), 0, 80) : '';
    // compté après les dénouements du jour : une histoire qui se termine laisse la place
    if ($title !== '' && count(story_open($pid)) < STORY_MAX_OPEN && story_may_open($pid, $day)) {
        $pdo->prepare("INSERT INTO persona_stories (persona_id, title, state, next, due_on, steps, source)
                       VALUES (?, ?, ?, ?, ?, 1, 'auto')")
            ->execute([$pid, $title, mb_substr(trim((string) ($new['etat'] ?? '')), 0, 300),
                mb_substr(trim((string) ($new['prochaine'] ?? '')), 0, 200), story_due($day, $new['dans'] ?? 2)]);
        $newId = (int) $pdo->lastInsertId();
    }
    $link = $pdo->prepare('UPDATE persona_life SET story_id = ? WHERE id = ?');
    foreach ($eventStory as $i => $ref) {
        $sid = $ref === 'nouvelle' ? $newId : (int) $ref;
        if ($sid > 0 && isset($eventIds[$i]) && ($sid === $newId || isset($advanced[$sid]))) {
            $link->execute([$sid, $eventIds[$i]]);
        }
    }
    $pdo->prepare("DELETE FROM persona_stories WHERE persona_id = ? AND closed = 1 AND date(updated_at) < date(?, ?)")
        ->execute([$pid, $day, '-' . STORY_KEEP_DAYS . ' days']);
}

/** Histoire lancée par l'utilisateur : elle démarre à la prochaine journée générée. */
function story_add(int $pid, string $title, string $idea): int
{
    $title = mb_substr(trim($title), 0, 80);
    if ($title === '') {
        return 0;
    }
    $today = chat_now()->format('Y-m-d');
    db()->prepare("INSERT INTO persona_stories (persona_id, title, state, next, due_on, steps, source)
                   VALUES (?, ?, '', ?, ?, 0, 'user')")
        ->execute([$pid, $title, mb_substr(trim($idea), 0, 200), $today]);
    return (int) db()->lastInsertId();
}

/** Clore (l'histoire s'arrête là) ou effacer une histoire. */
function story_close(int $pid, int $id, bool $delete): bool
{
    if ($delete) {
        db()->prepare('UPDATE persona_life SET story_id = NULL WHERE story_id = ?')->execute([$id]);
        $stmt = db()->prepare('DELETE FROM persona_stories WHERE id = ? AND persona_id = ?');
    } else {
        $stmt = db()->prepare("UPDATE persona_stories SET closed = 1, next = '', updated_at = datetime('now')
                               WHERE id = ? AND persona_id = ? AND closed = 0");
    }
    $stmt->execute([$id, $pid]);
    return $stmt->rowCount() > 0;
}
