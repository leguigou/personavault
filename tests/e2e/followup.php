<?php
declare(strict_types=1);

// Vérifie la tâche planifiée sur la copie temporaire et son faux modèle.
[$script, $appDir] = $argv;
require $appDir . '/src/bootstrap.php';

$pdo = db();
$pdo->exec('UPDATE conversations SET auto_followup = 0');
$pdo->exec("INSERT INTO conversations (persona_id, title, memory_enabled)
            SELECT id, 'Relance de test', 0 FROM personas ORDER BY id LIMIT 1");
$cid = (int) $pdo->lastInsertId();
facts_add((int) chat_conv_effective($cid)['persona_id'], 'Connaît Lyon', 'fait', 'confirme', $cid);
$insert = $pdo->prepare("INSERT INTO messages (conversation_id, role, content, created_at)
                         VALUES (?, ?, ?, datetime('now', ?))");
$expected = [];
for ($i = 1; $i <= 7; $i++) {
    $role = $i % 2 ? 'user' : 'assistant';
    $content = $i === 7 ? 'Je fête cette réussite à Lyon !' : 'Échange sur Lyon ' . $i;
    $insert->execute([$cid, $role, $content, '-8 hours']);
    $insert->execute([$cid, 'memory', 'Notification interne', '+0 hours']);
    $expected[] = ['role' => $role, 'content' => $content];
}
$pdo->prepare("UPDATE conversations SET summary = 'Sujet : ancienne destination' WHERE id = ?")->execute([$cid]);
set_setting('chat_followup_enabled', '1');
set_setting('chat_followup_from', '0');
set_setting('chat_followup_to', '24');
set_setting('chat_life_enabled', '1'); // le formulaire des Réglages, envoyé plus tôt sans la case, l'a coupée
set_setting('chat_followup_idle_hours', '6');
set_setting('chat_followup_min_gap_hours', '12');
set_setting('chat_followup_force_kind', 'rebond'); // vérifications du « dernier sujet » ci-dessous
set_setting('klipy_api_key', 'test-gif-key');
$pdo->prepare('UPDATE conversations SET klipy_formats = ? WHERE id = ?')->execute([KLIPY_FORMATS['gif'], $cid]);

$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($appDir . '/bin/followup.php');
passthru($command, $status);
if ($status !== 0) {
    exit($status);
}
passthru($command, $status);
if ($status !== 0) {
    exit($status);
}

$query = $pdo->prepare("SELECT request FROM llm_logs WHERE conversation_id = ? AND purpose = 'followup'");
$query->execute([$cid]);
$requests = $query->fetchAll(PDO::FETCH_COLUMN);
$request = json_decode($requests[0] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
$system = $request[0]['content'] ?? '';
$conversation = chat_conv_effective($cid);
if (count($requests) !== 1 || array_slice($request, 1, -1) !== array_slice($expected, -6)
    || !str_contains($system, 'Dernier sujet : « Je fête cette réussite à Lyon ! »')
    || str_contains($system, 'Notification interne') || str_contains($system, 'ancienne destination')
    || str_contains($system, 'mémoire longue') || (int) $conversation['unread'] !== 1
    || count(fetch_messages($cid, 0, 0, true)) !== 8) {
    throw new RuntimeException('La relance doit utiliser les six derniers échanges, rester cohérente et être enregistrée une seule fois comme non lue.');
}
echo "OK : relance fondée sur les six derniers échanges et enregistrée une seule fois.\n";
$messages = fetch_messages($cid, 0, 0, true);
$followup = end($messages);
if ($followup['klipy_url'] !== 'https://static.klipy.com/test/celebrate.gif') {
    throw new RuntimeException('La relance doit pouvoir joindre un GIF sans demande de l’utilisateur.');
}
echo "OK : GIF spontané ajouté à la relance sans demande de l’utilisateur.\n";

// Relances suivantes : le persona voit ses relances précédentes et s'arrête sans réponse.
$age = static function (int $sinceFollowup = 13) use ($pdo, $cid): void {
    $pdo->prepare("UPDATE messages SET created_at = datetime('now', '-7 hours') WHERE conversation_id = ? AND created_at > datetime('now', '-7 hours')")
        ->execute([$cid]);
    $pdo->prepare("UPDATE conversations SET last_followup_at = datetime('now', ?) WHERE id = ?")->execute(['-' . $sinceFollowup . ' hours', $cid]);
};
$run = static function () use ($command): void {
    passthru($command, $status);
    if ($status !== 0) {
        exit($status);
    }
};
$followupRequests = static function () use ($query, $cid): array {
    $query->execute([$cid]);
    return $query->fetchAll(PDO::FETCH_COLUMN);
};
$spontaneous = static function () use ($pdo, $cid): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND spontaneous = 1");
    $stmt->execute([$cid]);
    return (int) $stmt->fetchColumn();
};
if ($spontaneous() !== 1) {
    throw new RuntimeException('La relance doit être marquée comme message spontané.');
}

// une relance sans réponse : l'écart double (12 h → 24 h) avant la suivante
$age(13);
$run();
if (count($followupRequests()) !== 1 || $spontaneous() !== 1) {
    throw new RuntimeException('Après une relance sans réponse, la suivante attend 24 h (écart doublé).');
}
$age(25);
$run();
$requests = $followupRequests();
$system = json_decode($requests[1] ?? '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
$first = trim(preg_replace('/\s+/u', ' ', (string) $followup['content']));
if (count($requests) !== 2 || $spontaneous() !== 2
    || !str_contains($system, 'Tes derniers messages spontanés') || !str_contains($system, mb_substr($first, 0, 200))
    || !str_contains($system, 'Dernier sujet : « Je fête cette réussite à Lyon ! »')
    || !str_contains($system, 'Ton dernier message spontané est resté sans réponse') || !str_contains($system, 'sans question, sans attente de réponse')) {
    throw new RuntimeException('La deuxième relance doit partir après 24 h, rappeler la précédente, savoir qu’elle est restée sans réponse et rester légère.');
}
echo "OK : la relance suivante attend deux fois plus longtemps, voit les précédentes et reste légère, sans insister.\n";

$age(100);
$run();
if (count($followupRequests()) !== 2 || $spontaneous() !== 2) {
    throw new RuntimeException('Après deux relances sans réponse, le persona doit attendre l’utilisateur.');
}
echo "OK : pas de troisième relance d’affilée sans réponse.\n";

// retour de l'utilisateur après deux relances sans réponse : le persona reprend sans relever le silence
$backPersona = $pdo->query('SELECT * FROM personas WHERE id = (SELECT persona_id FROM conversations WHERE id = ' . (int) $cid . ')')->fetch();
$backBuilt = chat_build_messages($backPersona, [], chat_conv_effective($cid), fetch_messages($cid, CHAT_MIN_RECENT, 0, true), 'Me revoilà !');
if (!str_contains(json_encode($backBuilt, JSON_UNESCAPED_UNICODE), 'sans relever ni reprocher son silence')) {
    throw new RuntimeException('À son retour, la réponse doit reprendre sans relever le silence.');
}
$insert->execute([$cid, 'user', 'Me revoilà !', '-7 hours']);
$insert->execute([$cid, 'assistant', 'Ah, contente de te lire ! Ici, la tarte aux pommes a eu du succès.', '-7 hours']);
$backBuilt = chat_build_messages($backPersona, [], chat_conv_effective($cid), fetch_messages($cid, CHAT_MIN_RECENT, 0, true), 'Et toi ?');
if (str_contains(json_encode($backBuilt, JSON_UNESCAPED_UNICODE), 'sans relever ni reprocher son silence')) {
    throw new RuntimeException('Une fois la conversation reprise, plus de consigne sur le silence.');
}
echo "OK : à son retour, le persona reprend naturellement, sans relever le silence.\n";
$age();
$run();
if (count($followupRequests()) !== 3 || $spontaneous() !== 3) {
    throw new RuntimeException('Une réponse de l’utilisateur doit permettre de nouvelles relances.');
}
echo "OK : une réponse de l’utilisateur relance le compte.\n";

// Type de message imposé : « prendre des nouvelles » à partir d'un souvenir sur l'utilisateur,
// sans rappel du dernier sujet ; le type est retenu pour ne pas revenir aux réveils suivants.
set_setting('chat_followup_force_kind', 'nouvelles');
$age(25); // la relance précédente est restée sans réponse : écart doublé
$run();
$requests = $followupRequests();
$system = json_decode(end($requests) ?: '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
$kinds = (string) $pdo->query("SELECT followup_kinds FROM conversations WHERE id = $cid")->fetchColumn();
if (count($requests) !== 4 || !str_contains($system, 'prends de ses nouvelles') || !preg_match('/t\'a confié \(.+\) : « .+ »/u', $system)
    || str_contains($system, 'Dernier sujet') || !str_ends_with($kinds, 'nouvelles')) {
    throw new RuntimeException('Un réveil « nouvelles » doit partir d’un souvenir sur l’utilisateur, sans le dernier sujet : ' . $kinds);
}
set_setting('chat_followup_force_kind', '');
$conv = chat_conv_effective($cid);
$conv['followup_kinds'] = 'anecdote,proposition,decouverte';
$seen = [];
for ($i = 0; $i < 40; $i++) {
    $seen[followup_pick($conv, (int) $conv['persona_id'])['kind']] = true;
}
if (array_intersect_key($seen, array_flip(['anecdote', 'proposition', 'decouverte'])) || count($seen) < 2) {
    throw new RuntimeException('Les types des 3 derniers réveils ne doivent pas revenir : ' . implode(',', array_keys($seen)));
}
echo "OK : réveils variés (nouvelles de l’utilisateur, types qui tournent, dernier sujet seulement pour un rebond).\n";

// Petite attention quelques minutes après une réponse du persona : programmée après la réponse,
// envoyée par la tâche planifiée une fois l'heure passée, sans repousser la relance habituelle ;
// annulée si l'utilisateur a écrit entre-temps.
set_setting('chat_attention_chance', '100');
$say = $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?)");
$say->execute([$cid, 'user', 'Bonne soirée !']);
$say->execute([$cid, 'assistant', 'Merci, à toi aussi !']);
$before = (string) $pdo->query("SELECT last_followup_at FROM conversations WHERE id = $cid")->fetchColumn();
$runOutput = static function () use ($command): string {
    return (string) shell_exec($command . ' 2>&1');
};
$due = static fn (): string => (string) $pdo->query("SELECT attention_due FROM conversations WHERE id = $cid")->fetchColumn();
$early = attention_maybe($cid) ? $runOutput() : 'non programmée';
$pdo->exec("UPDATE conversations SET attention_due = datetime('now', '-1 minute') WHERE id = $cid");
$sentOut = $runOutput();
$againOut = $runOutput();
$requests = $followupRequests();
$system = json_decode(end($requests) ?: '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
$last = $pdo->query("SELECT role, spontaneous FROM messages WHERE conversation_id = $cid ORDER BY id DESC LIMIT 1")->fetch();
$after = (string) $pdo->query("SELECT last_followup_at FROM conversations WHERE id = $cid")->fetchColumn();
if (str_contains($early, 'petite attention') || !str_contains($sentOut, 'petite attention — sent') || str_contains($againOut, 'petite attention')
    || count($requests) !== 5 || !str_contains($system, 'petite attention') || $last['role'] !== 'assistant'
    || (int) $last['spontaneous'] !== 1 || $after !== $before || $due() !== '') {
    throw new RuntimeException("Petite attention : $early / $sentOut / $againOut / " . count($requests));
}
$say->execute([$cid, 'user', 'Encore un mot']);
$say->execute([$cid, 'assistant', 'Je t’écoute.']);
attention_maybe($cid);
$say->execute([$cid, 'user', 'En fait, rien.']);
$pdo->exec("UPDATE conversations SET attention_due = datetime('now', '-1 minute') WHERE id = $cid");
$movedOut = $runOutput();
if (!str_contains($movedOut, 'petite attention — moved') || count($followupRequests()) !== 5) {
    throw new RuntimeException('Petite attention à annuler si l’utilisateur a écrit : ' . $movedOut);
}
set_setting('chat_attention_chance', '20');
echo "OK : petite attention envoyée par la tâche planifiée après une réponse, une seule fois, annulée si l’utilisateur a écrit.\n";

// Planning : pas de relance pendant que le persona dort ; sinon son activité du moment est transmise.
$personaId = (int) chat_conv_effective($cid)['persona_id'];
$pdo->prepare("INSERT INTO prompts (persona_id, kind, title, body) VALUES (?, 'planning', 'Semaine', 'Tous les jours : dort')")->execute([$personaId]);
$planId = (int) $pdo->lastInsertId();
$pdo->exec("UPDATE messages SET created_at = datetime(created_at, '-2 days') WHERE conversation_id = $cid");
$pdo->exec("UPDATE conversations SET last_followup_at = '' WHERE id = $cid");
$count = count($followupRequests());
$runOutput();
if (count($followupRequests()) !== $count) {
    throw new RuntimeException('Pas de relance pendant que le persona dort d’après son planning.');
}
$pdo->prepare("UPDATE prompts SET body = 'Tous les jours : peinture à l’atelier' WHERE id = ?")->execute([$planId]);
$runOutput();
$requests = $followupRequests();
$system = json_decode(end($requests) ?: '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
if (count($requests) !== $count + 1 || !str_contains($system, 'En ce moment : peinture à l’atelier.')) {
    throw new RuntimeException('La relance doit connaître l’activité du moment d’après le planning.');
}
$pdo->prepare('DELETE FROM prompts WHERE id = ?')->execute([$planId]);
echo "OK : planning — pas de relance pendant le sommeil, activité du moment transmise.\n";

// Vie entre deux messages : journée générée une fois par jour par la tâche planifiée, racontée
// dans une anecdote spontanée, puis marquée comme racontée.
$lifeRows = $pdo->prepare('SELECT * FROM persona_life WHERE persona_id = ? ORDER BY at');
$lifeRows->execute([$personaId]);
$life = $lifeRows->fetchAll();
$lifeLogsBefore = (int) $pdo->query("SELECT COUNT(*) FROM llm_logs WHERE purpose = 'life'")->fetchColumn();
set_setting('chat_followup_force_kind', 'anecdote');
set_setting('chat_followup_max_streak', '5');
// un réveil précédent (type tiré au sort) a pu raconter un événement : on repart d'une journée vierge
$pdo->prepare('UPDATE persona_life SET told = 0 WHERE persona_id = ?')->execute([$personaId]);
$pdo->exec("UPDATE messages SET created_at = datetime(created_at, '-2 days') WHERE conversation_id = $cid");
$pdo->exec("UPDATE conversations SET last_followup_at = '' WHERE id = $cid");
$runOutput();
$lifeRequests = $followupRequests();
$system = json_decode(end($lifeRequests) ?: '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
$lifeRows->execute([$personaId]);
$told = array_column(array_filter($lifeRows->fetchAll(), static fn ($e) => (int) $e['told'] === 1), 'content');
$lifeLogs = (int) $pdo->query("SELECT COUNT(*) FROM llm_logs WHERE purpose = 'life'")->fetchColumn();
set_setting('chat_followup_force_kind', '');
set_setting('chat_followup_max_streak', '2');
if (count($life) !== 3 || $lifeLogsBefore === 0 || $lifeLogs !== $lifeLogsBefore || !str_contains($system, "raconte ce qui t'est arrivé aujourd'hui vers 0h10")
    || !str_contains($system, "Ta journée jusqu'ici") || str_contains($system, 'grande toile bleue')
    || $told !== ['Le galeriste de Lyon m’a appelée pour l’exposition.']
    || !str_contains($system, 'nouvel épisode de ton histoire « L’exposition de Lyon »')
    || !str_contains($system, '« L’exposition de Lyon » : Le galeriste veut voir ses toiles.')) {
    throw new RuntimeException('Vie du persona : journée générée une fois et racontée dans une anecdote (' . count($life)
        . " événements, $lifeLogsBefore/$lifeLogs appels, racontés : " . json_encode($told, JSON_UNESCAPED_UNICODE) . ")\n" . $system);
}
echo "OK : vie entre deux messages — journée du jour générée une fois, racontée dans une anecdote spontanée.\n";
$story = $pdo->query("SELECT * FROM persona_stories WHERE persona_id = $personaId")->fetchAll();
$linked = (int) $pdo->query("SELECT COUNT(*) FROM persona_life WHERE persona_id = $personaId AND story_id = " . (int) ($story[0]['id'] ?? 0))->fetchColumn();
if (count($story) !== 1 || $story[0]['title'] !== 'L’exposition de Lyon' || $linked !== 1
    || $story[0]['due_on'] !== chat_now()->modify('+2 days')->format('Y-m-d')) {
    throw new RuntimeException('Histoires : une histoire ouverte avec la journée, son premier événement rattaché. ' . json_encode($story, JSON_UNESCAPED_UNICODE));
}
echo "OK : histoires qui avancent — ouverte avec la journée, racontée comme un épisode dans un message spontané.\n";

// Nettoyage des souvenirs de l'histoire : promesse réglée effacée, doublons fusionnés, souvenir
// ajouté par l'utilisateur intact ; tout va dans la corbeille, d'où on peut restaurer.
$mc = [];
foreach (['Camille a promis de dire dès que Lucas répond.', 'Camille joue au concert de Léa samedi.',
    'Camille chante au concert de Léa samedi.', 'Camille a peur des orages.'] as $mcText) {
    $mc[] = $id = facts_add($personaId, $mcText);
    $pdo->exec("UPDATE user_memories SET subject = 'story' WHERE id = $id");
}
$mcMine = facts_add($personaId, 'Camille a promis de venir à mon anniversaire.');
$pdo->exec("UPDATE user_memories SET subject = 'story' WHERE id = $mcMine");
facts_guard_set($mcMine, ['origin' => 'manual']);
$mcOut = memclean_run($personaId, facts_llm_config($cid));
$mcLeft = array_column($pdo->query("SELECT id, content FROM user_memories WHERE persona_id = $personaId AND subject = 'story'")->fetchAll(), 'content', 'id');
$mcLog = (int) $pdo->query("SELECT COUNT(*) FROM llm_logs WHERE purpose = 'memclean'")->fetchColumn();
if ($mcOut['status'] !== 'done' || $mcOut['deleted'] !== 1 || $mcOut['merged'] !== 1 || isset($mcLeft[$mc[0]]) || isset($mcLeft[$mc[2]])
    || ($mcLeft[$mc[1]] ?? '') !== 'Camille joue et chante au concert de Léa samedi.' || !isset($mcLeft[$mc[3]], $mcLeft[$mcMine])
    || count(memclean_trash($personaId)) !== 2 || $mcLog !== 1 || memclean_due($personaId, chat_now())) {
    throw new RuntimeException('Nettoyage des souvenirs : ' . json_encode([$mcOut, $mcLeft, $mcLog], JSON_UNESCAPED_UNICODE));
}
echo "OK : nettoyage des souvenirs — promesse réglée effacée, doublons fusionnés, souvenirs de l’utilisateur intacts, corbeille.\n";

// Maître du jeu : coupé par défaut ; activé, il relit le fil toutes les 3 réponses, écrit son
// intervention dans le fil et joint sa note à la réponse suivante.
$gmBefore = gm_due($cid);
$pdo->prepare("UPDATE conversations SET gm_enabled = 1, gm_directive = 'Parle du Japon', gm_analyzed_id = (SELECT MAX(id) FROM messages WHERE conversation_id = ?) WHERE id = ?")
    ->execute([$cid, $cid]);
foreach (['Oh tu sais, la journée a filé.', 'Oh tu sais, rien de neuf.', 'Oh tu sais, je range l’atelier.'] as $line) {
    $say->execute([$cid, 'user', 'Et alors ?']);
    $say->execute([$cid, 'assistant', $line]);
}
$gmDue = gm_due($cid);
$gmDone = gm_analyze($cid);
$gmRow = $pdo->query("SELECT gm_note, gm_analyzed_id FROM conversations WHERE id = $cid")->fetch();
$gmLine = (string) $pdo->query("SELECT content FROM messages WHERE conversation_id = $cid AND role = 'gm' ORDER BY id DESC LIMIT 1")->fetchColumn();
$gmLog = json_decode((string) $pdo->query("SELECT request FROM llm_logs WHERE purpose = 'gm' ORDER BY id DESC LIMIT 1")->fetchColumn(), true);
$gmConv = chat_conv_effective($cid);
$gmPersona = $pdo->query('SELECT * FROM personas WHERE id = ' . (int) $gmConv['persona_id'])->fetch();
$gmBuilt = chat_build_messages($gmPersona, [], $gmConv, fetch_messages($cid, CHAT_MIN_RECENT, 0, true), 'Coucou');
$gmLast = json_encode(end($gmBuilt['messages']), JSON_UNESCAPED_UNICODE);
if ($gmBefore || !$gmDue || !$gmDone || gm_due($cid)
    || !str_contains((string) $gmRow['gm_note'], 'Pour toi, Camille Lefebvre : Camille pourrait raconter son projet de voyage au Japon.') || !str_contains((string) $gmRow['gm_note'], 'orage')
    || !str_contains($gmLine, 'Camille répète les mêmes débuts.') || !str_contains($gmLine, '→ Pour Camille Lefebvre : Camille pourrait raconter')
    || !str_contains((string) ($gmLog[0]['content'] ?? ''), 'Tu ne t\'adresses jamais à l\'utilisateur')
    || !str_contains((string) ($gmLog[0]['content'] ?? ''), 'commencent pareil')
    || !str_contains($gmLast, 'Note du maître du jeu pour ta réponse')
    || str_contains(json_encode(array_slice($gmBuilt['messages'], 1, -1), JSON_UNESCAPED_UNICODE), 'Camille répète')) {
    throw new RuntimeException('Maître du jeu : passage, intervention dans le fil et note pour la réponse suivante. ' . json_encode([$gmBefore, $gmDue, $gmDone, $gmRow, $gmLine], JSON_UNESCAPED_UNICODE));
}
$gmSpont = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = $cid AND spontaneous = 1")->fetchColumn();
echo "OK : maître du jeu — relit le fil toutes les 3 réponses, intervient dans le fil, guide la réponse suivante.\n";

// Relance : message du persona coupé → le maître du jeu le fait écrire aussitôt (case cochée par défaut),
// une seule fois ; la note a servi et s'efface.
foreach (['Le vernissage approche.', 'J’ai encadré trois toiles.', 'Et puis à la galerie, le directeur m’a dit que'] as $line) {
    $say->execute([$cid, 'user', 'Raconte !']);
    $say->execute([$cid, 'assistant', $line]);
}
$cutId = (int) $pdo->lastInsertId();
$gmRelaunched = gm_analyze($cid);
$gmAfter = $pdo->query("SELECT gm_note, gm_relaunched_id, gm_trigger FROM conversations WHERE id = $cid")->fetch();
$gmNew = $pdo->query("SELECT id, content, spontaneous FROM messages WHERE conversation_id = $cid AND role = 'assistant' ORDER BY id DESC LIMIT 1")->fetch();
$gmFollow = json_decode(end($followupRequests()) ?: '[]', true, 512, JSON_THROW_ON_ERROR)[0]['content'] ?? '';
$gmSpontAfter = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = $cid AND spontaneous = 1")->fetchColumn();
if (!$gmRelaunched || (int) $gmAfter['gm_trigger'] !== 1 || (int) $gmNew['id'] <= $cutId || (int) $gmNew['spontaneous'] !== 1
    || (int) $gmAfter['gm_relaunched_id'] !== (int) $gmNew['id'] || $gmAfter['gm_note'] !== '' || $gmSpontAfter !== $gmSpont + 1
    || !str_contains($gmFollow, "reprends exactement là où il s'est arrêté") || !str_contains($gmFollow, 'finir sa phrase sur la galerie')
    || gm_due($cid)) {
    throw new RuntimeException('Maître du jeu : relance du persona après un message coupé. ' . json_encode([$gmAfter, $gmNew, $gmSpont, $gmSpontAfter], JSON_UNESCAPED_UNICODE));
}
$pdo->exec("UPDATE conversations SET gm_enabled = 0, gm_note = '' WHERE id = $cid");
echo "OK : maître du jeu — fait écrire le persona aussitôt quand son message est coupé, une seule fois.\n";

