<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\IncomingRequest;
use Throwable;

/**
 * Append-only trail of security-relevant actions: who, what, and from where
 * (IP address and browser, for web and API requests).
 */
class Audit
{
    /**
     * Whether audit_log has the ip/user_agent columns (migration AuditHardening), once per request.
     */
    private static ?bool $hasSource = null;

    public static function log(string $action, string $detail = '', ?int $userId = null): void
    {
        try {
            $db  = db_connect();
            $row = [
                'user_id'    => $userId ?? (session()->get('user_id') ?: null),
                'action'     => mb_substr($action, 0, 80),
                'detail'     => mb_substr($detail, 0, 255),
                'created_at' => date('Y-m-d H:i:s'),
            ];
            self::$hasSource ??= $db->fieldExists('ip', 'audit_log');
            $request = service('request');
            if (self::$hasSource && $request instanceof IncomingRequest) {
                $row['ip']         = mb_substr((string) $request->getIPAddress(), 0, 45);
                $row['user_agent'] = mb_substr(mb_scrub((string) $request->getUserAgent()->getAgentString(), 'UTF-8'), 0, 255) ?: null;
            }
            $db->table('audit_log')->insert($row);
        } catch (Throwable $e) {
            // Deliberately broad: failing to write the trail must not fail the action being audited.
            log_message('error', 'Audit log failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }
}
