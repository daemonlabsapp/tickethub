<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\StepUp as Recent;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Sensitive admin actions (Config\Filters::$filters['stepUp']) need a recent
 * proof of identity: see App\Libraries\StepUp. Only changes are guarded; a
 * page can be read without it. The posted form is not replayed: the person
 * confirms, comes back to the page and submits again.
 */
class StepUp implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (strtolower($request->getMethod()) !== 'post' || ! session()->get('user_id') || Recent::recent()) {
            return null;
        }
        $back = (string) $request->getServer('HTTP_REFERER');
        $base = rtrim(site_url('/'), '/');
        // Only a page of this site is a place to come back to.
        session()->set('stepup_return', str_starts_with($back, $base . '/') ? substr($back, strlen($base)) : '/app/admin');
        session()->setFlashdata('toast', ['msg' => lang('Account.confirm.needed'), 'kind' => 'warn']);

        return redirect()->to('/account/confirm');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
