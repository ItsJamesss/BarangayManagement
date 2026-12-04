<?php
/**
 * DocuNest - Audit Logging
 * Barangay Mahayahay E-Record Management System
 */

if (!defined('BASE_URL')) {
    require_once __DIR__ . '/../config/app.php';
}

/**
 * Log an audit entry
 *
 * @param string      $action      Action performed (e.g. CREATE, UPDATE, DELETE, LOGIN)
 * @param string      $module      Module name (e.g. Residents, Users, Settings)
 * @param string      $description Human-readable description
 * @param int|null    $record_id   ID of the affected record
 */
function logAudit(string $action, string $module, string $description, ?int $record_id = null): void {
    try {
        $db = getDB();

        $userId   = $_SESSION['user_id'] ?? null;
        $userName = $_SESSION['user_name'] ?? 'System';

        // Get real client IP (support proxy headers)
        $ip = $_SERVER['HTTP_CLIENT_IP']
            ?? $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['REMOTE_ADDR']
            ?? '0.0.0.0';

        // Take first IP if multiple (proxy chain)
        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip)[0]);
        }

        // The cloud copy keeps its own log so replicated hall IDs never collide
        $table = isCloudNode() ? 'audit_logs_cloud' : 'audit_logs';
        $stmt = $db->prepare(
            "INSERT INTO {$table} (user_id, user_name, action, module, description, record_id, ip_address, created_at)
             VALUES (:user_id, :user_name, :action, :module, :description, :record_id, :ip_address, NOW())"
        );
        $stmt->execute([
            ':user_id'     => $userId,
            ':user_name'   => $userName,
            ':action'      => strtoupper($action),
            ':module'      => $module,
            ':description' => $description,
            ':record_id'   => $record_id,
            ':ip_address'  => $ip,
        ]);
    } catch (Exception $e) {
        // Silently fail - audit logging should not break the application
        error_log('Audit log error: ' . $e->getMessage());
    }
}
