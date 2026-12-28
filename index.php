<?php
declare(strict_types=1);

include $_SERVER['DOCUMENT_ROOT'] . '/includes/auth.php';

if (is_logged_in()) {
    header('Location: /dashboard');
} else {
    header('Location: /login');
}
exit;
