<?php
/**
 * PDO 单例连接
 */
require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;
    // 已有连接：检测是否存活（防止 "MySQL server has gone away"）
    if ($pdo !== null) {
        try {
            $pdo->query("SELECT 1")->fetchColumn();
            return $pdo;
        } catch (Throwable) {
            $pdo = null; // 连接已断，重置后重新连接
        }
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // 真预备语句
        ]);
        // 对齐连接与表的 collation，避免 utf8mb4_general_ci 与 utf8mb4_unicode_ci
        // 冲突导致中文 LIKE 匹配失败
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        if (DEBUG) {
            die('数据库连接失败: ' . htmlspecialchars($e->getMessage()));
        }
        die('数据库连接失败，请稍后重试。');
    }
    return $pdo;
}
