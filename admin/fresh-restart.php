<?php
/**
 * Fresh Restart feature has been removed.
 * Gracefully redirect any direct URL visits/bookmarks to Admin Dashboard.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

redirect(BASE_URL . 'admin/dashboard.php');

