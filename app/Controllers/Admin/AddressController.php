<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Libraries\SiteAddress;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Admin → Address & HTTPS: the tab's data and the root certificate download.
 */
class AddressController extends AdminBaseController
{
    /**
     * Tab data: what the server answers to, its certificate and anything to fix.
     */
    public static function tabData(IncomingRequest $request, ?array $me): array
    {
        $state = SiteAddress::gather($request);
        $cert  = SiteAddress::certificate($request->getGet('recheck') === null);

        return [
            'addrState'  => $state,
            'addrCert'   => $cert,
            'addrIssues' => SiteAddress::check($state, $cert),
            'addrLinks'  => SiteAddress::callbacks(),
            'addrRootCa' => is_file(SiteAddress::ROOT_CA_PATH),
        ];
    }

    /**
     * The internal CA's root certificate (TICKETHUB_TLS=internal), so an admin
     * can push it to client PCs. Public by nature — it is a CA certificate, the
     * private key never leaves Caddy's volume.
     */
    public function rootCa(): ResponseInterface
    {
        $pem = is_file(SiteAddress::ROOT_CA_PATH) ? (string) file_get_contents(SiteAddress::ROOT_CA_PATH) : '';
        if (! str_contains($pem, 'BEGIN CERTIFICATE')) {
            $this->toast(lang('Admin.msg.address.rootCaMissing'), 'warn');

            return redirect()->to('/app/admin/address');
        }

        return $this->response
            ->setHeader('Content-Type', 'application/x-x509-ca-cert')
            ->setHeader('Content-Disposition', 'attachment; filename="tickethub-root-ca.crt"')
            ->setBody($pem);
    }
}
