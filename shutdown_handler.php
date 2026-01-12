<?php
/**
 * Shutdown Handler - Biztosítja a PDO kapcsolatok megfelelő lezárását
 * 
 * Ez a handler minden script végén lefut, és:
 * - Explicit lezárja a PDO kapcsolatot
 * - Felszabadítja a memóriát
 * - Megelőzi a kapcsolat pool kimerülését
 */

register_shutdown_function(function () {
    global $pdo;

    // Zárjuk le a PDO kapcsolatot explicit módon
    if (isset($pdo) && $pdo instanceof PDO) {
        $pdo = null;
    }

    // Szabadítsuk fel a memóriát
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
});
