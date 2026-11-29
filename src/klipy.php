<?php
declare(strict_types=1);

/*
 * Mots-clés de recherche par émotion : seuls ces mots partent chez KLIPY (jamais le message).
 * Plusieurs variantes par émotion, pour ne pas retomber sur les mêmes médias ; la première est la
 * référence (mode déterministe des tests : klipy_shuffle = false).
 */
const CHAT_GIF_QUERIES = [
    'celebrate' => ['happy dance', 'celebration', 'yay', 'victory dance', 'party time', 'cheering', 'confetti'],
    'laugh'     => ['laughing reaction', 'lol', 'cracking up', 'laughing hard', 'giggle', 'funny laugh'],
    'surprise'  => ['surprised reaction', 'shocked', 'omg', 'mind blown', 'jaw drop', 'wait what'],
    'comfort'   => ['comforting hug', 'hug', 'virtual hug', 'there there', 'cuddle', 'sending love'],
    'excited'   => ['excited reaction', 'so excited', 'cant wait', 'hyped', 'jumping excited', 'yes yes yes'],
    'facepalm'  => ['funny facepalm', 'facepalm', 'eye roll', 'seriously', 'smh', 'oh no'],
    'wink'      => ['playful wink', 'wink', 'flirty', 'smirk', 'wink wink', 'cheeky'],
    'hello'     => ['friendly wave', 'hello', 'hi there', 'waving hi', 'hey you', 'good morning'],
    'love'      => ['heart eyes', 'love you', 'sending hearts', 'aww cute', 'blowing kiss'],
    'shy'       => ['shy blush', 'blushing', 'embarrassed', 'hiding face', 'shy smile'],
    'thinking'  => ['thinking', 'hmm', 'pondering', 'let me think', 'curious'],
    'approve'   => ['thumbs up', 'nice', 'good job', 'well done', 'nodding yes'],
    'pout'      => ['pouting', 'sulking', 'pout', 'grumpy', 'hmph'],
];

/** Indication donnée au modèle pour chaque émotion (il répond par la clé). */
const CHAT_GIF_MOOD_HINTS = [
    'celebrate' => 'fête, bonne nouvelle', 'laugh' => 'rire', 'surprise' => 'surprise', 'comfort' => 'réconfort, câlin',
    'excited' => 'enthousiasme', 'facepalm' => 'exaspération amusée', 'wink' => 'clin d’œil, taquinerie, flirt',
    'hello' => 'salut', 'love' => 'tendresse, affection', 'shy' => 'gêne, timidité', 'thinking' => 'réflexion, curiosité',
    'approve' => 'approbation, bravo', 'pout' => 'bouderie pour rire',
];

/** Émotions légères tirées au hasard pour une demande vague (« envoie-moi un gif »). */
const CHAT_GIF_LIGHT_MOODS = ['hello', 'celebrate', 'laugh', 'excited', 'wink', 'love', 'approve'];

const KLIPY_FORMATS = ['gif' => 1, 'sticker' => 2, 'clip' => 4];

function klipy_format_labels(): array
{
    return ['gif' => t('chat.klipy_gifs'), 'sticker' => t('chat.klipy_stickers'), 'clip' => t('chat.klipy_clips')];
}

function klipy_format_mask(mixed $formats): int
{
    $mask = 0;
    foreach (KLIPY_FORMATS as $format => $bit) {
        if (is_array($formats) && in_array($format, $formats, true)) {
            $mask |= $bit;
        }
    }
    return $mask;
}

function klipy_media_url(mixed $url): string
{
    return is_string($url) && preg_match('~\Ahttps://static\.klipy\.com/[a-z0-9/_\-.%]+\.(?:gif|webp|png|mp4)\z~i', $url) ? $url : '';
}

/** Variété des médias : désactivée seulement par les tests (résultats prévisibles). */
function klipy_shuffle(): bool
{
    return (bool) config('klipy_shuffle', true);
}

/**
 * Mots-clés à essayer pour une émotion, dans l'ordre. Chaque persona a ses « goûts » : un ordre
 * des variantes qui lui est propre (stable), dont on tire l'une des trois premières au hasard.
 * Deux personas ne puisent donc pas dans les mêmes recherches.
 */
function klipy_queries_for(string $mood, int $personaId, ?callable $rand = null): array
{
    $all = CHAT_GIF_QUERIES[$mood] ?? [];
    if ($all === [] || !klipy_shuffle()) {
        return array_slice($all, 0, 1);
    }
    $rand ??= static fn (int $min, int $max): int => random_int($min, $max);
    // ordre propre au persona : tri par empreinte (persona, émotion, variante)
    usort($all, static fn (string $a, string $b): int => crc32($personaId . '|' . $mood . '|' . $a) <=> crc32($personaId . '|' . $mood . '|' . $b));
    $top = array_slice($all, 0, 3);
    $first = $top[$rand(0, count($top) - 1)];
    return array_values(array_unique(array_merge([$first], $top, $all)));
}

/**
 * Choisit un média parmi les résultats d'une page : jamais un déjà vu dans la conversation ;
 * de préférence un qui n'a servi dans aucune conversation récente ($avoid), au hasard parmi eux.
 * @return array{0:string,1:string} [média inédit partout, média seulement inédit dans la conversation]
 */
function klipy_pick_url(array $urls, array $seen, array $avoid, ?callable $rand = null): array
{
    $urls = array_values(array_unique(array_filter($urls, static fn ($u) => is_string($u) && $u !== '' && !in_array($u, $seen, true))));
    if ($urls === []) {
        return ['', ''];
    }
    if (!klipy_shuffle()) {
        return [$urls[0], $urls[0]];
    }
    $rand ??= static fn (int $min, int $max): int => random_int($min, $max);
    $fresh = array_values(array_filter($urls, static fn (string $u) => !in_array($u, $avoid, true)));
    return [$fresh ? $fresh[$rand(0, count($fresh) - 1)] : '', $urls[$rand(0, count($urls) - 1)]];
}

/** Adresse du média d'un résultat KLIPY, selon le format. */
function klipy_result_url(mixed $result, string $format): string
{
    if (!is_array($result) || ($result['type'] ?? $format) !== $format) {
        return '';
    }
    $file = $result['file'] ?? [];
    $url = match ($format) {
        'clip' => $file['mp4'] ?? '',
        'sticker' => $file['md']['webp']['url'] ?? $file['md']['gif']['url'] ?? $file['md']['png']['url']
            ?? $file['sm']['webp']['url'] ?? $file['sm']['gif']['url'] ?? '',
        default => $file['md']['gif']['url'] ?? $file['sm']['gif']['url'] ?? '',
    };
    return klipy_media_url($url);
}

/** Médias envoyés récemment dans toutes les conversations : à éviter pour varier d'un persona à l'autre. */
function klipy_recent_everywhere(int $limit = 300): array
{
    $stmt = db()->prepare("SELECT klipy_url FROM messages WHERE klipy_url <> '' ORDER BY id DESC LIMIT " . max(1, $limit));
    $stmt->execute();
    return array_values(array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
}

function klipy_search_media(string $format, string $mood, string $key, array $seen, bool $diagnostic = false, int $personaId = 0, ?array $avoid = null): string
{
    if (!isset(CHAT_GIF_QUERIES[$mood])) {
        return '';
    }
    $base = ['per_page' => 8, 'content_filter' => 'high'];
    if ($format !== 'clip') {
        $base['format_filter'] = $format === 'gif' ? 'gif' : 'gif,webp';
    }
    if (!klipy_shuffle()) {
        // mode prévisible (tests) : première variante, page suivante seulement si tout est déjà vu
        $maxPages = $seen ? ($diagnostic ? 3 : 2) : 1;
        for ($page = 1; $page <= $maxPages; $page++) {
            $data = klipy_search_page($format, $key, $base + ['q' => CHAT_GIF_QUERIES[$mood][0], 'page' => $page], $diagnostic);
            $url = klipy_pick_url(array_map(static fn ($r) => klipy_result_url($r, $format), $data['data'] ?? []), $seen, [])[0];
            if ($url !== '') {
                return $url;
            }
            if (empty($data['has_next'])) {
                break;
            }
        }
        return '';
    }
    // variété : une variante choisie selon les goûts du persona, une page au hasard (1 à 3),
    // un résultat au hasard parmi ceux qui n'ont servi nulle part récemment
    $avoid ??= klipy_recent_everywhere();
    $queries = klipy_queries_for($mood, $personaId);
    $tries = [[$queries[0], random_int(1, 3)], [$queries[1] ?? $queries[0], 1]];
    if ($diagnostic) {
        $tries[] = [$queries[2] ?? $queries[0], 2];
    }
    $fallback = '';
    foreach ($tries as [$q, $page]) {
        $data = klipy_search_page($format, $key, $base + ['q' => $q, 'page' => $page], $diagnostic && $page === 1);
        [$fresh, $other] = klipy_pick_url(array_map(static fn ($r) => klipy_result_url($r, $format), $data['data'] ?? []), $seen, $avoid);
        if ($fresh !== '') {
            return $fresh;
        }
        $fallback = $fallback !== '' ? $fallback : $other;
    }
    return $fallback; // rien d'inédit partout : un média au moins inédit dans cette conversation
}

function klipy_search_page(string $format, string $key, array $params, bool $diagnostic): array
{
    $base = (string) config('klipy_api_base', 'https://api.klipy.com/api/v1');
    $ch = curl_init(rtrim($base, '/') . '/' . rawurlencode($key) . '/' . $format . 's/search?' . http_build_query($params));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = $status === 200 && is_string($body) ? json_decode($body, true) : null;
    $results = $data['data']['data'] ?? null;
    if (($data['result'] ?? null) === false || !is_array($results)) {
        if ($diagnostic) {
            throw new RuntimeException(match ($status) {
                400, 401, 403, 404 => t('settings.chat.klipy_test_rejected', ['status' => $status]),
                429 => t('settings.chat.klipy_test_limit'),
                default => t('settings.chat.klipy_test_unavailable'),
            });
        }
        return [];
    }
    return $data['data'];
}

function chat_seen_klipy(int $cid): array
{
    $stmt = db()->prepare("SELECT klipy_url FROM messages WHERE conversation_id = ? AND klipy_url <> ''
        UNION SELECT klipy_url FROM reply_versions WHERE conversation_id = ? AND klipy_url <> ''");
    $stmt->execute([$cid, $cid]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/** Les demandes explicites utilisent des mots-clés prédéfinis, sans transmettre le message à KLIPY. */
function klipy_requested_media(string $message): ?array
{
    if (!preg_match('/(?:^\s*(?:\/|(?:un|a)\s+(?:petit\s+)?)|\b(?:envoi(?:e[sz]?|yer)|montr(?:e[sz]?|er)|trouv(?:e[sz]?|er)|cherch(?:e[sz]?|er)|ajout(?:e[sz]?|er)|affich(?:e[sz]?|er)|partag(?:e[sz]?|er)|donn(?:e[sz]?|er)|send|show|veux|voudrais)\b[^.!?\n]{0,80}?\s)(gif|sticker|clip)\b/iu', $message, $match)) {
        return null;
    }
    $mood = match (true) {
        (bool) preg_match('/clin d[’\x27](?:œ|oe)il|wink|sédu|provocat|sexy|flirt|pomme|apple/iu', $message) => 'wink',
        (bool) preg_match('/f[êe]t|c[ée]l[ée]br|\bdans[ea]|réuss|applaud|celebr/iu', $message) => 'celebrate',
        (bool) preg_match('/rire|dr[oô]le|laugh|funny/iu', $message) => 'laugh',
        (bool) preg_match('/c[âa]lin|réconfort|hug/iu', $message) => 'comfort',
        (bool) preg_match('/surpris|étonn|shock/iu', $message) => 'surprise',
        (bool) preg_match('/amour|\\blove\\b|c(?:œ|oe)ur|bisou|kiss/iu', $message) => 'love',
        (bool) preg_match('/timid|rougi|g[êe]n[ée]|\\bshy\\b|blush/iu', $message) => 'shy',
        (bool) preg_match('/r[ée]fl[ée]chi|hmm|\\bthink/iu', $message) => 'thinking',
        (bool) preg_match('/bravo|bien jou[ée]|pouce|\\bnice\\b|thumbs/iu', $message) => 'approve',
        (bool) preg_match('/boud|vex[ée]|\\bpout|grogn/iu', $message) => 'pout',
        // demande vague : une émotion légère au hasard plutôt que toujours « salut »
        default => klipy_shuffle() ? CHAT_GIF_LIGHT_MOODS[random_int(0, count(CHAT_GIF_LIGHT_MOODS) - 1)] : 'hello',
    };
    return [strtolower($match[1]), $mood];
}

function chat_spontaneous_klipy(int $cid, array $persona, array $conv, string $message, string $reply, ?array $request = null, ?array $modelConfig = null): string
{
    $mask = (int) $conv['klipy_formats'];
    if ($mask === -1) {
        $mask = (int) $persona['klipy_formats'];
    }
    $formats = array_filter(KLIPY_FORMATS, static fn (int $bit): bool => ($bit & $mask) !== 0);
    if ($request !== null && !isset($formats[$request[0]])) {
        throw new RuntimeException(t('chat.klipy_format_disabled'));
    }
    $key = setting('klipy_api_key');
    if ($request !== null) {
        if ($key === '') {
            throw new RuntimeException(t('settings.chat.klipy_test_missing'));
        }
        $url = klipy_search_media($request[0], $request[1], $key, chat_seen_klipy($cid), true, (int) ($persona['id'] ?? 0));
        if ($url === '') {
            throw new RuntimeException(t('chat.klipy_no_media'));
        }
        return $url;
    }
    if (!$formats || $key === '') {
        return '';
    }
    $stmt = db()->prepare("SELECT klipy_url FROM messages WHERE conversation_id = ? AND role = 'assistant'
        AND reaction_reply = 0 ORDER BY id DESC LIMIT 4");
    $stmt->execute([$cid]);
    $recent = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (array_filter($recent)) {
        return '';
    }
    try {
        $result = llm_request([
            ['role' => 'system', 'content' => 'Choisis un média KLIPY facultatif qui accompagne cette réponse et convient au style du persona. '
                . 'Prends cette initiative même si l’utilisateur ne demande pas de média. '
                . 'Pour un moment drôle, une bonne nouvelle, une surprise ou un échange chaleureux, choisis un média si cette réaction paraît naturelle. '
                . 'Réponds uniquement par none ou par format:émotion. Formats autorisés : ' . implode(', ', array_keys($formats))
                . '. Émotions : ' . implode(', ', array_map(static fn (string $k): string => $k . ' (' . CHAT_GIF_MOOD_HINTS[$k] . ')', array_keys(CHAT_GIF_QUERIES)))
                . '. Varie les émotions d’un message à l’autre quand plusieurs conviennent'
                . '. Réponds none si le média n’apporte rien, notamment pour une demande pratique, un sujet intime ou une situation grave.'],
            ['role' => 'user', 'content' => json_encode([
                'persona' => $persona['name'],
                'style' => mb_substr((string) $conv['directive'], 0, 400),
                'message' => mb_substr($message, 0, 800),
                'réponse' => mb_substr($reply, 0, 800),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)],
        ], $modelConfig ?? chat_llm_config_for($conv), [
            'max_tokens' => 32, 'temperature' => 0, 'timeout' => 8, 'reasoning_effort' => 'none', 'purpose' => 'gif',
        ]);
        if (!preg_match('/\A\s*(?:```(?:text)?\s*)?([a-z]+)\s*:\s*([a-z]+)\s*(?:```\s*)?\z/i', $result['content'], $choice)) {
            return '';
        }
        $format = strtolower($choice[1]);
        $mood = strtolower($choice[2]);
        if (!isset($formats[$format], CHAT_GIF_QUERIES[$mood])) {
            return '';
        }
        return klipy_search_media($format, $mood, $key, chat_seen_klipy($cid), false, (int) ($persona['id'] ?? 0));
    } catch (Throwable) {
        return '';
    }
}
