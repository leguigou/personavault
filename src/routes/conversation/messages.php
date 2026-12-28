<?php
declare(strict_types=1);

/*
 * Discussion : recherche, édition / suppression de messages, affichage (en dernier).
 * Inclus par src/routes/conversation.php ($cid, $action, $conv, $persona, $personaPrompts).
 */

function chat_message_json(array $message, string $personaName): array
{
    $display = chat_message_display_fields($message);
    if ($message['role'] === 'memory') {
        $display['content'] = chat_memory_display_text($display['content']);
        $display += chat_memory_bubble_fields($display['content'], $personaName);
    }
    return $display + [
        'id' => (int) $message['id'],
        'role' => (string) $message['role'],
        'godmode' => !empty($message['godmode']),
        'reply_to' => chat_reply_quote($message),
        'image' => (string) $message['image'],
        'klipy_url' => klipy_media_url($message['klipy_url']),
        'version_id' => (int) $message['version_id'],
        'reaction' => chat_reaction_key($message['reaction'], (string) $message['role']),
        'bubble_reactions' => (object) chat_bubble_reactions($message),
        'reaction_reply' => (bool) $message['reaction_reply'],
        'at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($message['created_at'] . ' UTC')),
    ];
}

/* --- recherche et fenêtre de lecture dans la conversation affichée --- */
if ($action === 'find-messages' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $query = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 160) : '';
    $date = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';
    $day = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, chat_now()->getTimezone()) : false;
    if ($date !== '' && (!$day || $day->format('Y-m-d') !== $date)) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        exit;
    }
    if ($query === '' && !$day) {
        echo json_encode(['ok' => true, 'total' => 0, 'results' => []]);
        exit;
    }

    $sql = "FROM messages WHERE conversation_id = ? AND role IN ('user', 'assistant')";
    $params = [$cid];
    if ($day) {
        $sql .= ' AND created_at >= ? AND created_at < ?';
        $params[] = gmdate('Y-m-d H:i:s', $day->getTimestamp());
        $params[] = gmdate('Y-m-d H:i:s', $day->modify('+1 day')->getTimestamp());
    }
    $pdo = db()->readConnection();
    if ($query !== '') {
        $pdo->sqliteCreateFunction('pv_message_matches', static function (string $content, string $role) use ($query): int {
            return (int) (mb_stripos($role === 'assistant' ? chat_strip_context($content) : $content, $query) !== false);
        }, 2);
        $sql .= ' AND pv_message_matches(content, role) = 1';
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) ' . $sql);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $stmt = $pdo->prepare('SELECT id, role, content, image, klipy_url, created_at ' . $sql . ' ORDER BY id DESC LIMIT 40 OFFSET ' . $offset);
    $stmt->execute($params);
    $results = [];
    foreach ($stmt->fetchAll() as $row) {
        $content = $row['role'] === 'assistant' ? chat_strip_context($row['content']) : $row['content'];
        if ($row['content'] === '') {
            $content = $row['image'] !== '' ? t('chat.msg.photo_sent') : t('chat.klipy_alt');
        }
        $pos = $query === '' ? false : mb_stripos($content, $query);
        $start = $pos === false ? 0 : max(0, $pos - 55);
        $excerpt = ($start > 0 ? '…' : '') . mb_substr($content, $start, 220) . (mb_strlen($content) > $start + 220 ? '…' : '');
        $results[] = [
            'id' => (int) $row['id'], 'role' => $row['role'], 'excerpt' => $excerpt,
            'match_at' => $pos === false ? null : $pos - $start + (int) ($start > 0),
            'match_length' => $pos === false ? 0 : mb_strlen($query),
            'at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($row['created_at'] . ' UTC')),
        ];
    }
    echo json_encode(['ok' => true, 'total' => $total, 'results' => $results], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'message-window' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $id = max(0, (int) ($_GET['id'] ?? 0));
    $stmt = db()->prepare("SELECT * FROM messages WHERE conversation_id = ? AND id = ? AND role IN ('user', 'assistant')");
    $stmt->execute([$cid, $id]);
    $target = $stmt->fetch();
    if (!$target) {
        http_response_code(404);
        echo json_encode(['ok' => false]);
        exit;
    }
    $stmt = db()->prepare("SELECT * FROM messages WHERE conversation_id = ? AND id > ? AND role IN ('user', 'assistant') ORDER BY id LIMIT 14");
    $stmt->execute([$cid, $id]);
    $rows = [...fetch_messages($cid, 14, $id, true), $target, ...$stmt->fetchAll()];
    echo json_encode(['ok' => true, 'messages' => array_map(static fn (array $m): array => chat_message_json($m, (string) $persona['name']), $rows)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- recherche dans toutes les conversations du même persona --- */
if ($action === 'search' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        echo json_encode(['ok' => true, 'results' => []]);
        exit;
    }

    $rows = chat_persona_search((int) $persona['id'], $q, 10);
    $out  = [];
    foreach ($rows as $r) {
        $content = trim((string) $r['content']);
        $pos   = mb_stripos($content, $q);
        if ($pos === false) {
            // recherche par mots : on centre l'extrait sur le premier mot présent
            foreach (text_words($q, 2) as $w) {
                $pos = mb_stripos($content, $w);
                if ($pos !== false) {
                    break;
                }
            }
        }
        $start = $pos !== false ? max(0, $pos - 70) : 0;
        if ($start > 0) {
            // on recale sur un début de mot
            $space = mb_strpos($content, ' ', $start);
            if ($space !== false && $space - $start < 25) {
                $start = $space + 1;
            }
        }
        $excerpt = ($start > 0 ? '…' : '') . mb_substr($content, $start, 220) . (mb_strlen($content) > $start + 220 ? '…' : '');
        $out[] = [
            'id'              => (int) $r['id'],
            'conversation_id' => (int) $r['conversation_id'],
            'title'           => (string) $r['title'],
            'role'            => (string) $r['role'],
            'date'            => fr_date((string) $r['created_at']),
            'excerpt'         => $excerpt,
            'content'         => mb_substr($content, 0, 500),
        ];
    }
    echo json_encode(['ok' => true, 'results' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- ajouter, remplacer ou retirer une réaction à une bulle du personnage --- */
if ($action === 'react' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close();
    $mid = (int) ($_POST['mid'] ?? 0);
    $version = (int) ($_POST['version_id'] ?? 0);
    $bubble = filter_var($_POST['bubble'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $requested = $_POST['reaction'] ?? null;
    $reaction = chat_reaction_key($requested, 'assistant');
    if ($bubble === false || ($reaction === '' && $requested !== '')) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        exit;
    }

    $result = db_tx(static function (PDO $pdo) use ($cid, $mid, $version, $bubble, $reaction): ?array {
        $stmt = $pdo->prepare("SELECT * FROM messages WHERE id = ? AND conversation_id = ? AND role = 'assistant'");
        $stmt->execute([$mid, $cid]);
        $message = $stmt->fetch();
        if (!$message || (int) $message['version_id'] !== $version) {
            return null;
        }
        $bubbles = chat_message_bubbles($message);
        if (!isset($bubbles[$bubble])) {
            return null;
        }
        $reactions = chat_bubble_reactions($message, $bubbles);
        if (($reactions[$bubble] ?? '') !== $reaction) {
            if ($reaction === '') {
                unset($reactions[$bubble]);
            } else {
                $reactions[$bubble] = $reaction;
            }
            $first = $reactions[0] ?? '';
            unset($reactions[0]);
            $extra = chat_encode_reactions($reactions);
            $pdo->prepare('UPDATE messages SET reaction = ?, bubble_reactions = ? WHERE id = ?')
                ->execute([$first, $extra, $mid]);
            if ($version > 0) {
                $pdo->prepare('UPDATE reply_versions SET reaction = ?, bubble_reactions = ? WHERE id = ?')
                    ->execute([$first, $extra, $version]);
            }
        }
        return ['ok' => true, 'bubble' => $bubble, 'reaction' => $reaction, 'reply' => false];
    });
    if ($result === null) {
        http_response_code(409);
        $result = ['ok' => false, 'error' => t('error.chat.reply_changed')];
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- modifier un message --- */
if ($action === 'msg-edit' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close(); // route longue / AJAX : ne bloque pas les autres requêtes
    $chatLock = chat_require_write_lock($cid);
    $mid     = (int) ($_POST['mid'] ?? 0);
    $content = trim((string) ($_POST['content'] ?? ''));
    if ($content === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => t('error.message.empty')]);
        exit;
    }

    $stmt = db()->prepare('SELECT * FROM messages WHERE id = ? AND conversation_id = ?');
    $stmt->execute([$mid, $cid]);
    $msg = $stmt->fetch();
    if (!$msg) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => t('error.message.not_found')]);
        exit;
    }

    if ((string) $msg['role'] !== 'user') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => t('error.message.not_yours')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // modifier SON message invalide la suite : on la supprime et on rejoue la réponse.
    // Tout ou rien : modification, suppression de la suite et curseurs mémoire.
    $images = db_tx(static function (PDO $pdo) use ($cid, $mid, $content): array {
        $pdo->prepare('DELETE FROM conversation_topics WHERE source_message_id = ?')->execute([$mid]);
        $pdo->prepare("UPDATE messages SET content = ?, split_at = 0, split_points = '', reaction = '', bubble_reactions = '', reaction_pending = '' WHERE id = ?")
            ->execute([$content, $mid]);
        // les réponses gardées répondaient à l'ancien texte : elles ne valent plus
        $pdo->prepare('DELETE FROM reply_versions WHERE user_message_id = ?')->execute([$mid]);
        $st = $pdo->prepare("SELECT image FROM messages WHERE conversation_id = ? AND id > ? AND image <> ''");
        $st->execute([$cid, $mid]);
        $images = $st->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare('DELETE FROM messages WHERE conversation_id = ? AND id > ?')->execute([$cid, $mid]);
        chat_invalidate_summary($cid, $mid);
        // Le prochain passage peut relire le message édité.
        $pdo->prepare('UPDATE conversations
                              SET facts_cursor = MIN(facts_cursor, ?)
                            WHERE id = ?')->execute([$mid - 1, $cid]);
        return $images;
    });
    release_media(...array_map('strval', $images));
    $replay = true;

    echo json_encode([
        'ok'           => true,
        'content'      => $content,
        'image'        => (string) ($msg['image'] ?? ''), // la photo jointe reste avec le message
        'split_points' => [],
        'replay'       => $replay,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- passer d'une version de réponse à l'autre (‹ 1/3 ›) --- */
if ($action === 'version' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close();
    $chatLock = chat_require_write_lock($cid);
    $mid = (int) ($_POST['mid'] ?? 0);
    $dir = (int) ($_POST['dir'] ?? 0) < 0 ? -1 : 1;

    $stmt = db()->prepare("SELECT * FROM messages WHERE id = ? AND conversation_id = ? AND role = 'assistant'");
    $stmt->execute([$mid, $cid]);
    $msg  = $stmt->fetch();
    $ids  = $msg ? reply_version_ids(reply_user_message_id($cid, $mid)) : [];
    $pos  = $msg ? array_search((int) $msg['version_id'], $ids, true) : false;
    if ($pos === false) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => t('error.message.not_found')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $pos = max(0, min(count($ids) - 1, $pos + $dir));

    $st = db()->prepare('SELECT * FROM reply_versions WHERE id = ?');
    $st->execute([$ids[$pos]]);
    $v = $st->fetch();
    if ((int) $v['id'] !== (int) $msg['version_id']) {
        db_tx(static function (PDO $pdo) use ($cid, $mid, $v): void {
            $pdo->prepare("DELETE FROM user_memories WHERE subject = 'story' AND source_message_id = ?")->execute([$mid]);
            $pdo->prepare('DELETE FROM conversation_topics WHERE source_message_id = ?')->execute([$mid]);
            $pdo->prepare("UPDATE messages SET content = ?, model = ?, split_at = 0, split_points = ?, version_id = ?, reaction = ?, bubble_reactions = ?, klipy_url = ?, reaction_pending = '' WHERE id = ?")
                ->execute([$v['content'], $v['model'], $v['split_points'], (int) $v['id'], $v['reaction'], $v['bubble_reactions'], $v['klipy_url'], $mid]);
            chat_invalidate_summary($cid, $mid);
            $pdo->prepare('UPDATE conversations SET facts_cursor = MIN(facts_cursor, ?) WHERE id = ?')->execute([$mid - 1, $cid]);
        });
    }

    $reply = ['role' => 'assistant'] + $v;
    echo json_encode(chat_message_display_fields($reply) + [
        'ok'           => true,
        'version_id'   => (int) $v['id'],
        'reaction'     => chat_reaction_key($v['reaction'], 'assistant'),
        'klipy_url'      => klipy_media_url($v['klipy_url']),
        'bubble_reactions' => (object) chat_bubble_reactions($reply),
        'versions'     => ['index' => $pos + 1, 'total' => count($ids)],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- supprimer un message (et la réponse qui le suit si c'est un message utilisateur) --- */
if ($action === 'msg-delete' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close(); // route longue / AJAX : ne bloque pas les autres requêtes
    $chatLock = chat_require_write_lock($cid);

    $mid  = (int) ($_POST['mid'] ?? 0);
    $stmt = db()->prepare('SELECT * FROM messages WHERE id = ? AND conversation_id = ?');
    $stmt->execute([$mid, $cid]);
    $msg = $stmt->fetch();
    if (!$msg) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => t('error.message.not_found')]);
        exit;
    }

    $ids = [$mid];
    if ((string) $msg['role'] === 'user') {
        $stmt = db()->prepare("SELECT id, role FROM messages WHERE conversation_id = ? AND id > ?
                               AND role IN ('user', 'assistant') AND reaction_reply = 0 ORDER BY id ASC LIMIT 1");
        $stmt->execute([$cid, $mid]);
        if (($next = $stmt->fetch()) && $next['role'] === 'assistant') {
            $ids[] = (int) $next['id'];
            // ligne « recherche » entre la question et la réponse
            $web = db()->prepare("SELECT id FROM messages WHERE conversation_id = ? AND role = 'web' AND id > ? AND id < ?");
            $web->execute([$cid, $mid, (int) $next['id']]);
            array_push($ids, ...array_map('intval', $web->fetchAll(PDO::FETCH_COLUMN)));
        }
    }

    $in     = implode(',', array_map('intval', $ids));
    $images = db_tx(static function (PDO $pdo) use ($cid, $ids, $in): array {
        $images = $pdo->query("SELECT image FROM messages WHERE conversation_id = " . (int) $cid
            . " AND id IN (" . $in . ") AND image <> ''")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('DELETE FROM messages WHERE conversation_id = ' . (int) $cid . ' AND id IN (' . $in . ')');

        $min = min($ids);
        chat_invalidate_summary($cid, $min);
        // Le curseur des souvenirs durables ne doit pas pointer sur un message supprimé.
        $pdo->prepare('UPDATE conversations SET facts_cursor = COALESCE((SELECT MAX(id) FROM messages WHERE conversation_id = ? AND id < ?), 0) WHERE id = ? AND facts_cursor >= ?')
            ->execute([$cid, $min, $cid, $min]);
        return $images;
    });
    release_media(...array_map('strval', $images));

    echo json_encode(['ok' => true, 'deleted' => $ids], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- messages plus anciens (pagination) --- */
/* --- réponse coupée par la limite de longueur : augmenter la limite et terminer la phrase (src/cut_reply.php) --- */
if ($action === 'complete-cut' && $method === 'POST') {
    csrf_check_json();
    session_write_close();
    @set_time_limit(240);
    header('Content-Type: application/json; charset=utf-8');
    $tokens = (int) ($_POST['max_tokens'] ?? 0);
    $applied = $tokens > 0 ? cut_set_max_tokens((int) $conv['persona_id'], $tokens) : 0;
    $r = ($_POST['finish'] ?? '1') === '1' ? cut_complete($cid, (int) ($_POST['message_id'] ?? 0)) : ['ok' => true, 'error' => '', 'message' => null, 'finish_reason' => ''];
    echo json_encode([
        'ok'            => $r['ok'],
        'error'         => $r['error'],
        'max_tokens'    => $applied,
        'message'       => $r['message'] ? chat_message_json($r['message'], (string) $persona['name']) : null,
        'finish_reason' => $r['finish_reason'],
        'notice'        => $applied > 0 ? t('flash.cut.raised', ['count' => $applied]) : '',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'messages' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $before = max(0, (int) ($_GET['before'] ?? 0));
    $limit  = min(100, max(10, (int) ($_GET['limit'] ?? 50)));
    $afterGeneration = isset($_GET['generation']);
    $generation = [];
    if ($afterGeneration) {
        header('Cache-Control: no-store');
        $chatLock = chat_try_lock($cid);
        $stmt = db()->prepare('SELECT token, user_id, after_id, cancelled, finished
            FROM chat_generations WHERE conversation_id = ?');
        $stmt->execute([$cid]);
        $turn = $stmt->fetch() ?: null;
        $stmt->closeCursor();
        $generation = ['turn' => $turn];
        if ($chatLock === false) {
            echo json_encode(['ok' => true, 'generating' => true] + $generation);
            exit;
        }
    }
    $rows   = fetch_messages($cid, $limit, $before);
    $oldest = $rows ? (int) $rows[0]['id'] : 0;
    $left   = $oldest > 0
        ? (int) db()->query('SELECT COUNT(*) FROM messages WHERE conversation_id = ' . (int) $cid . ' AND id < ' . $oldest)->fetchColumn()
        : 0;

    echo json_encode([
        'ok'       => true,
        'messages' => array_map(static fn (array $m): array => chat_message_json($m, (string) $persona['name'])
            + ($afterGeneration ? ['versions' => reply_versions_info($cid, $m)] : []), $rows),
        'left'     => $left,
    ] + $generation, JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- premier message et suggestions d'une discussion vide --- */
if ($action === 'opening' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close();
    ignore_user_abort(true);
    $chatLock = chat_require_write_lock($cid);
    $conv = chat_conv_effective($cid);
    if ($conv === null) {
        http_response_code(404);
        echo json_encode(['ok' => false]);
        exit;
    }
    $messages = fetch_messages($cid, 50);
    if ($messages || $conv['opening_questions'] !== '') {
        $questions = chat_opening_questions($conv, $messages, count($messages));
        echo json_encode(['ok' => true, 'messages' => array_map(static fn (array $m): array => chat_message_json($m, (string) $persona['name']), $messages), 'questions' => $questions], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $opening = chat_generate_opening($persona, $personaPrompts, $conv);
    $message = db_tx(static function (PDO $pdo) use ($cid, $opening): ?array {
        if ($opening['content'] === '' && !$opening['questions']) {
            return null;
        }
        $pdo->prepare('UPDATE conversations SET opening_questions = ? WHERE id = ?')
            ->execute([json_encode($opening['questions'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $cid]);
        if ($opening['content'] === '') {
            return null;
        }
        $pdo->prepare('INSERT INTO messages (conversation_id, role, content, model) VALUES (?, "assistant", ?, ?)')
            ->execute([$cid, $opening['content'], $opening['model']]);
        return [
            'id' => (int) $pdo->lastInsertId(),
            'role' => 'assistant',
            'content' => $opening['content'],
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    });
    echo json_encode(['ok' => true, 'message' => $message, 'questions' => $opening['questions']], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- affichage --- */
if ($action === '' && $method === 'GET') {
    if ((int) ($conv['unread'] ?? 0) === 1) {
        db()->prepare('UPDATE conversations SET unread = 0 WHERE id = ?')->execute([$cid]);
        $conv['unread'] = 0;
    }
    $total    = (int) db()->query('SELECT COUNT(*) FROM messages WHERE conversation_id = ' . (int) $cid)->fetchColumn();
    $messages = fetch_messages($cid, 50);
    $targetMessage = max(0, (int) ($_GET['message'] ?? 0));
    if ($targetMessage && $messages && $targetMessage < (int) $messages[0]['id']) {
        $stmt = db()->prepare('SELECT content, role FROM messages WHERE id = ? AND conversation_id = ?');
        $stmt->execute([$targetMessage, $cid]);
        $source = $stmt->fetch();
        if ($source) {
            $sourceExcerpt = $source['role'] === 'assistant' ? chat_strip_context($source['content']) : $source['content'];
        }
    }
    // ‹ 1/3 › : seulement sous la dernière réponse (celle qu'on peut régénérer)
    $replyVersions = null;
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        if ($messages[$i]['role'] === 'assistant' && !$messages[$i]['reaction_reply']) {
            $info = reply_versions_info($cid, $messages[$i]);
            $replyVersions = $info ? ['mid' => (int) $messages[$i]['id']] + $info : null;
            break;
        }
        if ((string) $messages[$i]['role'] === 'user') {
            break;
        }
    }
    $contactView = setting('ui_chat_list', 'threads') === 'contacts';
    $convs = db()->query(
        'SELECT c.id, c.persona_id, c.title, c.pinned, c.unread, p.name AS persona_name, p.avatar AS persona_avatar
             FROM conversations c JOIN personas p ON p.id = c.persona_id ORDER BY ' . ($contactView
            ? 'COALESCE((SELECT m.created_at FROM messages m WHERE m.conversation_id = c.id AND m.role IN ("user", "assistant")
                 ORDER BY m.id DESC LIMIT 1), c.created_at) DESC, c.id DESC'
            : 'c.pinned DESC, c.updated_at DESC LIMIT 30')
    )->fetchAll();
    $sideContacts = $contactView ? array_slice(chat_contacts($convs), 0, 30, true) : [];

    render('chat', [
        'title'     => $conv['title'],
        'conv'      => $conv,
        'convDirective' => $convDirective,
        'persona'   => $persona,
        'memory'    => chat_memory_stats($cid, $conv),
        'messages'  => $messages,
        'replyVersions' => $replyVersions,
        'totalMsgs' => $total,
        'personaMemories' => chat_persona_memories((int) $persona['id'], (string) $persona['name'], 12),
        'olderLeft' => max(0, $total - count($messages)),
        'targetMessage' => $targetMessage,
        'sourceExcerpt' => $sourceExcerpt ?? false,
        'convs'     => $convs,
        'contactView' => $contactView,
        'sideContacts' => $sideContacts,
        'personaPrompts' => $personaPrompts,
        'chatReady' => chat_llm_ready(),
        'chatModel' => chat_llm_config_raw()['model'],
        'models'    => chat_models_ordered(chat_models()),
    ]);
    exit;
}
