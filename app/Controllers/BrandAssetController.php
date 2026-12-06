<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\Branding;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Serves the uploaded logo and favicon (Admin → Branding). Public: the sign-in
 * page shows them before anyone is signed in.
 *
 * Only the current logo/favicon names are served, so the URL is unguessable
 * and a replaced file disappears. A new upload gets a new random name, which is
 * why the response can be cached for a year.
 *
 * Extends the plain framework controller on purpose: no session user, no
 * remembered-login lookup for an image request.
 */
class BrandAssetController extends Controller
{
    public function show(string $name = ''): ResponseInterface
    {
        $path = Branding::servablePath($name);
        if ($path === null) {
            return $this->response->setStatusCode(404)
                ->setHeader('Cache-Control', 'no-store')
                ->setContentType('text/plain')
                ->setBody('Not found');
        }

        // The global filters start a session, and PHP's session cache limiter
        // queues "Expires: 1981" and "Pragma: no-cache" — drop them for an image.
        if (! headers_sent()) {
            header_remove('Expires');
            header_remove('Pragma');
        }

        return $this->response
            ->setContentType(Branding::mimeFor($name), '')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Cache-Control', 'public, max-age=31536000, immutable')
            ->setHeader('Content-Disposition', 'inline; filename="' . $name . '"')
            // Opened directly, the image is inert: no script, no plugins, no framing elsewhere.
            ->setHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
            ->setBody((string) file_get_contents($path));
    }
}
