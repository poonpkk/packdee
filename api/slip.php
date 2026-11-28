<?php
/** Upload a photo of a shipping slip (fallback when the QR won't scan). */
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/upload.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => t('api.pack.post_only')], 405);
if (!check_csrf($_POST['csrf'] ?? null)) json_out(['ok' => false, 'error' => t('api.pack.session_expired')], 403);
if (empty($_FILES['slip']['name'])) json_out(['ok' => false, 'error' => t('api.slip.no_photo')], 400);

try {
    $path = save_uploaded_image($_FILES['slip']);
    json_out(['ok' => true, 'path' => $path]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
}
