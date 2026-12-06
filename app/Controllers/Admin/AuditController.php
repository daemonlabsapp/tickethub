<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use CodeIgniter\HTTP\IncomingRequest;

/**
 * Admin → Audit log: read-only, so this holds only the tab's data.
 */
class AuditController extends AdminBaseController
{
    /**
     * Tab data: the most recent audit entries.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        return ['auditRows' => db_connect()->table('audit_log')->orderBy('id', 'DESC')->limit(100)->get()->getResultArray()];
    }
}
