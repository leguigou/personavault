<?php
declare(strict_types=1);

/*
 * Discussion : état du serveur de modèles et chargement du modèle.
 * Inclus par src/routes/conversation.php ($cid, $action, $conv, $persona, $personaPrompts).
 */

/* --- état du serveur / du modèle chargé (AJAX) --- */
if ($action === 'status' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $st     = lms_status();
    $cfg = chat_llm_config_for($conv);
    $wanted = (string) $cfg['model'];
    $window = max(2048, (int) $conv['context_window']);
    $loadedContext = $cfg['provider'] === 'lmstudio' ? chat_loaded_model_context($wanted, $st['loaded']) : null;
    $ids    = array_column($st['loaded'], 'id');
    $keys   = array_column($st['loaded'], 'key');
    echo json_encode([
        'ok'        => $st['reachable'],
        'reachable' => $st['reachable'],
        'loaded'    => $st['loaded'],
        'total'     => (int) $st['total'],
        'wanted'    => $wanted,
        'url'       => lms_root(),
        'is_loaded' => in_array($wanted, $ids, true) || in_array($wanted, $keys, true),
        'context_limit' => $loadedContext > 0 && $loadedContext < $window
            ? ['loaded' => $loadedContext, 'requested' => $window] : null,
        'vision'    => ($st['types'][$wanted] ?? '') === 'vlm',
        // modèles qui lisent les images : 👁 dans la liste « Modèle de cette conversation »
        'vision_models' => array_keys(array_filter($st['types'], static fn ($t) => $t === 'vlm')),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'reload-context' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close();
    $chatLock = chat_require_write_lock($cid);
    $current = chat_conv_effective($cid);
    $cfg = $current ? chat_llm_config_for($current) : [];
    $model = (string) ($cfg['model'] ?? '');
    if (($cfg['provider'] ?? '') !== 'lmstudio' || $model === '' || $model !== ($_POST['model'] ?? '')) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => t('error.lms.context_model_changed')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $window = max(2048, (int) $current['context_window']);
    $status = lms_status();
    if (!$status['reachable']) {
        echo json_encode(['ok' => false, 'error' => t('error.lms.down')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $matching = array_filter($status['loaded'], static fn (array $instance): bool =>
        $instance['key'] === $model || $instance['id'] === $model);
    $undersized = array_filter($matching, static fn (array $instance): bool =>
        $instance['ctx'] > 0 && $instance['ctx'] < $window);
    foreach ($undersized as $instance) {
        if (!lms_unload($instance['id'])) {
            echo json_encode(['ok' => false, 'error' => t('error.lms.context_unload_failed', ['model' => $model])], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    lms_touch_activity();
    $ok = count($matching) > count($undersized) || lms_load_sync($model, $window);
    echo json_encode(['ok' => $ok, 'error' => $ok ? null : t('error.lms.load_failed')], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- résultat du chargement en cours : réussi, échoué (avec le message de LM Studio) ou pas fini --- */
if ($action === 'load-result' && $method === 'GET') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $r = lms_load_result();
    if (($r['done'] ?? false) && !($r['ok'] ?? false)) {
        $r['hint'] = lms_load_hint((string) $r['error']);
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- chargement manuel du modèle (AJAX) --- */
if ($action === 'load' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json(['kind' => 'auth']);
    session_write_close(); // route longue / AJAX : ne bloque pas les autres requêtes

    $st = lms_status();
    if (!$st['reachable']) {
        echo json_encode([
            'ok'    => false,
            'kind'  => 'down',
            'error' => t('error.lms.down'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // le modèle de la conversation, et lui seul : s'il n'existe pas dans LM Studio, on le dit
    // (avant, un autre modèle était chargé à sa place sans prévenir)
    $model = (string) ($conv['model'] !== '' ? $conv['model'] : chat_llm_config()['model']);
    if ($model === '' || (!empty($st['available']) && !in_array($model, $st['available'], true))) {
        echo json_encode([
            'ok'    => false,
            'kind'  => 'not_found',
            'model' => $model,
            'error' => $model === '' ? t('error.lms.not_downloaded') : t('error.lms.model_missing', ['model' => $model]),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    lms_touch_activity();
    // 1. libérer la mémoire : les autres modèles chargés sont déchargés avant le chargement
    $purge = lms_purge_except($model);

    $ids   = array_column($st['loaded'], 'id');
    $keys  = array_column($st['loaded'], 'key');
    if (in_array($model, $ids, true) || in_array($model, $keys, true)) {
        echo json_encode([
            'ok'      => true,
            'already' => true,
            'model'   => $model,
            'purged'  => $purge['unloaded'],
            'purge_failed' => $purge['failed'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $ctx = max(2048, (int) ($conv['context_window'] ?? 8192));
    $ok  = lms_load_async($model, $ctx);
    echo json_encode([
        'ok'      => $ok,
        'started' => $ok,
        'purged'  => $purge['unloaded'],
        'purge_failed' => $purge['failed'],
        'model'   => $model,
        'ctx'     => $ctx,
        'error'   => $ok ? null : t('error.lms.load_failed'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
