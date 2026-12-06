<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\Csp;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public: the OpenAPI document and a Swagger UI page that renders it. No auth.
 */
class DocsApiController extends Controller
{
    private const SPEC = ROOTPATH . 'docs/api/openapi.json';

    public function spec(): ResponseInterface
    {
        if (! is_file(self::SPEC)) {
            return $this->response->setStatusCode(404)->setJSON(['error' => 'openapi.json not found']);
        }
        $spec = json_decode((string) file_get_contents(self::SPEC), true);
        if (! is_array($spec)) {
            return $this->response->setStatusCode(500)->setJSON(['error' => 'openapi.json is not valid JSON']);
        }
        // Point the document at this installation.
        $spec['servers'] = [['url' => rtrim(site_url('api'), '/'), 'description' => 'This TicketHub']];

        return $this->response
            ->setHeader('Content-Type', 'application/json; charset=utf-8')
            ->setHeader('Access-Control-Allow-Origin', '*')
            ->setBody(json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function docs(): ResponseInterface
    {
        $specUrl = site_url('api/openapi.json');
        $nonce   = Csp::nonce();
        // Swagger UI 5.17.14, self-hosted so the page works on air-gapped
        // installs. These are cdnjs's builds, still pinned by Subresource
        // Integrity, so a changed file is refused by the browser.
        // persistAuthorization is off so a bearer token typed into "Authorize"
        // is not kept in localStorage.
        $cdn  = base_url('assets/vendor/swagger-ui/');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>TicketHub API</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="' . $cdn . 'swagger-ui.min.css" integrity="sha512-+9UD8YSD9GF7FzOH38L9S6y56aYNx3R4dYbOCgvTJ2ZHpJScsahNdaMQJU/8osUiz9FPu0YZ8wdKf4evUbsGSg==">'
            . '<style>body{margin:0;background:#fff}.topbar{display:none}</style></head><body>'
            . '<div id="swagger-ui"></div>'
            . '<script src="' . $cdn . 'swagger-ui-bundle.min.js" integrity="sha512-7ihPQv5ibiTr0DW6onbl2MIKegdT6vjpPySyIb4Ftp68kER6Z7Yiub0tFoMmCHzZfQE9+M+KSjQndv6NhYxDgg=="></script>'
            . '<script nonce="' . $nonce . '">window.addEventListener("load",function(){window.ui=SwaggerUIBundle({url:' . json_encode($specUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',dom_id:"#swagger-ui",deepLinking:true,persistAuthorization:false,tryItOutEnabled:true});});</script>'
            . '</body></html>';

        return $this->response
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // This page's own policy: inline styles are Swagger UI's own.
            ->setHeader('Content-Security-Policy', "default-src 'self'; "
                . "script-src 'self' 'nonce-" . $nonce . "'; script-src-attr 'none'; "
                . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
                . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'")
            ->setBody($html);
    }
}
