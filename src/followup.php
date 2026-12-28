<?php
declare(strict_types=1);

/*
 * Messages spontanés (bin/followup.php) : quel genre de message le persona envoie.
 *
 * Sans indication, le modèle prolonge le dernier sujet. Chaque réveil reçoit donc un type
 * imposé, choisi au hasard (avec des poids) parmi ceux qui n'ont pas servi aux 4 derniers
 * réveils de la conversation : prendre des nouvelles de l'utilisateur à partir d'un souvenir
 * sur lui, une anecdote de sa journée, un imprévu, un souvenir partagé, une proposition,
 * une demande d'avis, son humeur, une découverte, une question inattendue, ou plus rarement
 * un rebond sur le dernier sujet (le seul type où le « dernier sujet » est rappelé).
 *
 * Contre les messages creux (« je pense à toi », « tu me manques ») : la consigne exige un
 * fait précis, les débuts des derniers messages spontanés sont interdits, et un message
 * qui reste une formule d'affection vide est réécrit une fois (followup_is_hollow).
 */

const FOLLOWUP_MEMORY = 4; // types récents à éviter

/** Formules d'affection qui, seules, font un message creux. */
const FOLLOWUP_HOLLOW_RX = '/\b(je\s+(pense|pensais|repensais|repense)\s+(fort\s+)?(à|a)\s+toi|tu\s+me\s+manques?|tu\s+m[\'’]as\s+manqué|(petit|un)\s+signe\s+de\s+vie|petit\s+coucou|(je\s+)?voulais\s+(juste\s+)?(te\s+dire\s+coucou|prendre\s+de\s+tes\s+nouvelles)|j[\'’]avais\s+envie\s+de\s+te\s+parler)\b/iu';

/**
 * Types de réveil : poids du tirage et consigne (« {fact} », « {date} » remplacés).
 * @return array<string, array{weight:int, needs:string, text:string}>
 */
function followup_kinds(): array
{
    return [
        'nouvelles'   => ['weight' => 3, 'needs' => 'user',
            'text' => "Cette fois, prends de ses nouvelles à propos de ce qu'il ou elle t'a confié ({date}) : « {fact} ». "
                . "Pose une question naturelle, comme quelqu'un qui s'en souvient, sans recopier la phrase."],
        'anecdote'    => ['weight' => 3, 'needs' => '',
            'text' => 'Cette fois, raconte un petit moment de ta journée, cohérent avec ta fiche (ton métier, ton quotidien, '
                . 'ton entourage) : un détail concret, pas une généralité, et ce que ça t\'a fait.'],
        'imprevu'     => ['weight' => 2, 'needs' => '',
            'text' => 'Cette fois, raconte un petit imprévu qui vient de t\'arriver (un contretemps, une rencontre, une gaffe, '
                . 'une bonne surprise), cohérent avec ta fiche et ton emploi du temps, avec ta réaction sur le vif.'],
        'souvenir'    => ['weight' => 2, 'needs' => 'story',
            'text' => 'Cette fois, évoque ce moment de votre histoire : « {fact} ». Dis ce qui te l\'a rappelé aujourd\'hui '
                . '(un lieu, un objet, une chanson, quelqu\'un), sans recopier la phrase.'],
        'proposition' => ['weight' => 2, 'needs' => '',
            'text' => 'Cette fois, propose quelque chose de précis : une sortie, une activité, un projet ou un petit jeu, '
                . "en lien avec ce que tu sais de lui ou d'elle, avec un détail concret (quand, où, pourquoi)."],
        'avis'        => ['weight' => 2, 'needs' => '',
            'text' => 'Cette fois, demande-lui son avis ou un conseil sur un choix concret que tu dois faire en ce moment '
                . '(cohérent avec ta fiche), en expliquant en une phrase ce qui te fait hésiter.'],
        'humeur'      => ['weight' => 1, 'needs' => '',
            'text' => 'Cette fois, partage ton humeur du moment et surtout ce qui la provoque (un fait précis), en une phrase sincère.'],
        'decouverte'  => ['weight' => 2, 'needs' => '',
            'text' => 'Cette fois, partage une découverte précise : une chanson, un lieu, un film, une photo que tu viens de prendre, '
                . 'une info. Nomme-la et dis ce qui t\'a plu ou étonné, et pourquoi tu voulais la lui montrer à lui ou à elle.'],
        'question'    => ['weight' => 1, 'needs' => '',
            'text' => 'Cette fois, pose-lui une question inattendue et légère sur un sujet que vous n\'avez pas encore abordé '
                . '(un goût, un souvenir d\'enfance, un « tu préfères… »), amenée par ce que tu es en train de faire.'],
        'rebond'      => ['weight' => 1, 'needs' => '',
            'text' => 'Cette fois, reviens sur le dernier sujet de votre conversation, avec une idée ou une question nouvelle.'],
    ];
}

/**
 * Un souvenir pour le réveil : sur l'utilisateur ($subject 'user') ou sur votre histoire
 * ('story'). Parmi les 8 plus récents, au hasard, en écartant ceux que les 3 derniers
 * réveils ont déjà évoqués.
 */
function followup_fact(int $cid, int $pid, string $subject): ?array
{
    $stmt = db()->prepare("SELECT * FROM user_memories WHERE subject = ? AND confidence <> 'hypothese'
        AND (persona_id = ? OR (persona_id IS NULL AND subject = 'user')) ORDER BY updated_at DESC, id DESC LIMIT 8");
    $stmt->execute([$subject, $pid]);
    $facts = $stmt->fetchAll();
    $stmt = db()->prepare("SELECT content FROM messages WHERE conversation_id = ? AND spontaneous = 1 ORDER BY id DESC LIMIT 3");
    $stmt->execute([$cid]);
    $recent = array_map(static fn ($c): array => text_words((string) $c, 4), $stmt->fetchAll(PDO::FETCH_COLUMN));
    $facts = array_values(array_filter($facts, static function (array $f) use ($recent): bool {
        foreach ($recent as $words) {
            if (duo_overlap(text_words((string) $f['content'], 4), $words) >= 0.3) {
                return false;
            }
        }
        return true;
    }));
    return $facts ? $facts[random_int(0, count($facts) - 1)] : null;
}

/**
 * Type du prochain réveil et sa consigne.
 * Réglage caché chat_followup_force_kind : impose un type (banc de tests).
 * @return array{kind:string, text:string, topic:bool}
 */
function followup_pick(array $conv, int $pid): array
{
    $kinds = followup_kinds();
    $cid = (int) $conv['id'];
    $recent = array_slice(array_filter(explode(',', (string) ($conv['followup_kinds'] ?? ''))), -FOLLOWUP_MEMORY);
    $material = ['user' => followup_fact($cid, $pid, 'user'), 'story' => followup_fact($cid, $pid, 'story')];

    $forced = setting('chat_followup_force_kind', '');
    $pool = [];
    foreach ($kinds as $key => $k) {
        if (($k['needs'] === '' || $material[$k['needs']]) && !in_array($key, $recent, true)) {
            $pool[$key] = $k['weight'];
        }
    }
    if (isset($kinds[$forced])) {
        $kind = $forced;
    } elseif (!$pool) {
        $kind = 'anecdote';
    } else {
        $roll = random_int(1, array_sum($pool));
        foreach ($pool as $kind => $weight) {
            if (($roll -= $weight) <= 0) {
                break;
            }
        }
    }

    $fact = $kinds[$kind]['needs'] !== '' ? $material[$kinds[$kind]['needs']] : null;
    $text = $kinds[$kind]['text'];
    // anecdote ou imprévu : un événement de sa journée (src/life.php) pas encore raconté
    $lifeEvent = in_array($kind, ['anecdote', 'imprevu'], true) ? life_untold($pid, chat_scene_now($conv, chat_now())) : null;
    if ($lifeEvent) {
        $story = !empty($lifeEvent['story_id']) ? story_get($pid, (int) $lifeEvent['story_id']) : null;
        $text = "Cette fois, raconte ce qui t'est arrivé aujourd'hui vers " . life_hour_label((string) $lifeEvent['at'])
            . ' : « ' . trim((string) $lifeEvent['content']) . ' ». '
            . ($story ? 'C\'est un nouvel épisode de ton histoire « ' . trim((string) $story['title']) . ' » : donne des nouvelles '
                . 'comme à quelqu\'un qui suit l\'affaire, et dis où ça en est. ' : '')
            . 'Avec tes mots, un détail concret et ce que ça t\'a fait, '
            . 'sans recopier la phrase.';
    }
    if ($fact) {
        $text = str_replace(['{fact}', '{date}'], [trim((string) $fact['content']), chat_llm_date((string) $fact['updated_at'])], $text);
    } elseif ($kinds[$kind]['needs'] !== '') {
        $kind = 'anecdote'; // type imposé sans souvenir disponible
        $text = $kinds['anecdote']['text'];
    }
    if ($kind !== 'rebond') {
        $text .= ' Ne reprends pas le dernier sujet de la conversation.';
    }
    return ['kind' => $kind, 'text' => $text, 'topic' => $kind === 'rebond', 'life_id' => (int) ($lifeEvent['id'] ?? 0)];
}

/**
 * Messages spontanés restés sans réponse avant la dernière prise de parole de l'utilisateur
 * (ou à la fin du fil s'il n'a pas encore répondu). Les messages de l'utilisateur en fin de
 * fil (celui qu'on traite) sont ignorés, comme le message écrit à la demande du maître du jeu
 * ($skipId : en pleine conversation, ce n'est pas une relance après un silence).
 */
function followup_unanswered(array $history, int $skipId = 0): int
{
    $i = count($history) - 1;
    while ($i >= 0 && ($history[$i]['role'] ?? '') === 'user') {
        $i--;
    }
    $n = 0;
    for (; $i >= 0 && ($history[$i]['role'] ?? '') !== 'user'; $i--) {
        if (($history[$i]['role'] ?? '') === 'assistant' && !empty($history[$i]['spontaneous'])
            && (int) ($history[$i]['id'] ?? 0) !== $skipId) {
            $n++;
        }
    }
    return $n;
}

/** Consigne quand les messages spontanés précédents sont restés sans réponse ('' sinon). */
function followup_unanswered_text(int $unanswered): string
{
    if ($unanswered < 1) {
        return '';
    }
    return "\n\nTon dernier message spontané est resté sans réponse" . ($unanswered > 1 ? " (et celui d'avant aussi)" : '')
        . " : l'utilisateur est sans doute occupé, c'est normal. Ce message-ci est plus léger que le précédent : "
        . "court, sans question, sans attente de réponse, quelque chose qu'on peut lire et laisser sans répondre "
        . "(un détail, une image, une pensée qui passe). Ne fais aucune allusion à son silence, ne demande pas s'il a "
        . "vu ton message, ne relance pas le sujet précédent, aucun reproche ni inquiétude.";
}

/** À son retour après des messages spontanés sans réponse : reprendre sans relever le silence ('' sinon). */
function followup_return_context(array $history, int $skipId = 0): string
{
    if (followup_unanswered($history, $skipId) < 1 || ($history[count($history) - 1]['role'] ?? '') !== 'user') {
        return '';
    }
    return "L'utilisateur revient après ne pas avoir répondu à ton ou tes derniers messages spontanés : c'est normal, "
        . "il avait sa vie. Réponds à ce qu'il dit maintenant, naturellement et chaleureusement, sans relever ni "
        . "reprocher son silence, sans lui demander pourquoi il n'a pas répondu ni s'il a vu tes messages, et sans "
        . "revenir de toi-même sur ce que tu disais dans ces messages.";
}

/** Écart minimal avant la relance suivante : doublé à chaque relance restée sans réponse (12 h, 24 h, 48 h…). */
function followup_min_gap_hours(int $minGap, int $unanswered): int
{
    return $minGap * (2 ** max(0, min(4, $unanswered)));
}

/** Retient le type utilisé (les FOLLOWUP_MEMORY derniers). */
function followup_remember(int $cid, string $previous, string $kind): void
{
    $kinds = array_slice([...array_filter(explode(',', $previous)), $kind], -FOLLOWUP_MEMORY);
    db()->prepare('UPDATE conversations SET followup_kinds = ? WHERE id = ?')->execute([implode(',', $kinds), $cid]);
}

/**
 * Modèle des messages spontanés, sans rien décharger ni charger : celui déjà en mémoire dans
 * LM Studio s'il y en a un, sinon le modèle de base des Réglages. Le modèle propre au persona
 * ou à la conversation est ignoré : sinon chaque relance ferait décharger puis recharger.
 * null si aucun modèle n'est configuré.
 */
function followup_model_config(array $status): ?array
{
    $cfg = chat_llm_config();
    if (!empty($status['loaded'])) {
        $cfg['model'] = (string) ($status['loaded'][0]['key'] ?: $status['loaded'][0]['id']);
    }
    return (string) $cfg['model'] !== '' ? $cfg : null;
}

/**
 * Génère et enregistre un message spontané. $pick : type imposé (sinon tiré par followup_pick).
 * Le message n'est enregistré que si la conversation n'a pas bougé pendant la génération.
 * @return array{status:string, kind:string, text:string, error:string}
 *         status : sent, dry (simulation), skip (conversation changée), asleep (dort d'après
 *         son planning) ou error
 */
function followup_send(array $conv, array $persona, array $history, int $gap, array $cfg, ?array $pick = null, bool $dry = false): array
{
    $cid  = (int) $conv['id'];
    $last = end($history);
    $stmt = db()->prepare('SELECT * FROM prompts WHERE persona_id = ?');
    $stmt->execute([(int) $persona['id']]);
    $prompts = $stmt->fetchAll();

    // emploi du temps (src/planning.php) : pas de message spontané pendant son sommeil
    $now = chat_now();
    $scene = chat_scene_now($conv, $now);
    $planState = planning_now(planning_body($prompts), (int) $persona['id'], $scene);
    // relance du maître du jeu (kind « gm ») : la conversation est en cours, le persona est éveillé
    if ($planState !== null && $planState['sleeping'] && $pick['kind'] !== 'gm') {
        return ['status' => 'asleep', 'kind' => (string) ($pick['kind'] ?? ''), 'text' => '', 'error' => ''];
    }
    $planning = planning_context($prompts, (int) $persona['id'], $scene);
    $life = life_context((int) $persona['id'], $scene);

    $conv = chat_with_persona($conv, $persona);
    // genre de message imposé (nouvelles, anecdote, souvenir, proposition…), différent des
    // derniers réveils : sans lui, le modèle prolonge le dernier sujet
    $dueTopic = $pick === null ? chat_topic_due($conv, $now) : null;
    $pick ??= $dueTopic === null ? followup_pick($conv, (int) $persona['id']) : [
        'kind' => 'sujet',
        'text' => chat_topic_context($dueTopic),
        'topic' => true,
    ];
    $out = ['status' => 'error', 'kind' => $pick['kind'], 'text' => '', 'error' => ''];
    $factsOn = (int) $conv['memory_enabled'] === 1 && (int) $conv['facts_enabled'] === 1;
    // souvenirs liés au dernier message seulement pour un rebond ; sinon les plus récents
    $factsQuery = $pick['topic'] && $last ? chat_history_text($last) : '';
    $facts = $factsOn ? array_merge(
        facts_relevant((int) $persona['id'], $factsQuery),
        facts_relevant((int) $persona['id'], $factsQuery, 3, 'story')
    ) : [];
    $feelings = feel_context($cid, $persona);

    $system = chat_system_prompt($persona, $prompts, $conv, $facts)
        . "\n\n" . chat_time_context($conv, $history, true, $pick['topic'], $now)
        . ($planning !== '' ? "\n\n" . $planning : '')
        . ($life !== '' ? "\n\n" . $life : '')
        . ($feelings !== '' ? "\n\n" . $feelings : '')
        . "\n\n" . str_replace(
            ['{persona}', '{gap}'],
            [(string) $persona['name'], chat_gap_duration($gap)],
            engine_prompt('followup')
        )
        . "\n\n" . $pick['text']
        // relance du maître du jeu : conversation en cours, pas une relance après un silence
        . ($pick['kind'] !== 'gm' ? followup_unanswered_text(followup_unanswered($history, (int) ($conv['gm_relaunched_id'] ?? 0))) : '')
        . followup_no_repeat($cid);

    $messages = [['role' => 'system', 'content' => $system]];
    $lastUserMessage = '';
    foreach ($history as $m) {
        $content = trim(chat_history_text($m) . ($m['image'] !== '' ? ' [photo jointe]' : ''));
        $messages[] = ['role' => (string) $m['role'], 'content' => $content];
        if ($m['role'] === 'user') {
            $lastUserMessage = $content;
        }
    }
    $messages[] = ['role' => 'user', 'content' => '[le téléphone vibre : écris ton message spontané maintenant]'];

    try {
        llm_log_context(['cid' => $cid]);
        $res = llm_request($messages, $cfg, [
            'purpose'          => 'followup',
            'temperature'      => max(0.7, (float) ($conv['temperature'] ?? 0.85)),
            'max_tokens'       => ['attention' => 120, 'gm' => 320][$pick['kind']] ?? 200,
            'timeout'          => 120,
            'reasoning_effort' => setting('chat_reasoning_effort', 'none'),
        ]);
    } catch (Throwable $e) {
        $out['error'] = 'échec génération (' . $e->getMessage() . ')';
        return $out;
    }

    $text = trim(chat_strip_context((string) $res['content']));
    if ($text === '') {
        $out['error'] = 'réponse vide';
        return $out;
    }
    // formule d'affection sans contenu, ou redite d'un message spontané récent : une réécriture
    if (followup_is_hollow($text, followup_recent($cid, 5))) {
        try {
            $retry = llm_request([...$messages,
                ['role' => 'assistant', 'content' => $text],
                ['role' => 'user', 'content' => '[Ce brouillon est trop vague ou répète un message précédent. '
                    . 'Réécris-le autrement : un fait précis (ce qui t\'arrive, ce que tu vois, ce que tu sais de lui ou d\'elle) '
                    . 'et pourquoi tu as envie de le lui dire, sans « je pense à toi », « tu me manques » ni « coucou ».]'],
            ], $cfg, [
                'purpose'          => 'followup',
                'temperature'      => min(1.2, max(0.7, (float) ($conv['temperature'] ?? 0.85)) + 0.15),
                'max_tokens'       => ['attention' => 120, 'gm' => 320][$pick['kind']] ?? 200,
                'timeout'          => 120,
                'reasoning_effort' => setting('chat_reasoning_effort', 'none'),
            ]);
            $better = trim(chat_strip_context((string) $retry['content']));
            if ($better !== '') {
                [$text, $res] = [$better, $retry];
            }
        } catch (Throwable) {
            // le premier jet reste utilisable
        }
    }
    $cap = $pick['kind'] === 'gm' ? 900 : 480; // relance du maître du jeu : peut finir un message coupé
    if (mb_strlen($text) > $cap) {
        $text = mb_substr($text, 0, $cap) . '…';
    }
    $out['text'] = $text;
    if ($dry) {
        $out['status'] = 'dry';
        return $out;
    }

    $chatLock = chat_try_lock($cid);
    if ($chatLock === false) {
        $out['status'] = 'skip';
        return $out;
    }
    try {
        // Les échanges récents ou le réglage peuvent avoir changé pendant la génération.
        // la relance du maître du jeu dépend de ses propres réglages, pas de ceux des messages spontanés
        $stmt = db()->prepare($pick['kind'] === 'gm'
            ? 'SELECT klipy_formats FROM conversations WHERE id = ? AND gm_enabled = 1 AND gm_trigger = 1'
            : "SELECT klipy_formats FROM conversations WHERE id = ? AND auto_followup = 1
                                AND NOT EXISTS (SELECT 1 FROM settings WHERE key = 'chat_followup_enabled' AND value <> '1')");
        $stmt->execute([$cid]);
        $formats = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($formats === false || fetch_messages($cid, CHAT_MIN_RECENT, 0, true) !== $history) {
            $out['status'] = 'skip';
            return $out;
        }
        $conv['klipy_formats'] = (int) $formats;
        $klipyUrl = in_array($pick['kind'], ['attention', 'gm'], true) ? ''
            : chat_spontaneous_klipy($cid, $persona, $conv, $lastUserMessage, $text, modelConfig: $cfg);
        $sent = db_tx(static function (PDO $pdo) use ($cid, $text, $res, $klipyUrl, $pick, $conv, $dueTopic, $now): bool {
            if ($dueTopic !== null) {
                $check = $pdo->prepare('SELECT id, memory_enabled, facts_enabled FROM conversations WHERE id = ?');
                $check->execute([$cid]);
                $current = $check->fetch();
                if (!$current || chat_topic_due($current, $now) !== $dueTopic || !chat_topic_close($pdo, $cid, (int) $dueTopic['id'])) {
                    return false;
                }
            }
            $pdo->prepare('INSERT INTO messages (conversation_id, role, content, model, klipy_url, spontaneous) VALUES (?, "assistant", ?, ?, ?, 1)')
                ->execute([$cid, $text, (string) ($res['model'] ?? ''), $klipyUrl]);
            if (!empty($pick['life_id'])) {
                life_mark_told($pdo, (int) $pick['life_id']);
            }
            if (in_array($pick['kind'], ['attention', 'gm'], true)) {
                // une petite attention ne repousse pas la relance habituelle après un long silence
                $pdo->prepare('UPDATE conversations SET unread = 1, updated_at = datetime("now") WHERE id = ?')->execute([$cid]);
            } else {
                $pdo->prepare('UPDATE conversations SET last_followup_at = datetime("now"), unread = 1, updated_at = datetime("now") WHERE id = ?')
                    ->execute([$cid]);
                followup_remember($cid, (string) ($conv['followup_kinds'] ?? ''), $pick['kind']);
            }
            return true;
        });
        $out['status'] = $sent ? 'sent' : 'skip';
    } catch (Throwable $e) {
        $out['error'] = 'écriture impossible (' . $e->getMessage() . ')';
    } finally {
        fclose($chatLock);
    }
    return $out;
}

/** Derniers messages spontanés de la conversation, du plus récent au plus ancien. */
function followup_recent(int $cid, int $limit = 3): array
{
    $stmt = db()->prepare("SELECT content FROM messages WHERE conversation_id = ? AND role = 'assistant' AND spontaneous = 1
                           ORDER BY id DESC LIMIT " . max(1, $limit));
    $stmt->execute([$cid]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $content) {
        $content = trim(preg_replace('/\s+/u', ' ', (string) $content) ?? '');
        if ($content !== '') {
            $out[] = $content;
        }
    }
    return $out;
}

/** Trois premiers mots d'un message, en minuscules ('' s'il est trop court). */
function followup_opening(string $text): string
{
    $words = array_slice(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 3);
    return count($words) >= 2 ? implode(' ', $words) : '';
}

/**
 * Message spontané à réécrire : une formule d'affection presque sans autre contenu
 * (« Je pense à toi 😊 »), ou la redite d'un message spontané récent (mêmes mots,
 * même début).
 */
function followup_is_hollow(string $text, array $previous): bool
{
    if (preg_match(FOLLOWUP_HOLLOW_RX, $text)
        && count(text_words((string) preg_replace(FOLLOWUP_HOLLOW_RX, ' ', $text), 4)) < 5) {
        return true;
    }
    $words = text_words($text, 4);
    $opening = followup_opening($text);
    foreach ($previous as $p) {
        if (duo_overlap($words, text_words((string) $p, 4)) >= 0.5 || ($opening !== '' && $opening === followup_opening((string) $p))) {
            return true;
        }
    }
    return false;
}

/**
 * Rappel des dernières relances de la conversation, pour que la suivante ne les répète pas
 * (ni leur sujet ni leur début) ; '' s'il n'y en a pas encore.
 */
function followup_no_repeat(int $cid): string
{
    $recent = followup_recent($cid, 5);
    if (!$recent) {
        return '';
    }
    $previous = array_map(static fn (string $c): string => '- « ' . mb_substr($c, 0, 200) . ' »', array_slice($recent, 0, 3));
    $openings = array_values(array_unique(array_filter(array_map('followup_opening', $recent))));
    return "\n\nTes derniers messages spontanés dans cette conversation, du plus récent au plus ancien :\n"
        . implode("\n", $previous)
        . "\nN'en reprends ni le sujet ni les formulations. Parle d'autre chose, ou raconte une suite nouvelle "
        . "de ce qui s'y passait."
        . ($openings ? ' Ne commence pas ton message par : ' . implode(', ', array_map(static fn (string $o): string => '« ' . $o . ' »', $openings)) . '.' : '');
}

/*
 * Petite attention : quelques minutes après une réponse du persona, il arrive qu'il renvoie
 * de lui-même un petit mot, comme une pensée après coup. Probabilité réglable (Réglages ›
 * Chat › Messages spontanés, chat_attention_chance en %). Le tirage a lieu après la réponse ;
 * la tâche planifiée (bin/followup.php, toutes les 5 min) envoie le mot une fois l'heure
 * prévue passée, soit 3 à 8 min après la réponse. Annulée si l'utilisateur a écrit entre-temps.
 */

const ATTENTION_DELAY = 180; // secondes minimum entre la réponse et la petite attention

/**
 * Consigne du type « attention » : une petite attention après coup, sous une forme tirée au
 * hasard pour qu'elle ne soit pas toujours le même mot doux.
 */
function attention_pick(): array
{
    $flavors = [
        'un détail précis de votre échange qui t\'est revenu et te fait encore sourire (cite-le avec tes mots)',
        'une petite taquinerie sur quelque chose qu\'il ou elle a dit',
        'un « au fait » : une précision ou une info utile que tu as oubliée de donner tout à l\'heure',
        'ta réaction après coup à ce qu\'il ou elle t\'a raconté, comme si tu venais d\'y repenser en faisant autre chose',
        'ce que tu fais là, maintenant, juste après votre échange (un détail concret de ton quotidien)',
    ];
    return [
        'kind'  => 'attention',
        'text'  => 'Cette fois, juste une petite attention, quelques minutes après votre échange : une seule phrase courte, '
            . 'sous cette forme : ' . $flavors[random_int(0, count($flavors) - 1)] . '. '
            . 'Pas de « je pense à toi » ni de mot doux sans contenu. Ne pose pas de nouvelle question et ne relance pas la discussion.',
        'topic' => false,
    ];
}

/** Après une réponse du persona : tire au sort une petite attention et la programme. */
function attention_maybe(int $cid): bool
{
    $chance = max(0, min(100, (int) setting('chat_attention_chance', '20')));
    if ($chance === 0 || setting('chat_followup_enabled', '1') !== '1' || random_int(1, 100) > $chance) {
        return false;
    }
    $stmt = db()->prepare("UPDATE conversations SET attention_due = datetime('now', ?), attention_msg = ?
                           WHERE id = ? AND auto_followup = 1");
    $stmt->execute(['+' . ATTENTION_DELAY . ' seconds', attention_last_id($cid), $cid]);
    return $stmt->rowCount() > 0;
}

/**
 * Petites attentions arrivées à échéance (appelé par la tâche planifiée). Chacune n'est
 * tentée qu'une fois : sans les conditions réunies, elle est abandonnée.
 * @return array<int,string> résultat par conversation (voir attention_run)
 */
function attention_due_run(bool $dry = false): array
{
    $rows = db()->query("SELECT id, attention_msg FROM conversations
                         WHERE attention_due <> '' AND attention_due <= datetime('now') ORDER BY attention_due")->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $cid = (int) $row['id'];
        if ($dry) {
            $out[$cid] = 'due';
            continue;
        }
        // on réserve d'abord : deux passages simultanés n'envoient qu'un mot
        $stmt = db()->prepare("UPDATE conversations SET attention_due = '' WHERE id = ? AND attention_due <> ''");
        $stmt->execute([$cid]);
        if ($stmt->rowCount() === 0) {
            continue;
        }
        $out[$cid] = attention_run($cid, (int) $row['attention_msg']);
    }
    return $out;
}
/**
 * Envoie la petite attention si la conversation n'a pas bougé depuis $lastId (le dernier
 * message au moment du tirage) : ce doit toujours être la réponse du persona, pas un message
 * spontané, et l'heure doit être dans la plage des relances.
 * @return string résultat (sent, moved, off, off_hours, llm_down, ou une erreur)
 */
function attention_run(int $cid, int $lastId): string
{
    $stmt = db()->prepare('SELECT * FROM conversations WHERE id = ? AND auto_followup = 1');
    $stmt->execute([$cid]);
    $conv = $stmt->fetch();
    if (!$conv || setting('chat_followup_enabled', '1') !== '1') {
        return 'off';
    }
    $history = fetch_messages($cid, CHAT_MIN_RECENT, 0, true);
    $last = end($history);
    if (!$last || (int) $last['id'] !== $lastId || $last['role'] !== 'assistant' || (int) $last['spontaneous'] === 1) {
        return 'moved';
    }
    $now  = chat_now();
    $hour = (int) $now->format('G');
    if ($hour < (int) setting('chat_followup_from', '8') || $hour >= (int) setting('chat_followup_to', '23')) {
        return 'off_hours';
    }
    $st = lms_status();
    $cfg = $st['reachable'] ? followup_model_config($st) : null;
    if ($cfg === null) {
        return 'llm_down';
    }
    $stmt = db()->prepare('SELECT * FROM personas WHERE id = ?');
    $stmt->execute([(int) $conv['persona_id']]);
    $persona = $stmt->fetch();
    if (!$persona) {
        return 'off';
    }
    $gap = max(60, $now->getTimestamp() - (strtotime((string) $last['created_at'] . ' UTC') ?: 0));
    $r = followup_send($conv, $persona, $history, $gap, $cfg, attention_pick());
    return $r['status'] === 'sent' ? 'sent' : ($r['error'] ?: $r['status']);
}

/** Dernier message (utilisateur ou persona) de la conversation, 0 s'il n'y en a pas. */
function attention_last_id(int $cid): int
{
    $stmt = db()->prepare("SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ? AND role IN ('user', 'assistant')");
    $stmt->execute([$cid]);
    return (int) $stmt->fetchColumn();
}
