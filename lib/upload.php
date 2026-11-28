<?php
/** Validate + store an uploaded item photo. Returns relative path or throws. */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';

/**
 * @param array  $file  one entry from $_FILES
 * @return string relative path like "uploads/itm_abc123.jpg"
 * @throws RuntimeException on any problem
 */
function save_uploaded_image(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(t('upload.err.failed', ['code' => $file['error'] ?? '?']));
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException(t('upload.err.too_large'));
    }
    // Verify it is really an image, and pick the extension from its real type.
    $info = @getimagesize($file['tmp_name']);
    $allowed = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF  => 'gif',
    ];
    if ($info === false || !isset($allowed[$info[2]])) {
        throw new RuntimeException(t('upload.err.type'));
    }
    $ext = $allowed[$info[2]];

    $dir = __DIR__ . '/../uploads';
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    if (!is_writable($dir)) { throw new RuntimeException(t('upload.err.not_writable')); }

    $name = 'itm_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException(t('upload.err.save'));
    }
    @chmod($dest, 0644);
    return 'uploads/' . $name;
}

/** Delete a stored image (best effort). */
function delete_item_image(?string $path): void {
    if (!$path) return;
    $full = __DIR__ . '/../' . $path;
    if (is_file($full) && str_starts_with(realpath($full) ?: '', realpath(__DIR__ . '/../uploads') ?: 'x')) {
        @unlink($full);
    }
}
