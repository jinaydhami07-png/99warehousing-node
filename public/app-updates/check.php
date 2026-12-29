<?php
/**
 * Live-update endpoint for the Android app (@capgo/capacitor-updater).
 *
 * The app POSTs here on every launch with the bundle it is currently running.
 * We answer with a newer bundle, or we say there is nothing to do.
 *
 * WHY THIS EXISTS
 * ---------------
 * The app is a Capacitor shell around the same pages the website serves. The
 * native shell changes rarely; the pages change often. Shipping a page tweak
 * through the Play Store means review, then waiting for each user to update —
 * so a typo fix could take a week to reach anyone. This lets the web layer be
 * replaced in place, on next launch.
 *
 * What it must NOT be used for: anything native. Google permits over-the-air
 * updates of interpreted code — HTML, CSS and JavaScript — and not changes to
 * the app's native behaviour. A new Capacitor plugin, a new permission or a
 * targetSdk bump is a Play release, not a bundle.
 *
 * THE SAFETY NET, AND WHY IT IS NOT HERE
 * --------------------------------------
 * A broken bundle cannot be rescued by another bundle if the app no longer
 * boots far enough to ask for one. The guard is on the device: each bundle
 * must call notifyAppReady(), and one that does not is rolled back to the
 * last good bundle, or to the one compiled into the APK. That call lives in
 * www/assets/native-update.js and the build refuses to produce a bundle
 * without it on every page.
 *
 * THE REQUEST (sent by the plugin, as JSON)
 *   platform, device_id, app_id, custom_id, plugin_version,
 *   version_build, version_code, version_name, version_os,
 *   is_emulator, is_prod
 *
 *   version_name is the bundle the device is running, or "builtin" when it is
 *   still on the one shipped inside the APK.
 *
 * THE RESPONSE
 *   update:   {"version": "1.0.1", "url": "https://…/bundle.zip", "checksum": "<sha256>"}
 *   no update:{"message": "…"}
 */

declare(strict_types=1);

header('Content-Type: application/json');
/* Never cached. A cached "you are up to date" would freeze every device on
   whatever bundle was current when the cache was filled. */
header('Cache-Control: no-store, no-cache, must-revalidate');

const APP_ID = 'com.warehousing99.app';

$raw = file_get_contents('php://input');
$req = json_decode($raw ?: '[]', true);
if (!is_array($req)) $req = [];

/* Only serve our own app. This endpoint is public, and handing bundles to
   anything that asks is how someone else's app ends up running our code. */
$appId = isset($req['app_id']) ? (string) $req['app_id'] : '';
if ($appId !== '' && $appId !== APP_ID) {
    echo json_encode(['message' => 'Unknown application']);
    exit;
}

$manifestPath = __DIR__ . '/latest.json';
if (!is_readable($manifestPath)) {
    /* No release published yet. Deliberately not an error: the app asks on
       every launch, and an error here would be logged as a failure forever. */
    echo json_encode(['message' => 'No live update published']);
    exit;
}

$manifest = json_decode((string) file_get_contents($manifestPath), true);
if (!is_array($manifest) || empty($manifest['version']) || empty($manifest['url']) || empty($manifest['checksum'])) {
    error_log('app-updates: latest.json is present but incomplete');
    echo json_encode(['message' => 'No live update published']);
    exit;
}

$current = isset($req['version_name']) ? (string) $req['version_name'] : 'builtin';
$latest  = (string) $manifest['version'];

/* "builtin" means the bundle inside the APK, which carries no version we can
   compare — so anything published is newer by definition.
   Otherwise only move FORWARD: version_compare stops a device that somehow
   holds a newer bundle from being dragged back to an older one, and stops an
   identical version being re-downloaded on every single launch. */
$needsUpdate = ($current === 'builtin') || version_compare($latest, $current, '>');

if (!$needsUpdate) {
    echo json_encode(['message' => 'Up to date']);
    exit;
}

echo json_encode([
    'version'  => $latest,
    'url'      => (string) $manifest['url'],
    'checksum' => (string) $manifest['checksum'],
]);
