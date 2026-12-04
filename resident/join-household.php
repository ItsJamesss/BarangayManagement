<?php
/**
 * DocuNest - Household QR invitation link
 * The household QR code and invitation link point here. Family members create their
 * account through resident/signup.php, which validates the invitation and joins them
 * to the household once their identity is verified.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';

$token = trim($_GET['token'] ?? '');
redirect(BASE_URL . 'resident/signup.php' . ($token !== '' ? '?invite=' . urlencode($token) : ''));
