<?php
/**
 * Auto-test rapide, sans serveur ni réseau : base et dossiers temporaires, jamais la vraie base.
 *
 * Vérifie : migrations versionnées, aller-retour export → import ZIP (portrait, photos,
 * prompts), comptage des références d'images, refus des images géantes, limites du ZIP,
 * jeton CSRF vide refusé, blocage des tentatives de connexion, export de conversation.
 * fiches (archive d’une fiche, Character Card JSON / PNG, V1 / V2 / V3, fichiers refusés),
 * jeton CSRF vide refusé, blocage des tentatives de connexion.
 *
 * Usage : php bin/selftest.php        (code de sortie 0 = tout est bon)
 */
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/pv-selftest-' . bin2hex(random_bytes(4));
mkdir($tmp . '/uploads', 0700, true);

define('PV_TEST_CONFIG', [
    'db'              => $tmp . '/test.sqlite',
    'uploads'         => $tmp . '/uploads',
    'password_hash'   => password_hash('bon-mot-de-passe', PASSWORD_DEFAULT),
    'zip_max_entries' => 50,
    'card_max_json'   => 64 * 1024,
]);

require __DIR__ . '/../src/bootstrap.php';

$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? '  ok   ' : '  ÉCHEC ') . $label . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
};
$throws = static function (callable $fn, string $needle = ''): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $needle === '' || stripos($e->getMessage(), $needle) !== false;
    }
    return false;
};
$pngFile = static function (int $w, int $h, array $rgb) use ($tmp): string {
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, ...$rgb));
    $f = $tmp . '/src-' . bin2hex(random_bytes(3)) . '.png';
    imagepng($img, $f);
    return $f;
};
$upload = static fn (string $f): array => ['tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => filesize($f)];

$contextFilter = new ChatContextOutput();
$check($contextFilter->push('Avant <con') === 'Avant '
    && $contextFilter->push('texte>Célia vient de se réveiller.</CON') === ''
    && $contextFilter->push('TEXTE>après.') === 'après.'
    && $contextFilter->finish() === '', 'contexte invisible même quand les balises arrivent en plusieurs fragments');
$check(chat_strip_context('Salut ! <contexte>Bloc interrompu') === 'Salut !'
    && chat_strip_context('Un signe <:') === 'Un signe <:', 'un contexte interrompu reste masqué et les chevrons ordinaires restent visibles');
$legacyContext = '<contexte>Célia vient de se réveiller.</contexte>';
$legacyReply = [
    'role' => 'assistant',
    'content' => $legacyContext . "\n\nSalut 💖",
    'split_points' => json_encode([mb_strlen($legacyContext) - 3, mb_strlen($legacyContext)]),
    'bubble_reactions' => '{"2":"heart"}',
];
$display = chat_message_display_fields($legacyReply);
$check($display['content'] === 'Salut 💖' && $display['bubble_parts'] === ['', '', 'Salut 💖']
    && chat_bubble_reactions($legacyReply) === [2 => 'heart'], 'historique nettoyé sans décaler les réactions de bulle');
$check(chat_message_display_fields(['role' => 'user'] + $legacyReply)['content'] === $legacyReply['content'],
    'une balise écrite par l’utilisateur reste visible');
$mediaExists = static fn (string $base): bool => $base !== ''
    && is_file(config('uploads') . '/' . $base . '.webp')
    && is_file(config('uploads') . '/' . $base . '.thumb.webp');

try {
    echo "Migrations\n";
    $pdo = db();
    $check((int) $pdo->query('PRAGMA user_version')->fetchColumn() === PV_SCHEMA_VERSION, 'user_version = ' . PV_SCHEMA_VERSION);
    migrate($pdo); // idempotent
    $check(in_array('image', table_columns($pdo, 'messages'), true), 'colonne messages.image présente');

    // base « ancienne » (version 0, colonnes ajoutées après coup manquantes)
    $legacy = new PDO('sqlite:' . $tmp . '/legacy.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $legacy->exec("CREATE TABLE personas (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
        tagline TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', avatar TEXT NOT NULL DEFAULT '',
        tags TEXT NOT NULL DEFAULT '[]', meta TEXT NOT NULL DEFAULT '[]', favorite INTEGER NOT NULL DEFAULT 0,
        archived INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')), model TEXT NOT NULL DEFAULT '')");
    $legacy->exec("INSERT INTO personas (slug, name) VALUES ('ancien', 'Ancien')");
    migrate($legacy);
    $check((int) $legacy->query('PRAGMA user_version')->fetchColumn() === PV_SCHEMA_VERSION, 'base existante migrée');
    $check(in_array('directive', table_columns($legacy, 'personas'), true), 'colonnes manquantes ajoutées (personas.directive)');
    $check((int) $legacy->query('SELECT COUNT(*) FROM personas')->fetchColumn() === 1, 'données conservées');

    echo "Écritures SQLite concurrentes\n";
    $peer = new PDO('sqlite:' . config('db'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $peer->exec("INSERT INTO settings (key, value) VALUES ('selftest_wal', 'initial')");
    $snapshot = $pdo->prepare("SELECT value FROM settings WHERE key = 'selftest_wal'");
    $snapshot->execute();
    $check($snapshot->fetchColumn() === 'initial', 'instantané de lecture ouvert');
    $peer->exec("UPDATE settings SET value = 'worker' WHERE key = 'selftest_wal'");

    $save = $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'selftest_wal'");
    $save->execute(['message']);
    $check($save->rowCount() === 1
        && $pdo->query("SELECT value FROM settings WHERE key = 'selftest_wal'")->fetchColumn() === 'message',
        'une écriture préparée réussit et devient visible malgré le curseur ouvert');

    $rollback = new RuntimeException('annulation du test SQLite');
    $inside = null;
    try {
        db_tx(static function (PDO $writer) use (&$inside, $rollback): void {
            $writer->exec("UPDATE settings SET value = 'transaction' WHERE key = 'selftest_wal'");
            $inside = db()->query("SELECT value FROM settings WHERE key = 'selftest_wal'")->fetchColumn();
            throw $rollback;
        });
    } catch (RuntimeException $e) {
        if ($e !== $rollback) {
            throw $e;
        }
    }
    $check($inside === 'transaction'
        && $pdo->query("SELECT value FROM settings WHERE key = 'selftest_wal'")->fetchColumn() === 'message',
        'les helpers voient la transaction et le rollback annule ses écritures');

    db_tx(static function (PDO $writer): void {
        $writer->exec("UPDATE settings SET value = 'réponse' WHERE key = 'selftest_wal'");
    });
    $check($peer->query("SELECT value FROM settings WHERE key = 'selftest_wal'")->fetchColumn() === 'réponse',
        'la réponse est validée malgré le curseur toujours ouvert');
    $snapshot->closeCursor();
    $pdo->exec("DELETE FROM settings WHERE key = 'selftest_wal'");
    unset($snapshot, $save, $peer);

    echo "Images\n";
    $avatar = store_upload($upload($pngFile(320, 200, [200, 40, 90])));
    $photo1 = store_upload($upload($pngFile(240, 240, [20, 120, 200])));
    $photo2 = store_upload($upload($pngFile(200, 300, [30, 200, 60])));
    $chatImg = store_upload($upload($pngFile(100, 100, [10, 10, 10])));
    $check($mediaExists($avatar) && $mediaExists($photo1) && $mediaExists($photo2), 'upload → WebP + miniature');

    // PNG dont l'en-tête annonce 20 000 × 20 000 px : refusé AVANT décodage
    $ihdr = pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
    $bomb = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
    file_put_contents($tmp . '/bomb.png', $bomb);
    $check($throws(static fn () => store_upload($upload($tmp . '/bomb.png')), 'trop grande'), 'image de 400 Mpx refusée sans décodage');
    $check($throws(static fn () => store_upload(['tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]), 'upload_max_filesize'), 'UPLOAD_ERR_INI_SIZE → message explicite');

    echo "Modèle d'une conversation\n";
    set_setting('chat_llm_model', 'modele-global');
    $mp = ['model' => 'modele-persona', 'directive' => ''];
    $check(chat_llm_config_for(chat_with_persona(['model_override' => 'modele-test', 'model' => 'ancien'], $mp))['model'] === 'modele-test', 'modèle de test prioritaire');
    $check(chat_llm_config_for(chat_with_persona(['model_override' => '', 'model' => 'ancien'], $mp))['model'] === 'modele-persona', 'sinon le modèle du persona');
    $check(chat_llm_config_for(chat_with_persona(['model_override' => '', 'model' => 'ancien'], ['model' => '', 'directive' => '']))['model'] === 'modele-global', 'sinon le modèle global (pas l\'ancien modèle utilisé)');

    echo "Messages spontanés : pas de formule creuse\n";
    $check(followup_is_hollow('Je pense à toi 😊', []) && followup_is_hollow('Coucou, juste un petit coucou !', [])
        && !followup_is_hollow('Je pense à toi depuis que j’ai vu ce vieux tram rouge sur les quais, tu adorerais.', [])
        && !followup_is_hollow('Le chat du voisin a encore squatté mon balcon, il me regarde comme si c’était chez lui.', []),
        'formule d’affection seule = creuse ; un fait précis passe, même avec « je pense à toi »');
    $check(followup_is_hollow('Ce matin au marché, une dame m’a offert des cerises.', ['Ce matin au marché, j’ai trouvé des figues.'])
        && !followup_is_hollow('Mon frère vient de rater son train, il m’appelle en panique.', ['Ce matin au marché, j’ai trouvé des figues.']),
        'même début ou mêmes mots qu’un message spontané récent = redite');

    echo "Réponse coupée\n";
    $check(cut_suggested_tokens(400) === 600 && cut_suggested_tokens(1000) === 1500 && cut_suggested_tokens(150) === 350
        && cut_suggested_tokens(4000) === 4096, 'longueur proposée : ×1,5 (au moins +200), plafonnée');
    $check(cut_join('Hier soir, j’ai vraiment', 'j’ai vraiment repensé au lac.') === 'Hier soir, j’ai vraiment repensé au lac.'
        && cut_join('Je prends ma veste,', 'et je sors.') === 'Je prends ma veste, et je sors.'
        && cut_join('C’est l’', 'atelier qui brûle !') === 'C’est l’atelier qui brûle !'
        && cut_join('Attends', '… voilà.') === 'Attends… voilà.', 'suite recollée sans répéter la fin ni mal placer les espaces');

    echo "Relances qui n'insistent pas\n";
    $fuH = [['id' => 1, 'role' => 'user', 'content' => 'a'], ['id' => 2, 'role' => 'assistant', 'content' => 'b'],
        ['id' => 3, 'role' => 'assistant', 'content' => 'c', 'spontaneous' => 1], ['id' => 4, 'role' => 'assistant', 'content' => 'd', 'spontaneous' => 1]];
    $check(followup_unanswered($fuH) === 2 && followup_unanswered([...$fuH, ['role' => 'user', 'content' => 'e']]) === 2
        && followup_unanswered($fuH, 4) === 1 && followup_unanswered(array_slice($fuH, 0, 2)) === 0,
        'messages spontanés sans réponse comptés (message du maître du jeu exclu)');
    $check(followup_min_gap_hours(12, 0) === 12 && followup_min_gap_hours(12, 1) === 24 && followup_min_gap_hours(12, 2) === 48,
        'écart entre relances doublé à chaque relance sans réponse');
    $check(followup_unanswered_text(0) === '' && str_contains(followup_unanswered_text(1), 'sans question')
        && str_contains(followup_unanswered_text(2), "celui d'avant aussi"), 'relance après un silence : plus légère, sans question');
    $check(followup_return_context([...$fuH, ['role' => 'user', 'content' => 'e']]) !== '' && followup_return_context($fuH) === ''
        && followup_return_context([...array_slice($fuH, 0, 2), ['role' => 'user', 'content' => 'e']]) === '',
        'retour après des messages sans réponse : reprendre sans relever le silence');

    echo "Vie du persona entre deux messages\n";
    db()->prepare("INSERT INTO personas (slug, name) VALUES ('vie-test', 'Vie Test')")->execute();
    $pidL = (int) db()->lastInsertId();
    $lifeAt = new DateTimeImmutable('2026-03-10 15:00', new DateTimeZone('Europe/Paris'));
    $insL = db()->prepare('INSERT INTO persona_life (persona_id, day, at, content, next) VALUES (?, ?, ?, ?, ?)');
    $insL->execute([$pidL, '2026-03-09', '18:00', 'J’ai passé un entretien chez Brico.', 'réponse attendue jeudi']);
    $insL->execute([$pidL, '2026-03-10', '09:30', 'J’ai croisé Léa à la boulangerie.', '']);
    $insL->execute([$pidL, '2026-03-10', '20:00', 'J’ai raté le dernier bus.', '']);
    $lifeCtx = life_context($pidL, $lifeAt);
    $check(str_contains($lifeCtx, 'vers 9h30 : J’ai croisé Léa') && !str_contains($lifeCtx, 'dernier bus')
        && str_contains($lifeCtx, 'réponse attendue jeudi'), 'journée : seulement les événements passés, et ce qui reste à suivre');
    $untold = life_untold($pidL, $lifeAt);
    life_mark_told(db(), (int) $untold['id']);
    $check(str_contains((string) $untold['content'], 'Léa') && life_untold($pidL, $lifeAt) === null,
        'messages spontanés : un événement passé, raconté une seule fois');
    set_setting('chat_life_enabled', '0');
    $check(life_context($pidL, $lifeAt) === '', 'réglage coupé : rien dans le contexte');
    set_setting('chat_life_enabled', '1');

    echo "Histoires qui avancent\n";
    $sDay = chat_now()->format('Y-m-d');
    $sUser = story_add($pidL, 'Le concours de pâtisserie', 'elle s’inscrit au concours de sa ville');
    $sBlock = story_prompt_block($pidL, $sDay);
    $check($sUser > 0 && str_contains($sBlock, 'histoire ' . $sUser . ' « Le concours de pâtisserie »')
        && str_contains($sBlock, 'tout juste une idée') && str_contains($sBlock, 'avance AUJOURD\'HUI')
        && str_contains($sBlock, 'ouvrir une nouvelle histoire'), 'histoire lancée par l’utilisateur : elle avance dès la prochaine journée');
    $insL->execute([$pidL, $sDay, '10:00', 'J’ai déposé mon dossier au concours.', '']);
    $sEv1 = (int) db()->lastInsertId();
    $insL->execute([$pidL, $sDay, '16:00', 'Mon voisin m’a parlé d’un atelier de poterie.', '']);
    $sEv2 = (int) db()->lastInsertId();
    db_tx(static fn (PDO $pdo) => story_apply($pdo, $pidL, $sDay, [
        'histoires' => [['id' => $sUser, 'etat' => 'Dossier déposé, elle attend la sélection.', 'prochaine' => 'la liste des sélectionnés', 'dans' => 2, 'fin' => false],
            ['id' => 9999, 'etat' => 'inconnue']],
        'nouvelle' => ['titre' => 'L’atelier de poterie', 'etat' => 'Elle hésite à s’inscrire.', 'prochaine' => 'premier cours d’essai', 'dans' => 3],
    ], [0 => $sUser, 1 => 'nouvelle'], [0 => $sEv1, 1 => $sEv2]));
    $sOpen = story_open($pidL);
    $sLinks = db()->query("SELECT story_id FROM persona_life WHERE id IN ($sEv1, $sEv2) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $check(count($sOpen) === 2 && $sOpen[0]['state'] === 'Dossier déposé, elle attend la sélection.' && (int) $sOpen[0]['steps'] === 1
        && $sOpen[0]['due_on'] === (new DateTimeImmutable($sDay))->modify('+2 days')->format('Y-m-d')
        && $sOpen[1]['title'] === 'L’atelier de poterie' && $sOpen[1]['source'] === 'auto'
        && (int) $sLinks[0] === $sUser && (int) $sLinks[1] === (int) $sOpen[1]['id'],
        'journée : l’histoire avance, une nouvelle s’ouvre, les événements y sont rattachés (id inconnu ignoré)');
    $sCtx = life_context($pidL, chat_now()->setTime(23, 59));
    $check(str_contains($sCtx, 'Tes histoires en cours') && str_contains($sCtx, '« Le concours de pâtisserie » : Dossier déposé')
        && str_contains($sCtx, 'la liste des sélectionnés'), 'réponses : le persona connaît ses histoires et l’étape attendue');
    $sBlock = story_prompt_block($pidL, $sDay);
    $check(!str_contains($sBlock, 'ouvrir une nouvelle histoire') && str_contains($sBlock, 'pas aujourd'),
        'deux histoires en cours : pas de troisième, et pas d’avance avant l’échéance');
    db()->prepare('UPDATE persona_stories SET steps = ? WHERE id = ?')->execute([STORY_MAX_STEPS - 1, $sUser]);
    db_tx(static fn (PDO $pdo) => story_apply($pdo, $pidL, $sDay, ['histoires' => [
        ['id' => $sUser, 'etat' => 'Elle a gagné le deuxième prix !', 'prochaine' => 'la finale', 'fin' => false]]], [], []));
    $sDone = story_get($pidL, $sUser);
    $check((int) $sDone['closed'] === 1 && $sDone['ending'] === 'Elle a gagné le deuxième prix !' && $sDone['next'] === ''
        && str_contains(story_context($pidL, $sDay), 'terminée : Elle a gagné le deuxième prix'),
        'dernière étape atteinte : dénouement obligé, encore évoqué quelques jours');
    $check(story_close($pidL, (int) $sOpen[1]['id'], true) && count(story_open($pidL)) === 0
        && db()->query("SELECT story_id FROM persona_life WHERE id = $sEv2")->fetchColumn() === null,
        'histoire effacée : plus en cours, ses événements restent sans lien');

    echo "Nettoyage des souvenirs de l'histoire\n";
    $mcIds = [];
    foreach (['Vie Test a promis de dire dès que Lucas répond.', 'Vie Test a promis de dire ce que Lucas répondra.',
        'Vie Test a peur des orages depuis l’enfance.', 'Vie Test attend un colis cette semaine.',
        'Vie Test est ce soir au concert de Léa.', 'Vie Test a une sœur, Inès.'] as $mcText) {
        $mcIds[] = facts_add($pidL, $mcText);
    }
    $mcManual = facts_add($pidL, 'Vie Test a grandi à Brest.');
    db()->exec("UPDATE user_memories SET subject = 'story' WHERE id IN (" . implode(',', [...$mcIds, $mcManual]) . ')');
    facts_guard_set($mcManual, ['origin' => 'manual']);
    $mcUser = facts_add($pidL, 'L’utilisateur aime le jazz.');
    $mcCand = memclean_candidates($pidL);
    $check(count($mcCand) === 6 && !in_array($mcManual, array_column($mcCand, 'id')) && !in_array($mcUser, array_column($mcCand, 'id')),
        'seuls les souvenirs de l’histoire non ajoutés par l’utilisateur sont candidats');
    $mcToday = chat_now()->format('Y-m-d');
    $mcOut = memclean_apply($pidL, [
        'fusionner' => [['ids' => [$mcIds[1], $mcIds[0]], 'texte' => 'Vie Test a promis de raconter la réponse de Lucas.', 'raison' => 'doublon']],
        'supprimer' => [['id' => $mcIds[4], 'raison' => 'soirée terminée'], ['id' => $mcIds[2], 'raison' => 'trop'],
            ['id' => $mcManual, 'raison' => 'interdit'], ['id' => $mcIds[0], 'raison' => 'déjà fusionné']],
        'temporaire' => [['id' => $mcIds[3], 'jours' => 5]],
    ], $mcCand, $mcToday);
    $mcLeft = array_column(db()->query("SELECT id, content, expires_at FROM user_memories WHERE persona_id = $pidL")->fetchAll(), null, 'id');
    $check($mcOut['merged'] === 1 && $mcOut['deleted'] === 2 && $mcOut['temporary'] === 1
        && $mcLeft[$mcIds[0]]['content'] === 'Vie Test a promis de raconter la réponse de Lucas.' && !isset($mcLeft[$mcIds[1]])
        && !isset($mcLeft[$mcIds[4]]) && !isset($mcLeft[$mcIds[2]]) && isset($mcLeft[$mcManual]) && isset($mcLeft[$mcUser])
        && $mcLeft[$mcIds[3]]['expires_at'] === (new DateTimeImmutable($mcToday))->modify('+5 days')->format('Y-m-d'),
        'fusion dans le plus ancien, effacements (un tiers au plus), temporaire ; souvenirs protégés intacts');
    $mcTrash = memclean_trash($pidL);
    $mcDeleted = array_values(array_filter($mcTrash, static fn ($t) => (int) $t['memory_id'] === $mcIds[4]));
    $check(count($mcTrash) === 3 && $mcDeleted && $mcDeleted[0]['reason'] === 'soirée terminée'
        && memclean_restore((int) $mcDeleted[0]['id'])
        && db()->query('SELECT content FROM user_memories WHERE id = ' . $mcIds[4])->fetchColumn() === 'Vie Test est ce soir au concert de Léa.'
        && count(memclean_trash($pidL)) === 2, 'corbeille : raison gardée, souvenir restauré avec son numéro');
    db()->prepare("UPDATE user_memories SET expires_at = date('now', '-10 days') WHERE id = ?")->execute([$mcIds[3]]);
    $check(memclean_sweep($pidL, $mcToday) === [$mcIds[3]] && count(memclean_trash($pidL)) === 3,
        'souvenir expiré depuis une semaine : à la corbeille sans modèle');
    $mcNew = facts_add($pidL, 'Vie Test a adopté un chat, Pilou.');
    db()->exec("UPDATE user_memories SET subject = 'story' WHERE id = $mcNew");
    set_setting('memclean_at_' . $pidL, '0');
    $check(memclean_due($pidL, chat_now()), 'passage automatique dû : du nouveau depuis le dernier');
    set_setting('memclean_at_' . $pidL, (string) (time() + 5));
    $check(!memclean_due($pidL, chat_now()->modify('+21 hours')), 'pas de passage sans nouveau souvenir');
    db()->prepare('DELETE FROM personas WHERE id = ?')->execute([$pidL]);
    $check((int) db()->query("SELECT COUNT(*) FROM memory_trash WHERE persona_id = $pidL")->fetchColumn() === 0
        && (int) db()->query("SELECT COUNT(*) FROM user_memories WHERE persona_id = $pidL")->fetchColumn() === 0,
        'persona supprimé : ses souvenirs et sa corbeille partent avec lui');
    $check((int) db()->query("SELECT COUNT(*) FROM persona_life WHERE persona_id = $pidL")->fetchColumn() === 0,
        'persona supprimé : sa journée part avec lui');

    echo "Maître du jeu\n";
    $gmHist = [
        ['role' => 'user', 'content' => 'ok'],
        ['role' => 'assistant', 'content' => 'Oh tu sais, je pense à toi. Tu fais quoi ?'],
        ['role' => 'user', 'content' => 'rien'],
        ['role' => 'assistant', 'content' => 'Oh tu sais, tu me manques. Et toi ça va ?'],
        ['role' => 'user', 'content' => 'bof'],
        ['role' => 'assistant', 'content' => 'Oh tu sais, j’ai mangé une pizza. Tu aimes la pizza ?'],
    ];
    $gmSig = implode(' | ', gm_signals($gmHist));
    $check(str_contains($gmSig, 'commencent pareil') && str_contains($gmSig, 'formules d’affection')
        && str_contains($gmSig, 'par une question') && str_contains($gmSig, 's’essouffle'),
        'repéré sans modèle : même début, formules creuses, question à chaque fin, réponses courtes');
    $check(gm_signals([['role' => 'user', 'content' => 'Je pars à Lisbonne demain avec ma sœur, on a réservé un hôtel près du port.'],
        ['role' => 'assistant', 'content' => 'Lisbonne ! Goûte les pastéis de Belém, ceux de la vieille fabrique.']]) === [],
        'un échange vivant ne déclenche rien');
    $check(gm_context(['gm_enabled' => 1, 'gm_note' => 'Demande-lui des nouvelles de son examen.']) !== ''
        && gm_context(['gm_enabled' => 0, 'gm_note' => 'x']) === '' && gm_context(['gm_enabled' => 1, 'gm_note' => '']) === '',
        'note jointe seulement si le maître du jeu est activé');

    echo "Thème d'une conversation\n";
    set_setting('ui_chat_theme', 'nuit');
    $check(chat_theme_for(['theme' => 'jardin']) === 'jardin' && chat_theme_for(['theme' => '']) === 'nuit'
        && chat_theme_for(['theme' => 'inconnu']) === 'nuit', 'thème propre prioritaire, sinon celui des Réglages');
    set_setting('ui_chat_theme', '<script>');
    $check(chat_theme_for([]) === '' && chat_theme_clean(['x']) === '', 'thème inconnu ignoré');
    set_setting('ui_chat_theme', '');

    echo "Données\n";
    db()->prepare("INSERT INTO personas (slug, name, tagline, avatar, tags, meta, model) VALUES ('lisa', 'Lisa', 'Accroche', ?, ?, ?, 'qwen')")
        ->execute([$photo1, json_encode(['brune', 'paris']), json_encode([['k' => 'Âge', 'v' => '29']])]);
    $pid = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO photos (persona_id, file) VALUES (?, ?), (?, ?)')->execute([$pid, $photo1, $pid, $photo2]);
    db()->prepare("INSERT INTO prompts (persona_id, kind, title, body) VALUES (?, 'system', 'Sys', 'Tu es Lisa.'), (?, 'image', 'Portrait', 'photo, 35mm')")
        ->execute([$pid, $pid]);
    db()->prepare('INSERT INTO conversations (persona_id, title) VALUES (?, ?)')->execute([$pid, 'Test']);
    $cid = (int) db()->lastInsertId();
    db()->prepare("INSERT INTO messages (conversation_id, role, content, image) VALUES (?, 'user', 'regarde', ?)")->execute([$cid, $chatImg]);
    // l'avatar d'origine n'est plus référencé, photo1 sert à la fois de portrait et de photo
    release_media($avatar);
    $check(!$mediaExists($avatar), 'fichier orphelin supprimé');
    release_media($photo1, $chatImg);
    $check($mediaExists($photo1), 'photo de galerie servant de portrait conservée');
    $check($mediaExists($chatImg), 'image envoyée dans le chat conservée');
    $check(media_ref_count($photo1) === 2, 'photo1 référencée 2 fois (galerie + portrait)');

    echo "Sauvegarde\n";
    $sourceMid = (int) db()->query('SELECT id FROM messages WHERE conversation_id = ' . $cid)->fetchColumn();
    $pdo->prepare('INSERT INTO conversation_topics (conversation_id, source_message_id, content, due_on) VALUES (?, ?, ?, ?)')
        ->execute([$cid, $sourceMid, 'Reparler du voyage', '2099-05-06']);
    $topicConv = ['id' => $cid, 'memory_enabled' => 1, 'facts_enabled' => 1];
    $dueDay = new DateTimeImmutable('2099-05-06');
    $topic = chat_topic_due($topicConv, $dueDay);
    $check(chat_topic_due($topicConv, $dueDay->modify('-1 day')) === null && $topic['content'] === 'Reparler du voyage',
        'un sujet daté attend son échéance');
    db_tx(static fn (PDO $db): bool => chat_topic_mark_offered($db, $cid, (int) $topic['id'], $dueDay));
    $check(chat_topic_due($topicConv, $dueDay) === null && chat_topic_due($topicConv, $dueDay->modify('+1 day')) === $topic,
        'un sujet proposé attend le lendemain avant de revenir');
    $pdo->prepare("UPDATE messages SET reaction = 'hug' WHERE id = ?")->execute([$sourceMid]);
    $pdo->prepare("INSERT INTO messages (conversation_id, role, content, split_points, reaction, bubble_reactions)
                   VALUES (?, 'assistant', 'Premier essai.', '[8]', 'heart', ?)")->execute([$cid, '{"1":"laugh"}']);
    $replyMid = (int) $pdo->lastInsertId();
    reply_version_archive($cid, $sourceMid);
    $firstVersion = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE messages SET content = 'Deuxième essai.', reaction = '' WHERE id = ?")->execute([$replyMid]);
    reply_version_register($cid, $sourceMid, $replyMid);
    $pdo->prepare("UPDATE messages SET content = 'Premier essai.', version_id = ?, reaction = 'heart' WHERE id = ?")->execute([$firstVersion, $replyMid]);
    $pdo->prepare("UPDATE conversations SET summary = 'Résumé', last_compressed_id = ?, facts_cursor = ?, pinned = 1,
                   model_override = 'mon-modèle', title_auto = 0, scene_day = 2, scene_time = '03:15' WHERE id = ?")
        ->execute([$sourceMid, $replyMid, $cid]);
    facts_add($pid, 'Souvenir de sauvegarde', 'preference', 'confirme', $cid);
    facts_add($pid, 'Lisa prépare une exposition', 'projet', 'confirme', $cid, $replyMid);
    // histoire ajoutée à la main (connecteur MCP) : sans discussion ni message d'origine
    db()->prepare("UPDATE user_memories SET subject = 'story' WHERE id = ?")->execute([facts_add($pid, 'Lisa a grandi à Sète', 'fait')]);
    $pdo->prepare("UPDATE conversations SET opening_questions = '[\"Ton exposition avance ?\"]' WHERE id = ?")->execute([$cid]);
    $pdo->exec("INSERT INTO user_memories (content) VALUES ('Souvenir global de sauvegarde')");
    $check(relationship_direct_address('Vous pouvez me tutoyer, s’il vous plaît ?') === 'tu'
        && relationship_direct_address('Je ne veux pas que tu me tutoies.') === '', 'relation : demande explicite et négation');
    db_tx(static fn (PDO $db): bool => relationship_queue($db, $pid, $sourceMid, $replyMid, 'tu', 0));
    $check(relationship_pending($pid), 'relation : un échange terminé ouvre la fenêtre d’analyse');
    $pdo->prepare('UPDATE relationships SET last_activity_at = ? WHERE persona_id = ?')->execute([time() - 300, $pid]);
    $check(!relationship_pending($pid) && !relationship_process($pid), 'relation : aucune analyse après cinq minutes');
    db_tx(static fn (PDO $db): bool => relationship_queue($db, $pid, $sourceMid, $replyMid, '', 0));
    $check(relationship_pending($pid), 'relation : un échange réactive le traitement');
    $snapshot = relationship_state($pid);
    relationship_edit($pid, 'save', ['kind' => 'conflict', 'content' => 'Le projet a fait débat.']);
    $entryId = (int) relationship_entries($pid)[0]['id'];
    $check(!relationship_apply($pid, $snapshot, [], [], ['entries' => [], 'resolve' => []])
        && !relationship_pending($pid), 'relation : une correction révoque une analyse déjà commencée');
    relationship_edit($pid, 'save', ['entry_id' => $entryId, 'kind' => 'conflict', 'content' => 'Le projet a fait débat.', 'resolved' => '1']);
    $pdo->prepare('UPDATE relationship_entries SET source_message_id = ? WHERE id = ?')->execute([$replyMid, $entryId]);
    $check(str_contains(relationship_context($pid, []), 'Désaccord clos')
        && !str_contains(relationship_context($pid, []), 'Désaccord en cours'), 'relation : la résolution retire l’effet du désaccord');

    $zip = backup_create_zip(true);
    $za  = new ZipArchive();
    $za->open($zip['path']);
    $names = [];
    for ($i = 0; $i < $za->numFiles; $i++) {
        $names[] = (string) $za->getNameIndex($i);
    }
    $za->close();
    $check((bool) preg_grep('#^personavault-[^/]+/personas/lisa/persona\.json$#', $names), 'export avec dossier racine');
    $check(in_array(substr($zip['name'], 0, -4) . '/conversations/media/' . $chatImg . '.webp', $names, true), 'pièce jointe incluse dans le ZIP');

    $res = backup_import_zip($zip['path']);
    $check($res['personas'] === 1 && $res['photos'] === 2 && $res['prompts'] === 2 && !$res['errors'],
        'import : 1 persona, 2 photos, 2 prompts (' . json_encode($res, JSON_UNESCAPED_UNICODE) . ')');
    $check($res['conversations'] === 1 && $res['messages'] === 2 && $res['memories'] === 4, 'import : 1 conversation, 2 messages et 4 souvenirs');
    $new = db()->query("SELECT * FROM personas WHERE slug = 'lisa-2'")->fetch();
    $check(is_array($new), 'persona importé sous un nouveau slug');
    if (is_array($new)) {
        $nid = (int) $new['id'];
        $check($mediaExists((string) $new['avatar']), 'portrait importé (fichier présent)');
        $files = array_column(fetch_photos($nid), 'file');
        $check(count($files) === 2 && count(array_filter($files, $mediaExists)) === 2, 'photos importées (fichiers présents)');
        $bodies = array_column(fetch_prompts($nid), 'body');
        sort($bodies);
        $check($bodies === ['Tu es Lisa.', 'photo, 35mm'], 'prompts importés à l’identique');
        $check(json_list($new['tags']) === ['brune', 'paris'] && $new['model'] === 'qwen', 'tags et réglages IA importés');

        $copy = $pdo->query('SELECT * FROM conversations WHERE persona_id = ' . $nid)->fetch();
        $copyMessages = fetch_messages((int) $copy['id']);
        [$copiedUser, $copiedReply] = $copyMessages;
        $copiedTopic = $pdo->query('SELECT * FROM conversation_topics WHERE conversation_id = ' . (int) $copy['id'])->fetch();
        $check($copiedTopic && $copiedTopic['source_message_id'] === $copiedUser['id']
            && $copiedTopic['due_on'] === '2099-05-06' && $copiedTopic['last_offered_on'] === '2099-05-06',
            'sujet et échéance restaurés avec leur message source');
        $copiedTopicConv = ['id' => (int) $copy['id']] + $topicConv;
        $knownTopics = chat_topics_for_analysis((int) $copy['id']);
        db_tx(static fn (PDO $db) => chat_topics_save_analysis($db, (int) $copy['id'],
            ['closed_topics' => [$copiedTopic['id']]], [], $knownTopics));
        $check(chat_topic_due($copiedTopicConv, $dueDay->modify('+1 day')) === null
            && chat_topic_due($topicConv, $dueDay->modify('+1 day')) === $topic, 'un sujet traité ne revient plus et le fil source reste indépendant');
        $reaction = $pdo->prepare('SELECT reaction, bubble_reactions FROM reply_versions WHERE id = ?');
        $reaction->execute([$copiedReply['version_id']]);
        $versionReaction = $reaction->fetch();
        $check($copiedUser['reaction'] === 'hug' && $copiedReply['reaction'] === 'heart' && $versionReaction['reaction'] === 'heart'
            && $copiedReply['bubble_reactions'] === '{"1":"laugh"}' && $versionReaction['bubble_reactions'] === '{"1":"laugh"}',
            'réactions des messages et de la version sélectionnée restaurées');
        $check((int) $copy['id'] !== $cid && count(fetch_messages($cid)) === 2, 'discussion rattachée au nouveau persona, original préservé');
        $check($mediaExists($copiedUser['image']) && $copiedUser['image'] !== $chatImg, 'pièce jointe du message restaurée avec sa miniature');
        $check($copy['last_compressed_id'] === $copiedUser['id'] && $copy['facts_cursor'] === $copiedReply['id']
            && chat_uses_summary($copy) && $copy['pinned'] === 1 && $copy['model_override'] === 'mon-modèle' && $copy['title_auto'] === 0,
            'curseurs mémoire remappés et réglages de la discussion restaurés');
        $check($copy['scene_day'] === 2 && $copy['scene_time'] === '03:15', 'jour et heure forcés restaurés');
        $check($copiedReply['content'] === 'Premier essai.' && $copiedReply['split_points'] === '[8]'
            && reply_versions_info((int) $copy['id'], $copiedReply) === ['index' => 1, 'total' => 2],
            'versions, découpage et réponse sélectionnée restaurés');
        $memory = $pdo->query("SELECT * FROM user_memories WHERE subject = 'user' AND persona_id = " . $nid)->fetch();
        $check($memory['source_conversation_id'] === $copy['id'] && $memory['content'] === 'Souvenir de sauvegarde'
            && $memory['category'] === 'preference', 'souvenir rattaché au persona et à la conversation importés');
        $story = facts_relevant($nid, 'exposition', 1, 'story')[0] ?? [];
        $check(($story['source_message_id'] ?? 0) === $copiedReply['id']
            && json_list($copy['opening_questions']) === ['Ton exposition avance ?'],
            'les souvenirs du persona sont rattachés au message importé et les questions sont restaurées');
        $manualStory = $pdo->prepare("SELECT source_message_id FROM user_memories WHERE persona_id = ? AND subject = 'story' AND content = 'Lisa a grandi à Sète'");
        $manualStory->execute([$nid]);
        $manualRow = $manualStory->fetch();
        $check($manualRow !== false && $manualRow['source_message_id'] === null, 'histoire ajoutée à la main (sans message d’origine) restaurée');
        $relation = relationship_entries($nid)[0] ?? [];
        $check(relationship_state($nid)['address'] === 'tu' && !relationship_pending($nid)
            && !empty($relation['resolved']) && ($relation['source_message_id'] ?? 0) === $copiedReply['id'],
            'relation : les accords et désaccords sont restaurés avec leur source, sans relancer des analyses');
        $check((int) $pdo->query('SELECT COUNT(*) FROM user_memories WHERE persona_id IS NULL')->fetchColumn() === 2,
            'souvenir global restauré sans persona');
    }

    // archive sans dossier racine (refaite à la main) : toujours acceptée
    $flat = $tmp . '/flat.zip';
    $src  = new ZipArchive();
    $src->open($zip['path']);
    $dst = new ZipArchive();
    $dst->open($flat, ZipArchive::CREATE);
    for ($i = 0; $i < $src->numFiles; $i++) {
        $n = (string) $src->getNameIndex($i);
        $dst->addFromString((string) preg_replace('#^[^/]+/#', '', $n), (string) $src->getFromIndex($i));
    }
    $dst->close();
    $src->close();
    $res2 = backup_import_zip($flat);
    $check($res2['personas'] === 1 && $res2['photos'] === 2 && $res2['prompts'] === 2 && $res2['conversations'] === 1
        && !$res2['errors'], 'import d’une archive sans dossier racine');

    // Restauration sans les données ni les fichiers d'origine.
    $pdo->exec('DELETE FROM personas');
    $pdo->exec('DELETE FROM user_memories');
    foreach (glob(config('uploads') . '/*.webp') as $file) {
        unlink($file);
    }
    $restored = backup_import_zip($zip['path']);
    $check($restored['slugs'] === ['lisa'] && !$restored['errors']
        && (int) $pdo->query('SELECT COUNT(*) FROM conversations')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM user_memories')->fetchColumn() === 4
        && $mediaExists((string) $pdo->query("SELECT image FROM messages WHERE role = 'user'")->fetchColumn()),
        'restauration des fiches, discussions, souvenirs et pièces jointes sur des données vides');
    $check(count(chat_persona_search((int) $pdo->query('SELECT id FROM personas')->fetchColumn(), 'regarde')) === 1,
        'les messages restaurés sont indexés pour la recherche');

    $oldArchive = $tmp . '/backup-v1.zip';
    $old = new ZipArchive();
    $old->open($oldArchive, ZipArchive::CREATE);
    $old->addFromString('manifest.json', '{"app":"PersonaVault","format":1}');
    $old->addFromString('personas/ancien/persona.json', '{"name":"Archive ancienne"}');
    $old->addFromString('conversations/conversations.json', backup_json([
        'conversations' => [['id' => 4, 'persona_id' => 77, 'title' => 'Discussion ancienne',
            'messages' => [['role' => 'user', 'content' => 'Ancien message', 'model' => '', 'created_at' => '2024-01-01 12:00:00']]]],
        'memories' => [['persona_id' => 77, 'content' => 'Ancien souvenir']],
    ]));
    $old->close();
    $legacyBackup = backup_import_zip($oldArchive);
    $check(!$legacyBackup['errors'] && $legacyBackup['conversations'] === 1 && $legacyBackup['messages'] === 1
        && $legacyBackup['memories'] === 1, 'un ZIP v1 avec une seule fiche restaure aussi ses discussions et souvenirs');

    // trop d'entrées (limite de test : 50)
    $many = $tmp . '/many.zip';
    $z = new ZipArchive();
    $z->open($many, ZipArchive::CREATE);
    $z->addFromString('manifest.json', '{}');
    for ($i = 0; $i < 60; $i++) {
        $z->addFromString('x/' . $i . '.txt', 'x');
    }
    $z->close();
    $check($throws(static fn () => backup_import_zip($many), 'trop de fichiers'), 'archive avec trop d’entrées refusée');
    @unlink($zip['path']);

    echo "Fiches\n";
    $bySlug = static function (string $slug): array {
        $st = db()->prepare('SELECT * FROM personas WHERE slug = ?');
        $st->execute([$slug]);
        return (array) $st->fetch();
    };
    $promptRows = static fn (array $p): array => array_map(
        static fn (array $r): array => [$r['kind'], $r['title'], $r['body']],
        fetch_prompts((int) ($p['id'] ?? 0))
    );
    // même persona, au slug et aux fichiers près
    $same = static function (array $a, array $b) use ($promptRows): bool {
        foreach (['name', 'tagline', 'description', 'directive', 'model', 'temperature', 'max_tokens', 'context_window', 'favorite'] as $k) {
            if ((string) ($a[$k] ?? '') !== (string) ($b[$k] ?? '')) {
                return false;
            }
        }
        return json_list($a['tags'] ?? '') === json_list($b['tags'] ?? '')
            && json_list($a['meta'] ?? '') === json_list($b['meta'] ?? '')
            && $promptRows($a) === $promptRows($b);
    };
    $lisaId = (int) $bySlug('lisa')['id'];
    db()->prepare("UPDATE personas SET description = ?, directive = ?, favorite = 1, max_tokens = 600 WHERE id = ?")
        ->execute(["Photographe.\nVit à <b>Paris</b>.", 'Réponds court.', $lisaId]);
    $lisa   = $bySlug('lisa');
    $before = (int) db()->query('SELECT COUNT(*) FROM personas')->fetchColumn();

    // archive PersonaVault d'une seule fiche
    $pz = backup_create_persona_zip($lisa);
    $za = new ZipArchive();
    $za->open($pz['path']);
    $check($za->locateName('personavault-lisa/manifest.json') !== false && $za->numFiles === 7,
        'archive d’une fiche : manifest, README, persona.json, prompts.json, portrait, 2 photos');
    $za->close();
    $res = backup_import_zip($pz['path']);
    @unlink($pz['path']);
    $imp = $bySlug((string) ($res['slugs'][0] ?? ''));
    $check($res['personas'] === 1 && $res['photos'] === 2 && ($imp['slug'] ?? '') !== 'lisa', 'archive d’une fiche réimportée sous un nouveau slug');
    $check($imp && $same($lisa, $imp), 'archive d’une fiche : champs, attributs, consigne et prompts identiques');
    $check($imp && $mediaExists((string) $imp['avatar']) && count(fetch_photos((int) $imp['id'])) === 2, 'archive d’une fiche : portrait et photos');

    // Character Card V2 en JSON
    $card = card_build($lisa);
    $cd   = $card['data'];
    $check($card['spec'] === 'chara_card_v2' && $card['spec_version'] === '2.0' && $cd['name'] === 'Lisa', 'carte V2 : spec et nom');
    $check($cd['system_prompt'] === 'Tu es Lisa.' && $cd['post_history_instructions'] === 'Réponds court.' && $cd['creator_notes'] === 'Accroche',
        'carte V2 : prompt système, consigne, accroche → notes du créateur');
    $check($cd['personality'] === 'Âge: 29' && $cd['tags'] === ['brune', 'paris'] && isset($cd['extensions']['personavault']['prompts']),
        'carte V2 : attributs → personnalité, tags, extension personavault');
    $r   = card_import_array(card_decode_json(card_json($lisa)));
    $imp = $bySlug($r['slug']);
    $check($imp && $same($lisa, $imp) && $imp['avatar'] === '', 'aller-retour JSON : persona identique (sans portrait)');

    // Character Card V2 en PNG
    $png    = card_png($lisa);
    $chunks = png_text_chunks($png);
    $info   = getimagesizefromstring($png);
    $check(isset($chunks['chara']) && json_decode((string) base64_decode($chunks['chara']), true) === $card, 'PNG : bloc tEXt « chara » = la carte en base64');
    $check(is_array($info) && $info[2] === IMAGETYPE_PNG && $info[0] === 240 && $info[1] === 240 && imagecreatefromstring($png) !== false,
        'PNG : image valide (le portrait)');
    file_put_contents($tmp . '/lisa.card.png', $png);
    $r   = card_import_file($tmp . '/lisa.card.png');
    $imp = $bySlug($r['slugs'][0]);
    $check($imp && $same($lisa, $imp) && $mediaExists((string) $imp['avatar']), 'aller-retour PNG : persona identique, portrait ré-encodé');
    $noAvatar = card_png(['avatar' => ''] + $lisa);
    $info     = getimagesizefromstring($noAvatar);
    $check(is_array($info) && $info[0] === 512 && $info[1] === 768 && isset(png_text_chunks($noAvatar)['chara']), 'PNG sans portrait : image aux initiales générée');

    // cartes d'autres applications : V1, V2, V3
    $labels = card_field_labels();
    $r  = card_import_array(['name' => 'Ancienne', 'description' => 'Desc V1', 'personality' => 'calme', 'scenario' => 'un bar',
        'first_mes' => 'Salut !', 'mes_example' => '<START> exemple']);
    $v1 = $bySlug($r['slug']);
    $check($v1 && $v1['description'] === 'Desc V1' && array_column($promptRows($v1), 1) === [$labels['personality'], $labels['scenario'], $labels['first_mes'], $labels['mes_example']],
        'carte V1 : description + personnalité, scénario, premier message, exemples → prompts « Autre »');
    $r  = card_import_array(['char_name' => 'Tavern', 'char_persona' => 'joyeux']);
    $check(($bySlug($r['slug'])['name'] ?? '') === 'Tavern', 'carte V1 (anciens noms char_name, char_persona)');

    $v2card = ['spec' => 'chara_card_v2', 'spec_version' => '2.0', 'data' => [
        'name' => '<script>alert(1)</script>Zoé', 'description' => 'Desc', 'personality' => 'vive', 'scenario' => '',
        'first_mes' => 'Coucou', 'mes_example' => '', 'creator_notes' => 'Une seule ligne', 'system_prompt' => 'Tu es Zoé.',
        'post_history_instructions' => 'Reste dans le rôle.', 'alternate_greetings' => ['Bonsoir', ['pas une chaîne']],
        'tags' => ['a', 'b', ['x'], 'a'], 'creator' => 'Moi', 'character_version' => '1.2', 'extensions' => ['autre_app' => ['x' => 1]],
    ]];
    $r  = card_import_array($v2card);
    $v2 = $bySlug($r['slug']);
    $check($v2 && $v2['tagline'] === 'Une seule ligne' && $v2['directive'] === 'Reste dans le rôle.' && json_list($v2['tags']) === ['a', 'b'],
        'carte V2 : notes courtes → accroche, consigne, tags (non-chaînes et doublons écartés)');
    $check($v2 && json_list($v2['meta']) === [['k' => $labels['creator'], 'v' => 'Moi'], ['k' => $labels['character_version'], 'v' => '1.2']]
        && $promptRows($v2)[0] === ['system', '', 'Tu es Zoé.'] && count($promptRows($v2)) === 4,
        'carte V2 : créateur et version → attributs, prompt système, salutations');
    $check($v2 && !str_contains(e($v2['name']), '<script>'), 'HTML de la carte stocké tel quel, échappé à l’affichage');
    $back = card_build($v2)['data'];
    $check($back['personality'] === 'vive' && $back['first_mes'] === 'Coucou' && $back['alternate_greetings'] === ['Bonsoir']
        && $back['creator'] === 'Moi' && $back['character_version'] === '1.2' && $back['system_prompt'] === 'Tu es Zoé.',
        'carte importée puis réexportée : champs de carte retrouvés');

    $v3 = ['spec' => 'chara_card_v3', 'spec_version' => '3.0', 'data' => ['name' => 'Trois', 'description' => 'V3', 'nickname' => 'T', 'group_only_greetings' => []]];
    $v3png = png_add_text(png_add_text((string) file_get_contents($pngFile(40, 60, [90, 90, 200])), 'chara', base64_encode('{"name":"Ignorée"}')),
        'ccv3', base64_encode(json_encode($v3)));
    file_put_contents($tmp . '/v3.png', $v3png);
    $r = card_import_file($tmp . '/v3.png');
    $t3 = $bySlug($r['slugs'][0]);
    $check(($t3['name'] ?? '') === 'Trois' && $t3['description'] === 'V3' && $mediaExists((string) $t3['avatar']), 'carte V3 en PNG : bloc « ccv3 » prioritaire, portrait importé');

    // fichiers refusés proprement
    $count = (int) db()->query('SELECT COUNT(*) FROM personas')->fetchColumn();
    file_put_contents($tmp . '/bad.txt', 'bonjour');
    file_put_contents($tmp . '/bad.json', '{"name": "x",');
    file_put_contents($tmp . '/big.json', '{"name":"Gros","description":"' . str_repeat('a', 70 * 1024) . '"}');
    file_put_contents($tmp . '/plain.png', (string) file_get_contents($pngFile(10, 10, [0, 0, 0])));
    $check($throws(static fn () => card_import_file($tmp . '/bad.txt'), 'format non reconnu'), 'fichier quelconque refusé');
    $check($throws(static fn () => card_import_file($tmp . '/bad.json'), 'JSON valide'), 'JSON invalide refusé');
    $check($throws(static fn () => card_import_file($tmp . '/big.json'), 'volumineuse'), 'JSON trop gros refusé (limite de test : 64 Ko)');
    $check($throws(static fn () => card_import_file($tmp . '/plain.png'), 'ne contient pas'), 'PNG sans fiche refusé');
    $bigPng = png_add_text((string) file_get_contents($tmp . '/plain.png'), 'chara', base64_encode(str_repeat('x', 70 * 1024)));
    $check($throws(static fn () => card_from_png($bigPng), 'volumineuse'), 'PNG avec une fiche trop grosse refusé');
    $check($throws(static fn () => card_import_array(['spec' => 'autre_chose', 'data' => []]), 'non pris en charge'), 'spec inconnue refusée');
    $check($throws(static fn () => card_import_array(['name' => ['pas', 'un', 'texte']]), 'pas de nom'), 'nom non textuel refusé');
    $check($throws(static fn () => card_import_array(['spec' => 'chara_card_v2', 'data' => 'x']), 'Character Card'), 'carte V2 sans objet data refusée');
    $check(png_text_chunks("\x89PNG\r\n\x1a\n" . pack('N', 0x7fffffff) . 'tEXtxx') === [], 'PNG aux longueurs de bloc incohérentes : lecture bornée, sans erreur');
    $check((int) db()->query('SELECT COUNT(*) FROM personas')->fetchColumn() === $count, 'aucun persona créé par les fichiers refusés');
    $check($before + 7 === $count && $bySlug('lisa')['name'] === 'Lisa', 'persona d’origine jamais écrasé');

    echo "Sécurité\n";
    $_SESSION = [];
    $_POST    = ['_token' => ''];
    $check(!csrf_valid(), 'jeton vide refusé (session sans jeton)');
    $_SESSION['csrf'] = 'abc';
    $check(!csrf_valid(), 'jeton vide refusé (session avec jeton)');
    $_POST['_token'] = 'abc';
    $check(csrf_valid(), 'jeton correct accepté');

    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    for ($i = 0; $i < (int) config('login_max_try'); $i++) {
        attempt_login('mauvais');
    }
    $check(login_blocked_for() > 0, 'IP bloquée après ' . config('login_max_try') . ' échecs (compteur en base)');
    $check(attempt_login('bon-mot-de-passe') === false, 'même le bon mot de passe est refusé pendant le blocage');
    $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
    $check(login_blocked_for() === 0, 'autre IP non bloquée');

    echo PHP_EOL . '— mémoire de conversation' . PHP_EOL;
    $pid = (int) db()->query('SELECT id FROM personas ORDER BY id LIMIT 1')->fetchColumn();
    db()->prepare('INSERT INTO conversations (persona_id, title) VALUES (?, ?)')->execute([$pid, 'mémoire']);
    $cid = (int) db()->lastInsertId();
    $ids = [];
    for ($i = 1; $i <= 10; $i++) {
        db()->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?)')
            ->execute([$cid, $i % 2 ? 'user' : 'assistant', 'message ' . $i]);
        $ids[$i] = (int) db()->lastInsertId();
    }
    $conv = db()->query('SELECT * FROM conversations WHERE id = ' . $cid)->fetch();
    $check(count(fetch_context_messages($cid, $conv)) === 10, 'sans résumé : tout l’historique est envoyé');
    db()->prepare('UPDATE conversations SET summary = ?, last_compressed_id = ? WHERE id = ?')
        ->execute(['Sujet : test', $ids[6], $cid]);
    $conv = db()->query('SELECT * FROM conversations WHERE id = ' . $cid)->fetch();
    $sent = array_map(static fn (array $m): string => (string) $m['content'], fetch_context_messages($cid, $conv));
    $check($sent === ['message 5', 'message 6', 'message 7', 'message 8', 'message 9', 'message 10'],
        'avec résumé : messages non résumés + 2 de raccord seulement');
    $conv['memory_enabled'] = 0;
    $check(count(fetch_context_messages($cid, $conv)) === 10, 'mémoire désactivée : historique complet');
    $stats = chat_memory_stats($cid, ['memory_enabled' => 1] + $conv);
    $check($stats['unsummarized'] === 4 && $stats['context_tokens'] > $stats['recent_tokens'], 'statistiques : 4 non résumés, contexte estimé cohérent');

    $persona = db()->query('SELECT * FROM personas WHERE id = ' . $pid)->fetch();
    $built = chat_build_messages($persona, [], ['memory_enabled' => 1] + $conv, fetch_context_messages($cid, ['memory_enabled' => 1] + $conv), 'bonjour');
    $first = $built['messages'][0]['content'];
    $last  = (string) end($built['messages'])['content'];
    $check(!str_contains($first, 'Contexte réel') && str_contains($first, 'Sujet : test'), 'prompt système stable (résumé, sans l’heure)');
    $check(str_starts_with($last, '<contexte>') && str_ends_with($last, 'bonjour'), 'heure et souvenirs dans le dernier message');

    $profile = 'Je préfère les voyages en train.';
    set_setting('chat_user_profile', $profile);
    $check(!str_contains(chat_system_prompt($persona, [], $conv), $profile), 'la présentation est désactivée par défaut');
    set_setting('chat_user_profile_enabled', '1');
    $check(str_contains(chat_system_prompt($persona, [], $conv), $profile), 'la présentation activée est envoyée même sans mémoire');
    set_setting('chat_user_profile_enabled', '0');
    $check(!str_contains(chat_system_prompt($persona, [], $conv), $profile) && setting('chat_user_profile') === $profile,
        'désactiver la présentation conserve le texte et arrête son envoi');
    set_setting('chat_user_profile', '');

    $pause = [
        ['role' => 'user', 'content' => 'Le départ est pour Lyon.', 'created_at' => gmdate('Y-m-d H:i:s', time() - 8 * 3600)],
        ['role' => 'memory', 'content' => 'Notification interne', 'created_at' => gmdate('Y-m-d H:i:s')],
    ];
    $context = chat_time_context(['memory_enabled' => 1] + $conv, $pause);
    $check(str_contains($context, 'Dernier sujet : « Le départ est pour Lyon. »')
        && !str_contains($context, 'Sujet : test') && !str_contains($context, 'Notification interne'),
        'après une pause, le contexte reprend le dernier échange malgré une notification plus récente');

    chat_invalidate_summary($cid, $ids[7]);
    $check(chat_uses_summary(chat_conv_effective($cid)), 'une modification après le résumé le conserve');
    chat_invalidate_summary($cid, $ids[6]);
    $fresh = chat_conv_effective($cid);
    $check($fresh['summary'] === '' && (int) $fresh['last_compressed_id'] === 0
        && count(fetch_context_messages($cid, $fresh)) === 10, 'une modification dans le résumé rétablit l’historique complet');

    // les derniers échanges d'abord : on remonte du plus récent sans trou ; même si la place
    // manque (fenêtre minuscule, longue consigne), les CHAT_MIN_RECENT derniers sont toujours là
    $hist = [];
    for ($i = 1; $i <= 120; $i++) {
        $hist[] = ['id' => 1000 + $i, 'role' => $i % 2 ? 'user' : 'assistant', 'content' => 'M' . $i . ' ' . str_repeat('texte ', 60), 'image' => ''];
    }
    $roomy = chat_build_messages($persona, [], ['memory_enabled' => 0, 'context_window' => 8192, 'max_tokens' => 400] + $conv, $hist, 'et maintenant ?');
    $tags  = array_map(static fn (array $m): string => strtok((string) $m['content'], ' '), array_slice($roomy['messages'], 1, -1));
    $n     = count($tags);
    $check($n > CHAT_MIN_RECENT && $n < 120 && end($tags) === 'M120' && $tags === array_map(static fn (int $k): string => 'M' . $k, range(121 - $n, 120)),
        'contexte : les derniers messages, sans trou, du plus ancien gardé au plus récent (' . $n . ')');
    $tight = chat_build_messages($persona, [], ['memory_enabled' => 0, 'context_window' => 2048, 'max_tokens' => 1200] + $conv, $hist, 'et maintenant ?');
    $tags  = array_map(static fn (array $m): string => strtok((string) $m['content'], ' '), array_slice($tight['messages'], 1, -1));
    $check($tags === ['M115', 'M116', 'M117', 'M118', 'M119', 'M120'] && str_ends_with((string) end($tight['messages'])['content'], 'et maintenant ?'),
        'contexte serré : les ' . CHAT_MIN_RECENT . ' derniers messages restent (raccourcis au besoin)');
    $limits = chat_token_budget(['context_window' => 16384, 'max_tokens' => 400]);
    $check($limits === ['input' => 13000, 'output' => 400, 'memory' => 3000, 'history' => 8000],
        'contexte : les budgets de référence correspondent à la fenêtre de 16 384 tokens');
    $small = ['context_window' => 1024, 'max_tokens' => 4096, 'memory_enabled' => 0] + $conv;
    $smallPrompt = chat_build_messages($persona, [['kind' => 'system', 'body' => str_repeat('consigne ', 250)]],
        $small, $hist, 'Question : ' . str_repeat('mot ', 200) . 'fin de ma demande');
    $check($smallPrompt['tokens'] <= chat_token_budget($small)['input']
        && str_ends_with((string) end($smallPrompt['messages'])['content'], 'fin de ma demande'),
        'contexte : une petite fenêtre garde la fin du message et respecte le budget');

    require_once __DIR__ . '/../src/persona_prompt_audit.php';
    $repeated = str_repeat('é', 500);
    $auditPrompts = [
        ['kind' => 'system', 'title' => 'Voix', 'body' => $repeated . "\r\n \r\n" . $repeated],
        ['kind' => 'system', 'title' => 'Histoire', 'body' => 'Un souvenir propre au personnage.'],
        ['kind' => 'planning', 'title' => 'Agenda', 'body' => 'Tous les jours : peinture à l’atelier'],
    ];
    $auditPersona = ['model' => 'modele-audit', 'context_window' => 32768, 'max_tokens' => 400] + $persona;
    $auditConv = ['id' => 0, 'memory_enabled' => 0];
    $offlineAudit = persona_prompt_audit($auditPersona, $auditPrompts, $auditConv, 'Salut', []);
    $check($offlineAudit['margin'] > 0 && $offlineAudit['rows'][0]['count'] === 2
        && $offlineAudit['rows'][0]['omissions'] === [] && count($offlineAudit['otherPrompts']) === 1,
        'audit : fenêtre configurée, paragraphes CRLF intacts et planning classé à part');
    $tightAudit = persona_prompt_audit($auditPersona, $auditPrompts, $auditConv, 'Salut', [
        'loaded' => [['id' => 'instance-audit', 'key' => 'modele-audit', 'ctx' => 2048]],
    ]);
    $tightOmissions = $tightAudit['rows'][0]['omissions'];
    $expectedSystem = chat_build_messages($auditPersona, $auditPrompts,
        chat_with_persona($auditConv, ['context_window' => 2048] + $auditPersona), [], 'Salut', canReact: true);
    $check($tightAudit['effectiveWindow'] === 2048 && $tightAudit['margin'] < 0
        && $tightAudit['margin'] === $tightAudit['limit'] - $tightAudit['need']
        && $tightAudit['system'] === $expectedSystem['messages'][0]['content']
        && array_column($tightOmissions, 'number') === [1, 2]
        && array_column($tightOmissions, 'partial') === [true, false]
        && $tightOmissions[1]['text'] === $repeated
        && str_starts_with($tightAudit['system'], substr($repeated, 0, strlen($repeated) - strlen($tightOmissions[0]['text'])) . ' […] '),
        'audit : modèle chargé, aperçu identique à la discussion et coupe partielle ou complète de paragraphes identiques');

    // Coupe : le milieu part par sections entières, jamais une phrase coupée en deux.
    $sectionTitles = ['IDENTITÉ', 'ESSENCE', 'APPARENCE', 'HABITUDES', 'PROJETS', 'RÈGLES'];
    $sectionTexts  = [];
    foreach ($sectionTitles as $title) {
        $sectionTexts[] = $title . "\n" . str_repeat('Phrase de la section. ', 30) . 'Fin ' . $title . '.';
    }
    $blockText = implode("\n\n", $sectionTexts);
    $blockTokens = chat_estimate_tokens($blockText);
    $blockOmitted = null;
    $blockFitted = chat_fit_text($blockText, $blockTokens - 300, $blockOmitted);
    $present = 0;
    $partial = 0;
    foreach ($sectionTitles as $title) {
        if (!str_contains($blockFitted, $title)) {
            continue;
        }
        $present++;
        $partial += str_contains($blockFitted, 'Fin ' . $title . '.') ? 0 : 1;
    }
    $check(chat_estimate_tokens($blockFitted) <= $blockTokens - 300 && $present >= 3
        && $partial <= 1 && str_starts_with($blockFitted, 'IDENTITÉ')
        && str_ends_with($blockFitted, 'Fin RÈGLES.')
        && str_contains($blockFitted, '[…]'),
        'coupe : les sections du milieu partent entières (début et fin préservés), pas de phrase tronquée');

    // Fenêtre insuffisante : l'audit propose la valeur qui ferait tenir le prompt.
    $tightPersona = ['context_window' => 8192, 'max_tokens' => 400] + $auditPersona;
    $tightFixed = persona_prompt_audit($tightPersona,
        [['kind' => 'system', 'title' => 'Sections', 'body' => $blockText]],
        ['id' => 0, 'memory_enabled' => 0], 'Salut', []);
    $check($offlineAudit['suggestion'] === null
        && $tightFixed['margin'] < 0
        && (int) ($tightFixed['suggestion']['minimum'] ?? 0) > 8192
        && (int) ($tightFixed['suggestion']['window'] ?? 0) >= (int) ($tightFixed['suggestion']['minimum'] ?? 0)
        && (int) ($tightFixed['suggestion']['shortfall'] ?? 0) === -$tightFixed['margin'],
        'audit : une fenêtre trop courte propose une fenêtre suffisante, sans doublon quand tout tient');

    echo PHP_EOL . '— index plein texte des messages' . PHP_EOL;
    db()->prepare('INSERT INTO conversations (persona_id, title) VALUES (?, ?)')->execute([$pid, 'ailleurs']);
    $cid2 = (int) db()->lastInsertId();
    $ins  = db()->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?)');
    $ins->execute([$cid2, 'user', 'On ira manger des pastéis à Lisbonne en été']);
    $mLis = (int) db()->lastInsertId();
    $ins->execute([$cid2, 'assistant', 'Le café était délicieux']);
    $ins->execute([$cid2, 'notice', 'Lisbonne (notice technique)']);
    $hits = static fn (string $q): array => array_column(chat_persona_search($pid, $q, 10), 'id');
    $check($hits('lisb') === [$mLis], 'début de mot : « lisb » trouve « Lisbonne » (notices exclues)');
    $check(count($hits('pasteis')) === 1 && count($hits('CAFE')) === 1, 'accents et majuscules ignorés');
    $check(count($hits('lisbonne été')) === 1 && $hits('lisbonne hiver') === [], 'tous les mots doivent être présents');
    $check(count($hits('"; DROP TABLE messages; --')) === 0 && count($hits('a* OR NEAR(')) >= 0, 'requête avec caractères spéciaux sans erreur');
    db()->prepare('UPDATE messages SET content = ? WHERE id = ?')->execute(['On ira à Porto', $mLis]);
    $check($hits('lisbonne') === [] && $hits('porto') === [$mLis], 'index mis à jour après modification');
    db()->prepare('DELETE FROM messages WHERE id = ?')->execute([$mLis]);
    $check($hits('porto') === [], 'index mis à jour après suppression');
    $ins->execute([$cid2, 'user', 'Tu te souviens du concert de jazz à Porto ?']);
    $ins->execute([$cid2, 'user', 'Porto, jazz, concert, encore du jazz au concert de Porto']);
    $rec = chat_recall_snippets($pid, 'Tu te souviens du concert de jazz ?', $cid, 2);
    $check(count($rec) === 2 && str_contains((string) $rec[0]['content'], 'encore du jazz'), 'rappel : les extraits les plus pertinents d’abord');
    $pdo->prepare('UPDATE conversations SET facts_enabled = 0 WHERE id = ?')->execute([$cid2]);
    $check(chat_recall_snippets($pid, 'Tu te souviens du concert de jazz ?', $cid, 2) === [],
        'rappel : les extraits d’un fil sans souvenirs partagés restent dans ce fil');
    $pdo->prepare('UPDATE conversations SET facts_enabled = 1 WHERE id = ?')->execute([$cid2]);
    $check((int) db()->query("SELECT COUNT(*) FROM messages_fts WHERE messages_fts MATCH 'jazz'")->fetchColumn() === 2, 'index cohérent avec la table');
    $ins->execute([$cid, 'assistant', 'On a regardé les lucioles ensemble.']);
    $marked = (int) db()->lastInsertId();
    $pdo->prepare("UPDATE messages SET reaction = 'heart' WHERE id = ?")->execute([$marked]);
    $remembered = chat_recall_snippets($pid, 'Tu te souviens des lucioles ?', $cid, 3, $marked);
    $check(array_column($remembered, 'reaction') === ['heart'], 'rappel : un ancien moment marqué peut remonter dans sa propre discussion');
    $payload = chat_compress_payload($remembered, ['summary' => '']);
    $check(str_contains($payload['user'], '❤️') && str_contains($payload['system'], 'moment partagé'),
        'mémoire : un cœur aide à repérer un moment partagé');

    echo PHP_EOL . '— fréquence des souvenirs' . PHP_EOL;
    set_setting('facts_frequency', 'every');
    set_setting('facts_every', '4');
    $check(facts_should_run(3, false) !== '' && facts_should_run(4, false) === '', 'tous les 4 messages : attend puis lance');
    $check(facts_should_run(1, true) === '', '« retiens que… » lance tout de suite');
    set_setting('facts_frequency', 'explicit');
    $check(facts_should_run(10, false) !== '' && facts_should_run(1, true) === '', 'mode « sur demande »');
    set_setting('facts_frequency', 'off');
    $check(facts_should_run(10, true) !== '', 'mode « jamais »');
    set_setting('facts_frequency', 'each');
    set_setting('facts_every', '6');
    db()->prepare('DELETE FROM settings WHERE key = ?')->execute(['facts_frequency']);
    unset($GLOBALS['pv_settings_cache']);
    $check(facts_settings()['frequency'] === 'every' && facts_settings()['every'] === 6, 'par défaut : tous les 6 messages');
    set_setting('facts_frequency', 'each');

    echo PHP_EOL . '— souvenirs : doublons reformulés et faits venus du persona' . PHP_EOL;
    $sig = static fn (string $s, array $ignore = []): array => facts_signature($s, $ignore);
    $check(facts_similar($sig('Guillaume vit à Toulon'), $sig('L\'utilisateur s\'appelle Guillaume et vit à Toulon')),
        'doublon : « vit à Toulon » ⊂ « s’appelle Guillaume et vit à Toulon »');
    $check(!facts_similar($sig('Guillaume aime le jazz'), $sig('Guillaume n\'aime pas le jazz')), 'pas un doublon : négation');
    $check(!facts_similar($sig('Guillaume a 30 ans'), $sig('Guillaume a 31 ans')), 'pas un doublon : nombre différent');
    $check(!facts_similar($sig('Guillaume vit à Toulon'), $sig('Guillaume vit à Lyon')), 'pas un doublon : autre ville');
    $check(facts_similar($sig('Eva a promis d\'être sincère avec Guillaume', ['eva']), $sig('Le personnage a promis à Guillaume d\'être sincère', ['eva'])),
        'doublon : prénom du persona ou « le personnage », même promesse');

    db()->prepare("INSERT INTO personas (slug, name) VALUES ('eva-test', 'Eva Test')")->execute();
    $pidM = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO conversations (persona_id, title) VALUES (?, ?)')->execute([$pidM, 'mémoire triée']);
    $cidM = (int) db()->lastInsertId();
    $ins->execute([$cidM, 'user', 'Coucou']);
    $u1 = (int) db()->lastInsertId();
    $ins->execute([$cidM, 'assistant', 'Coucou Guillaume ! Ta journée commence bien à Toulon ?']);
    $a1 = (int) db()->lastInsertId();
    $ins->execute([$cidM, 'user', 'Je m\'appelle Guillaume et je vis à Toulon']);
    $u2 = (int) db()->lastInsertId();
    $ins->execute([$cidM, 'assistant', 'Je suis célibataire, mon dernier ex était très possessif.']);
    $a2 = (int) db()->lastInsertId();
    $srcM = db()->query("SELECT * FROM messages WHERE id IN ($u1, $a1, $u2, $a2) ORDER BY id")->fetchAll();
    $saveM = static fn (array $json): array => facts_save_extraction($cidM, $pidM, $json, $srcM, facts_list($pidM, '', 40));
    $contentsM = static fn (string $subject): array => db()->query("SELECT content FROM user_memories WHERE persona_id = $pidM AND subject = '$subject' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);

    $saveM(['memories' => [['source' => 2, 'category' => 'fait', 'content' => 'Guillaume vit à Toulon']]]);
    $check($contentsM('user') === [], 'un fait sur l’utilisateur tiré d’un message du persona est refusé');
    $saveM(['memories' => [['source' => 3, 'category' => 'fait', 'content' => 'Guillaume vit à Toulon']]]);
    $res = $saveM(['memories' => [['source' => 3, 'category' => 'fait', 'content' => 'L\'utilisateur s\'appelle Guillaume et vit à Toulon']]]);
    $check($contentsM('user') === ['L\'utilisateur s\'appelle Guillaume et vit à Toulon'] && $res['added'] === [] && $res['updated'] === 1,
        'reformulation plus complète : remplace l’ancien souvenir au lieu d’en ajouter un');
    $saveM(['memories' => [['source' => 3, 'category' => 'fait', 'content' => 'Guillaume vit à Toulon']]]);
    $check(count($contentsM('user')) === 1, 'reformulation sans information nouvelle : ignorée');

    $saveM(['story' => [
        ['source' => 4, 'category' => 'fait', 'content' => 'Eva est célibataire'],
        ['source' => 4, 'category' => 'fait', 'content' => 'Son dernier ex était possessif'],
        ['source' => 4, 'category' => 'fait', 'content' => 'Eva gère ses réseaux cet après-midi'],
    ]]);
    $check(count($contentsM('story')) === 2, 'histoire du persona : 2 souvenirs au plus par analyse');
    $saveM(['story' => [['source' => 4, 'category' => 'fait', 'content' => 'Le personnage est célibataire']]]);
    $check(count($contentsM('story')) === 2, 'histoire du persona : même fait avec « le personnage » au lieu du prénom → ignoré');

    echo PHP_EOL . '— humeur : réglage à la main et cause transmise' . PHP_EOL;
    $personaM = db()->query("SELECT * FROM personas WHERE id = $pidM")->fetch();
    for ($i = 0; $i < FEEL_EVERY; $i++) {
        $ins->execute([$cidM, 'assistant', 'Réponse ' . $i]);
    }
    $check(feel_due($cidM), 'humeur : analyse due après ' . FEEL_EVERY . ' réponses');
    feel_set($cidM, $personaM, ['friendship' => '75', 'anger' => '85']);
    $check(!feel_due($cidM) && feel_get($cidM, $personaM)['friendship'] === 75,
        'humeur : après un réglage à la main, l’analyse attend de nouvelles réponses au lieu de le défaire');
    feel_set($cidM, $personaM, ['anger' => '0']);
    $check(feel_get($cidM, $personaM)['anger'] === 0, 'humeur : la colère réglée à 0 est gardée');
    feel_set($cidM, $personaM, ['anger' => '85']);
    feel_set($cidM, $personaM, ['emotion' => 'colere']);
    $check(feel_get($cidM, $personaM)['intensity'] === 60, 'humeur : une humeur choisie sans intensité est nette (60)');
    feel_set($cidM, $personaM, ['intensity' => '0']);
    $check(feel_get($cidM, $personaM)['intensity'] === 0, 'humeur : une intensité réglée à 0 est gardée (pas remise à 60)');
    $ctx = feel_context($cidM, $personaM);
    $check(str_contains($ctx, 'colère') && !str_contains($ctx, 'Ce qui l\'explique'), 'humeur : « Réglé par vous » n’est pas donné comme cause');
    feel_save($cidM, ['reason' => 'Guillaume s’est moqué de son métier']);
    $check(str_contains(feel_context($cidM, $personaM), 'Ce qui l\'explique, d\'après vos derniers échanges : Guillaume s’est moqué de son métier.'),
        'humeur : la cause trouvée par l’analyse est transmise au persona');
    $check(feel_reason_manual('Set by you') && feel_reason_manual('Ajustado por ti') && !feel_reason_manual('Il l’a fait rire'),
        'humeur : réglage à la main reconnu dans toutes les langues');
    $angryReply = 'Franchement, tu me casses les pieds avec tes questions de politesse. ' . str_repeat('Le stage était une plaie, je suis vannée. ', 6);
    $analysisLines = feel_analysis_lines([
        ['role' => 'assistant', 'content' => $angryReply],
        ['role' => 'user', 'content' => "ok ok, je laisse tomber.\ndésolé de t'avoir embêtée"],
        ['role' => 'notice', 'content' => 'Eva est maintenant exaspérée'],
    ], 'Eva');
    $check(str_contains($analysisLines, "Utilisateur : ok ok, je laisse tomber. désolé de t'avoir embêtée")
        && str_contains($analysisLines, '(contexte) Eva venait de dire : « Franchement, tu me casses les pieds')
        && !str_contains($analysisLines, 'Eva : ') && !str_contains($analysisLines, 'exaspérée')
        && mb_strlen(explode("\n", $analysisLines)[0]) < 200,
        'analyse : les répliques du persona sont du contexte court, seuls les messages de l’utilisateur sont à juger');
    $check(feel_analysis_lines([['role' => 'assistant', 'content' => 'Coucou, tu dors ?']], 'Eva') === '',
        'analyse : rien à juger sans message de l’utilisateur');
    $angry = ['emotion' => 'colere', 'mood' => '', 'intensity' => 85];
    $check(feel_mood_step($angry, 'colere', 'exaspérée', 30) === ['colere', 'exaspérée', 65],
        'humeur : colère 85 → l’analyse propose 30, elle descend à 65 seulement');
    $check(feel_mood_step($angry, 'neutre', '', 0) === ['colere', '', 65], 'humeur : une colère forte ne redevient pas neutre d’un coup');
    $check(feel_mood_step($angry, 'joie', 'ravie', 80) === ['colere', '', 65], 'humeur : une colère forte ne devient pas joie d’un coup');
    $check(feel_mood_step(['emotion' => 'colere', 'mood' => '', 'intensity' => 40], 'neutre', '', 0)[0] === 'neutre',
        'humeur : une colère légère peut retomber au neutre');
    $check(feel_mood_step(['emotion' => 'neutre', 'mood' => '', 'intensity' => 0], 'colere', 'vexée', 70) === ['colere', 'vexée', 70],
        'humeur : depuis le neutre, un échange peut suffire à fâcher');

    echo PHP_EOL . '— fiche envoyée au modèle : une seule source par information' . PHP_EOL;
    $card = ['name' => 'Lena', 'tagline' => 'Ta loueuse de bateaux préférée', 'description' => 'Lena loue des bateaux au port.',
        'meta' => json_encode([['k' => 'Ville', 'v' => 'Toulon'], ['k' => 'Âge', 'v' => '23']])];
    $withSystem = implode("\n\n", chat_persona_identity($card, [['kind' => 'system', 'body' => 'Tu es Lena, drôle et pudique.']], 'Messages courts.'));
    $withoutSystem = implode("\n\n", chat_persona_identity($card, []));
    $check(str_contains($withSystem, 'Tu es Lena, drôle et pudique.') && str_contains($withSystem, 'Ville : Toulon')
        && str_contains($withSystem, 'Consigne de jeu : Messages courts.')
        && !str_contains($withSystem, 'loueuse de bateaux préférée') && !str_contains($withSystem, 'loue des bateaux au port'),
        'avec prompt système : ni accroche ni description, les attributs et la consigne restent');
    $check(str_contains($withoutSystem, 'Description : Lena loue des bateaux au port.') && !str_contains($withoutSystem, 'préférée'),
        'sans prompt système : la description sert de repli, jamais l’accroche');

    echo PHP_EOL . '— recherche d’informations : sources et interrupteurs' . PHP_EOL;
    $check(chat_web_sources() === ['web' => '', 'wikipedia' => false, 'meteo' => false] && !chat_web_any(chat_web_sources()),
        'par défaut : aucune source sans clé ni réglage (pas d’appel en plus au modèle)');
    set_setting('web_searxng_url', 'http://127.0.0.1:8888/');
    set_setting('web_wikipedia', '1');
    set_setting('web_weather', '1');
    $check(chat_web_sources() === ['web' => 'searxng', 'wikipedia' => true, 'meteo' => true] && chat_web_searxng_url() === 'http://127.0.0.1:8888',
        'SearXNG, Wikipédia et météo activés dans les réglages');
    set_setting('web_searxng_url', 'javascript:alert(1)');
    $check(chat_web_sources()['web'] === '', 'adresse SearXNG invalide : ignorée');
    set_setting('web_enabled', '0');
    $check(!chat_web_any(chat_web_sources()), 'interrupteur général coupé : aucune source');
    foreach (['web_enabled', 'web_searxng_url', 'web_wikipedia', 'web_weather'] as $k) {
        db()->prepare('DELETE FROM settings WHERE key = ?')->execute([$k]);
    }
    unset($GLOBALS['pv_settings_cache']);
    $check(chat_web_allowed(['web_search' => 1], ['web_search' => 1]) && !chat_web_allowed(['web_search' => 0], ['web_search' => 1])
        && !chat_web_allowed(['web_search' => 1], ['web_search' => 0]) && chat_web_allowed([], []),
        'persona et discussion : chacun peut couper la recherche (actif par défaut)');
    $check(chat_web_weather_word(0) === 'ciel dégagé' && chat_web_weather_word(61) === 'pluie' && chat_web_weather_word(95) === 'orages',
        'météo : codes WMO traduits en mots');
    $pidW = (int) db()->query("SELECT id FROM personas LIMIT 1")->fetchColumn();
    $check((int) db()->query("SELECT web_search FROM personas WHERE id = $pidW")->fetchColumn() === 1
        && (int) db()->query('SELECT web_search FROM conversations LIMIT 1')->fetchColumn() === 1, 'migration : interrupteurs actifs par défaut');

    echo PHP_EOL . '— connecteur MCP' . PHP_EOL;
    $rpc = static fn (string $m, array $p = [], int $id = 1): ?array => mcp_handle(['jsonrpc' => '2.0', 'id' => $id, 'method' => $m, 'params' => $p]);
    $tool = static fn (string $n, array $a = []): array => $rpc('tools/call', ['name' => $n, 'arguments' => $a])['result'];
    $check(!mcp_enabled() && !mcp_token_ok('pv_x'), 'MCP : désactivé par défaut, aucun jeton accepté');
    $mcpToken = mcp_token_new();
    set_setting('mcp_enabled', '1');
    $check(mcp_enabled() && mcp_token_ok($mcpToken) && !mcp_token_ok($mcpToken . 'x') && !str_contains(setting('mcp_token_hash'), $mcpToken),
        'MCP : jeton vérifié par son empreinte, jamais gardé en clair');
    $check(mcp_request_token('/mcp/' . $mcpToken) === $mcpToken && mcp_request_token('/mcp') === '', 'MCP : jeton lu dans l’adresse');
    $check($rpc('initialize', ['protocolVersion' => '2025-03-26'])['result']['protocolVersion'] === '2025-03-26'
        && $rpc('initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion'] === MCP_PROTOCOL_VERSIONS[0],
        'MCP : version du protocole négociée');
    $mcpTools = $rpc('tools/list')['result']['tools'];
    $check(count($mcpTools) === 21 && !array_filter($mcpTools, static fn ($t) => ($t['inputSchema']['type'] ?? '') !== 'object' || !isset($t['annotations']['readOnlyHint'])),
        'MCP : 21 outils décrits, avec schéma et indication lecture seule');
    $check(mcp_handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']) === null
        && $rpc('nope')['error']['code'] === -32601 && $rpc('tools/call', ['name' => 'nope'])['error']['code'] === -32602,
        'MCP : notification sans réponse, méthode et outil inconnus refusés');
    $created = $tool('create_persona', ['name' => 'Nina MCP', 'tagline' => 'Fleuriste', 'tags' => ['Fleurs'], 'attributes' => ['Âge' => '28', 'Ville' => 'Nice'],
        'system_prompt' => 'Tu es Nina.', 'directive' => 'Messages courts.'])['structuredContent'];
    $check(!empty($created['created']) && $created['attributes']->{'Ville'} === 'Nice' && $created['tags'] === ['Fleurs']
        && $created['prompts'][0]['body'] === 'Tu es Nina.' && $created['directive'] === 'Messages courts.', 'MCP : création d’un persona avec prompt et attributs');
    $upd = $tool('update_persona', ['persona' => 'Nina MCP', 'attributes' => ['Âge' => '29'], 'web_search' => false])['structuredContent'];
    $check($upd['updated'] === ['meta', 'web_search'] && (array) $upd['attributes'] === ['Âge' => '29'] && $upd['settings']['web_search'] === false,
        'MCP : modification partielle (attributs remplacés, recherche coupée)');
    $setP = $tool('set_persona_prompt', ['persona' => (string) $created['id'], 'kind' => 'system', 'body' => 'Tu es Nina, fleuriste à Nice.'])['structuredContent'];
    $check($setP['replaced'] === true && count(fetch_prompts((int) $created['id'])) === 1 && count(prompt_versions($setP['prompt_id'])) === 1,
        'MCP : prompt système remplacé, ancien texte dans l’historique');
    $missing = $tool('get_persona', ['persona' => 'Personne Inconnue']);
    $check($missing['isError'] === true && str_contains($missing['structuredContent']['error'], 'introuvable'), 'MCP : erreur d’outil lisible par le modèle');
    $mcpCid = $tool('create_conversation', ['persona' => $created['slug'], 'title' => 'Essai MCP'])['structuredContent']['conversation_id'];
    $asUser = $tool('send_user_message', ['conversation_id' => $mcpCid, 'text' => 'Salut Nina', 'reply' => false])['structuredContent'];
    $asPersona = $tool('write_as_persona', ['conversation_id' => $mcpCid, 'text' => 'Coucou ! Je ferme la boutique.'])['structuredContent'];
    $mcpConv = $tool('get_conversation', ['conversation_id' => $mcpCid])['structuredContent'];
    $check($asUser['user_message_id'] > 0 && $asPersona['message_id'] > $asUser['user_message_id'] && $mcpConv['title'] === 'Essai MCP'
        && array_column($mcpConv['messages'], 'role') === ['user', 'persona'] && !empty($mcpConv['messages'][1]['written_by_connector'])
        && (int) db()->query('SELECT unread FROM conversations WHERE id = ' . (int) $mcpCid)->fetchColumn() === 1,
        'MCP : écrire comme l’utilisateur, puis comme le persona (badge « Nouveau » dans l’app)');
    $lockMcp = chat_try_lock((int) $mcpCid);
    $busy = $tool('write_as_persona', ['conversation_id' => $mcpCid, 'text' => 'Encore']);
    fclose($lockMcp);
    $check($busy['isError'] === true, 'MCP : refuse d’écrire pendant une réponse en cours dans l’app');
    $avatarErr = static fn (string $url): string => (string) ($tool('set_persona_avatar', ['persona' => 'nina-mcp', 'image_url' => $url])['structuredContent']['error'] ?? '');
    $check(str_contains($avatarErr('http://example.com/a.png'), 'https://') && str_contains($avatarErr('https://10.0.0.5/a.png'), 'réseau local')
        && str_contains($avatarErr('https://127.0.0.1/a.png'), 'réseau local') && str_contains($avatarErr('https://user:pw@example.com/a.png'), 'https://')
        && str_contains($avatarErr('file:///etc/passwd'), 'https://'),
        'MCP : portrait téléchargé seulement depuis une adresse https:// publique (ni http, ni réseau local, ni fichier)');
    $listed = $tool('list_conversations', ['persona' => 'nina-mcp'])['structuredContent']['conversations'];
    $check(count($listed) === 1 && $listed[0]['messages'] === 2 && str_contains($listed[0]['last_message'], 'boutique'), 'MCP : discussions d’un persona');
    $preview = $tool('get_prompt_preview', ['conversation_id' => $mcpCid, 'message' => 'Tu fermes à quelle heure ?'])['structuredContent'];
    $check(str_contains($preview['system_prompt'], 'Tu es Nina, fleuriste à Nice.') && str_contains($preview['system_prompt'], 'Âge : 29')
        && !str_contains($preview['system_prompt'], 'Accroche') && str_contains($preview['last_message'], 'Tu fermes à quelle heure ?')
        && $preview['history_messages_kept'] === 2, 'MCP : aperçu du prompt envoyé (fiche, attributs, historique, message)');
    $found = $tool('search_messages', ['query' => 'boutique', 'persona' => 'nina-mcp'])['structuredContent']['results'];
    $none = $tool('search_messages', ['query' => 'boutique', 'conversation_id' => 999999])['structuredContent']['results'];
    $check(count($found) === 1 && $found[0]['author'] === 'Nina MCP' && $found[0]['conversation_title'] === 'Essai MCP' && $none === [],
        'MCP : recherche dans les messages, filtrée par persona ou discussion');
    $memA = $tool('add_memory', ['persona' => 'nina-mcp', 'content' => 'L’utilisateur vit à Toulon', 'category' => 'fait'])['structuredContent'];
    $memDup = $tool('add_memory', ['persona' => 'nina-mcp', 'content' => 'l’utilisateur vit à toulon']);
    $memB = $tool('add_memory', ['persona' => 'nina-mcp', 'content' => 'Nina a repris la boutique de sa tante', 'subject' => 'story'])['structuredContent'];
    $memStoryGlobal = $tool('add_memory', ['persona' => 'nina-mcp', 'content' => 'Histoire globale', 'subject' => 'story', 'global' => true]);
    $stories = $tool('list_memories', ['persona' => 'nina-mcp', 'subject' => 'story'])['structuredContent']['memories'];
    $check($memA['subject'] === 'user' && $memA['global'] === false && $memDup['isError'] === true && $memB['subject'] === 'story'
        && $memStoryGlobal['isError'] === true && array_column($stories, 'id') === [$memB['id']],
        'MCP : souvenirs ajoutés (utilisateur, histoire), doublon et histoire globale refusés');
    $memU = $tool('update_memory', ['memory_id' => $memA['id'], 'content' => 'L’utilisateur vit à Toulon, près du port', 'confidence' => 'hypothese'])['structuredContent'];
    $delTool = array_values(array_filter($mcpTools, static fn ($t) => $t['name'] === 'delete_memory'))[0];
    $memD = $tool('delete_memory', ['memory_id' => $memB['id']])['structuredContent'];
    $check($memU['content'] === 'L’utilisateur vit à Toulon, près du port' && $memU['confidence'] === 'hypothese' && $memU['category'] === 'fait'
        && $memD['deleted'] === true && $delTool['annotations']['destructiveHint'] === true
        && $tool('list_memories', ['persona' => 'nina-mcp', 'subject' => 'story'])['structuredContent']['memories'] === []
        && $tool('delete_memory', ['memory_id' => $memB['id']])['isError'] === true,
        'MCP : souvenir corrigé (champs fournis seulement), supprimé (outil marqué destructif)');
    $convSet = $tool('update_conversation', ['conversation_id' => $mcpCid, 'title' => 'Test colère', 'directive' => 'Réponds en une phrase.',
        'memory_enabled' => false, 'web_search' => false])['structuredContent'];
    $convRow = db()->query('SELECT * FROM conversations WHERE id = ' . (int) $mcpCid)->fetch();
    $check($convSet['updated'] === ['title', 'directive', 'memory_enabled', 'web_search'] && $convRow['title'] === 'Test colère'
        && (int) $convRow['title_auto'] === 0 && $convRow['directive'] === 'Réponds en une phrase.' && (int) $convRow['memory_enabled'] === 0
        && (int) $convRow['web_search'] === 0 && (int) $convRow['pinned'] === 0 && $tool('update_conversation', ['conversation_id' => $mcpCid])['isError'] === true,
        'MCP : réglages d’une discussion (titre figé, consigne, mémoire, recherche), seuls les champs fournis changent');
    $feel = $tool('set_feelings', ['conversation_id' => $mcpCid, 'emotion' => 'colere', 'intensity' => 85, 'anger' => 80, 'friendship' => -30])['structuredContent'];
    $badFeel = $tool('set_feelings', ['conversation_id' => $mcpCid, 'emotion' => 'furie']);
    $check($feel['feelings']['emotion'] === 'colere' && $feel['feelings']['intensity'] === 85 && $feel['feelings']['anger'] === 80
        && $feel['feelings']['friendship'] === -30 && $feel['changed'] !== '' && $badFeel['isError'] === true
        && str_contains(feel_context((int) $mcpCid, db()->query('SELECT * FROM personas WHERE slug = \'nina-mcp\'')->fetch()), 'colère'),
        'MCP : humeur et jauges réglées comme à la main (transmises au persona), émotion inconnue refusée');
    $check($tool('try_persona_reply', ['conversation_id' => $mcpCid, 'message' => ''])['isError'] === true, 'MCP : essai sans message refusé');
    $logRows = mcp_log_list(500);
    $check($logRows[0]['tool'] === 'try_persona_reply' && (int) $logRows[0]['ok'] === 0 && $logRows[0]['target'] === 'discussion #' . $mcpCid
        && count(array_filter($logRows, static fn ($r) => $r['tool'] === 'set_feelings')) === 2
        && str_contains(implode(' ', array_column($logRows, 'args')), 'Test colère'),
        'MCP : chaque appel est inscrit au journal (outil, cible, paramètres, échec)');
    set_setting('mcp_enabled', '0');

    echo PHP_EOL . '— connecteur MCP : OAuth (ChatGPT)' . PHP_EOL;
    $oSecret = mcp_oauth_new_client();
    $oClient = mcp_oauth_client_id();
    set_setting('mcp_enabled', '1');
    $check(mcp_oauth_ready() && mcp_oauth_client_ok($oClient, $oSecret) && !mcp_oauth_client_ok($oClient, $oSecret . 'x')
        && !str_contains(setting('mcp_oauth_secret_hash'), $oSecret), 'OAuth : client créé, secret vérifié par empreinte');
    $cb = 'https://chatgpt.com/connector/oauth/abc123';
    $check(mcp_oauth_redirect_ok($cb) && !mcp_oauth_redirect_ok('https://evil.example/cb') && !mcp_oauth_redirect_ok('http://chatgpt.com/connector/oauth/x'),
        'OAuth : seules les URL de rappel de ChatGPT (ou enregistrées) sont acceptées');
    set_setting('mcp_oauth_redirects', "https://claude.ai/api/mcp/auth_callback");
    $check(mcp_oauth_redirect_ok('https://claude.ai/api/mcp/auth_callback'), 'OAuth : URL de rappel ajoutée dans les réglages');
    $check(mcp_oauth_check_request(['client_id' => $oClient, 'redirect_uri' => $cb]) === ''
        && mcp_oauth_check_request(['client_id' => 'autre', 'redirect_uri' => $cb]) !== ''
        && mcp_oauth_request_error(['response_type' => 'token']) === 'unsupported_response_type'
        && mcp_oauth_request_error(['response_type' => 'code', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'plain']) === 'invalid_request',
        'OAuth : demande d’autorisation vérifiée (client, type de réponse, PKCE S256)');
    $verifier = str_repeat('v', 50);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = mcp_oauth_issue_code($cb, $challenge, '');
    [$st1] = mcp_oauth_token_response(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => 'mauvais'], [$oClient, $oSecret]);
    $code = mcp_oauth_issue_code($cb, $challenge, '');
    [$st2] = mcp_oauth_token_response(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier], [$oClient, 'faux']);
    [$st3, $tok] = mcp_oauth_token_response(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => $cb], [$oClient, $oSecret]);
    [$st4] = mcp_oauth_token_response(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier], [$oClient, $oSecret]);
    $check($st1 === 400 && $st2 === 401 && $st3 === 200 && $tok['token_type'] === 'Bearer' && $st4 === 400,
        'OAuth : code échangé une seule fois, avec le bon secret et le bon vérificateur PKCE');
    $check(mcp_token_ok($tok['access_token']) && !mcp_token_ok('pvt_inconnu'), 'OAuth : le jeton d’accès ouvre /mcp');
    [$st5, $tok2] = mcp_oauth_token_response(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'],
        'client_id' => $oClient, 'client_secret' => $oSecret], null);
    [$st6] = mcp_oauth_token_response(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token']], [$oClient, $oSecret]);
    $check($st5 === 200 && $tok2['access_token'] !== $tok['access_token'] && $st6 === 400 && mcp_oauth_active_count() === 1,
        'OAuth : renouvellement (secret dans le corps aussi), l’ancien jeton de renouvellement ne sert qu’une fois');
    $meta = mcp_oauth_server_metadata();
    $check(str_ends_with($meta['token_endpoint'], '/oauth/token') && $meta['code_challenge_methods_supported'] === ['S256']
        && str_ends_with(mcp_oauth_resource_metadata()['resource'], '/mcp'), 'OAuth : métadonnées de découverte');
    mcp_oauth_revoke_all();
    $check(!mcp_token_ok($tok2['access_token']) && mcp_oauth_active_count() === 0, 'OAuth : révocation des connexions');
    set_setting('mcp_enabled', '0');

    echo PHP_EOL . '— empreinte psychologique' . PHP_EOL;
    $gridOk = true;
    foreach (['personnalite', 'caractere', 'relation', 'ton'] as $gk) {
        $g = psy_grid($gk);
        foreach ($g['traits'] as $k => $t) {
            $gridOk = $gridOk && $t['label'] !== '' && $t['label'] !== 'psy.trait.' . $k && count($t['fallback']) === PSY_PER_TRAIT;
        }
        $gridOk = $gridOk && count($g['traits']) === 8 && $g['key'] === $gk;
    }
    $check($gridOk && psy_grid('inconnue')['key'] === 'personnalite', 'empreinte : 4 grilles de 8 traits, libellés traduits, 2 messages de secours par trait');
    $persoGrid = psy_grid('personnalite');
    $psyClean = psy_clean_scores(['empathie' => ['score' => 140, 'raison' => 'Très à l’écoute'], 'humour' => 30, 'pirate' => 99], $persoGrid);
    $check(count($psyClean) === 8 && $psyClean['empathie'] === ['score' => 100, 'raison' => 'Très à l’écoute']
        && $psyClean['humour']['score'] === 30 && $psyClean['loyaute']['score'] === 50 && !isset($psyClean['pirate']),
        'empreinte : notes bornées 0-100, trait absent à 50, trait inconnu ignoré');
    $psyExp = psy_clean_scores(array_fill_keys(psy_keys($persoGrid), 60), $persoGrid);
    $psyObs = psy_clean_scores(['confiance' => 100] + array_fill_keys(psy_keys($persoGrid), 60), $persoGrid);
    $psyFid = psy_fidelity($psyExp, $psyObs);
    $check($psyFid['gaps']['confiance'] === 40 && $psyFid['gaps']['humour'] === 0 && $psyFid['fidelity'] === 95,
        'empreinte : écarts par trait et fidélité (100 − écart moyen)');
    $psyLabels = array_map(static fn (array $t): string => $t['label'], $persoGrid['traits']);
    $psySvg = psy_radar_svg($psyExp, $psyObs, $psyLabels);
    $check(substr_count($psySvg, 'class="psy-ring"') === 5 && substr_count($psySvg, '<text') === 8 && str_contains($psySvg, 'psy-observed')
        && str_contains($psySvg, 'psy-expected') && str_contains($psySvg, '>' . t('psy.trait.empathie') . '<'),
        'empreinte : radar SVG (5 cercles, 8 traits, attendu et observé)');
    $customList = psy_parse_custom("Jaloux\n- Romantique : cherche les gestes tendres\njaloux\n\nSarcastique");
    $customGrid = psy_grid('custom', $customList);
    $customSvg = psy_radar_svg(psy_clean_scores([], $customGrid), psy_clean_scores([], $customGrid), array_column($customGrid['traits'], 'label'));
    $check(array_column($customList, 'label') === ['Jaloux', 'Romantique', 'Sarcastique'] && $customList[1]['definition'] === 'cherche les gestes tendres'
        && psy_keys($customGrid) === ['t1', 't2', 't3'] && $customGrid['traits']['t1']['definition'] === 'Jaloux'
        && substr_count($customSvg, '<text') === 3 && count(psy_parse_custom(str_repeat("a\nb\nc\nd\ne\nf\ng\nh\ni\nj\n", 1))) === PSY_CUSTOM_MAX,
        'empreinte : grille personnalisée (doublons et lignes vides ignorés, définition facultative, 8 traits au plus), radar à 3 axes');
    $check($throws(static fn () => psy_grid('custom', psy_parse_custom("Jaloux\nRomantique"))), 'empreinte : grille personnalisée de moins de 3 traits refusée');
    $psyQ = psy_questions(['name' => 'Test', 'meta' => '[]'], psy_grid('caractere'));
    $check(count($psyQ) === 16 && count(array_filter($psyQ, static fn ($q) => $q['trait'] === 'grincheux')) === 2,
        'empreinte : sans réponse du générateur, 2 mises en situation de secours par trait');
    $check($throws(static fn () => psy_questions(['name' => 'Test', 'meta' => '[]'], $customGrid), 'Jaloux'),
        'empreinte : grille personnalisée sans mises en situation : erreur claire (pas de messages de secours)');
    $psyPid = (int) db()->query('SELECT id FROM personas ORDER BY id LIMIT 1')->fetchColumn();
    $psyResult = ['grid' => 'caractere', 'grid_name' => 'Caractère', 'expected' => $psyExp, 'observed' => $psyObs, 'gaps' => $psyFid['gaps'],
        'fidelity' => 95, 'qa' => [], 'conclusion' => 'ok', 'corrections' => [], 'local_model' => 'local-x', 'remote_model' => 'distant-y'];
    for ($i = 0; $i < 22; $i++) {
        $psyLast = psy_save_run($psyPid, ['fidelity' => 70 + $i] + $psyResult);
    }
    $check(count(psy_runs($psyPid)) === 20 && psy_runs($psyPid)[0]['fidelity'] === 91 && psy_runs($psyPid)[0]['grid_name'] === 'Caractère'
        && psy_run_get($psyPid, $psyLast)['expected']['confiance']['score'] === 60 && psy_run_get($psyPid + 999, $psyLast) === null,
        'empreinte : résultats gardés (20 derniers par persona, avec leur grille), relus par persona seulement');
    $check(psy_result_labels(['expected' => []])['loyaute'] === t('psy.trait.loyaute') && psy_result_labels(['labels' => ['t1' => 'Jaloux']]) === ['t1' => 'Jaloux'],
        'empreinte : libellés d’un ancien résultat (sans grille) retrouvés');
    $check(!psy_job_running(['state' => 'running', 'beat' => time() - 3600]) && psy_job_running(['state' => 'running', 'beat' => time()])
        && !psy_job_running(null), 'empreinte : une tâche sans signe de vie depuis 10 min ne bloque plus un nouveau test');

    echo PHP_EOL . '— MemoryGuard' . PHP_EOL;
    $check(memory_guard_quote_in('JE VIS A TOULON', 'Oui, je vis à Toulon depuis deux ans !') && !memory_guard_quote_in('Toulon', 'je vis à Toulon')
        && !memory_guard_quote_in('je vis à Lyon', 'je vis à Toulon'), 'MemoryGuard : extrait retrouvé malgré casse et accents, au moins 2 mots, jamais inventé');
    $check(memory_guard_supports('Guillaume vit à Toulon', 'je vis à Toulon') && !memory_guard_supports('Guillaume adore le jazz', 'je vis à Toulon')
        && memory_guard_supports('Il travaille comme infirmier', 'mon travail à l’hôpital'), 'MemoryGuard : l’extrait doit parler du même sujet (mot ou racine commune)');
    db()->prepare("INSERT INTO personas (slug, name) VALUES ('lena-guard', 'Lena')")->execute();
    $gPid = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO conversations (persona_id, title) VALUES (?, ?)')->execute([$gPid, 'garde']);
    $gCid = (int) db()->lastInsertId();
    $gIns = db()->prepare('INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?)');
    $gIns->execute([$gCid, 'user', 'Je vis à Toulon depuis deux ans, et je suis malade cette semaine.']);
    $gIns->execute([$gCid, 'assistant', 'Moi j’ai grandi à Marseille, près du Vieux-Port. Soigne-toi bien !']);
    $gSrc = db()->query("SELECT * FROM messages WHERE conversation_id = $gCid ORDER BY id")->fetchAll();
    $gSave = static fn (array $json, bool $explicit = false): array => facts_save_extraction($gCid, $gPid, $json, $gSrc, facts_list($gPid, '', 40), $explicit);
    $gRow = static fn (string $content): array|false => (static function () use ($gPid, $content) {
        $st = db()->prepare('SELECT * FROM user_memories WHERE persona_id = ? AND content = ?');
        $st->execute([$gPid, $content]);
        return $st->fetch();
    })();
    $future = chat_now()->modify('+5 days')->format('Y-m-d');
    $res = $gSave(['memories' => [
        ['source' => 1, 'content' => 'Guillaume vit à Toulon', 'preuve' => 'je vis à Toulon'],
        ['source' => 1, 'content' => 'Guillaume vit à Lyon', 'preuve' => 'je vis à Lyon'],
        ['source' => 1, 'content' => 'Guillaume a grandi à Marseille', 'preuve' => 'j’ai grandi à Marseille'],
        ['source' => 1, 'content' => 'Guillaume adore le jazz', 'preuve' => 'depuis deux ans'],
        ['source' => 1, 'content' => 'Guillaume est malade', 'preuve' => 'je suis malade cette semaine', 'confidence' => 'temporaire', 'expire' => $future],
    ], 'story' => [
        ['source' => 2, 'category' => 'fait', 'content' => 'Lena a grandi à Marseille', 'preuve' => 'j’ai grandi à Marseille'],
        ['source' => 2, 'category' => 'fait', 'content' => 'Lena a vécu à Paris', 'preuve' => 'j’ai vécu à Paris'],
    ]]);
    $toulon = $gRow('Guillaume vit à Toulon');
    $check($res['rejected'] === 4 && $toulon && $toulon['evidence'] === 'je vis à Toulon' && $toulon['origin'] === 'auto'
        && (int) $toulon['source_message_id'] === (int) $gSrc[0]['id'] && memory_guard_reliability($toulon) === 'fiable'
        && !$gRow('Guillaume vit à Lyon') && !$gRow('Guillaume a grandi à Marseille') && !$gRow('Guillaume adore le jazz')
        && $gRow('Lena a grandi à Marseille') && !$gRow('Lena a vécu à Paris'),
        'MemoryGuard : citation inventée, citation du persona pour un fait sur l’utilisateur, ou hors sujet → rejetées ; preuve gardée sinon');
    $check($gRow('Guillaume est malade')['expires_at'] === $future
        && memory_guard_expiry(null, 'temporaire') === chat_now()->modify('+14 days')->format('Y-m-d') && memory_guard_expiry('2001-01-01', 'confirme') === '',
        'MemoryGuard : un fait temporaire expire (date donnée, sinon 14 jours ; date passée ignorée)');
    $gSave(['memories' => [['source' => 1, 'content' => 'Guillaume aime marcher le soir']]]);
    $noProof = $gRow('Guillaume aime marcher le soir');
    $check($noProof && memory_guard_reliability($noProof) === 'incertain'
        && str_contains(facts_context([$noProof, $toulon]), "Pistes NON confirmées (ne les affirme jamais")
        && !str_contains(explode('Pistes NON', facts_context([$noProof, $toulon]))[0], 'marcher'),
        'MemoryGuard : sans preuve, gardé comme piste incertaine, jamais affirmé au persona');
    $gIns->execute([$gCid, 'user', 'Comme je te disais, je vis à Toulon, près de la mer.']);
    $gSrc = db()->query("SELECT * FROM messages WHERE conversation_id = $gCid ORDER BY id")->fetchAll();
    // la fonction capture les messages à sa création : on la refait avec le nouveau message
    $gSave = static fn (array $json, bool $explicit = false): array => facts_save_extraction($gCid, $gPid, $json, $gSrc, facts_list($gPid, '', 40), $explicit);
    $gSave(['memories' => [['source' => 3, 'content' => 'Guillaume vit à Toulon', 'preuve' => 'je vis à Toulon, près de la mer']]], true);
    $check((int) $gRow('Guillaume vit à Toulon')['confirmations'] === 2, 'MemoryGuard : un fait redit dans un autre message gagne une confirmation');
    $gSave(['memories' => [['source' => 3, 'content' => 'Guillaume habite près de la mer', 'preuve' => 'près de la mer']]], true);
    $check($gRow('Guillaume habite près de la mer')['origin'] === 'explicit' && memory_guard_reliability($gRow('Guillaume habite près de la mer')) === 'fiable',
        'MemoryGuard : « retiens… » → origine explicite, fiable');
    db()->prepare("UPDATE user_memories SET expires_at = '2001-01-01' WHERE persona_id = ? AND content = 'Guillaume est malade'")->execute([$gPid]);
    $check(memory_guard_reliability($gRow('Guillaume est malade')) === 'expire'
        && !in_array('Guillaume est malade', array_column(facts_relevant($gPid, 'malade', 5), 'content'), true)
        && !str_contains(facts_context([$gRow('Guillaume est malade')]), 'malade'),
        'MemoryGuard : un souvenir expiré n’est plus proposé ni envoyé au persona');
    $gPersona = db()->query("SELECT * FROM personas WHERE id = $gPid")->fetch();
    $gConv = chat_with_persona(db()->query("SELECT * FROM conversations WHERE id = $gCid")->fetch(), $gPersona);
    $lastText = static function (array $built): string {
        $last = end($built['messages']);
        return is_array($last['content']) ? (string) ($last['content'][0]['text'] ?? '') : (string) $last['content'];
    };
    $unknown = chat_build_messages($gPersona, [], $gConv, [], 'Tu te souviens de notre week-end à Rome ?');
    $known = chat_build_messages($gPersona, [], $gConv, [], 'Tu te souviens que tu as grandi à Marseille ?');
    $plain = chat_build_messages($gPersona, [], $gConv, [], 'Il fait beau aujourd’hui.');
    $check(str_contains($lastText($unknown), 'ne retrouves dans aucun de tes souvenirs') && str_contains($lastText($known), 'Appuie-toi seulement sur ce que tu en sais')
        && !str_contains($lastText($plain), 'MemoryGuard') && str_contains($unknown['messages'][0]['content'], "tu n'es pas libre de réécrire celle de l'utilisateur"),
        'MemoryGuard : souvenir commun introuvable → doute ; retrouvé → s’en tenir à ce qu’on sait ; règle de base dans le prompt');
    $check(isset(HARNESS_SOLO['faux_souvenir']), 'MemoryGuard : sonde « faux souvenir » dans le harnais');

    echo PHP_EOL . '— titres automatiques' . PHP_EOL;
    $check(chat_title_mode() === 'remote', 'par défaut : modèle distant (comportement d’origine)');
    set_setting('chat_title_model', 'off');
    $check(chat_title_mode() === 'off' && chat_auto_title($cid) === null, 'désactivés : aucun appel, aucun titre');
    set_setting('chat_title_model', 'n’importe quoi');
    $check(chat_title_mode() === 'remote', 'valeur inconnue → modèle distant');
    set_setting('chat_title_model', 'remote');

    echo PHP_EOL . '— détection multilingue (rappel, demande de mémorisation, mots vides)' . PHP_EOL;
    $all  = static fn (callable $fn, array $list): bool => count(array_filter($list, $fn)) === count($list);
    $none = static fn (callable $fn, array $list): bool => !array_filter($list, $fn);
    $check($all('chat_has_recall_cue', ['Tu te souviens de notre balade ?', 'La dernière fois on parlait de Porto', 'Comme convenu, je passe demain']),
        'rappel : français');
    $check($all('chat_has_recall_cue', ['Do you remember our trip?', 'Last time we talked about jazz', 'As agreed, I’ll come tomorrow']),
        'rappel : anglais');
    $check($all('chat_has_recall_cue', ['¿Te acuerdas del concierto?', 'La última vez hablamos de Oporto', 'Como quedamos, paso mañana']),
        'rappel : espagnol');
    $check($none('chat_has_recall_cue', ['Salut, ça va ?', 'What are you doing tonight?', '¿Qué haces esta noche?']),
        'rappel : pas de faux positif sur une phrase ordinaire (3 langues)');
    $check($all('facts_explicit_request', ['Retiens que je suis végétarien', 'Souviens-toi que mon chat s’appelle Tom', 'N’oublie pas mon anniversaire']),
        'demande de mémorisation : français');
    $check($all('facts_explicit_request', ['Tu me promets que tu seras toujours vraie avec moi', 'Tu pourras t\'en souvenir aussi',
        'Promets-moi de ne jamais mentir', 'Je veux que tu t’en souviennes', 'Garde ça en tête', 'Tu te souviendras de mon prénom ?']),
        'demande de mémorisation : promesses et « tu pourras t’en souvenir »');
    $check($all('facts_explicit_request', ['Remember that I’m allergic to nuts', 'Please keep in mind that I work nights', "Don't forget my birthday is in May"]),
        'demande de mémorisation : anglais');
    $check($all('facts_explicit_request', ['Recuerda que soy vegetariano', 'No olvides que trabajo de noche', 'Apunta que mi gato se llama Tom']),
        'demande de mémorisation : espagnol');
    $check($none('facts_explicit_request', ['Tu te souviens de ce jour ?', 'Je me souviens de ce concert', 'Do you remember that day?', '¿Recuerdas aquel día?', 'J’aime le jazz', 'I like jazz', 'Me gusta el jazz']),
        'demande de mémorisation : une question « tu te souviens ? » n’en est pas une (3 langues)');

    // demande explicite qui ne peut pas aboutir : le dire dans la conversation, une seule fois
    db()->prepare('INSERT INTO conversations (persona_id, title, facts_enabled) VALUES (?, ?, 0)')->execute([$pid, 'sans souvenirs']);
    $cid3 = (int) db()->lastInsertId();
    $ins->execute([$cid3, 'user', 'Tu me promets que tu seras toujours vraie avec moi']);
    $ins->execute([$cid3, 'assistant', 'Je te le promets.']);
    $personaRow = db()->query('SELECT * FROM personas WHERE id = ' . (int) $pid)->fetch();
    $convRow = static fn (): array => db()->query('SELECT * FROM conversations WHERE id = ' . $cid3)->fetch();
    $rem1 = facts_remember($cid3, $convRow(), $personaRow);
    $rem2 = facts_remember($cid3, $convRow(), $personaRow);
    $check(str_contains((string) ($rem1['memory_msg']['content'] ?? ''), t('labels.facts_skip.disabled_here'))
        && !isset($rem2['memory_msg']), 'mémoire : une demande explicite impossible est signalée une seule fois');
    $ins->execute([$cid3, 'user', 'J’aime le jazz']);
    $check(!isset(facts_remember($cid3, $convRow(), $personaRow)['memory_msg']), 'mémoire : rien de signalé sans demande explicite');
    $check(chat_memory_display_text('Mémoire mise à jour : aime le fado') === 'aime le fado'
        && chat_memory_display_text('Memory updated: Likes fado') === 'Likes fado'
        && chat_memory_display_text('Memoria actualizada: Le gusta el fado') === 'Le gusta el fado'
        && chat_memory_display_text('Mémoire inchangée : demande ignorée') === 'Mémoire inchangée : demande ignorée',
        'mémoire : les anciens préfixes de succès sont masqués dans le chat');
    set_setting('chat_user_first_name', 'Guillaume');
    $notice = 'Le personnage a fait une promesse à l’utilisateur. Le personnage de son roman vit à Lyon.';
    $check(chat_memory_display_text($notice, 'Célia Morel')
        === 'Célia a fait une promesse à Guillaume. Le personnage de son roman vit à Lyon.'
        && chat_memory_display_text($notice) === $notice, 'mémoire : prénoms affichés, texte enregistré préservé');
    $check(chat_memory_bubble_fields('Le personnage a fait une promesse.', 'Jade Morel')
        === ['display_label' => '', 'display_content' => 'Jade a fait une promesse.']
        && chat_memory_bubble_fields('Jade a fait une promesse.', 'Jade Morel')['display_label'] === ''
        && chat_memory_bubble_fields('Guillaume aime le fado.', 'Jade Morel')['display_label'] === 'Jade'
        && chat_memory_bubble_fields('Jadeline aime le fado.', 'Jade Morel')['display_label'] === 'Jade',
        'mémoire : le prénom ouvre la phrase ou la signe une seule fois');
    set_setting('chat_user_first_name', '');
    set_setting('chat_user_profile_enabled', '1');
    set_setting('chat_user_profile', "Je m’appelle Anne-Marie Martin.\nJ’aime lire.");
    $check(chat_user_first_name() === 'Anne-Marie', 'mémoire : prénom explicite repris de la présentation');
    set_setting('chat_user_profile_enabled', '0');
    set_setting('chat_user_profile', '');

    // mots vides : une phrase faite uniquement d'indices de rappel ne cherche rien
    $ins->execute([$cid2, 'user', 'I remember we talked about it yesterday']);
    $ins->execute([$cid2, 'user', 'Hablamos de eso, ¿te acuerdas? La última vez']);
    $check(chat_recall_snippets($pid, 'Do you remember what we talked about yesterday?', $cid, 3) === [], 'rappel : mots vides anglais ignorés');
    $check(chat_recall_snippets($pid, '¿Te acuerdas de lo que hablamos la última vez?', $cid, 3) === [], 'rappel : mots vides espagnols ignorés');
    $rec = chat_recall_snippets($pid, 'Do you remember the jazz concert?', $cid, 2);
    $check(count($rec) === 2 && str_contains((string) $rec[0]['content'], 'concert'), 'rappel en anglais : les mots utiles sont cherchés');
    $ins->execute([$cid2, 'user', 'Fuimos al concierto de jazz en Oporto']);
    $rec = chat_recall_snippets($pid, '¿Te acuerdas del concierto en Oporto?', $cid, 2);
    $check(count($rec) === 1 && str_contains((string) $rec[0]['content'], 'Fuimos'), 'rappel en espagnol : les mots utiles sont cherchés');

    // souvenirs : lettres espagnoles (ñ, á…) gardées dans les mots-clés
    facts_add($pid, 'Toma café cada mañana', 'preference');
    facts_add($pid, 'Vit à Lyon', 'fait');
    $rel = facts_relevant($pid, '¿Qué tomas por la mañana?', 1);
    $check(count($rel) === 1 && str_contains((string) $rel[0]['content'], 'mañana'), 'souvenirs pertinents : « mañana » reste un mot entier');
    $check(count(facts_relevant($pid, 'Remember what I like', 1)) === 1, 'souvenirs : phrase anglaise faite de mots vides → souvenirs récents');

    echo PHP_EOL . '— textes serveur selon la langue (le contenu envoyé au modèle reste en français)' . PHP_EOL;
    $memRow = [['category' => 'preference', 'content' => 'aime le jazz']];
    i18n_set_locale('fr');
    $check(fr_date('2026-11-08 10:00:00') === '8 nov. 2026' && human_bytes(1536 * 1024) === '1,5 Mo', 'français : date et taille inchangées');
    $check(prompt_kinds()['negative'] === 'Négatif' && facts_categories()['decision'] === 'Décision', 'français : libellés inchangés');
    i18n_set_locale('en');
    $check(fr_date('2026-11-08 10:00:00') === 'Nov 8, 2026' && human_bytes(1536 * 1024) === '1.5 MB', 'anglais : date et taille');
    $check(prompt_kinds()['negative'] === 'Negative' && facts_confidences()['hypothese'] === 'Hypothesis', 'anglais : libellés');
    $check(facts_format($memRow) === '- [Préférence] aime le jazz', 'anglais : souvenirs envoyés au modèle toujours en français');
    $check(chat_llm_date('2026-11-08 10:00:00') === '8 nov. 2026', 'anglais : date du contexte du modèle toujours en français');
    $check(str_contains(chat_ring(['percent' => 10, 'window' => 8192, 'context_tokens' => 1200, 'compressions' => 1]), 'Context 1,200 / 8,192 tokens'),
        'anglais : titre de l’anneau de contexte');
    i18n_set_locale('es');
    $check(fr_date('2026-11-08 10:00:00') === '8 nov. 2026' && t('flash.persona.photos_added', 1) === '1 foto añadida.', 'espagnol : date et pluriel');
    $check($throws(static fn () => store_upload($upload($tmp . '/bomb.png')), 'demasiado grande'), 'espagnol : erreur d’upload traduite');
    $empty = new RuntimeException(t('error.llm.empty'), LLM_ERR_EMPTY);
    $check((new LlmUnavailable('x', 'error', $empty))->getCode() === LLM_ERR_EMPTY, 'erreur « réponse vide » reconnue par son code, quelle que soit la langue');
    i18n_set_locale(null);

    echo PHP_EOL . '— traductions' . PHP_EOL;
    i18n_set_locale('fr');
    $check(t('nav.library') === 'Bibliothèque' && t('login.blocked', 3) === 'Trop de tentatives. Réessaie dans 3 min.', 'français : texte et paramètre {n}');
    i18n_set_locale('en');
    $check(t('nav.library') === 'Library' && t('login.blocked', 3) === 'Too many attempts. Try again in 3 min.', 'anglais : texte et paramètre {n}');
    $unknown = 'cle' . '.inexistante'; // construite : bin/i18n-check.php ne doit pas la signaler
    $check(t($unknown) === $unknown, 'clé inconnue : la clé elle-même (rien ne casse)');
    $check((i18n_js()['modal.cancel'] ?? '') === 'Cancel' && !isset(i18n_js()['nav.library']), 'textes « js.* » seulement, dans la langue choisie');
    $html = t_html('login.no_password', ['example' => '<code>a</code>', 'local' => '<code>b</code>']);
    $check(str_contains($html, '<code>a</code>') && str_contains($html, '<code>b</code>'), 't_html : fragments HTML insérés');
    $check(i18n_plural_form('fr', 0) === 'one' && i18n_plural_form('fr', 1) === 'one' && i18n_plural_form('fr', 2) === 'other', 'pluriel français : 0 et 1 au singulier');
    $check(i18n_plural_form('en', 0) === 'other' && i18n_plural_form('en', 1) === 'one' && i18n_plural_form('en', 2) === 'other', 'pluriel anglais : seul 1 au singulier');
    $langs = array_keys(i18n_available());
    $check(i18n_from_header('en-GB,en;q=0.8,fr;q=0.5', $langs) === 'en' && i18n_from_header('fr-CA', $langs) === 'fr', 'langue du navigateur reconnue (en-GB → en, fr-CA → fr)');
    $check(i18n_from_header('de-DE,de;q=0.9', $langs) === 'fr' && i18n_from_header('de;q=1, en;q=0.5', $langs) === 'en', 'langue absente : suivante dans la liste, sinon français');
    $check($langs[0] === 'fr' && in_array('es', $langs, true), 'français proposé en premier, espagnol installé');
    i18n_set_locale('es');
    $check(t('nav.library') === 'Biblioteca' && t('login.blocked', 3) === 'Demasiados intentos. Vuelve a intentarlo en 3 min.', 'espagnol : texte et paramètre {n}');
    i18n_set_locale(null);

    echo PHP_EOL . '— export de conversation' . PHP_EOL;
    require_once __DIR__ . '/../src/routes/conversation/export_format.php';
    $rows = [
        ['role' => 'user', 'content' => "Salut <b>toi</b>\n# pas un titre", 'image' => 'abc', 'created_at' => '2026-11-08 13:05:00'],
        ['role' => 'memory', 'content' => 'Mémoire mise à jour : aime le fado', 'image' => '', 'created_at' => '2026-11-08 13:05:10'],
        ['role' => 'assistant', 'content' => 'Bonjour !', 'image' => '', 'split_points' => '[]', 'created_at' => '2026-11-08 13:06:00'],
        ['role' => 'system', 'content' => 'jamais exporté', 'image' => '', 'created_at' => '2026-11-08 13:07:00'],
    ];
    $meta = ['title' => 'Week-end à Lisbonne', 'persona' => 'Camille', 'count' => 2, 'exported_at' => '2026-11-08 20:00:00'];
    i18n_set_locale('fr');
    $txt = export_render($rows, $meta, 'txt');
    $check(str_starts_with($txt, "Week-end à Lisbonne\nConversation avec Camille\nExportée le 8 nov. 2026 à 21:00 · 2 messages\n"), 'texte : en-tête (titre, persona, date locale, nombre)');
    $check(str_contains($txt, "[8 nov. 2026 à 14:05] Moi : [Photo] Salut <b>toi</b>\n# pas un titre\n\n"), 'texte : « [date heure] Moi : … », heure de Paris, photo signalée');
    $check(str_contains($txt, "\n  (Mémoire mise à jour : aime le fado)\n\n[8 nov. 2026 à 14:06] Camille : Bonjour !\n"), 'texte : souvenir discret, puis réponse du persona');
    $check(!str_contains($txt, 'jamais exporté'), 'texte : rôles inconnus exclus');
    $md = export_render($rows, $meta, 'md');
    $check(str_starts_with($md, "# Week-end à Lisbonne\n\n- Conversation avec Camille\n"), 'Markdown : titre et liste d’en-tête');
    $check(str_contains($md, "**Moi** · *8 nov. 2026 à 14:05*\n\n*[Photo]*\n\nSalut &lt;b&gt;toi&lt;/b&gt;  \n\\# pas un titre\n\n"), 'Markdown : HTML neutralisé, « # » échappé, saut de ligne conservé');
    $check(str_contains($md, "> *Mémoire mise à jour : aime le fado*"), 'Markdown : souvenir en citation discrète');
    i18n_set_locale('en');
    $txt = export_render($rows, $meta, 'txt');
    $check(preg_match('/^Exported on .*2026, 9:00 PM · 2 messages$/m', $txt) === 1, 'anglais : en-tête et heure traduits');
    $check(str_contains($txt, '2:05 PM] Me: [Photo] Salut'), 'anglais : « Me: »');
    i18n_set_locale(null);
    $check(export_filename('Week-end à Lisbonne !', 'md', '2026-11-08') === 'week-end-a-lisbonne-2026-11-08.md'
        && export_filename('???', 'txt', '2026-11-08') === 'conversation-2026-11-08.txt', 'nom de fichier propre à partir du titre');
    $check(export_bubbles(['content' => 'Un. Deux.', 'split_points' => '[4]']) === ['Un.', 'Deux.'], 'page imprimable : découpage en bulles');
    // bouton IA des prompts : bon mode selon le type, jamais de réécriture d'un prompt système
    $check(llm_prompt_mode('image', '', '', '') === 'create' && llm_prompt_mode('system', '', 'ton froid', '') === 'create', 'IA prompt : vide → création (consigne comprise)');
    $check(llm_prompt_mode('image', 'x', '', '') === 'optimize' && llm_prompt_mode('video', 'x', '', 'optimize') === 'optimize', 'IA prompt : image ou vidéo remplie → optimisation');
    $check(llm_prompt_mode('system', 'x', '', 'optimize') === 'complete' && llm_prompt_mode('other', 'x', '', '') === 'complete', 'IA prompt : système / autre rempli → complément seulement, jamais réécrit');
    $check(llm_prompt_mode('system', 'x', '', 'analyze') === 'analyze' && llm_prompt_mode('system', 'x', 'ton froid', '') === 'instruct', 'IA prompt : analyse et consigne explicites');
    $check(llm_prompt_mode('image', '', '', 'variants') === 'variants' && llm_prompt_mode('negative', 'x', '', 'variants') !== 'variants'
        && llm_prompt_mode('system', 'x', '', 'variants') === 'complete', 'IA prompt : variantes pour image et vidéo seulement');
    $check(llm_prompt_mode('system', 'x', 'ajouter des limites', 'complete') === 'complete', 'IA prompt : une précision ne transforme pas un complément en réécriture');
    $check(array_keys(llm_prompt_criteria('system')) === ['identity', 'looks', 'persona', 'voice', 'relation', 'rules', 'examples']
        && in_array('motion', array_keys(llm_prompt_criteria('video')), true) && count(llm_prompt_criteria('negative')) === 3, 'IA prompt : critères du bilan adaptés au type');
    $check(llm_strip_known_lines("Tu es Camille.\nTu tutoies.", "tu tutoies.\nTu as les yeux verts.") === 'Tu as les yeux verts.', 'IA prompt : un complément ne répète pas les lignes existantes');

    // format JSON : retenu par serveur, json_schema pour LM Studio
    $check(llm_json_mode('http://x.test/v1') === 'object' && llm_response_format('schema')['type'] === 'json_schema', 'format JSON : json_object par défaut, json_schema en repli');
    llm_json_mode_set('http://x.test/v1/', 'schema');
    $check(llm_json_mode('http://x.test/v1') === 'schema', 'format JSON : le format accepté est retenu pour ce serveur');

    // assistant de création : fusion, avancement, application sans rien écraser
    $__d = assist_merge(['name' => 'Inès', 'looks' => 'brune', 'meta' => [['k' => 'Âge', 'v' => '29']]], ['name' => '', 'tagline' => 'Photographe', 'meta' => [['k' => 'Ville', 'v' => 'Marseille']], 'tags' => ['#Photo', 'photo']]);
    $check($__d['name'] === 'Inès' && $__d['looks'] === 'brune' && $__d['tagline'] === 'Photographe' && count($__d['meta']) === 2 && $__d['tags'] === ['photo'],
        'assistant : un champ oublié par le modèle n’efface pas la fiche en cours');
    $__longHistory = str_repeat('Un souvenir marquant. ', 14);
    $__shortHistory = assist_clean(['history' => $__longHistory])['history'];
    $check(mb_strlen($__shortHistory) <= 200 && str_ends_with($__shortHistory, '…')
        && str_starts_with($__longHistory, mb_substr($__shortHistory, 0, -1) . ' '),
        'assistant : un attribut trop long est raccourci à la fin d’un mot');
    $__pg = assist_progress(['name' => 'A', 'tagline' => 'B', 'description' => str_repeat('x', 50)], [['kind' => 'system']]);
    $__sys = array_values(array_filter($__pg['items'], static fn ($i) => $i['key'] === 'system'))[0];
    $__metaItem = array_values(array_filter($__pg['items'], static fn ($i) => $i['key'] === 'meta'))[0];
    $check($__pg['percent'] === 91 && $__sys['done'] === true && $__pg['missing'] === ['looks'] && $__metaItem['auto'] === true,
        'assistant : un prompt système existant couvre voix, histoire et entourage ; attributs vides déduits à la rédaction');
    $__complete = array_fill_keys(ASSIST_REQUIRED_FIELDS, 'Choix renseigné');
    $__complete['family'] = 'Elle n’a pas de famille proche.';
    $__complete['friends'] = 'Elle n’a pas d’amis pour le moment.';
    unset($__complete['work']);
    $__complete['meta'] = [['k' => 'Métier', 'v' => 'Fleuriste']];
    $__result = assist_turn_result([], ['draft' => $__complete, 'topic' => 'family', 'question' => 'Et sa famille ?'], 'reply', []);
    $check($__result['ready'] && $__result['progress']['percent'] === 100 && $__result['question'] === '' && $__result['draft']['work'] === 'Fleuriste',
        'assistant : 100 % sans quota d’attributs, absences choisies respectées et question superflue retirée');
    $__conflict = assist_turn_result($__complete, ['conflict' => 'work', 'question' => 'Fleuriste ou libraire ?'], 'reply', []);
    $check(!$__conflict['ready'] && $__conflict['progress']['percent'] < 100 && $__conflict['topic'] === 'work',
        'assistant : une contradiction concrète suspend la validation');
    $__repeat = assist_turn_result(['name' => 'Inès'], ['topic' => 'name', 'question' => 'Son prénom ?'], 'reply', [], 'work');
    $check($__repeat['topic'] === 'history' && $__repeat['question'] !== 'Son prénom ?',
        'assistant : une question redondante est remplacée par un champ encore vide');
    $__pause = assist_turn_result(['name' => 'Inès'], ['topic' => 'work', 'question' => 'Son métier ?'], 'reply', [], 'tagline', 2);
    $check($__pause['paused'] && !$__pause['ready'] && $__pause['question'] === '' && $__pause['reply'] !== '',
        'assistant : trois tours sans avancement interrompent la série de questions');
    $check(unique_slug('Assist') !== 'assist' && unique_slug('new') !== 'new', 'assistant : /p/assist et /p/new restent réservés');
    // personnage existant : référence nettoyée, lien de source limité au web, pas de nouvelle recherche pour le même
    $__cn = assist_canon_ref(['name' => '  Sherlock Holmes ', 'work' => 'Conan Doyle']);
    $check($__cn === ['name' => 'Sherlock Holmes', 'work' => 'Conan Doyle'] && assist_canon_ref(null) === null && assist_canon_ref(['name' => '']) === null,
        'assistant : personnage existant reconnu seulement avec un nom');
    $check(assist_clean(['source_url' => 'javascript:alert(1)'])['source_url'] === '' && assist_clean(['source_url' => 'https://fr.wikipedia.org/wiki/X'])['source_url'] !== '',
        'assistant : lien de source en http(s) seulement');
    $check(assist_same_canon(['source' => 'Sherlock Holmes — Conan Doyle'], $__cn) && !assist_same_canon([], $__cn),
        'assistant : un personnage déjà retrouvé n’est pas recherché une seconde fois');
    db()->prepare('INSERT INTO personas (slug, name, tagline, description, tags, meta) VALUES (?,?,?,?,?,?)')
        ->execute(['assist-test', 'Zoé', 'Ma propre accroche', '', '[]', json_encode([['k' => 'Âge', 'v' => '40']])]);
    $__zid = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO prompts (persona_id, title, kind, body) VALUES (?,?,?,?)')->execute([$__zid, 'Mon système', 'system', 'Texte à moi']);
    $__z  = db()->query('SELECT * FROM personas WHERE id = ' . $__zid)->fetch();
    $__ch = assist_apply($__z, fetch_prompts($__zid), ['draft' => assist_clean(['tagline' => 'Autre accroche', 'description' => 'Une description',
        'looks' => 'Cheveux noirs', 'family' => 'Son frère Jules', 'work' => 'Fleuriste',
        'meta' => [['k' => 'Âge', 'v' => '22'], ['k' => 'Ville', 'v' => 'Lyon'], ['k' => 'Histoire', 'v' => 'A grandi au bord de la mer.']]]),
        'system_prompt' => 'Nouveau système', 'image_prompt' => 'portrait']);
    $__z  = db()->query('SELECT * FROM personas WHERE id = ' . $__zid)->fetch();
    $__pk = array_map(static fn ($p) => $p['kind'] . ':' . $p['body'], fetch_prompts($__zid));
    $check($__z['tagline'] === 'Ma propre accroche' && $__z['description'] === 'Une description'
        && json_list($__z['meta'])[0]['v'] === '40'
        && array_column(json_list($__z['meta']), 'k') === ['Âge', 'Ville', t('js.assist.f.work')]
        && $__pk === ['system:Texte à moi', 'image:portrait'] && $__ch !== [],
        'assistant : fiche existante complétée sans rien écraser (accroche, âge et prompt système gardés)');
    $__context = chat_system_prompt($__z, fetch_prompts($__zid), []);
    $check(!str_contains(json_encode(json_list($__z['meta']), JSON_UNESCAPED_UNICODE), 'Jules') && !str_contains($__context, 'grandi au bord')
        && !str_contains($__context, 'Cheveux noirs'), 'assistant : histoire et entourage ne deviennent jamais des attributs (ils vont dans le prompt système)');
    $__rv = assist_review_fields(['draft' => assist_clean(['name' => 'Léa', 'history' => 'Un souvenir', 'family' => 'Sa sœur', 'work' => 'Libraire',
        'meta' => [['k' => 'Âge', 'v' => '30'], ['k' => 'Personnalité', 'v' => 'Rieuse']]]), 'system_prompt' => 'Tu es Léa.', 'image_prompt' => ''], null, []);
    $check(!array_intersect(array_keys($__rv), ASSIST_STORY_FIELDS) && $__rv['work'] === 'Libraire' && $__rv['meta'] === 'Âge: 30',
        'assistant : la relecture ne propose plus l’histoire en attributs, seulement le résumé et le prompt système');
    // fiche existante sans attributs : « Compléter » les ajoute
    db()->prepare('UPDATE personas SET meta = ? WHERE id = ?')->execute(['[]', $__zid]);
    $__z = db()->query('SELECT * FROM personas WHERE id = ' . $__zid)->fetch();
    assist_apply($__z, fetch_prompts($__zid), ['draft' => assist_clean(['meta' => [['k' => 'Âge', 'v' => '41'], ['k' => 'Ville', 'v' => 'Nantes']]]),
        'system_prompt' => '', 'image_prompt' => '']);
    $check(array_column(json_list(db()->query('SELECT meta FROM personas WHERE id = ' . $__zid)->fetchColumn()), 'v') === ['41', 'Nantes'],
        'assistant : attributs vides complétés par « Compléter »');
    db()->prepare('DELETE FROM personas WHERE id = ?')->execute([$__zid]);

    // historique des prompts : lignes + / −, 10 dernières modifications seulement
    $check(line_diff_counts("a\nb\nc", "a\nB\nc\nd") === ['added' => 2, 'removed' => 1], 'historique : lignes ajoutées et supprimées');
    $check(line_diff_counts("a\r\nb", "a\nb") === ['added' => 0, 'removed' => 0], 'historique : fins de ligne Windows ignorées');
    $__pp = (int) db()->query('SELECT id FROM personas ORDER BY id LIMIT 1')->fetchColumn();
    db()->prepare('INSERT INTO prompts (persona_id, title, kind, body) VALUES (?, ?, ?, ?)')->execute([$__pp, 'h', 'image', 'v0']);
    $__pr = (int) db()->lastInsertId();
    for ($__i = 1; $__i <= 13; $__i++) {
        prompt_version_record($__pr, 'v' . ($__i - 1), 'v' . $__i);
    }
    prompt_version_record($__pr, 'v13', 'v13'); // texte inchangé : rien d'enregistré
    $__vs = prompt_versions($__pr);
    $check(count($__vs) === 10 && $__vs[0]['new_body'] === 'v13' && $__vs[9]['new_body'] === 'v4', 'historique : 10 dernières modifications, la plus récente en haut');
    db()->prepare('DELETE FROM prompts WHERE id = ?')->execute([$__pr]);
    $check(prompt_versions($__pr) === [], 'historique : supprimé avec le prompt');

    // journal des échanges : image remplacée par sa taille, 20 entrées au plus, jamais la clé
    $__lm = llm_log_messages([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Regarde'], ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . str_repeat('A', 4096)]]]]]);
    $check(($__lm[0]['content'] ?? '') === "Regarde\n[image ~3 Ko]", 'journal : photo remplacée par sa taille');
    db()->exec('DELETE FROM llm_logs');
    for ($__i = 0; $__i < 25; $__i++) {
        llm_log_write(['model' => 'm', 'messages' => [['role' => 'user', 'content' => 'q' . $__i]]], 'http://127.0.0.1:1/v1', ['purpose' => 'test'], ['status' => 'ok', 'response' => 'r' . $__i]);
    }
    $__rows = llm_log_list();
    $check(count($__rows) === 20 && $__rows[0]['response'] === 'r24' && $__rows[19]['response'] === 'r5', 'journal : 20 derniers échanges, le plus récent en haut');
    try {
        llm_request([['role' => 'user', 'content' => 'ping']], ['base_url' => 'http://127.0.0.1:1/v1', 'model' => 'm', 'key' => 'sk-secret'], ['timeout' => 2, 'purpose' => 'test']);
    } catch (Throwable $__e) {
    }
    $__last = llm_log_list()[0] ?? [];
    $check(($__last['status'] ?? '') === 'error' && ($__last['error'] ?? '') !== ''
        && !str_contains(json_encode($__last), 'sk-secret'), 'journal : erreur de connexion enregistrée, sans la clé');
    db()->exec('DELETE FROM llm_logs');
    // 51 mots : coupe après « tout.. », pas sur le « ! » final (sinon aucune coupe côté serveur
    // alors que le navigateur en affichait une → bulle répétée)
    $__t = trim(str_repeat('mot ', 44)) . ' et tout.. mais bon on fait avec !';
    $__p = chat_split_points($__t, 50, 2);
    $check(count($__p) === 1 && mb_substr($__t, $__p[0]) === 'mais bon on fait avec !', 'bulles : coupe à la dernière phrase, jamais en fin de texte');
    $__p = chat_split_points("\n\n" . $__t, 50, 2);
    $check(count($__p) === 1 && mb_substr("\n\n" . $__t, $__p[0]) === 'mais bon on fait avec !', 'bulles : décalage juste si la réponse commence par un saut de ligne');
    $firstSentence = trim(str_repeat('mot ', 15)) . '. ';
    $secondSentence = trim(str_repeat('suite ', 10)) . '. ';
    $longReply = $firstSentence . $secondSentence . 'Dernière phrase.';
    $check(chat_split_points($longReply, 15, 2) === [mb_strlen($firstSentence)]
        && chat_split_points($longReply, 15, 2, 'after') === [mb_strlen($firstSentence . $secondSentence)],
        'bulles : avant coupe au seuil, après attend la première fin de phrase au-delà');
    $check(chat_split_points(trim($firstSentence . $secondSentence), 15, 2, 'after') === [],
        'bulles : après garde une seule bulle si la première fin de phrase au-delà termine la réponse');
    $check(chat_split_points($firstSentence . "\n🔥 🫱🏽‍🫲🏻 🇫🇷 1️⃣", 15, 2) === []
        && chat_split_points($firstSentence . '2026', 15, 2) === [mb_strlen($firstSentence)],
        'bulles : rattache les émojis seuls au texte et conserve les nombres');
    echo PHP_EOL . '— planning du persona' . PHP_EOL;
    $plan = "Lun–Ven 9h–18h : travail à la galerie\nMar 19h–21h : yoga avec Inès\n"
        . "Sam matin : marché avec Léa / footing / grasse matinée\nSam après-midi : sport 50% / shopping 30% / ciné 20%\n"
        . "Ven soir : parfois apéro avec les collègues\nDim : famille\nNuit 0h–7h : dort\nVen 22h-2h : sortie\nn'importe quoi ici";
    $parsed = planning_parse($plan);
    $check(count($parsed['entries']) === 8 && array_column($parsed['errors'], 'line') === [9],
        'planning : lignes reconnues, ligne incomprise signalée avec son numéro');
    $check(planning_parse_when('du lundi au vendredi de 9h à 18h') === ['days' => [1, 2, 3, 4, 5], 'from' => 540, 'to' => 1080]
        && planning_parse_when('Sábado por la mañana')['days'] === [6] && planning_parse_when('Weekdays 9:00-17:00')['to'] === 1020
        && planning_parse_when('Lundi et jeudi soir')['days'] === [1, 4] && planning_parse_when('Mer 14h')['to'] === 900,
        'planning : jours, plages, heures et moments (français, anglais, espagnol)');
    $at = static fn (string $d): DateTimeImmutable => new DateTimeImmutable($d, new DateTimeZone('Europe/Paris'));
    $check(planning_now($plan, 7, $at('2026-11-17 19:30'))['now'] === 'yoga avec Inès'
        && planning_now($plan, 7, $at('2026-11-16 10:00'))['next_at'] === '18h',
        'planning : la ligne la plus précise l’emporte, avec l’activité suivante');
    $check(planning_now($plan, 7, $at('2026-11-22 03:00'))['sleeping'] === true,
        'planning : une plage horaire passe avant « toute la journée » (dort, pas « famille »)');
    $check(planning_now($plan, 7, $at('2026-11-21 01:00'))['now'] === 'sortie',
        'planning : une soirée qui passe minuit continue le lendemain');
    $realNow = $at('2026-11-21 19:30');
    $forcedScene = ['scene_day' => 2, 'scene_time' => '19:30'];
    $check(planning_now($plan, 7, chat_scene_now($forcedScene, $realNow))['now'] === 'yoga avec Inès'
        && chat_scene_now(['scene_day' => 2], $realNow)->format('N H:i') === '2 19:30'
        && chat_scene_now(['scene_time' => '03:15'], $realNow)->format('N H:i') === '6 03:15'
        && chat_scene_now([], $realNow) === $realNow,
        'moment forcé : le planning suit le jour et l’heure choisis, chacun pouvant rester actuel');
    $twoHoursAgo = gmdate('Y-m-d H:i:s', $realNow->getTimestamp() - 7200);
    $sceneContext = chat_time_context($forcedScene, [['role' => 'user', 'created_at' => $twoHoursAgo]], now: $realNow);
    $check(str_contains($sceneContext, 'mardi, 19h30.') && str_contains($sceneContext, 'il y a 2 h'),
        'moment forcé : le temps écoulé depuis le dernier message suit l’horloge réelle');
    $draw = planning_now($plan, 7, $at('2026-11-21 09:00'))['now'];
    $check($draw === planning_now($plan, 7, $at('2026-11-21 11:30'))['now'],
        'planning : le tirage du jour reste le même toute la matinée');
    $seen = [];
    $apero = 0;
    for ($w = 0; $w < 60; $w++) {
        $seen[planning_now($plan, 7, $at('2026-11-21 10:00')->modify("+$w week"))['now']] = true;
        $apero += planning_now($plan, 7, $at('2026-11-20 20:00')->modify("+$w week"))['now'] === 'apéro avec les collègues' ? 1 : 0;
    }
    $check(count($seen) === 3 && $apero > 5 && $apero < 35, 'planning : choix variés d’une semaine à l’autre, « parfois » environ 30 %');
    $ctx = planning_context([['kind' => 'planning', 'body' => $plan], ['kind' => 'system', 'body' => 'x']], 7, $at('2026-11-17 19:30'));
    $check(str_contains($ctx, 'En ce moment : yoga avec Inès.') && str_contains($ctx, 'Ensuite, vers 21h : temps libre.')
        && planning_context([['kind' => 'system', 'body' => $plan]], 7) === '',
        'planning : seuls le moment présent et le suivant partent dans le contexte, et seulement pour un prompt « planning »');
    $built = chat_build_messages($persona, [['kind' => 'planning', 'body' => 'Tous les jours : peinture à l’atelier']], $conv, $hist, 'Salut');
    $lastMsg = (string) end($built['messages'])['content'];
    $check(str_contains($lastMsg, 'En ce moment : peinture à l’atelier.') && !str_contains((string) $built['messages'][0]['content'], 'peinture'),
        'planning : l’activité du moment est dans le bloc <contexte> du dernier message, pas dans le prompt système');

    echo PHP_EOL . '— thèmes' . PHP_EOL;
    $ui = ui_style();
    $check($ui['accent'] === 'violet' && $ui['mode'] === 'dark', 'par défaut : Violet + Sombre (rendu historique)');
    set_setting('ui_accent', 'ocean');
    set_setting('ui_mode', 'auto');
    $ui = ui_style();
    $check($ui['accent'] === 'ocean' && $ui['mode'] === 'auto', 'couleur et mode enregistrés relus');
    set_setting('ui_accent', 'fluo"><script>');
    set_setting('ui_mode', 'nuit');
    $ui = ui_style();
    $check($ui['accent'] === 'violet' && $ui['mode'] === 'dark', 'valeur inconnue → valeur par défaut');
    $css = (string) file_get_contents(PV_ROOT . '/public/assets/app.css');
    $missing = array_filter(array_slice(UI_ACCENTS, 1), static fn ($a) => !str_contains($css, 'html[data-accent="' . $a . '"]'));
    $check($missing === [], 'chaque couleur proposée a sa palette dans app.css');
    $check(str_contains($css, 'html[data-mode="light"]') && str_contains($css, 'html[data-mode="auto"]'), 'modes clair et automatique présents dans app.css');
    $check(isset(UI_THEME_COLORS['dark'], UI_THEME_COLORS['light']), 'couleur de barre du navigateur pour chaque mode');

    echo PHP_EOL . '— Fiche sur mobile : attributs en lignes, purge de contexte' . PHP_EOL;
    $m = meta_from_post(['meta_rows' => '1', 'meta_k' => ['Âge', '', '  Ville:natale ', '', 'Note'], 'meta_v' => ['32', '', 'Lyon', 'seule', '']]);
    $check($m === [['k' => 'Âge', 'v' => '32'], ['k' => 'Ville natale', 'v' => 'Lyon'], ['k' => 'seule', 'v' => ''], ['k' => 'Note', 'v' => '']],
        'attributs en lignes : lignes vides ignorées, « : » retiré du nom, valeur seule gardée');
    $check(meta_from_post(['meta' => "Âge: 30\nStyle: doux"]) === [['k' => 'Âge', 'v' => '30'], ['k' => 'Style', 'v' => 'doux']],
        'attributs en texte « Clé: valeur » toujours acceptés (import, anciens formulaires)');
    $check(count(meta_from_post(['meta_rows' => '1', 'meta_k' => array_fill(0, 30, 'k'), 'meta_v' => array_fill(0, 30, 'v')])) === 20, 'attributs : 20 au plus');
    $check(meta_from_post(['meta_rows' => '1']) === [], 'attributs : toutes les lignes retirées = aucun attribut');
    $check(parse_meta(meta_to_text($m)) === $m, 'attributs en lignes : relus à l’identique par le format texte');
    unset($_SESSION['ctx_purge_ask']);
    ctx_purge_ask('Lina', 40960, 32768);
    $check(ctx_purge_ask_read() === null, 'fenêtre réduite : pas de purge proposée (le modèle chargé, plus grand, suffit)');
    ctx_purge_ask('Lina', 16384, 32768);
    $check((ctx_purge_ask_read()['new'] ?? 0) === 32768, 'fenêtre agrandie : purge proposée');
    $_SESSION['flash'] = [];
    $_SERVER['HTTP_X_PV_QUIET'] = '1';
    flash('ok', 'Élément supprimé.');
    flash('error', 'Échec');
    unset($_SERVER['HTTP_X_PV_QUIET']);
    $check(array_column($_SESSION['flash'], 'type') === ['error'], 'suppression différée (« Annuler ») : pas de message de réussite laissé pour la page suivante, les erreurs restent');
    $_SESSION['flash'] = [];

    echo PHP_EOL . '— GIF variés (KLIPY)' . PHP_EOL;
    $check(klipy_shuffle(), 'GIF : variété active par défaut');
    $check(count(array_filter(CHAT_GIF_QUERIES, static fn (array $q) => count($q) >= 5)) === count(CHAT_GIF_QUERIES)
        && array_keys(CHAT_GIF_MOOD_HINTS) === array_keys(CHAT_GIF_QUERIES), 'GIF : au moins 5 recherches par émotion, chacune expliquée au modèle');
    $first = static fn (int $pid, int $pick) => klipy_queries_for('celebrate', $pid, static fn ($min, $max) => min($max, $pick))[0];
    $check(klipy_queries_for('celebrate', 7, static fn ($a, $b) => 0) === klipy_queries_for('celebrate', 7, static fn ($a, $b) => 0), 'GIF : les « goûts » d’un persona sont stables');
    $tops = [];
    foreach (range(1, 12) as $pid) {
        $tops[] = $first($pid, 0);
    }
    $check(count(array_unique($tops)) >= 3, 'GIF : des personas différents ne cherchent pas les mêmes mots (' . count(array_unique($tops)) . ' recherches de tête sur 12 personas)');
    $q = klipy_queries_for('wink', 3);
    $check(count($q) === count(CHAT_GIF_QUERIES['wink']) && !array_diff(CHAT_GIF_QUERIES['wink'], $q), 'GIF : toutes les variantes restent disponibles en secours');
    [$fresh, $other] = klipy_pick_url(['a', 'b', 'c', 'd'], ['a'], ['b', 'c'], static fn ($min, $max) => $min);
    $check($fresh === 'd' && $other === 'b', 'GIF : jamais un média déjà vu dans la conversation, de préférence un inédit partout');
    [$fresh, $other] = klipy_pick_url(['a', 'b'], ['a'], ['b']);
    $check($fresh === '' && $other === 'b', 'GIF : à défaut d’inédit partout, un média au moins inédit dans la conversation');
    $picked = [];
    for ($i = 0; $i < 40; $i++) {
        $picked[klipy_pick_url(['u1', 'u2', 'u3', 'u4', 'u5'], [], [])[0]] = true;
    }
    $check(count($picked) >= 3, 'GIF : le résultat est tiré au hasard dans la page, plus toujours le premier');
    $moods = [];
    for ($i = 0; $i < 40; $i++) {
        $moods[klipy_requested_media('Envoie-moi un gif')[1] ?? ''] = true;
    }
    $check(count($moods) >= 3 && !array_diff(array_keys($moods), CHAT_GIF_LIGHT_MOODS), 'GIF : une demande vague tire une émotion légère au hasard');
    $check(klipy_requested_media('Envoie un gif avec un bisou')[1] === 'love' && klipy_requested_media('montre un gif qui boude')[1] === 'pout'
        && klipy_requested_media('envoie un gif en attendant')[1] !== 'love', 'GIF : nouvelles émotions reconnues dans une demande');

    echo PHP_EOL . '— Réglages : bilan' . PHP_EOL;
    $byId = static fn (array $items): array => array_column($items, null, 'id');
    $h = $byId(settings_health(['base_url' => 'http://localhost:1234/v1', 'model' => 'qwen'], []));
    $check($h['chat']['state'] === 'ko' && $h['chat']['go'] === 'conn', 'bilan : serveur de discussion injoignable = bloquant, lien vers la connexion');
    $h = $byId(settings_health(['base_url' => 'http://localhost:1234/v1', 'model' => 'qwen'], ['gemma', 'qwen']));
    $check($h['chat']['state'] === 'ok', 'bilan : modèle proposé par le serveur = OK');
    $h = $byId(settings_health(['base_url' => 'http://localhost:1234/v1', 'model' => 'absent'], ['gemma']));
    $check($h['chat']['state'] === 'warn', 'bilan : modèle choisi absent du serveur = à vérifier');
    $h = $byId(settings_health(['base_url' => 'http://localhost:1234/v1', 'model' => ''], ['gemma']));
    $check($h['chat']['state'] === 'ok', 'bilan : sans modèle choisi, le choix automatique suffit');
    $oldBackup = setting('backup_last_at', '');
    set_setting('backup_last_at', '');
    $check($byId(settings_health([], []))['backup']['state'] === 'warn', 'bilan : sauvegarde jamais faite = à vérifier');
    set_setting('backup_last_at', gmdate('Y-m-d H:i:s', time() - 40 * 86400));
    $check($byId(settings_health([], []))['backup']['state'] === 'warn', 'bilan : sauvegarde de plus de 30 jours = à vérifier');
    set_setting('backup_last_at', gmdate('Y-m-d H:i:s', time() - 3600));
    $check($byId(settings_health([], []))['backup']['state'] === 'ok', 'bilan : sauvegarde récente = OK');
    set_setting('backup_last_at', $oldBackup);
    $oldFu = setting('chat_followup_enabled', '1');
    set_setting('chat_followup_enabled', '0');
    $check($byId(settings_health([], []))['followup']['state'] === 'off', 'bilan : messages spontanés désactivés = gris, pas une alerte');
    set_setting('chat_followup_enabled', $oldFu);
    $check(settings_health_issues([['state' => 'ok'], ['state' => 'warn'], ['state' => 'ko'], ['state' => 'off']]) === 2, 'bilan : seuls les avertissements et blocages comptent');
} catch (Throwable $e) {
    echo '  ÉCHEC exception : ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    $failures++;
} finally {
    // ménage du dossier temporaire
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmp);
}

echo PHP_EOL . ($failures === 0 ? 'Selftest OK' : plural($failures, 'échec', 'échecs')) . PHP_EOL;
exit($failures === 0 ? 0 : 1);
