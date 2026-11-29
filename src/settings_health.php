<?php
declare(strict_types=1);

/*
 * Bilan en haut des Réglages : ce qui marche, ce qui demande un geste, avec un lien vers le réglage.
 * Aucun appel réseau ici : la liste des modèles du serveur de discussion est déjà demandée par la page.
 *
 * Chaque point : ['id', 'state' => ok|warn|ko|off, 'title', 'text', 'go' => ancre (onglet ou section)].
 */

/**
 * @param array $chatCfg    configuration du modèle de discussion (sans la clé)
 * @param array $chatModels modèles annoncés par ce serveur ([] = injoignable ou non configuré)
 */
function settings_health(array $chatCfg, array $chatModels, ?int $now = null): array
{
    $now ??= time();
    $items = [];

    // 1. discussion : le modèle qui fait parler les personas
    $model = trim((string) ($chatCfg['model'] ?? ''));
    $base  = trim((string) ($chatCfg['base_url'] ?? ''));
    $ids   = array_map(static fn ($m) => (string) ($m['id'] ?? $m), $chatModels);
    $fallback = llm_ready() ? (string) (llm_config()['model'] ?? '') : '';
    if ($base === '') {
        $items[] = ['id' => 'chat', 'state' => 'ko', 'title' => t('health.chat'), 'text' => t('health.chat_missing'), 'go' => 'conn'];
    } elseif ($chatModels === []) {
        $items[] = ['id' => 'chat', 'state' => 'ko', 'title' => t('health.chat'),
            'text' => $fallback !== '' ? t('health.chat_down_fallback', ['model' => $fallback]) : t('health.chat_down'), 'go' => 'conn'];
    } elseif ($model === '') {
        // aucun modèle choisi : l'app prend elle-même un modèle du serveur (chat_llm_config)
        $items[] = ['id' => 'chat', 'state' => 'ok', 'title' => t('health.chat'), 'text' => t('health.chat_auto'), 'go' => 'conn'];
    } elseif (!in_array($model, $ids, true)) {
        $items[] = ['id' => 'chat', 'state' => 'warn', 'title' => t('health.chat'), 'text' => t('health.chat_unknown', ['model' => $model]), 'go' => 'conn'];
    } else {
        $items[] = ['id' => 'chat', 'state' => 'ok', 'title' => t('health.chat'), 'text' => $model, 'go' => 'conn'];
    }

    // 2. création de fiches et boutons IA
    $llm = llm_config();
    $items[] = llm_ready()
        ? ['id' => 'ia', 'state' => 'ok', 'title' => t('health.ia'), 'text' => (string) $llm['model'], 'go' => 'ia']
        : ['id' => 'ia', 'state' => 'warn', 'title' => t('health.ia'), 'text' => t('health.ia_missing'), 'go' => 'ia'];

    // 3. souvenirs durables
    $facts = facts_settings();
    if ($facts['frequency'] === 'off') {
        $items[] = ['id' => 'facts', 'state' => 'off', 'title' => t('health.facts'), 'text' => t('health.facts_off'), 'go' => 'facts'];
    } elseif ($facts['model'] === 'remote' && !llm_ready()) {
        $items[] = ['id' => 'facts', 'state' => 'warn', 'title' => t('health.facts'), 'text' => t('health.facts_remote_missing'), 'go' => 'facts'];
    } else {
        $items[] = ['id' => 'facts', 'state' => 'ok', 'title' => t('health.facts'),
            'text' => $facts['model'] === 'remote' ? t('health.facts_remote') : t('health.facts_local'), 'go' => 'facts'];
    }

    // 4. messages spontanés : la tâche planifiée doit passer régulièrement
    if (setting('chat_followup_enabled', '1') !== '1') {
        $items[] = ['id' => 'followup', 'state' => 'off', 'title' => t('health.followup'), 'text' => t('health.followup_off'), 'go' => 'followup'];
    } else {
        $last = setting('followup_last_run', '');
        $age  = $last !== '' ? $now - (int) strtotime($last . ' UTC') : null;
        $items[] = match (true) {
            $age === null => ['id' => 'followup', 'state' => 'warn', 'title' => t('health.followup'), 'text' => t('health.followup_never'), 'go' => 'followup'],
            $age > 2 * 3600 => ['id' => 'followup', 'state' => 'warn', 'title' => t('health.followup'), 'text' => t('health.followup_stale', ['when' => rel_time_long($last)]), 'go' => 'followup'],
            default => ['id' => 'followup', 'state' => 'ok', 'title' => t('health.followup'), 'text' => t('health.followup_ok', ['when' => rel_time_long($last)]), 'go' => 'followup'],
        };
    }

    // 5. sauvegarde : jamais faite, ou trop ancienne (plus de 30 jours)
    $backup = setting('backup_last_at', '');
    $bAge   = $backup !== '' ? $now - (int) strtotime($backup . ' UTC') : null;
    $items[] = match (true) {
        $bAge === null => ['id' => 'backup', 'state' => 'warn', 'title' => t('health.backup'), 'text' => t('health.backup_never'), 'go' => 'backup'],
        $bAge > 30 * 86400 => ['id' => 'backup', 'state' => 'warn', 'title' => t('health.backup'), 'text' => t('health.backup_old', ['when' => rel_time_long($backup)]), 'go' => 'backup'],
        default => ['id' => 'backup', 'state' => 'ok', 'title' => t('health.backup'), 'text' => t('health.backup_ok', ['when' => rel_time_long($backup)]), 'go' => 'backup'],
    };

    // 6. GIF : activés sur au moins un persona mais aucune clé KLIPY
    $gifPersonas = (int) db()->query('SELECT COUNT(*) FROM personas WHERE klipy_formats > 0 AND archived = 0')->fetchColumn();
    if ($gifPersonas > 0 && setting('klipy_api_key') === '') {
        $items[] = ['id' => 'klipy', 'state' => 'warn', 'title' => t('health.klipy'), 'text' => t('health.klipy_missing', $gifPersonas), 'go' => 'klipy'];
    }

    return $items;
}

/** Nombre de points qui demandent un geste (avertissements et blocages). */
function settings_health_issues(array $items): int
{
    return count(array_filter($items, static fn (array $i) => in_array($i['state'], ['warn', 'ko'], true)));
}
