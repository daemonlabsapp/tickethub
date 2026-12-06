<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Admin → People & access → Import: bulk-add people from a CSV file.
 * The GET app/admin/import page itself is the plug-in tab (AdminController::index).
 *
 * @var RouteCollection $routes
 */
$routes->group('app', ['filter' => 'adminAuth'], static function ($routes) {
    $routes->get('admin/import/template', 'Admin\ImportController::template');
    $routes->post('admin/import/preview', 'Admin\ImportController::preview');
    $routes->post('admin/import/run', 'Admin\ImportController::run');
    $routes->post('admin/import/cancel', 'Admin\ImportController::cancel');
});
