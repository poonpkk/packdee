<?php
/** Upload a photo of a shipping slip (fallback when the QR won't scan). */
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/upload.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST only.'], 405);
if (!check_csrf($_POST['csrf'] ?? null)) json_out(['ok' => false, 'error' => 'Session expired.'], 403);
if (empty($_FILES['slip']['name'])) json_out(['ok' => false, 'error' => 'No photo.'], 400);

try {
    $path = save_uploaded_image($_FILES['slip']);
    json_out(['ok' => true, 'path' => $path]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
