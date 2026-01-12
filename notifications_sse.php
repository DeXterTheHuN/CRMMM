<?php
/**
 * Server-Sent Events (SSE) endpoint for notifications.
 *
 * This script streams notification counts to connected clients,
 * reducing the need for frequent polling requests. It computes
 * the same counts as the `get_counts` action in notifications_api.php
 * and sends them whenever they change. Only logged-in users can
 * connect, and admin users receive pending approval counts.
 */

require_once 'config.php';
require_once __DIR__ . '/middleware/SSEConnectionLimiter.php';

// SSE-compatible authentication check
// Instead of using Route::protect('auth') which sends HTML redirect,
// we manually check session and send SSE-formatted error if not authenticated
if (!isset($_SESSION['user_id'])) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');

    // Send SSE auth_error event (renamed from 'error' to avoid conflict with native onerror)
    echo "event: auth_error\n";
    echo "data: " . json_encode([
        'error' => 'unauthorized',
        'message' => 'Kérlek jelentkezz be!'
    ], JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
    exit;
}

// Session adatok kimentése lokális változókba MIELŐTT lezárjuk a session-t
// Kritikus: a session_write_close() után a $_SESSION tömb nem olvasható biztonságosan
$userId = $_SESSION['user_id'];
$userRole = $_SESSION['role'] ?? null;
$isAdmin = ($userRole === 'admin');

// SSE Connection Limiter middleware alkalmazása
// Limitálja a concurrent SSE kapcsolatok számát felhasználónként (max 3)
if (!SSEConnectionLimiter::checkLimit($userId)) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');

    // 429 Too Many Requests - túl sok egyidejű SSE kapcsolat
    http_response_code(429);
    echo "event: error\n";
    echo "data: " . json_encode([
        'error' => 'too_many_connections',
        'message' => 'Túl sok egyidejű kapcsolat. Kérlek zárd be a többi lapot!'
    ], JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
    exit;
}

// A session lezárása, hogy a hosszú SSE folyamat ne tartsa zárolva a PHP session-t.
// Így más kérések (pl. API hívások) párhuzamosan futhatnak.
session_write_close();

// Instantiate repositories for notifications and approval notifications.
/** @var NotificationRepository $notificationRepo */
$notificationRepo = new NotificationRepository($pdo);
/** @var ApprovalNotificationRepository $approvalNotifRepo */
$approvalNotifRepo = new ApprovalNotificationRepository($pdo);

// Ha a kliens bezárja az oldalt, a script azonnal leállhat.
// Ellenőrizzük, hogy a függvény létezik-e (bizonyos safe_mode konfigurációkban nem érhető el)
if (function_exists('ignore_user_abort')) {
    ignore_user_abort(true);
}

// PHP execution time limit feloldása SSE-hez
// Az alapértelmezett 30s limit korábban megszakítaná a kapcsolatot
set_time_limit(0);
ini_set('max_execution_time', '0');

// Maximális futási idő másodpercben. Ha elérjük, kilépünk a ciklusból, így az SSE
// kapcsolat lezárul és a kliens újra tud kapcsolódni. Ezzel megelőzzük, hogy
// végtelen folyamatok gyűljenek fel a szerveren.
$startTime = time();
$maxDuration = SSE_MAX_DURATION; // 2 perc (120 másodperc)

/*
 * Server‑Sent Events (SSE) endpoint for CRM értesítések.
 *
 * Ez az endpoint folyamatosan figyeli az adatbázist, és amint változás történik
 * az értesítések számában vagy jóváhagyási értesítésekben,
 * push‑olja az adatokat a kliensnek. Így megszüntethető a gyakori polling,
 * és valósidejű frissítéseket kaphatnak a felhasználók. A stream bezárul,
 * ha a kliens megszakítja a kapcsolatot.
 */

// SSE fejléc beállítása
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');

// Kimeneti puffer kikapcsolása
while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

// Segédváltozó a változások figyeléséhez
$lastPayloadHash = '';
$lastHeartbeat = time();

// SSE loop try-catch blokkban a graceful error handling érdekében
try {
    while (true) {
        // Kapcsolat ellenőrzése: ha a kliens bontja, kilépünk a ciklusból
        if (connection_aborted()) {
            break;
        }

        // Ha a maximális futási idő letelt, lezárjuk a ciklust, hogy a kapcsolat
        // automatikusan újracsatlakozhasson a kliens oldalon. Ezzel elkerüljük a
        // végtelenül futó folyamatokat, amelyek felhalmozódhatnak a szerveren.
        if (time() - $startTime >= $maxDuration) {
            break;
        }

        // Heartbeat mechanizmus: SSE comment küldése proxy timeout megelőzésére
        // Sok proxy/load balancer 30-60 másodperc inaktivitás után bontja a kapcsolatot
        if (time() - $lastHeartbeat >= 30) {
            echo ": ping\n\n";
            if (ob_get_level() > 0) {
                ob_flush();
            }
            // Ellenőrizzük a flush() return value-t: false = connection lost
            if (!flush()) {
                // Kliens disconnect észlelve a heartbeat során
                break;
            }
            $lastHeartbeat = time();
        }

        // 2) Függő jóváhagyások száma (csak adminoknak)
        $approvalCount = $isAdmin ? $notificationRepo->getPendingApprovalsCount() : 0;

        // 3) Új ügyfelek megyénként és összesen
        $newByCounty = $notificationRepo->getNewClientsByCounty($userId, $isAdmin);
        $newClientsCount = $notificationRepo->getNewClientsTotal($userId, $isAdmin);

        // 4) Jóváhagyási értesítések (ügyintézőknek)
        $approvalNotifications = $approvalNotifRepo->getUnreadByUser($userId);
        if (!empty($approvalNotifications)) {
            // Olvasottnak jelöljük a kiküldött értesítéseket
            foreach ($approvalNotifications as $notif) {
                try {
                    $approvalNotifRepo->markRead($notif['id'], $userId);
                } catch (PDOException $e) {
                    // Logoljuk a hibát, de folytatjuk a többi értesítéssel
                    error_log("SSE markRead failed (User: {$userId}, Notification: {$notif['id']}): " . $e->getMessage());
                }
            }
        }

        // Payload összeállítása
        $payload = [
            'approvals_pending' => (int) $approvalCount,
            'new_clients_total' => (int) $newClientsCount,
            'new_clients_by_county' => $newByCounty,
            'approval_notifications' => $approvalNotifications,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('crc32b', $json);

        // Csak akkor küldünk eseményt, ha változott valami
        if ($hash !== $lastPayloadHash) {
            echo "data: {$json}\n\n";

            // flush() return value ellenőrzés: false = connection lost
            if (ob_get_level() > 0) {
                ob_flush();
            }
            if (!flush()) {
                // Kliens disconnect észlelve
                break;
            }

            $lastPayloadHash = $hash;
        }

        // Várakozás a következő ellenőrzésig (SSE_POLL_INTERVAL = 30s)
        // Ez csökkenti az adatbázis terhelést, miközben még elfogadható frissítési gyakoriságot biztosít
        sleep(SSE_POLL_INTERVAL);

        // Memória cleanup: változók felszabadítása és garbage collection
        unset($approvalCount, $newByCounty, $newClientsCount, $approvalNotifications, $payload, $json, $hash);
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }
} catch (PDOException $e) {
    // Adatbázis hiba logolása és SSE error event küldése
    error_log("SSE Database Error (User: {$userId}): " . $e->getMessage() . " | File: " . $e->getFile() . " | Line: " . $e->getLine());

    echo "event: error\n";
    echo "data: " . json_encode(['error' => 'Database error'], JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
} catch (Exception $e) {
    // Általános hiba logolása és SSE error event küldése
    error_log("SSE General Error (User: {$userId}): " . $e->getMessage() . " | File: " . $e->getFile() . " | Line: " . $e->getLine());
    echo "event: error\n";
    echo "data: " . json_encode(['error' => 'Server error'], JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
} finally {
    // Release SSE connection slot
    SSEConnectionLimiter::releaseConnection($userId);

    // Explicit PDO connection cleanup
    $pdo = null;
}

exit;
?>