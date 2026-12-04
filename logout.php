<?php
/**
 * DocuNest - Logout
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/resident-auth.php';

if (isResidentLoggedIn() && !isLoggedIn()) {
    clearResidentSession();
    session_regenerate_id(true);
    setFlash('success', 'You have been signed out successfully.');
    redirect(BASE_URL . 'login.php');
}
logoutUser();
