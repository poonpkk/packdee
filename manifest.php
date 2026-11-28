<?php
/** PWA manifest. Served dynamically so the app name and URLs follow config()
 *  and base_url() — the app can live in a subfolder. */
require_once __DIR__ . '/lib/auth.php';
header('Content-Type: application/manifest+json');
$cfg = config();
echo json_encode([
    'name'             => $cfg['app_name'],
    'short_name'       => 'PackDee',
    'description'      => t('manifest.description'),
    'lang'             => current_lang(),
    'start_url'        => base_url('index.php'),
    'scope'            => base_url(''),
    'display'          => 'standalone',
    'orientation'      => 'portrait',
    // Splash background is the app's page colour; theme matches the
    // <meta name="theme-color"> in lib/layout.php — they must not disagree,
    // or the status bar and the splash flash two different colours.
    'background_color' => '#F5F4F0',
    'theme_color'      => '#FFFFFF',
    'icons' => [
        ['src' => base_url('assets/icons/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => base_url('assets/icons/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        // Android crops maskable icons to a circle; this one keeps the logo
        // inside the safe zone so nothing gets clipped.
        ['src' => base_url('assets/icons/icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
