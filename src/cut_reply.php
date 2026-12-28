<?php
declare(strict_types=1);

/*
 * Réponse coupée par la limite de longueur (finish_reason « length ») : la page propose
 * d'augmenter la longueur maximale du persona et de terminer la phrase. La suite est
 * ajoutée à la MÊME bulle (et à sa version gardée), sans nouveau message.
 */

const CUT_MAX_TOKENS = 4096; // plafond du champ « longueur maximale » de la fiche

/** Longueur proposée : ×1,5 arrondi à la centaine, +200 au moins, plafonnée. */
function cut_suggested_tokens(int $current): int
{
    $next = max($current + 200, (int) (ceil($current * 1.5 / 100) * 100));
    return min(CUT_MAX_TOKENS, $next);
}

/** Nouvelle longueur maximale du persona (bornée comme la fiche). */
function cut_set_max_tokens(int $pid, int $tokens): int
{
    $tokens = max(64, min(CUT_MAX_TOKENS, $tokens));
    db()->prepare('UPDATE personas SET max_tokens = ?, updated_at = datetime("now") WHERE id = ?')->execute([$tokens, $pid]);
    return $tokens;
}

/** Recollage : retire de la suite ce qui répète la fin du texte, puis joint avec ou sans espace. */
function cut_join(string $text, string $more): string
{
    $text = rtrim($text);
    $more = trim($more);
    // le modèle recopie parfois les derniers mots avant de continuer
    for ($n = min(80, mb_strlen($text), mb_strlen($more)); $n >= 4; $n--) {
        if (mb_strtolower(mb_substr($text, -$n)) === mb_strtolower(mb_substr($more, 0, $n))) {
            $more = ltrim(mb_substr($more, $n));
            break;
        }
    }
    if ($more === '') {
        return $text;
    }
    $glue = preg_match('/^[,.;:!?…)»\]]/u', $more) || preg_match('/[\'’(«\-\[]$/u', $text) ? '' : ' ';
    return $text . $glue . $more;
}

/**
 * Termine la dernière réponse du persona, coupée au milieu d'une phrase.
 * @return array{ok:bool, error:string, message:?array, finish_reason:string}
 */
function cut_complete(int $cid, int $mid): array
{
    $fail = static fn (string $error): array => ['ok' => false, 'error' => $error, 'message' => null, 'finish_reason' => ''];
    $stmt = db()->prepare("SELECT * FROM messages WHERE id = ? AND conversation_id = ? AND role = 'assistant'");
    $stmt->execute([$mid, $cid]);
    $msg = $stmt->fetch();
    if (!$msg || trim((string) $msg['content']) === '') {
        return $fail(t('error.message.not_found'));
    }
    // seulement la dernière réponse : la suite du fil ne doit pas déjà y avoir répondu
    $after = db()->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND id > ? AND role IN ('user', 'assistant')");
    $after->execute([$cid, $mid]);
    if ((int) $after->fetchColumn() > 0) {
        return $fail(t('flash.cut.not_last'));
    }
    $conv = chat_conv_effective($cid);
    $stmt = db()->prepare('SELECT * FROM personas WHERE id = ?');
    $stmt->execute([(int) $conv['persona_id']]);
    $persona = $stmt->fetch();
    $stmt = db()->prepare('SELECT * FROM prompts WHERE persona_id = ?');
    $stmt->execute([(int) $conv['persona_id']]);
    $prompts = $stmt->fetchAll();
    $conv = chat_with_persona($conv, $persona);

    $history = array_values(array_filter(fetch_messages($cid, CHAT_MIN_RECENT, 0, true),
        static fn (array $m): bool => (int) $m['id'] <= $mid && in_array($m['role'], ['user', 'assistant'], true)));
    $messages = [['role' => 'system', 'content' => chat_system_prompt($persona, $prompts, $conv)]];
    foreach ($history as $m) {
        $messages[] = ['role' => (string) $m['role'], 'content' => trim(chat_history_text($m))];
    }
    $tail = mb_substr(rtrim((string) $msg['content']), -90);
    $messages[] = ['role' => 'user', 'content' => '[Consigne : ta réponse précédente a été coupée au milieu d\'une phrase, '
        . 'juste après « …' . $tail . ' ». Écris uniquement la suite, en reprenant exactement là où elle s\'arrête, sans répéter '
        . 'ce qui précède, et termine-la naturellement. Aucun commentaire, aucune consigne recopiée.]'];
    $cfg = chat_llm_config_for($conv);
    llm_log_context(['cid' => $cid]);
    try {
        $res = llm_request($messages, $cfg, ['purpose' => 'chat', 'temperature' => (float) $conv['temperature'],
            'max_tokens' => max(200, (int) $conv['max_tokens']), 'timeout' => 180,
            'reasoning_effort' => setting('chat_reasoning_effort', 'none')]);
    } catch (Throwable $e) {
        return $fail(t('flash.cut.failed', ['error' => mb_substr($e->getMessage(), 0, 160)]));
    }
    $more = trim((string) preg_replace('/^\s*\[[^\]]*\]\s*/u', '', chat_strip_context((string) $res['content'])));
    if ($more === '') {
        return $fail(t('flash.cut.empty'));
    }
    $content = cut_join((string) $msg['content'], $more);
    db_tx(static function (PDO $pdo) use ($msg, $content): void {
        $pdo->prepare('UPDATE messages SET content = ? WHERE id = ?')->execute([$content, (int) $msg['id']]);
        if ((int) ($msg['version_id'] ?? 0) > 0) {
            $pdo->prepare('UPDATE reply_versions SET content = ? WHERE id = ?')->execute([$content, (int) $msg['version_id']]);
        }
    });
    $msg['content'] = $content;
    return ['ok' => true, 'error' => '', 'message' => $msg, 'finish_reason' => (string) ($res['finish_reason'] ?? '')];
}
