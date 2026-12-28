<?php
declare(strict_types=1);

/*
 * Maître du jeu des conversations avec un persona (activable par conversation).
 *
 * Toutes les GM_EVERY réponses du persona, en arrière-plan (bin/gm.php, ou la page si le
 * serveur ne peut pas lancer de processus), le maître du jeu relit les derniers échanges :
 *   - le code repère d'abord ce qui se voit sans modèle (mêmes débuts de réponse, formules
 *     d'affection répétées, une question à chaque fin de réponse, redites, utilisateur qui
 *     répond de plus en plus court) ;
 *   - le modèle en fait un constat, une note pour la prochaine réponse du persona (une
 *     question à poser, une chose à raconter, un changement de ton) et, rarement, un petit
 *     événement de la scène.
 * La note est jointe au contexte de la réponse suivante, puis effacée. L'intervention est
 * écrite dans le fil (rôle « gm »), affichée ou masquée selon conversations.gm_visible ;
 * elle n'est jamais envoyée au persona comme une réplique.
 */

const GM_EVERY = 3;      // réponses du persona entre deux passages
const GM_HISTORY = 14;   // messages relus

/** Le maître du jeu doit-il passer ? */
function gm_due(int $cid): bool
{
    $stmt = db()->prepare("SELECT gm_enabled, gm_analyzed_id FROM conversations WHERE id = ?");
    $stmt->execute([$cid]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['gm_enabled'] !== 1) {
        return false;
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND role = 'assistant'
                           AND spontaneous = 0 AND id > ?");
    $stmt->execute([$cid, (int) $row['gm_analyzed_id']]);
    return (int) $stmt->fetchColumn() >= GM_EVERY;
}

/** Lance le passage en arrière-plan ; false si le serveur ne peut pas lancer de processus. */
function gm_spawn(int $cid): bool
{
    if (!config('feelings_background', true)) {
        return true; // banc de tests : ni processus ni passage mené par la page
    }
    return pv_spawn_script('bin/gm.php', $cid);
}

/**
 * Ce que le code repère sans modèle dans les derniers échanges.
 * @param array<int,array{role:string, content:string}> $history
 * @return list<string>
 */
function gm_signals(array $history): array
{
    $bot = array_values(array_filter($history, static fn (array $m): bool => $m['role'] === 'assistant'));
    $user = array_values(array_filter($history, static fn (array $m): bool => $m['role'] === 'user'));
    $last = array_slice($bot, -4);
    $out = [];

    $openings = array_count_values(array_filter(array_map(static fn (array $m): string => followup_opening((string) $m['content']), $last)));
    arsort($openings);
    if ($openings && reset($openings) >= 2) {
        $out[] = 'plusieurs réponses du persona commencent pareil (« ' . array_key_first($openings) . ' »)';
    }
    $hollow = count(array_filter(array_slice($bot, -6), static fn (array $m): bool => (bool) preg_match(FOLLOWUP_HOLLOW_RX, (string) $m['content'])));
    if ($hollow >= 2) {
        $out[] = 'formules d’affection répétées (« je pense à toi », « tu me manques »…)';
    }
    if (count($last) >= 3 && count(array_filter($last, static fn (array $m): bool => str_ends_with(rtrim((string) $m['content'], " \t\n😊🙂😉❤️💕"), '?'))) >= 3) {
        $out[] = 'le persona finit presque chaque réponse par une question';
    }
    for ($i = 1; $i < count($last); $i++) {
        if (duo_overlap(text_words((string) $last[$i]['content'], 4), text_words((string) $last[$i - 1]['content'], 4)) >= 0.45) {
            $out[] = 'le persona se répète d’une réponse à l’autre';
            break;
        }
    }
    $short = array_slice($user, -3);
    if (count($short) === 3 && array_sum(array_map(static fn (array $m): int => count(text_words((string) $m['content'], 1)), $short)) <= 9) {
        $out[] = 'l’utilisateur répond de plus en plus court : l’échange s’essouffle';
    }
    return $out;
}

/** Consigne du maître du jeu. */
function gm_prompt(array $conv, array $persona, string $life, array $signals, bool $canRelaunch = false): string
{
    $name = (string) $persona['name'];
    $about = trim((string) $persona['tagline'] . "\n" . mb_substr(trim((string) $persona['description']), 0, 500));
    $summary = (int) ($conv['memory_enabled'] ?? 1) === 1 ? mb_substr(trim((string) ($conv['summary'] ?? '')), 0, 600) : '';
    $directive = trim((string) ($conv['gm_directive'] ?? ''));
    return "Tu es le maître du jeu discret d'une conversation entre {$name} (un personnage joué par une IA) et l'utilisateur "
        . "(la personne réelle qui écrit). Ton rôle : garder l'échange vivant, cohérent et surprenant, en guidant {$name}, "
        . "et seulement {$name}. Tu ne t'adresses jamais à l'utilisateur, tu ne lui dis pas quoi faire ni quoi demander, "
        . "et tu n'écris pas la réponse de {$name} : tu notes ce que {$name} devrait faire dans sa prochaine réponse.\n"
        . "Dans les échanges, les lignes « Utilisateur : » sont de l'utilisateur, les lignes « {$name} : » sont du personnage. "
        . "Ne confonds jamais les deux.\n\n"
        . ($about !== '' ? "Qui est {$name} :\n{$about}\n\n" : '')
        . ($summary !== '' ? "Résumé de la conversation :\n{$summary}\n\n" : '')
        . ($life !== '' ? $life . "\n\n" : '')
        . ($directive !== '' ? "Consigne de l'utilisateur pour toi (prioritaire) : {$directive}\n\n" : '')
        . ($signals ? "Repéré automatiquement dans les derniers échanges :\n- " . implode("\n- ", $signals) . "\n\n" : '')
        . "Lis les derniers échanges, puis réponds :\n"
        . "- « constat » : ce qui va ou ne va pas dans l'échange, en une phrase courte (boucle, question restée sans réponse, "
        . "sujet qui s'épuise, incohérence avec la fiche ou la journée, ou au contraire un bon moment à prolonger) ;\n"
        . "- « note » : ce que {$name} devrait faire dans sa prochaine réponse, 1 à 2 phrases à la 3e personne qui commencent "
        . "par « {$name} » (ex. : « {$name} pourrait demander à l'utilisateur comment s'est passé son examen. »), propre à "
        . "CETTE conversation : une question que {$name} pose à l'utilisateur sur ce qu'il a dit, une chose à laquelle {$name} "
        . "n'a pas répondu, un événement de la journée de {$name} à raconter, un changement de ton ou de sujet. "
        . "Jamais un conseil général, jamais une consigne pour l'utilisateur ;\n"
        . "- « evenement » : rarement (au plus une fois sur trois), un petit événement de la scène autour de {$name}, "
        . "raconté à la 3e personne "
        . "(un bruit, un appel, la météo, un imprévu banal), une phrase au présent cohérente avec l'heure ; sinon une chaîne vide.\n"
        . ($canRelaunch
            ? "- « relancer » : true si {$name} doit écrire tout de suite un second message, sans attendre l'utilisateur : "
                . "son dernier message est coupé au milieu d'une phrase, ou il est vraiment naturel qu'il ou elle enchaîne "
                . "(une pensée qui suit, une précision, une photo promise) ; la note dit alors ce que contient ce message. "
                . "Sinon false, ce qui est le cas le plus fréquent.\n"
                . 'Réponds uniquement par un objet JSON : {"constat":"…","note":"…","evenement":"","relancer":false}'
            : 'Réponds uniquement par un objet JSON : {"constat":"…","note":"…","evenement":""}');
}

/** Dernier message du persona coupé au milieu d'une phrase (fin sans ponctuation). */
function gm_looks_cut(string $text): bool
{
    $text = rtrim($text);
    return $text !== '' && (bool) preg_match('/[\p{L}\p{N},;:\-–]$/u', $text);
}

/** Consigne du second message écrit à la demande du maître du jeu. */
function gm_relaunch_pick(string $note, bool $cut): array
{
    return [
        'kind'  => 'gm',
        'text'  => 'Cette fois, tu envoies un second message juste après le précédent, comme un deuxième SMS. '
            . ($cut ? "Ton message précédent s'est arrêté au milieu d'une phrase : reprends exactement là où il s'est arrêté, "
                . 'sans répéter le début, et termine ta pensée. ' : '')
            . 'Suis cette indication du maître du jeu, sans jamais la mentionner : ' . $note,
        'topic' => true,
    ];
}

/** Passage en cours (verrou tenu) : la page attend son intervention, puis une éventuelle relance. */
function gm_busy(int $cid): bool
{
    $lock = @fopen(PV_ROOT . '/storage/gm-' . $cid . '.lock', 'c');
    if ($lock === false) {
        return false;
    }
    $free = flock($lock, LOCK_EX | LOCK_NB);
    if ($free) {
        flock($lock, LOCK_UN);
    }
    fclose($lock);
    return !$free;
}

/**
 * Passage du maître du jeu. Sûr à appeler depuis plusieurs processus (verrous).
 * @return bool vrai si une note a été posée
 */
function gm_analyze(int $cid): bool
{
    is_dir(PV_ROOT . '/storage') || @mkdir(PV_ROOT . '/storage', 0775, true);
    $lock = @fopen(PV_ROOT . '/storage/gm-' . $cid . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return false;
    }
    try {
        if (!gm_due($cid)) {
            return false;
        }
        $conv = chat_conv_effective($cid);
        $stmt = db()->prepare('SELECT * FROM personas WHERE id = ?');
        $stmt->execute([(int) $conv['persona_id']]);
        $persona = $stmt->fetch();
        if (!$persona) {
            return false;
        }
        $history = array_values(array_filter(fetch_messages($cid, GM_HISTORY, 0, true),
            static fn (array $m): bool => empty($m['godmode'])));
        if (!$history) {
            return false;
        }
        $lastId = (int) end($history)['id'];
        $name = (string) $persona['name'];
        $lines = array_map(static fn (array $m): string => ($m['role'] === 'user' ? 'Utilisateur' : $name) . ' : '
            . mb_substr(trim(chat_history_text($m)), 0, 500), $history);
        $life = life_context((int) $persona['id'], chat_scene_now($conv, chat_now()));
        $signals = gm_signals($history);
        // relance possible : réglage coché, dernier message du persona, pas déjà une relance
        $lastMsg = end($history);
        $canRelaunch = (int) ($conv['gm_trigger'] ?? 1) === 1 && $lastMsg['role'] === 'assistant'
            && $lastId !== (int) ($conv['gm_relaunched_id'] ?? 0);
        $cut = $canRelaunch && gm_looks_cut((string) $lastMsg['content']);
        if ($cut) {
            $signals[] = "le dernier message de {$name} semble coupé au milieu d'une phrase";
        }
        $messages = [
            ['role' => 'system', 'content' => gm_prompt($conv, $persona, $life, $signals, $canRelaunch)],
            ['role' => 'user', 'content' => "Derniers échanges :\n" . implode("\n", $lines)],
        ];
        $cfg = chat_llm_config_for(chat_with_persona($conv, $persona));
        $opts = ['purpose' => 'gm', 'temperature' => 0.7, 'max_tokens' => 300, 'timeout' => 120,
            'reasoning_effort' => setting('chat_reasoning_effort', 'none')];
        llm_log_context(['cid' => $cid]);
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
            // passage raté : on n'insiste pas avant les prochaines réponses
            db()->prepare('UPDATE conversations SET gm_analyzed_id = ? WHERE id = ?')->execute([$lastId, $cid]);
            return false;
        }
        $constat = mb_substr(trim((string) ($data['constat'] ?? '')), 0, 300);
        $note = mb_substr(trim((string) ($data['note'] ?? '')), 0, 400);
        $event = mb_substr(trim((string) ($data['evenement'] ?? '')), 0, 240);
        // note écrite à la 3e personne (« Lydia pourrait… ») : sans ambiguïté pour le persona comme dans le fil
        $hidden = ($note !== '' ? "Pour toi, {$name} : " . $note : '')
            . ($event !== '' ? ' Il se passe quelque chose autour de toi : ' . $event . ' Réagis-y naturellement.' : '');
        $shown = trim(implode("\n", array_filter([
            $constat,
            $note !== '' ? '→ ' . t('chat.gm.for', ['name' => $name]) . ' ' . $note : '',
            $event !== '' ? '✦ ' . $event : '',
        ])));
        db_tx(static function (PDO $pdo) use ($cid, $lastId, $hidden, $shown): void {
            $pdo->prepare('UPDATE conversations SET gm_analyzed_id = ?, gm_note = ? WHERE id = ?')->execute([$lastId, trim($hidden), $cid]);
            if ($shown !== '') {
                $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, 'gm', ?)")->execute([$cid, $shown]);
            }
        });
        $relaunch = $canRelaunch && $note !== '' && filter_var($data['relancer'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($relaunch) {
            gm_relaunch($cid, $persona, $lastId, $note, $cut, $cfg);
        }
        return trim($hidden) !== '';
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Le persona écrit aussitôt le message demandé par le maître du jeu (message spontané),
 * si personne n'a écrit depuis le passage. La note a alors servi : elle s'efface.
 */
function gm_relaunch(int $cid, array $persona, int $lastId, string $note, bool $cut, array $cfg): bool
{
    $history = fetch_messages($cid, CHAT_MIN_RECENT, 0, true);
    $last = end($history);
    if (!$last || (int) $last['id'] !== $lastId || $last['role'] !== 'assistant') {
        return false;
    }
    $gap = max(30, chat_now()->getTimestamp() - (strtotime((string) $last['created_at'] . ' UTC') ?: 0));
    $r = followup_send(chat_conv_effective($cid), $persona, $history, $gap, $cfg, gm_relaunch_pick($note, $cut));
    if ($r['status'] !== 'sent') {
        return false;
    }
    $newId = (int) db()->query("SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = $cid AND role = 'assistant'")->fetchColumn();
    db()->prepare("UPDATE conversations SET gm_relaunched_id = ?, gm_analyzed_id = MAX(gm_analyzed_id, ?), gm_note = '' WHERE id = ?")
        ->execute([$newId, $newId, $cid]);
    return true;
}

/** Pour le bloc <contexte> de la prochaine réponse ('' sans note). */
function gm_context(array $conv): string
{
    $note = (int) ($conv['gm_enabled'] ?? 0) === 1 ? trim((string) ($conv['gm_note'] ?? '')) : '';
    return $note === '' ? '' : "Note du maître du jeu pour ta réponse (suis-la naturellement, ne la mentionne jamais) : " . $note;
}

/** La note a servi : on l'efface (sauf si une nouvelle a été posée entre-temps). */
function gm_note_used(int $cid, string $note): void
{
    if (trim($note) !== '') {
        db()->prepare("UPDATE conversations SET gm_note = '' WHERE id = ? AND gm_note = ?")->execute([$cid, $note]);
    }
}
