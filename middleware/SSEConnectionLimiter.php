<?php
/**
 * SSE Connection Limiter Middleware
 * 
 * Prevents resource exhaustion by limiting the number of concurrent
 * Server-Sent Events connections per user.
 */

class SSEConnectionLimiter
{
    /**
     * @var array Stores active connection counts per user
     */
    private static $connections = [];

    /**
     * Maximum concurrent SSE connections allowed per user
     */
    private const MAX_CONNECTIONS_PER_USER = 3;

    /**
     * Check if a user can establish a new SSE connection
     * 
     * @param int $userId User ID
     * @return bool True if connection is allowed, false if limit exceeded
     */
    public static function checkLimit($userId)
    {
        $key = "sse_conn_{$userId}";
        self::$connections[$key] = self::$connections[$key] ?? 0;

        if (self::$connections[$key] >= self::MAX_CONNECTIONS_PER_USER) {
            return false;
        }

        self::$connections[$key]++;
        return true;
    }

    /**
     * Release a connection slot when SSE endpoint terminates
     * 
     * @param int $userId User ID
     * @return void
     */
    public static function releaseConnection($userId)
    {
        $key = "sse_conn_{$userId}";
        if (isset(self::$connections[$key]) && self::$connections[$key] > 0) {
            self::$connections[$key]--;
        }
    }

    /**
     * Get current connection count for a user (for debugging/monitoring)
     * 
     * @param int $userId User ID
     * @return int Number of active connections
     */
    public static function getConnectionCount($userId)
    {
        $key = "sse_conn_{$userId}";
        return self::$connections[$key] ?? 0;
    }
}
