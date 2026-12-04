<?php
/**
 * DocuNest - Role-Based Access Control
 * Implements least-privilege access in line with the Data Privacy Act of 2012
 * (RA 10173): each role only gets the permissions its duties require.
 */

/** Roles in the barangay, with a short description of their duties. */
function rbacRoles(): array {
    return [
        'superadmin'=> ['label' => 'Super Administrator',  'desc' => 'Everything a System Administrator can do, plus system maintenance: maintenance mode, backups and system health. Only a Super Administrator can manage other Super Administrators.'],
        'admin'     => ['label' => 'System Administrator', 'desc' => 'Manages user accounts, settings, sync and backups. No access to confidential blotter records.'],
        'captain'   => ['label' => 'Punong Barangay',      'desc' => 'Full access to records, including confidential blotter/dispute records.'],
        'secretary' => ['label' => 'Barangay Secretary',   'desc' => 'Records, certificates, aid and reports. Can file blotter entries but cannot read them.'],
        'lupon'     => ['label' => 'Lupon Tagapamayapa',   'desc' => 'Handles blotter and dispute records. Read-only access to resident records.'],
        'staff'     => ['label' => 'Staff / Encoder',      'desc' => 'Encodes residents, processes certificates and releases aid. Sensitive fields are masked.'],
        'resident'  => ['label' => 'Resident',             'desc' => 'Resident account holder with access to personal resident portal.'],
    ];
}

/**
 * Permission matrix: permission => roles that have it.
 * Anything not listed here is denied.
 */
function rbacMatrix(): array {
    $all = ['admin', 'captain', 'secretary', 'lupon', 'staff'];
    $matrix = [
        'dashboard.view'        => $all,
        'residents.view'        => $all,
        'residents.manage'      => ['admin', 'captain', 'secretary', 'staff'],
        'verifications.manage'  => ['admin', 'captain', 'secretary'],
        'residents.sensitive'   => ['admin', 'captain', 'secretary'],          // contact, birth date, income unmasked
        'residents.export'      => ['admin', 'captain', 'secretary'],
        'households.manage'     => ['admin', 'captain', 'secretary', 'staff'],
        'puroks.manage'         => ['admin', 'captain', 'secretary'],
        'certificates.process'  => ['admin', 'captain', 'secretary', 'staff'],
        'certificates.delete'   => ['admin', 'captain'],
        'passes.print'          => ['admin', 'captain', 'secretary', 'staff'],
        'blotter.create'        => ['captain', 'secretary', 'lupon'],           // intake only
        'blotter.view'          => ['captain', 'lupon'],                        // confidential content
        'blotter.manage'        => ['captain', 'lupon'],
        'aid.distribute'        => ['admin', 'captain', 'secretary', 'staff'],
        'aid.manage'            => ['admin', 'captain', 'secretary'],
        'aid.override'          => ['captain', 'secretary'],                    // release despite a duplicate flag
        'benefits.manage'       => ['admin', 'captain', 'secretary', 'staff'],
        'announcements.manage'  => ['admin', 'captain', 'secretary'],
        'gis.view'              => $all,
        'gis.sensitive'         => ['captain', 'secretary'],                    // names of vulnerable residents on the map
        'gis.edit'              => ['admin', 'captain', 'secretary'],
        'reports.view'          => ['admin', 'captain', 'secretary'],
        'audit.view'            => ['admin', 'captain'],
        'users.manage'          => ['admin'],
        'settings.manage'       => ['admin'],
        'sync.manage'           => ['admin'],
        'maintenance.manage'    => [],
        'security.manage'       => [],                                         // superadmin only (added below)
    ];
    // The Super Administrator has every System Administrator permission, plus maintenance
    foreach ($matrix as $perm => $roles) {
        if (in_array('admin', $roles, true) || in_array($perm, ['maintenance.manage', 'security.manage'], true)) $matrix[$perm][] = 'superadmin';
    }
    return $matrix;
}

function currentRole(): string {
    return $_SESSION['user_role'] ?? '';
}

function roleLabel(?string $role): string {
    return rbacRoles()[$role]['label'] ?? ucfirst((string)$role);
}

/** Does the signed-in user (or the given role) have this permission? */
function can(string $permission, ?string $role = null): bool {
    $role = $role ?? currentRole();
    return in_array($role, rbacMatrix()[$permission] ?? [], true);
}

/** Stop the request unless the user has the permission; logs the denied attempt. */
function requirePermission(string $permission): void {
    requireLogin();
    if (can($permission)) return;
    if (function_exists('logAudit')) {
        logAudit('ACCESS_DENIED', 'Security', "Denied '{$permission}' on " . basename($_SERVER['PHP_SELF'] ?? ''));
    }
    setFlash('error', 'Access denied. Your role (' . roleLabel(currentRole()) . ') does not have permission for that.');
    redirect(BASE_URL . 'admin/dashboard.php');
}

/**
 * Mask a sensitive value for users without residents.sensitive.
 * e.g. 09171234567 -> 0917•••••67
 */
function maskSensitive(?string $value, string $perm = 'residents.sensitive'): string {
    $value = (string)$value;
    if ($value === '' || can($perm)) return $value;
    $len = mb_strlen($value);
    if ($len <= 4) return str_repeat('•', $len);
    return mb_substr($value, 0, 4) . str_repeat('•', max(3, $len - 6)) . mb_substr($value, -2);
}
