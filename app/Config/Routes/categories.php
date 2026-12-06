<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Admin → Ticket setup → Categories (the GET is served by AdminController as
 * the `categories` plug-in tab).
 *
 * @var RouteCollection $routes
 */
$routes->group('app', ['filter' => 'adminAuth'], static function ($routes) {
    $routes->post('admin/categories', 'Admin\CategoriesController::create');
    $routes->post('admin/categories/(:num)/rename', 'Admin\CategoriesController::rename/$1');
    $routes->post('admin/categories/(:num)/move', 'Admin\CategoriesController::move/$1');
    $routes->post('admin/categories/(:num)/toggle', 'Admin\CategoriesController::toggle/$1');
    $routes->post('admin/categories/(:num)/default', 'Admin\CategoriesController::makeDefault/$1');
    $routes->post('admin/categories/(:num)/delete', 'Admin\CategoriesController::delete/$1');
});
