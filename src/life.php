<?php
declare(strict_types=1);

/*
 * Vie du persona entre deux messages.
 *
 * Une fois par jour (tâche planifiée bin/followup.php), le modèle imagine 3 petits événements
 * de la journée du persona, cohérents avec sa fiche et son emploi du temps, et donnant une
 * suite à ce qui était « à suivre » les jours précédents. La journée est propre au persona
 * (la même dans toutes ses conversations) et sert :
 *   - aux réponses : « ta journée jusqu'ici » (les événements déjà passés) dans le contexte ;
 *   - aux messages spontanés : une anecdote ou un imprévu raconte un événement pas encore raconté.
 * Réglage : Réglages › Messages spontanés › « Vie entre deux messages » (chat_life_enabled).
 */

const LIFE_EVENTS = 3;        // événements par jour
const LIFE_KEEP_DAYS = 14;    // jours gardés (continuité des « à suivre »)
const LIFE_RETRY = 3600;      // secondes avant de retenter une génération ratée
const LIFE_ACTIVE_DAYS = 14;  // personas dont une conversation a vécu dans ce délai

function life_enabled(): bool
{
    return setting('chat_life_enabled', '1') === '1';
}

/** « 9h30 » / « 14h » à partir de « 09:30 ». */
function life_hour_label(string $at): string
{
    [$h, $m] = array_map('intval', explode(':', $at . ':0'));
    return $h . 'h' . ($m > 0 ? sprintf('%02d', $m) : '');
}

/** Événements d'un jour (Y-m-d), dans l'ordre de la journée. */
function life_day(int $pid, string $day): array
{
    $stmt = db()->prepare('SELECT * FROM persona_life WHERE persona_id = ? AND day = ? ORDER BY at, id');
    $stmt->execute([$pid, $day]);
    return $stmt->fetchAll();
}

/** Ce qui reste « à suivre » des jours précédents (les plus récents d'abord). */
function life_pending(int $pid, string $day, int $limit = 2): array
{
    $stmt = db()->prepare("SELECT * FROM persona_life WHERE persona_id = ? AND day < ? AND day >= date(?, '-3 days')
                           AND next <> '' ORDER BY day DESC, at DESC LIMIT " . max(1, $limit));
    $stmt->execute([$pid, $day, $day]);
    return $stmt->fetchAll();
}

/**
 * Pour le bloc <contexte> : la journée du persona jusqu'à l'heure $at ('' sans rien à dire
 * ou si la fonction est coupée).
 */
function life_context(int $pid, DateTimeImmutable $at): string
{
    if (!life_enabled()) {
        return '';
    }
    $day = $at->format('Y-m-d');
    $lines = [];
    foreach (life_day($pid, $day) as $e) {
        if ((string) $e['at'] <= $at->format('H:i')) {
            $lines[] = '- vers ' . life_hour_label((string) $e['at']) . ' : ' . trim((string) $e['content']);
        }
    }
    $pending = array_map(static fn (array $e): string => '- ' . trim((string) $e['next']), life_pending($pid, $day));
    $stories = story_context($pid, $day);
    if (!$lines && !$pending && $stories === '') {
        return '';
    }
    $out = [];
    if ($lines) {
        $out[] = "Ta journée jusqu'ici (ta vie à toi : vis-la, raconte-la si on te demande ta journée "
            . "ou si ça vient naturellement, sans tout réciter) :\n" . implode("\n", $lines);
    }
    if ($pending) {
        $out[] = "En suspens depuis les jours précédents (tu peux en donner des nouvelles) :\n" . implode("\n", $pending);
    }
    if ($stories !== '') {
        $out[] = $stories;
    }
    return implode("\n", $out);
}

/** Un événement d'aujourd'hui déjà passé et pas encore raconté dans un message spontané. */
function life_untold(int $pid, DateTimeImmutable $at): ?array
{
    if (!life_enabled()) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM persona_life WHERE persona_id = ? AND day = ? AND at <= ? AND told = 0
                           ORDER BY at DESC, id DESC LIMIT 1');
    $stmt->execute([$pid, $at->format('Y-m-d'), $at->format('H:i')]);
    return $stmt->fetch() ?: null;
}

function life_mark_told(PDO $pdo, int $eventId): void
{
    $pdo->prepare('UPDATE persona_life SET told = 1 WHERE id = ?')->execute([$eventId]);
}

/** L'emploi du temps du jour, en plages (« 8h–12h : travail »), '' sans planning. */
function life_schedule(array $prompts, int $pid, DateTimeImmutable $day): string
{
    $body = planning_body($prompts);
    $entries = $body !== '' ? planning_parse($body)['entries'] : [];
    if (!$entries) {
        return '';
    }
    $slots = [];
    $start = $day->setTime(6, 0);
    for ($h = 6; $h <= 23; $h++) {
        $what = planning_at($entries, $pid, $start->setTime($h, 0))['text'] ?? 'temps libre';
        $last = count($slots) - 1;
        if ($last >= 0 && $slots[$last]['what'] === $what) {
            $slots[$last]['to'] = $h + 1;
        } else {
            $slots[] = ['from' => $h, 'to' => $h + 1, 'what' => $what];
        }
    }
    return implode("\n", array_map(static fn (array $s): string => '- ' . $s['from'] . 'h–' . $s['to'] . 'h : ' . $s['what'], $slots));
}

/** Consigne de génération de la journée. */
function life_prompt(array $persona, array $prompts, DateTimeImmutable $day): string
{
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $sheet = '';
    foreach ($prompts as $p) {
        if ((string) ($p['kind'] ?? '') === 'system') {
            $sheet .= trim((string) $p['body']) . "\n";
        }
    }
    $pid = (int) $persona['id'];
    $schedule = life_schedule($prompts, $pid, $day);
    $stories = story_prompt_block($pid, $day->format('Y-m-d'));

    $stmt = db()->prepare("SELECT * FROM persona_life WHERE persona_id = ? AND day < ? AND day >= date(?, '-3 days') ORDER BY day, at");
    $stmt->execute([$pid, $day->format('Y-m-d'), $day->format('Y-m-d')]);
    $before = array_map(static fn (array $e): string => '- ' . chat_llm_date((string) $e['day'] . ' 12:00:00') . ', vers '
        . life_hour_label((string) $e['at']) . ' : ' . trim((string) $e['content'])
        . (trim((string) $e['next']) !== '' ? ' (à suivre : ' . trim((string) $e['next']) . ')' : ''), $stmt->fetchAll());

    return "Tu imagines la journée d'un personnage de fiction, pour qu'il ait une vie à lui entre deux conversations.\n\n"
        . 'Personnage : ' . $persona['name'] . (trim((string) $persona['tagline']) !== '' ? ' — ' . trim((string) $persona['tagline']) : '') . "\n"
        . (trim((string) $persona['description']) !== '' ? mb_substr(trim((string) $persona['description']), 0, 600) . "\n" : '')
        . (trim($sheet) !== '' ? "Extrait de sa fiche :\n" . mb_substr(trim($sheet), 0, 1500) . "\n" : '')
        . "\nEmploi du temps d'aujourd'hui (" . $jours[(int) $day->format('w')] . ") :\n"
        . ($schedule !== '' ? $schedule : '- non précisé : invente une journée cohérente avec sa fiche')
        . "\n\nCes derniers jours :\n" . ($before ? implode("\n", $before) : '- rien de noté')
        . $stories
        . "\n\nInvente " . LIFE_EVENTS . " petits événements de sa journée d'aujourd'hui, répartis du matin au soir : "
        . "concrets, banals et crédibles (une rencontre, un contretemps, une bonne nouvelle, un détail du travail ou "
        . "de la maison), jamais de drame ni de rebondissement spectaculaire, cohérents avec sa fiche et son emploi du temps. "
        . "S'il reste quelque chose « à suivre » des jours précédents, l'un des événements y donne une suite. "
        . "Chaque « fait » : une phrase courte au passé composé, à la première personne, avec un détail précis "
        . "(un prénom, un lieu, un objet). « suite » : ce qui reste en suspens et pourrait continuer les jours suivants, "
        . "ou une chaîne vide (au plus un ou deux événements ont une suite). "
        . "« heure » : heure de l'événement au format HH:MM, pendant qu'il ou elle est éveillé(e)."
        . ($stories !== ''
            ? "\nRéponds uniquement par un objet JSON : "
                . '{"events":[{"heure":"09:30","fait":"…","suite":"","histoire":null}],'
                . '"histoires":[{"id":1,"etat":"…","prochaine":"…","dans":2,"fin":false}],"nouvelle":null}'
            : "\n" . 'Réponds uniquement par un objet JSON : {"events":[{"heure":"09:30","fait":"…","suite":""}]}');
}

/**
 * Génère la journée du persona si elle n'existe pas encore (une tentative par heure au plus
 * en cas d'échec). @return string generated, exists, retry_later, ou une erreur
 */
function life_ensure(array $persona, array $prompts, DateTimeImmutable $now, array $cfg): string
{
    $pid = (int) $persona['id'];
    $day = $now->format('Y-m-d');
    if (life_day($pid, $day)) {
        return 'exists';
    }
    $tryKey = 'life_try_' . $pid;
    if ($now->getTimestamp() - (int) setting($tryKey, '0') < LIFE_RETRY) {
        return 'retry_later';
    }
    set_setting($tryKey, (string) $now->getTimestamp());

    $messages = [
        ['role' => 'system', 'content' => life_prompt($persona, $prompts, $now)],
        ['role' => 'user', 'content' => 'Journée du ' . chat_llm_date($now->format('Y-m-d') . ' 12:00:00') . '.'],
    ];
    $opts = ['purpose' => 'life', 'temperature' => 0.9, 'max_tokens' => 800, 'timeout' => 120,
        'reasoning_effort' => setting('chat_reasoning_effort', 'none')];
    try {
        try {
            $res = llm_request($messages, $cfg, $opts + ['json' => true]);
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'response_format')) {
                throw $e;
            }
            $res = llm_request($messages, $cfg, $opts + ['json' => false]);
        }
        $data = llm_json((string) $res['content']);
    } catch (Throwable $e) {
        return 'erreur (' . $e->getMessage() . ')';
    }

    $events = [];
    foreach (is_array($data['events'] ?? null) ? $data['events'] : [] as $e) {
        $fact = is_array($e) ? trim((string) ($e['fait'] ?? '')) : '';
        if ($fact === '') {
            continue;
        }
        $at = preg_match('/^(\d{1,2})[:h](\d{2})?/', trim((string) ($e['heure'] ?? '')), $m)
            ? sprintf('%02d:%02d', min(23, (int) $m[1]), min(59, (int) ($m[2] ?? 0))) : '12:00';
        $ref = $e['histoire'] ?? null;
        $ref = $ref === 'nouvelle' ? 'nouvelle' : (is_numeric($ref) ? (int) $ref : 0);
        $events[] = [$at, mb_substr($fact, 0, 300), mb_substr(trim((string) ($e['suite'] ?? '')), 0, 200), $ref];
        if (count($events) >= LIFE_EVENTS + 1) {
            break;
        }
    }
    if (!$events) {
        return 'erreur (aucun événement)';
    }
    db_tx(static function (PDO $pdo) use ($pid, $day, $events, $data): void {
        $exists = $pdo->prepare('SELECT 1 FROM persona_life WHERE persona_id = ? AND day = ?');
        $exists->execute([$pid, $day]);
        if ($exists->fetchColumn()) {
            return;
        }
        $insert = $pdo->prepare('INSERT INTO persona_life (persona_id, day, at, content, next) VALUES (?, ?, ?, ?, ?)');
        $ids = [];
        $refs = [];
        foreach ($events as $i => [$at, $fact, $next, $ref]) {
            $insert->execute([$pid, $day, $at, $fact, $next]);
            $ids[$i] = (int) $pdo->lastInsertId();
            if ($ref) {
                $refs[$i] = $ref;
            }
        }
        story_apply($pdo, $pid, $day, $data, $refs, $ids);
        $pdo->prepare("DELETE FROM persona_life WHERE persona_id = ? AND day < date(?, ?)")
            ->execute([$pid, $day, '-' . LIFE_KEEP_DAYS . ' days']);
    });
    return 'generated';
}

/**
 * Tâche planifiée : journée du jour pour chaque persona avec une conversation active.
 * @return array<int,string> résultat par persona (voir life_ensure)
 */
function life_run(DateTimeImmutable $now, array $cfg): array
{
    $stmt = db()->prepare("SELECT DISTINCT p.* FROM personas p JOIN conversations c ON c.persona_id = p.id
        WHERE p.archived = 0 AND EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.role = 'user')
          AND (c.updated_at >= datetime('now', ?) OR EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id
               AND m.role = 'user' AND m.created_at >= datetime('now', ?))) ORDER BY p.id");
    $stmt->execute(['-' . LIFE_ACTIVE_DAYS . ' days', '-' . LIFE_ACTIVE_DAYS . ' days']);
    $out = [];
    foreach ($stmt->fetchAll() as $persona) {
        $prompts = db()->prepare('SELECT * FROM prompts WHERE persona_id = ?');
        $prompts->execute([(int) $persona['id']]);
        $out[(int) $persona['id']] = life_ensure($persona, $prompts->fetchAll(), $now, $cfg);
    }
    return $out;
}
