<?php
/**
 * Passage du maître du jeu dans une conversation (src/gm.php).
 * Lancé en arrière-plan après une réponse, toutes les quelques réponses.
 *
 * Usage : php bin/gm.php <id de la conversation>
 */
require __DIR__ . '/../src/bootstrap.php';

$cid = (int) ($argv[1] ?? 0);
if ($cid <= 0) {
    fwrite(STDERR, "Usage : php bin/gm.php <id>\n");
    exit(1);
}
@set_time_limit(300);
gm_analyze($cid);
