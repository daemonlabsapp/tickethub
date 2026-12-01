<?php

namespace App\Controllers\Api;

use CodeIgniter\Controller;

/** Public: the OpenAPI document and a Swagger UI page that renders it. No auth. */
class DocsApiController extends Controller
{
    private const SPEC = ROOTPATH . 'docs/api/openapi.json';

    public function spec()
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

    public function docs()
    {
        $specUrl = site_url('api/openapi.json');
        $nonce   = \App\Libraries\Csp::nonce();
        $cdn     = 'https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.17.14/';
        // Swagger UI comes from cdnjs, pinned by Subresource Integrity: a changed
        // file is refused by the browser. persistAuthorization is off so a
        // bearer token typed into "Authorize" is not kept in localStorage.
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>TicketHub API</title>'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<link rel="stylesheet" href="' . $cdn . 'swagger-ui.min.css" integrity="sha512-+9UD8YSD9GF7FzOH38L9S6y56aYNx3R4dYbOCgvTJ2ZHpJScsahNdaMQJU/8osUiz9FPu0YZ8wdKf4evUbsGSg==" crossorigin="anonymous" referrerpolicy="no-referrer">'
            . '<style>body{margin:0;background:#fff}.topbar{display:none}</style></head><body>'
            . '<div id="swagger-ui"></div>'
            . '<script src="' . $cdn . 'swagger-ui-bundle.min.js" integrity="sha512-7ihPQv5ibiTr0DW6onbl2MIKegdT6vjpPySyIb4Ftp68kER6Z7Yiub0tFoMmCHzZfQE9+M+KSjQndv6NhYxDgg==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>'
            . '<script nonce="' . $nonce . '">window.addEventListener("load",function(){window.ui=SwaggerUIBundle({url:' . json_encode($specUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',dom_id:"#swagger-ui",deepLinking:true,persistAuthorization:false,tryItOutEnabled:true});});</script>'
            . '</body></html>';

        return $this->response
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            // This page's own policy (the global one allows no CDN at all).
            ->setHeader('Content-Security-Policy', "default-src 'self'; "
                . "script-src 'nonce-" . $nonce . "' https://cdnjs.cloudflare.com; script-src-attr 'none'; "
                . "style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; img-src 'self' data:; "
                . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'")
            ->setBody($html);
    }
}
