<?php

declare(strict_types=1);

namespace App\Filters;

use App\Enums\Role;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AgentAuth implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = SessionUser::resolve();
        if (! $user) {
            return redirect()->to('/login');
        }
        if (! Role::isStaff($user['role'])) {
            return redirect()->to('/portal');
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
