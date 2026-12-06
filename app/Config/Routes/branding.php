<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Branding module routes: the public logo/favicon and the admin Branding tab
 * actions (the GET of the tab is served by AdminController; see App\Libraries\AdminTabs).
 *
 * @var RouteCollection $routes
 */

// Public: the sign-in page shows the logo before anyone is signed in.
$routes->get('branding/(:segment)', 'BrandAssetController::show/$1');

$routes->group('app', ['filter' => 'adminAuth'], static function ($routes) {
    $routes->post('admin/branding', 'Admin\BrandingController::save');
    $routes->post('admin/branding/reset', 'Admin\BrandingController::reset');
});
