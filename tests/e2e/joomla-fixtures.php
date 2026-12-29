<?php

declare(strict_types=1);

// Run inside a Joomla container: enables the plugin and writes the test article; prints its path.
require '/var/www/html/configuration.php';
$c = new JConfig();
$db = new PDO("mysql:host={$c->host};dbname={$c->db};charset=utf8mb4", $c->user, $c->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p = $c->dbprefix;
$db->exec("UPDATE {$p}extensions SET enabled = 1 WHERE element = 'edgeperf' AND folder = 'system'");
$layout = require __DIR__ . '/layout.php';
$id = (int) $db->query("SELECT id FROM {$p}content WHERE alias = 'edgeperf'")->fetchColumn();
if ($id === 0) {
    $user = (int) $db->query("SELECT MIN(id) FROM {$p}users")->fetchColumn();
    $row = ['title' => 'edgeperf', 'alias' => 'edgeperf', 'introtext' => '', 'fulltext' => '', 'state' => 1, 'catid' => 2, 'created' => '2026-01-01 00:00:00', 'created_by' => $user,
        'modified' => '2026-01-01 00:00:00', 'publish_up' => '2026-01-01 00:00:00', 'images' => '{}', 'urls' => '{}', 'attribs' => '{}', 'metadata' => '{}', 'metakey' => '', 'metadesc' => '', 'access' => 1, 'language' => '*'];
    $columns = implode(',', array_map(static fn(string $k): string => "`{$k}`", array_keys($row)));
    $db->prepare("INSERT INTO {$p}content ({$columns}) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    $id = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO {$p}workflow_associations (item_id, stage_id, extension) VALUES (?, 1, 'com_content.article')")->execute([$id]);
}
$db->prepare("UPDATE {$p}content SET `fulltext` = ? WHERE id = ?")->execute([$layout('images/edgeperf-e2e'), $id]);
echo "/index.php?option=com_content&view=article&id={$id}\n";
