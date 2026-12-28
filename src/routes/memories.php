<?php
declare(strict_types=1);

/*
 * Page Souvenirs : liste, ajout, modification, suppression.
 */

/* --------------------------------------------------------------- souvenirs */

if ($path === '/memories' && $method === 'GET') {
    $q    = trim((string) ($_GET['q'] ?? ''));
    $rows = facts_list(null, $q);
    $personas = db()->query('SELECT id, name FROM personas ORDER BY name')->fetchAll();
    render('memories', [
        'title'    => t('labels.title.memories'),
        'rows'     => $rows,
        'trash'    => memclean_trash(),
        'q'        => $q,
        'personas' => $personas,
        'stats'    => [
            'total'   => (int) db()->query('SELECT COUNT(*) FROM user_memories')->fetchColumn(),
            'shared'  => (int) db()->query('SELECT COUNT(*) FROM user_memories WHERE persona_id IS NULL')->fetchColumn(),
        ],
    ]);
    exit;
}

if ($path === '/memories' && $method === 'POST') {
    csrf_check();
    $content = trim((string) ($_POST['content'] ?? ''));
    if ($content === '') {
        flash('error', t('flash.memory.empty'));
        redirect('/memories');
    }
    // ajouté à la main : l'utilisateur l'affirme lui-même (MemoryGuard : fiable)
    facts_guard_set(facts_add(
        (int) ($_POST['persona_id'] ?? 0),
        $content,
        (string) ($_POST['category'] ?? 'fait'),
        (string) ($_POST['confidence'] ?? 'confirme'),
        null
    ), ['origin' => 'manual']);
    flash('ok', t('flash.memory.added'));
    redirect('/memories');
}

// corbeille du nettoyage des souvenirs de l'histoire (src/memclean.php)
if (preg_match('#^/memories/trash/(\d+)/restore$#', $path, $m) && $method === 'POST') {
    csrf_check();
    $ok = memclean_restore((int) $m[1]);
    flash($ok ? 'ok' : 'error', $ok ? t('flash.memclean.restored') : t('flash.memclean.restore_failed'));
    redirect('/memories#memclean');
}

if (preg_match('#^/memories/(\d+)(?:/(\w+))?$#', $path, $m) && $method === 'POST') {
    csrf_check();
    $mid    = (int) $m[1];
    $action = $m[2] ?? '';
    if ($action === 'delete') {
        facts_delete($mid);
        flash('ok', t('flash.memory.deleted'));
    } else {
        facts_update(
            $mid,
            (string) ($_POST['content'] ?? ''),
            (string) ($_POST['category'] ?? 'fait'),
            (string) ($_POST['confidence'] ?? 'confirme')
        );
        flash('ok', t('flash.memory.updated'));
    }
    redirect('/memories');
}
