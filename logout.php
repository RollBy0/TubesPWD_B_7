<?php
/** Keluar dari sesi. */
require __DIR__ . '/init.php';

if (is_post()) {
    verify_csrf();
    $_SESSION = [];
    session_destroy();
}
redirect('index.php');