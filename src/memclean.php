<?php
declare(strict_types=1);

/*
 * Nettoyage des souvenirs de l'histoire du persona (subject = 'story').
 *
 * Ces souvenirs s'accumulent : promesses tenues, scènes terminées, situations du moment
 * (« Lydia attend la réponse de Lucas »), doublons formulés autrement. Une fois par jour
 * (tâche planifiée) ou à la demande, un passage du modèle relit tous les souvenirs de
 * l'histoire d'un persona avec les derniers échanges, puis efface ce qui est réglé ou
 * dépassé, fusionne les doublons et rend temporaire ce qui ne vaut que quelques jours.
 *
 * Jamais touchés : les souvenirs sur l'utilisateur, ceux ajoutés ou demandés par lui
 * (origin manual / explicit). Tout ce qui est effacé va dans la corbeille (30 jours),
 * d'où on peut le restaurer.
 */

const MEMCLEAN_MIN = 4;          // souvenirs de l'histoire au moins pour un passage
const MEMCLEAN_MAX = 80;         // souvenirs relus par passage
const MEMCLEAN_EVERY = 20 * 3600; // secondes entre deux passages automatiques
const MEMCLEAN_KEEP_DAYS = 30;   // jours de corbeille
const MEMCLEAN_EXPIRED_DAYS = 7; // souvenirs expirés depuis ce délai : à la corbeille sans modèle

function memclean_enabled(): bool
{
    return setting('memclean_enabled', '1') === '1';
}

/** Souvenirs de l'histoire que le nettoyage peut toucher (les plus anciens d'abord). */
function memclean_candidates(int $pid, int $limit = MEMCLEAN_MAX): array
{
    $stmt = db()->prepare("SELECT * FROM user_memories WHERE persona_id = ? AND subject = 'story'
                           AND origin NOT IN ('manual', 'explicit') ORDER BY id LIMIT " . max(1, $limit));
    $stmt->execute([$pid]);
    return $stmt->fetchAll();
}

/** Passage automatique dû : assez de souvenirs, du nouveau depuis le dernier passage, pas trop tôt. */
function memclean_due(int $pid, DateTimeImmutable $now): bool
{
    $last = (int) setting('memclean_at_' . $pid, '0');
    if ($now->getTimestamp() - $last < MEMCLEAN_EVERY) {
        return false;
    }
    $stmt = db()->prepare("SELECT COUNT(*), MAX(strftime('%s', updated_at)) FROM user_memories WHERE persona_id = ?
                           AND subject = 'story' AND origin NOT IN ('manual', 'explicit')");
    $stmt->execute([$pid]);
    [$count, $newest] = $stmt->fetch(PDO::FETCH_NUM);
    return (int) $count >= MEMCLEAN_MIN && (int) $newest > $last;
}

/** Derniers échanges avec le persona (sa conversation la plus récente), pour savoir ce qui est réglé. */
function memclean_recent_lines(int $pid, string $name, int $limit = 14): array
{
    $stmt = db()->prepare("SELECT id FROM conversations WHERE persona_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1");
    $stmt->execute([$pid]);
    $cid = (int) $stmt->fetchColumn();
    if ($cid === 0) {
        return [];
    }
    $rows = array_filter(fetch_messages($cid, $limit, 0, true),
        static fn (array $m): bool => in_array($m['role'], ['user', 'assistant'], true) && empty($m['godmode']));
    return array_map(static fn (array $m): string => '(' . chat_llm_date((string) $m['created_at']) . ') '
        . ($m['role'] === 'user' ? 'Utilisateur' : $name) . ' : ' . mb_substr(trim(chat_history_text($m)), 0, 300), array_values($rows));
}

function memclean_prompt(string $name, string $today): string
{
    return "Tu fais le ménage dans les souvenirs de l'histoire de {$name}, un personnage de fiction joué par une IA : "
        . "ce que {$name} a raconté de sa propre vie au fil des conversations. Ces souvenirs lui sont rappelés à chaque "
        . "réponse ; ceux qui sont dépassés lui font reparler de choses finies comme si elles étaient encore d'actualité.\n"
        . "Nous sommes le {$today}.\n\n"
        . "À effacer (« supprimer ») : ce qui est réglé ou dépassé (une promesse tenue, une attente qui a eu sa réponse, "
        . "une scène ou une soirée terminée, un « en ce moment » d'il y a plusieurs jours), ce qui est contredit par un "
        . "souvenir plus récent ou par les derniers échanges, ce qui n'a aucun intérêt durable.\n"
        . "À fusionner (« fusionner ») : plusieurs souvenirs qui disent la même chose ; donne le texte fusionné, une "
        . "phrase à la 3e personne qui garde chaque détail utile (prénoms, lieux, dates).\n"
        . "À rendre temporaire (« temporaire ») : ce qui est encore vrai mais ne vaudra que quelques jours (une attente, "
        . "un projet de la semaine), avec « jours » de 1 à 30.\n"
        . "À garder sans rien faire : sa personnalité, son passé, sa famille, ses goûts, ses relations, les événements "
        . "marquants, tout ce qui reste vrai. Dans le doute, garde. N'efface jamais plus d'un tiers des souvenirs.\n"
        . "Chaque « raison » : quelques mots en français (ex. : « promesse tenue le 12/03 », « doublon du #41 »).\n"
        . 'Réponds uniquement par un objet JSON : {"supprimer":[{"id":12,"raison":"…"}],'
        . '"fusionner":[{"ids":[3,7],"texte":"…","raison":"…"}],"temporaire":[{"id":5,"jours":7}]}';
}

/**
 * Applique la décision du modèle. Retourne le bilan :
 * ['deleted' => n, 'merged' => n, 'temporary' => n, 'expired' => n, 'removed' => [ids], 'updated' => [id => texte]]
 */
function memclean_apply(int $pid, array $data, array $candidates, string $today): array
{
    $byId = [];
    foreach ($candidates as $m) {
        $byId[(int) $m['id']] = $m;
    }
    $out = ['deleted' => 0, 'merged' => 0, 'temporary' => 0, 'expired' => 0, 'removed' => [], 'updated' => []];
    $maxDelete = max(1, intdiv(count($byId), 3));
    $touched = [];
    db_tx(static function (PDO $pdo) use ($pid, $data, &$byId, &$out, &$touched, $maxDelete, $today): void {
        $trash = $pdo->prepare("INSERT INTO memory_trash (persona_id, memory_id, data, action, reason, merged_into)
                                VALUES (?, ?, ?, ?, ?, ?)");
        $drop = static function (array $m, string $action, string $reason, int $into = 0) use ($pdo, $pid, $trash, &$out): void {
            $trash->execute([$pid, (int) $m['id'], json_encode($m, JSON_UNESCAPED_UNICODE), $action, mb_substr($reason, 0, 200), $into ?: null]);
            $pdo->prepare('DELETE FROM user_memories WHERE id = ?')->execute([(int) $m['id']]);
            $out['removed'][] = (int) $m['id'];
        };
        // fusions d'abord : les doublons ne comptent pas dans la limite d'effacement
        foreach (is_array($data['fusionner'] ?? null) ? $data['fusionner'] : [] as $f) {
            $ids = is_array($f) && is_array($f['ids'] ?? null) ? array_values(array_unique(array_map('intval', $f['ids']))) : [];
            $ids = array_values(array_filter($ids, static fn (int $id): bool => isset($byId[$id]) && !isset($touched[$id])));
            $text = is_array($f) ? mb_substr(trim((string) ($f['texte'] ?? '')), 0, 400) : '';
            if (count($ids) < 2 || mb_strlen($text) < 6) {
                continue;
            }
            sort($ids);
            $keep = array_shift($ids); // le plus ancien garde sa date et sa source
            $pdo->prepare("UPDATE user_memories SET content = ?, confirmations = confirmations + ?, updated_at = datetime('now') WHERE id = ?")
                ->execute([$text, count($ids), $keep]);
            $out['updated'][$keep] = $text;
            $touched[$keep] = true;
            foreach ($ids as $id) {
                $drop($byId[$id], 'merge', (string) ($f['raison'] ?? ''), $keep);
                $touched[$id] = true;
                $out['merged']++;
            }
        }
        foreach (is_array($data['supprimer'] ?? null) ? $data['supprimer'] : [] as $s) {
            $id = is_array($s) ? (int) ($s['id'] ?? 0) : (int) $s;
            if (!isset($byId[$id]) || isset($touched[$id]) || $out['deleted'] >= $maxDelete) {
                continue;
            }
            $drop($byId[$id], 'delete', is_array($s) ? (string) ($s['raison'] ?? '') : '');
            $touched[$id] = true;
            $out['deleted']++;
        }
        foreach (is_array($data['temporaire'] ?? null) ? $data['temporaire'] : [] as $tmp) {
            $id = is_array($tmp) ? (int) ($tmp['id'] ?? 0) : 0;
            if (!isset($byId[$id]) || isset($touched[$id]) || (string) $byId[$id]['expires_at'] !== '') {
                continue;
            }
            $days = max(1, min(30, (int) ($tmp['jours'] ?? 7)));
            $pdo->prepare('UPDATE user_memories SET expires_at = ? WHERE id = ?')
                ->execute([(new DateTimeImmutable($today))->modify("+{$days} days")->format('Y-m-d'), $id]);
            $touched[$id] = true;
            $out['temporary']++;
        }
    });
    return $out;
}

/** Souvenirs de l'histoire expirés depuis une semaine : à la corbeille, sans modèle. Purge la vieille corbeille. */
function memclean_sweep(int $pid, string $today): array
{
    $stmt = db()->prepare("SELECT * FROM user_memories WHERE persona_id = ? AND subject = 'story'
                           AND origin NOT IN ('manual', 'explicit') AND expires_at <> '' AND expires_at < date(?, ?)");
    $stmt->execute([$pid, $today, '-' . MEMCLEAN_EXPIRED_DAYS . ' days']);
    $ids = [];
    db_tx(static function (PDO $pdo) use ($pid, $stmt, $today, &$ids): void {
        $trash = $pdo->prepare("INSERT INTO memory_trash (persona_id, memory_id, data, action, reason) VALUES (?, ?, ?, 'expire', ?)");
        foreach ($stmt->fetchAll() as $m) {
            $trash->execute([$pid, (int) $m['id'], json_encode($m, JSON_UNESCAPED_UNICODE), 'expiré le ' . $m['expires_at']]);
            $pdo->prepare('DELETE FROM user_memories WHERE id = ?')->execute([(int) $m['id']]);
            $ids[] = (int) $m['id'];
        }
        $pdo->prepare("DELETE FROM memory_trash WHERE created_at < datetime('now', ?)")->execute(['-' . MEMCLEAN_KEEP_DAYS . ' days']);
    });
    return $ids;
}

/**
 * Un passage de nettoyage pour un persona.
 * @return array bilan (voir memclean_apply) + 'status' : done, nothing, error ; 'error' : message
 */
function memclean_run(int $pid, array $cfg, ?DateTimeImmutable $now = null): array
{
    $now ??= chat_now();
    $today = $now->format('Y-m-d');
    $out = ['status' => 'nothing', 'error' => '', 'deleted' => 0, 'merged' => 0, 'temporary' => 0, 'expired' => 0,
        'removed' => [], 'updated' => []];
    $stmt = db()->prepare('SELECT * FROM personas WHERE id = ?');
    $stmt->execute([$pid]);
    $persona = $stmt->fetch();
    if (!$persona) {
        return ['status' => 'error', 'error' => 'persona introuvable'] + $out;
    }
    set_setting('memclean_at_' . $pid, (string) $now->getTimestamp());
    $expired = memclean_sweep($pid, $today);
    $out['expired'] = count($expired);
    $out['removed'] = $expired;

    $candidates = memclean_candidates($pid);
    if (count($candidates) >= MEMCLEAN_MIN) {
        $name = (string) $persona['name'];
        $list = array_map(static fn (array $m): string => '#' . (int) $m['id'] . ' (' . chat_llm_date((string) $m['created_at']) . ')'
            . ((string) $m['expires_at'] !== '' ? ' [temporaire jusqu\'au ' . $m['expires_at'] . ']' : '')
            . ' ' . trim((string) $m['content']), $candidates);
        $recent = memclean_recent_lines($pid, $name);
        $stories = story_context($pid, $today);
        $messages = [
            ['role' => 'system', 'content' => memclean_prompt($name, chat_llm_date($now->format('Y-m-d H:i:s')))],
            ['role' => 'user', 'content' => "Souvenirs de l'histoire de {$name} :\n" . implode("\n", $list)
                . ($stories !== '' ? "\n\nSes histoires en cours :\n" . $stories : '')
                . "\n\nDerniers échanges :\n" . ($recent ? implode("\n", $recent) : '- aucun')],
        ];
        $opts = ['purpose' => 'memclean', 'temperature' => 0.2, 'max_tokens' => 900, 'timeout' => 180,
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
            return ['status' => 'error', 'error' => $e->getMessage()] + $out;
        }
        $applied = memclean_apply($pid, is_array($data) ? $data : [], $candidates, $today);
        $out = array_merge($out, $applied, ['removed' => array_merge($expired, $applied['removed']), 'expired' => count($expired)]);
    }
    $changed = $out['deleted'] + $out['merged'] + $out['temporary'] + $out['expired'];
    $out['status'] = $changed > 0 ? 'done' : 'nothing';
    // les fusions du passage ont touché updated_at : pas de nouveau passage pour elles
    set_setting('memclean_at_' . $pid, (string) max($now->getTimestamp(), time()));
    set_setting('memclean_report_' . $pid, json_encode(['at' => $now->format('Y-m-d H:i'), 'deleted' => $out['deleted'],
        'merged' => $out['merged'], 'temporary' => $out['temporary'], 'expired' => $out['expired']]));
    return $out;
}

/**
 * Tâche planifiée : un passage par jour pour chaque persona actif qui a du nouveau.
 * @return array<int,array> bilan par persona nettoyé
 */
function memclean_run_due(DateTimeImmutable $now, array $cfg): array
{
    $out = [];
    $stmt = db()->query("SELECT DISTINCT persona_id FROM user_memories WHERE subject = 'story' AND persona_id IS NOT NULL
                         AND persona_id IN (SELECT id FROM personas WHERE archived = 0)");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        if (memclean_due((int) $pid, $now)) {
            $out[(int) $pid] = memclean_run((int) $pid, $cfg, $now);
        }
    }
    return $out;
}

/** Corbeille : derniers souvenirs effacés ou fusionnés (persona donné, ou tous). */
function memclean_trash(?int $pid = null, int $limit = 100): array
{
    $sql = 'SELECT t.*, p.name AS persona_name FROM memory_trash t LEFT JOIN personas p ON p.id = t.persona_id';
    $params = [];
    if ($pid !== null) {
        $sql .= ' WHERE t.persona_id = ?';
        $params[] = $pid;
    }
    $stmt = db()->prepare($sql . ' ORDER BY t.id DESC LIMIT ' . max(1, $limit));
    $stmt->execute($params);
    return array_map(static function (array $row): array {
        $row['memory'] = json_decode((string) $row['data'], true) ?: [];
        return $row;
    }, $stmt->fetchAll());
}

/** Remet un souvenir de la corbeille (avec son numéro d'origine s'il est libre). */
function memclean_restore(int $trashId): bool
{
    $stmt = db()->prepare('SELECT * FROM memory_trash WHERE id = ?');
    $stmt->execute([$trashId]);
    $row = $stmt->fetch();
    $m = $row ? (json_decode((string) $row['data'], true) ?: []) : [];
    if (!$m || trim((string) ($m['content'] ?? '')) === '') {
        return false;
    }
    $persona = db()->prepare('SELECT 1 FROM personas WHERE id = ?');
    $persona->execute([(int) $row['persona_id']]);
    if (!$persona->fetchColumn()) {
        return false;
    }
    $cols = array_column(db()->query('PRAGMA table_info(user_memories)')->fetchAll(), 'name');
    $m = array_intersect_key($m, array_flip($cols));
    $taken = db()->prepare('SELECT 1 FROM user_memories WHERE id = ?');
    $taken->execute([(int) ($m['id'] ?? 0)]);
    if ($taken->fetchColumn()) {
        unset($m['id']);
    }
    // un souvenir expiré remis en place ne doit pas repartir aussitôt
    if ((string) $row['action'] === 'expire') {
        $m['expires_at'] = '';
    }
    if (isset($m['source_message_id'])) {
        $exists = db()->prepare('SELECT 1 FROM messages WHERE id = ?');
        $exists->execute([(int) $m['source_message_id']]);
        if (!$exists->fetchColumn()) {
            $m['source_message_id'] = null;
        }
    }
    db_tx(static function (PDO $pdo) use ($m, $trashId): void {
        $keys = array_keys($m);
        $pdo->prepare('INSERT INTO user_memories (' . implode(', ', $keys) . ') VALUES (' . implode(', ', array_fill(0, count($keys), '?')) . ')')
            ->execute(array_values($m));
        $pdo->prepare('DELETE FROM memory_trash WHERE id = ?')->execute([$trashId]);
    });
    return true;
}
