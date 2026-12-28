<?php
declare(strict_types=1);

/*
 * Discussion : interrupteurs (mémoire, relances), titre, suppression.
 * Inclus par src/routes/conversation.php ($cid, $action, $conv, $persona, $personaPrompts).
 */

if ($action === 'new' && $method === 'POST') {
    csrf_check();
    $newId = chat_create_conversation($persona, sharedMemory: ($_POST['mode'] ?? '') === 'with-memory');
    if ($newId === 0) {
        flash('error', t('flash.chat.pick_persona'));
    }
    redirect('/chat/' . ($newId ?: $cid));
}

if ($action === 'fork' && $method === 'POST') {
    csrf_check();
    $mid = filter_var($_POST['mid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $newId = $mid === false ? 0 : chat_fork_conversation($cid, $mid);
    if (!$newId) {
        flash('error', t('error.message.not_found'));
    }
    redirect('/chat/' . ($newId ?: $cid));
}

if ($action === 'scene-time' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();

    $reset = ($_POST['op'] ?? '') === 'reset';
    $day = $reset ? '0' : ($_POST['scene_day'] ?? null);
    $time = $reset ? '' : ($_POST['scene_time'] ?? null);
    $scene = chat_scene_override($day, $time);
    $valid = $day === (string) $scene['scene_day'] && $time === $scene['scene_time'];
    if ($valid) {
        db()->prepare('UPDATE conversations SET scene_day = ?, scene_time = ? WHERE id = ?')
            ->execute([$scene['scene_day'], $scene['scene_time'], $cid]);
    }
    $message = $valid ? t('chat.scene.saved') : t('chat.scene.invalid');

    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        if (!$valid) {
            http_response_code(422);
        }
        echo json_encode($valid ? ['ok' => true, 'message' => $message] + $scene : ['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($valid ? 'ok' : 'error', $message);
    redirect('/chat/' . $cid);
}

/* --- modèle de cette conversation seulement (pour tester ; vide = celui du persona) --- */
if ($action === 'model-override' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    $override = mb_substr(trim((string) ($_POST['model'] ?? '')), 0, 200);
    // retour au modèle du persona : on oublie aussi le « dernier modèle utilisé » (le modèle de test)
    db()->prepare($override === ''
        ? "UPDATE conversations SET model_override = '', model = '' WHERE id = ?"
        : 'UPDATE conversations SET model_override = ? WHERE id = ?')
        ->execute($override === '' ? [$cid] : [$override, $cid]);
    $raw = db()->prepare('SELECT * FROM conversations WHERE id = ?');
    $raw->execute([$cid]);
    $eff = chat_with_persona((array) $raw->fetch(), $persona); // depuis la ligne brute
    $effective = (string) ($eff['model'] !== '' ? $eff['model'] : chat_llm_config_raw()['model']);
    // nouveau modèle : les autres sont déchargés et il commence à se charger tout de suite
    $purged = [];
    $loading = false;
    if (setting('lms_single_model', '1') === '1' && $effective !== '') {
        $st = lms_status();
        if ($st['reachable'] && (empty($st['available']) || in_array($effective, $st['available'], true))) {
            $purged = lms_make_room_for($effective, $st);
            $already = in_array($effective, array_merge(array_column($st['loaded'], 'key'), array_column($st['loaded'], 'id')), true);
            if (!$already) {
                $loading = lms_load_async($effective, max(2048, (int) ($eff['context_window'] ?? 8192)));
            }
        }
    }
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok'       => true,
            'model'    => $effective,
            'override' => $override !== '',
            'purged'   => $purged,
            'loading'  => $loading,
            'message'  => $override !== '' ? t('flash.chat.model_override_set', ['model' => $override]) : t('flash.chat.model_override_cleared'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    redirect('/chat/' . $cid);
}

/* --- épingler / désépingler (bouton de la liste des discussions) --- */
if ($action === 'pin' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    $pinned = !empty($_POST['pinned']) ? 1 : 0;
    db()->prepare('UPDATE conversations SET pinned = ? WHERE id = ?')->execute([$pinned, $cid]);
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'pinned' => (bool) $pinned], JSON_UNESCAPED_UNICODE);
        exit;
    }
    redirect('/chat');
}

/* --- thème d'affichage de la conversation ('' = celui des Réglages › Apparence) --- */
if ($action === 'theme' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    $theme = chat_theme_clean($_POST['theme'] ?? '');
    // sans toucher à updated_at : changer l'apparence ne remonte pas la conversation dans la liste
    db()->prepare('UPDATE conversations SET theme = ? WHERE id = ?')->execute([$theme, $cid]);
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'theme' => chat_theme_for(['theme' => $theme]), 'message' => t('flash.chat.toggles_saved')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash('ok', t('flash.chat.toggles_saved'));
    redirect('/chat/' . $cid);
}

/* --- options propres à la conversation (mémoire / relances / épinglage) --- */
if ($action === 'toggles' && $method === 'POST') {
    csrf_check();
    // sans toucher à updated_at : changer un réglage ne remonte pas la conversation dans la liste
    db()->prepare('UPDATE conversations SET memory_enabled = ?, auto_followup = ?, pinned = ?, web_search = ? WHERE id = ?')
        ->execute([
            !empty($_POST['memory_enabled']) ? 1 : 0,
            !empty($_POST['auto_followup']) ? 1 : 0,
            !empty($_POST['pinned']) ? 1 : 0,
            // interrupteur absent du formulaire (ancienne page) : on garde la valeur
            isset($_POST['web_search_present']) ? (!empty($_POST['web_search']) ? 1 : 0) : (int) ($conv['web_search'] ?? 1),
            $cid,
        ]);
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        // interrupteur basculé dans le panneau : enregistré tout de suite, sans recharger
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'message' => t('flash.chat.toggles_saved')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash('ok', t('flash.chat.toggles_saved'));
    redirect('/chat/' . $cid);
}


/* --- maître du jeu de la conversation (src/gm.php) : activé, visible, consigne --- */
if (in_array($action, ['gm', 'gm-directive', 'gm-analyze'], true) && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    if ($action === 'gm-analyze') {
        // serveur sans processus d'arrière-plan : la page demande elle-même le passage
        session_write_close();
        @set_time_limit(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'done' => gm_analyze($cid)]);
        exit;
    }
    if ($action === 'gm') {
        $enabled = !empty($_POST['gm_enabled']) ? 1 : 0;
        // activé maintenant : premier passage après les prochaines réponses, pas sur tout l'historique
        $from = $enabled && (int) ($conv['gm_enabled'] ?? 0) === 0
            ? (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ' . (int) $cid)->fetchColumn()
            : (int) ($conv['gm_analyzed_id'] ?? 0);
        db()->prepare("UPDATE conversations SET gm_enabled = ?, gm_visible = ?, gm_trigger = ?, gm_analyzed_id = ?,
                       gm_note = CASE WHEN ? = 1 THEN gm_note ELSE '' END WHERE id = ?")
            ->execute([$enabled, !empty($_POST['gm_visible']) ? 1 : 0, !empty($_POST['gm_trigger']) ? 1 : 0, $from, $enabled, $cid]);
    } else {
        db()->prepare('UPDATE conversations SET gm_directive = ? WHERE id = ?')
            ->execute([mb_substr(trim((string) ($_POST['gm_directive'] ?? '')), 0, 1000), $cid]);
    }
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'message' => t('flash.chat.gm_saved')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash('ok', t('flash.chat.gm_saved'));
    redirect('/chat/' . $cid);
}

/* --- nettoyage des souvenirs de l'histoire du persona, à la demande (src/memclean.php) --- */
if ($action === 'memclean' && $method === 'POST') {
    csrf_check_json();
    session_write_close();
    @set_time_limit(240);
    header('Content-Type: application/json; charset=utf-8');
    $r = memclean_run((int) $conv['persona_id'], facts_llm_config($cid));
    echo json_encode([
        'ok'      => $r['status'] !== 'error',
        'error'   => $r['status'] === 'error' ? t('flash.memclean.failed', ['error' => mb_substr($r['error'], 0, 160)]) : '',
        'message' => $r['status'] === 'nothing' ? t('flash.memclean.nothing') : t('flash.memclean.done', [
            'deleted' => $r['deleted'] + $r['expired'], 'merged' => $r['merged'], 'temporary' => $r['temporary']]),
        'removed' => $r['removed'],
        'updated' => (object) $r['updated'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- histoires du persona qui avancent sur plusieurs jours (src/stories.php) --- */
if ($action === 'story' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    $pid = (int) $conv['persona_id'];
    $op = (string) ($_POST['op'] ?? '');
    $ok = match ($op) {
        'add'    => story_add($pid, (string) ($_POST['title'] ?? ''), (string) ($_POST['idea'] ?? '')) > 0,
        'close'  => story_close($pid, (int) ($_POST['story_id'] ?? 0), false),
        'delete' => story_close($pid, (int) ($_POST['story_id'] ?? 0), true),
        default  => false,
    };
    $message = !$ok ? t('flash.chat.story_failed') : match ($op) {
        'add'   => t('flash.chat.story_add'),
        'close' => t('flash.chat.story_close'),
        default => t('flash.chat.story_delete'),
    };
    if ($ajax) {
        $stmt = db()->prepare('SELECT * FROM personas WHERE id = ?');
        $stmt->execute([$pid]);
        $persona = $stmt->fetch();
        $token = csrf_token();
        ob_start();
        require PV_ROOT . '/views/story_list.php';
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message, 'error' => $ok ? '' : $message, 'html' => ob_get_clean()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($ok ? 'ok' : 'error', $message);
    redirect('/chat/' . $cid);
}

/* --- consigne propre à cette conversation (s'ajoute à celle du persona) --- */
if ($action === 'directive' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    $ajax ? csrf_check_json() : csrf_check();
    $directive = mb_substr(trim((string) ($_POST['directive'] ?? '')), 0, 2000);
    db()->prepare('UPDATE conversations SET directive = ?, updated_at = datetime("now") WHERE id = ?')->execute([$directive, $cid]);
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'message' => t('flash.chat.directive_saved')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash('ok', t('flash.chat.directive_saved'));
    redirect('/chat/' . $cid);
}

if ($action === 'character' && $method === 'POST') {
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    if ($ajax) {
        csrf_check_json();
    } else {
        csrf_check();
    }
    $changes = [];
    if (array_key_exists('fidelity', $_POST) && !feel_persona_minor($persona)) {
        $fidelity = chat_trait_level($_POST['fidelity']);
        if (isset($_POST['inherit_fidelity']) || $fidelity !== null) {
            $changes['fidelity_override'] = isset($_POST['inherit_fidelity']) ? null : $fidelity;
        }
    }
    if (array_key_exists('remorse', $_POST)) {
        $remorse = chat_trait_level($_POST['remorse']);
        if (isset($_POST['automatic_remorse']) || $remorse !== null) {
            $changes['remorse_override'] = isset($_POST['automatic_remorse']) ? null : $remorse;
        }
    }
    $obedience = chat_trait_level($_POST['coerced_obedience'] ?? null);
    if ($obedience !== null) {
        $changes['coerced_obedience'] = $obedience;
    }
    if ($changes) {
        $assignments = implode(', ', array_map(static fn (string $field): string => $field . ' = ?', array_keys($changes)));
        db()->prepare('UPDATE conversations SET ' . $assignments . ' WHERE id = ?')
            ->execute([...array_values($changes), $cid]);
    }
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'message' => t('character.saved')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash('ok', t('character.saved'));
    redirect('/chat/' . $cid);
}

if ($action === 'klipy' && $method === 'POST') {
    csrf_check();
    $formats = isset($_POST['inherit']) ? -1 : klipy_format_mask($_POST['klipy_formats'] ?? []);
    db()->prepare('UPDATE conversations SET klipy_formats = ? WHERE id = ?')->execute([$formats, $cid]);
    flash('ok', t('flash.chat.toggles_saved'));
    redirect('/chat/' . $cid);
}

if ($action === 'reasoning' && $method === 'POST') {
    csrf_check();
    db()->prepare('UPDATE conversations SET reasoning_effort = ? WHERE id = ?')
        ->execute([chat_reasoning_effort($_POST['reasoning_effort'] ?? ''), $cid]);
    flash('ok', t('flash.chat.toggles_saved'));
    redirect('/chat/' . $cid);
}

if ($action === 'rename' && $method === 'POST') {
    csrf_check();
    $title = trim((string) ($_POST['title'] ?? ''));
    db()->prepare('UPDATE conversations SET title = ?, title_auto = 0, updated_at = datetime("now") WHERE id = ?')
        ->execute([$title !== '' ? mb_substr($title, 0, 120) : $conv['title'], $cid]);
    redirect('/chat/' . $cid);
}

if ($action === 'delete' && $method === 'POST') {
    csrf_check();
    $chatLock = chat_try_lock($cid);
    if ($chatLock === false) {
        flash('error', t('error.chat.generation_in_progress'));
        redirect('/chat/' . $cid);
    }
    $stmt = db()->prepare("SELECT image FROM messages WHERE conversation_id = ? AND image <> ''");
    $stmt->execute([$cid]);
    $images = $stmt->fetchAll(PDO::FETCH_COLUMN);
    db()->prepare('DELETE FROM conversations WHERE id = ?')->execute([$cid]);
    release_media(...array_map('strval', $images)); // photos envoyées dans le chat
    flash('ok', t('flash.chat.deleted'));
    redirect('/chat');
}

/* --- titre automatique ou réécriture à la demande --- */
if (in_array($action, ['autotitle', 'retitle'], true) && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check_json();
    session_write_close(); // route longue / AJAX : ne bloque pas les autres requêtes
    try {
        $title = chat_auto_title($cid, $action === 'retitle');
        echo json_encode($title ? ['ok' => true, 'title' => $title] : ['ok' => false], JSON_UNESCAPED_UNICODE);
    } catch (DomainException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => public_error($e)], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
