<?php
require_once __DIR__ . '/lib/auth.php';
boot();
$_SESSION = [];
session_destroy();
header('Location: ' . base_url('login.php'));
