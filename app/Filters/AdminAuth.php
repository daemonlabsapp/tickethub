<?php

declare(strict_types=1);

namespace App\Filters;

use App\Enums\Role;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AdminAuth implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = SessionUser::resolve();
        if (! $user) {
            return redirect()->to('/login');
        }
        if ($user['role'] !== Role::Administrator->value) {
            session()->setFlashdata('toast', ['msg' => 'Admin is restricted to administrators', 'kind' => 'warn']);

            return redirect()->to(in_array($user['role'], [Role::Supervisor->value, Role::Agent->value], true) ? '/app/dashboard' : '/portal');
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
