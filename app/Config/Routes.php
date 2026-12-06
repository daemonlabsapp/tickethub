<?php

use CodeIgniter\Router\RouteCollection;

/**
 * Core routes. Modules add their own from app/Config/Routes/*.php (required at
 * the end of this file). Order matters inside a group: a fixed path such as
 * tickets/export must come before the tickets/(:segment) pattern it would match.
 *
 * @var RouteCollection $routes
 */

// ---------------------------------------------------------------- sign-in (public)

$routes->get('/', 'AuthController::index');
$routes->get('login', 'AuthController::login');
$routes->post('login', 'AuthController::attempt');
$routes->get('logout', 'AuthController::logoutConfirm');
$routes->post('logout', 'AuthController::logout');
$routes->get('auth/azure', 'AuthController::azure');
$routes->get('auth/azure/callback', 'AuthController::azureCallback');
$routes->get('forgot', 'AuthController::forgot');
$routes->post('forgot', 'AuthController::sendReset');
$routes->get('reset/(:segment)', 'AuthController::reset/$1');
$routes->post('reset/(:segment)', 'AuthController::doReset/$1');

// ---------------------------------------------------------------- API

$routes->group('api', ['namespace' => 'App\Controllers\Api'], static function ($routes) {
    // Inbound email webhook (secret-authenticated, CSRF-exempt via Filters config).
    $routes->post('inbound-email', 'InboundEmailController::receive');

    // JSON API — bearer token bound to a user, so scoping and audit come for free.
    $routes->group('', ['filter' => 'apiAuth'], static function ($routes) {
        $routes->get('tickets', 'TicketsApiController::index');
        $routes->post('tickets', 'TicketsApiController::create');
        $routes->get('tickets/(:segment)', 'TicketsApiController::show/$1');
        $routes->post('tickets/(:segment)/reply', 'TicketsApiController::reply/$1');
    });
});

// ---------------------------------------------------------------- any signed-in user

// File downloads + own account.
$routes->group('', ['filter' => 'portalAuth'], static function ($routes) {
    $routes->get('files/(:segment)', 'FilesController::serve/$1');
    $routes->get('account/new-password', 'AccountController::newPassword');
    $routes->post('account/password', 'AccountController::password');
});

// ---------------------------------------------------------------- agent workspace (/app)

$routes->group('app', ['filter' => 'agentAuth'], static function ($routes) {
    $routes->get('dashboard', 'DashboardController::index');

    // Tickets
    $routes->group('tickets', static function ($routes) {
        $routes->get('/', 'TicketsController::index');
        $routes->get('export', 'TicketsController::export');
        $routes->post('/', 'TicketsController::create');
        $routes->post('bulk', 'TicketsController::bulk');
        $routes->post('views', 'TicketsController::saveView');
        $routes->post('views/(:num)/delete', 'TicketsController::deleteView/$1');
        $routes->get('(:segment)', 'TicketsController::show/$1');
        $routes->post('(:segment)/message', 'TicketsController::message/$1');
        $routes->post('(:segment)/update', 'TicketsController::update/$1');
        $routes->post('(:segment)/resolve', 'TicketsController::resolve/$1');
        $routes->post('(:segment)/reopen', 'TicketsController::reopen/$1');
        $routes->post('(:segment)/escalate', 'TicketsController::escalate/$1');
        $routes->post('(:segment)/delete', 'TicketsController::delete/$1');
        $routes->get('(:segment)/merge-search', 'TicketsController::mergeSearch/$1');
        $routes->post('(:segment)/merge', 'TicketsController::merge/$1');
        $routes->post('(:segment)/approve', 'TicketsController::approveRequest/$1');
        $routes->post('(:segment)/reject', 'TicketsController::rejectRequest/$1');
        $routes->post('(:segment)/claim', 'TicketsController::claim/$1');
        $routes->post('(:segment)/tasks', 'TicketsController::addTask/$1');
        $routes->post('(:segment)/tasks/(:num)/toggle', 'TicketsController::toggleTask/$1/$2');
        $routes->post('(:segment)/links', 'TicketsController::linkTicket/$1');
        $routes->post('(:segment)/links/(:num)/remove', 'TicketsController::unlinkTicket/$1/$2');
        $routes->post('(:segment)/time', 'TicketsController::logTime/$1');
        $routes->post('(:segment)/time/(:num)/delete', 'TicketsController::deleteTime/$1/$2');
        $routes->post('(:segment)/watchers', 'TicketsController::addWatcher/$1');
        $routes->post('(:segment)/watchers/(:num)/remove', 'TicketsController::removeWatcher/$1/$2');
        $routes->post('(:segment)/tags', 'TicketsController::addTag/$1');
        $routes->post('(:segment)/tags/remove', 'TicketsController::removeTag/$1');
        $routes->post('(:segment)/tasks/(:num)/delete', 'TicketsController::deleteTask/$1/$2');
        $routes->post('(:segment)/fields', 'TicketsController::fields/$1');
        $routes->post('(:segment)/assets', 'TicketsController::linkAsset/$1');
    });

    // Problems
    $routes->group('problems', static function ($routes) {
        $routes->get('/', 'ProblemsController::index');
        $routes->post('/', 'ProblemsController::create');
        $routes->get('(:num)', 'ProblemsController::show/$1');
        $routes->post('(:num)', 'ProblemsController::update/$1');
        $routes->post('(:num)/delete', 'ProblemsController::delete/$1');
        $routes->get('(:num)/link-search', 'ProblemsController::linkSearch/$1');
        $routes->post('(:num)/link', 'ProblemsController::link/$1');
        $routes->post('(:num)/unlink/(:num)', 'ProblemsController::unlink/$1/$2');
    });

    // Changes
    $routes->group('changes', static function ($routes) {
        $routes->get('/', 'ChangesController::index');
        $routes->get('(:num)', 'ChangesController::show/$1');
        $routes->post('(:num)/link', 'ChangesController::link/$1');
        $routes->post('(:num)/unlink/(:num)', 'ChangesController::unlink/$1/$2');
        $routes->post('/', 'ChangesController::create');
        $routes->post('(:num)/approve', 'ChangesController::approve/$1');
        $routes->post('(:num)/reject', 'ChangesController::reject/$1');
        $routes->post('(:num)/state', 'ChangesController::state/$1');
        $routes->post('(:num)', 'ChangesController::update/$1');
        $routes->post('(:num)/delete', 'ChangesController::delete/$1');
    });

    // Assets
    $routes->group('assets', static function ($routes) {
        $routes->get('/', 'AssetsController::index');
        $routes->get('import', 'AssetsController::importForm');
        $routes->post('import', 'AssetsController::import');
        $routes->post('/', 'AssetsController::create');
        $routes->get('(:num)', 'AssetsController::show/$1');
        $routes->get('(:num)/modal', 'AssetsController::modal/$1');
        $routes->get('(:num)/edit', 'AssetsController::editModal/$1');
        $routes->get('(:num)/assign-search', 'AssetsController::assignSearch/$1');
        $routes->post('(:num)/assign', 'AssetsController::assign/$1');
        $routes->post('(:num)', 'AssetsController::update/$1');
        $routes->post('(:num)/delete', 'AssetsController::delete/$1');
        $routes->post('(:num)/ticket', 'AssetsController::raiseTicket/$1');
    });

    // Service catalog
    $routes->group('catalog', static function ($routes) {
        $routes->get('/', 'CatalogController::index');
        $routes->post('/', 'CatalogController::create');
        $routes->post('(:num)/request', 'CatalogController::request/$1');
        $routes->post('(:num)/update', 'CatalogController::update/$1');
        $routes->post('(:num)/delete', 'CatalogController::delete/$1');
    });

    // Knowledge base
    $routes->group('kb', static function ($routes) {
        $routes->get('/', 'KnowledgeController::index');
        $routes->get('suggest', 'KnowledgeController::suggest');
        $routes->post('/', 'KnowledgeController::create');
        $routes->get('(:num)', 'KnowledgeController::article/$1');
        $routes->post('(:num)/vote', 'KnowledgeController::vote/$1');
        $routes->post('(:num)/update', 'KnowledgeController::update/$1');
        $routes->post('(:num)/delete', 'KnowledgeController::delete/$1');
    });

    // Reports
    $routes->get('reports', 'ReportsController::index');
    $routes->get('reports/export', 'ReportsController::export');

    // Announcements
    $routes->post('announcements', 'AnnouncementsController::create');
    $routes->post('announcements/(:num)', 'AnnouncementsController::update/$1');
    $routes->post('announcements/(:num)/delete', 'AnnouncementsController::delete/$1');

    // Search palette, requester history, notifications
    $routes->get('search', 'SearchController::palette');
    $routes->get('users/(:num)/history', 'SearchController::requesterHistory/$1');
    $routes->get('notifications', 'SearchController::notifications');
    $routes->post('notifications/read', 'SearchController::readAllNotifications');
    $routes->post('notifications/(:num)/read', 'SearchController::readNotification/$1');
});

// ---------------------------------------------------------------- admin area (Administrators only)

// The page (one URL per tab, see App\Libraries\AdminTabs) is AdminController;
// each tab's actions are a controller under App\Controllers\Admin. Module tabs
// register their actions in app/Config/Routes/*.php.
$routes->group('app/admin', ['filter' => 'adminAuth'], static function ($routes) {
    $routes->get('/', 'AdminController::index');
    $routes->get('(:segment)', 'AdminController::index/$1');

    $routes->group('', ['namespace' => 'App\Controllers\Admin'], static function ($routes) {
        // People & access
        $routes->post('agents', 'AgentsController::create');
        $routes->post('agents/(:num)', 'AgentsController::update/$1');
        $routes->post('people', 'PeopleController::create');
        $routes->post('people/(:num)', 'PeopleController::update/$1');
        $routes->post('groups', 'GroupsController::create');
        $routes->post('groups/(:num)', 'GroupsController::update/$1');
        $routes->post('groups/(:num)/delete', 'GroupsController::delete/$1');

        // Service levels and automation
        $routes->post('slas', 'SlaController::create');
        $routes->post('slas/(:num)', 'SlaController::update/$1');
        $routes->post('slas/(:num)/delete', 'SlaController::delete/$1');
        $routes->post('rules', 'RulesController::create');
        $routes->post('rules/(:num)', 'RulesController::update/$1');
        $routes->post('rules/(:num)/delete', 'RulesController::delete/$1');
        $routes->post('rules/run', 'RulesController::run');

        // Ticket setup
        $routes->post('fields', 'FieldsController::create');
        $routes->post('fields/(:num)', 'FieldsController::update/$1');
        $routes->post('fields/(:num)/delete', 'FieldsController::delete/$1');

        // Routing
        $routes->post('routing', 'RoutingController::create');
        $routes->post('routing/default', 'RoutingController::saveDefaults');
        $routes->post('routing/(:num)', 'RoutingController::update/$1');
        $routes->post('routing/(:num)/delete', 'RoutingController::delete/$1');

        // Business hours
        $routes->post('hours', 'HoursController::create');
        $routes->post('hours/(:num)', 'HoursController::update/$1');

        // Email: templates, sending, inbound webhook, Microsoft 365 and IMAP mailboxes
        $routes->post('templates/(:num)', 'EmailTemplatesController::update/$1');
        $routes->post('mail', 'MailController::save');
        $routes->post('mail/test', 'MailController::test');
        $routes->post('inbound', 'MailController::saveInbound');
        $routes->post('graph', 'MailController::saveGraph');
        $routes->post('graph/fetch', 'MailController::fetchGraph');
        $routes->post('imap', 'MailController::saveImap');
        $routes->post('imap/test', 'MailController::testImap');
        $routes->post('imap/fetch', 'MailController::fetchImap');

        // Integrations: API tokens and PDQ Connect
        $routes->post('tokens', 'IntegrationsController::createToken');
        $routes->post('tokens/(:num)/revoke', 'IntegrationsController::revokeToken/$1');
        $routes->post('pdq', 'IntegrationsController::savePdq');
        $routes->post('pdq/test', 'IntegrationsController::testPdq');
        $routes->post('pdq/sync', 'IntegrationsController::syncPdq');

        // Single sign-on
        $routes->post('sso', 'SsoController::save');

        // Site-wide time zone and language (on the Business hours tab)
        $routes->post('timezone', 'HoursController::saveTimezone');
        $routes->post('locale', 'HoursController::saveLocale');

        // The on/off switch on several tabs
        $routes->post('toggle/(:segment)/(:num)', 'ToggleController::toggle/$1/$2');
    });
});

// ---------------------------------------------------------------- self-service portal

$routes->group('portal', ['filter' => 'portalAuth'], static function ($routes) {
    $routes->get('/', 'PortalController::home');
    $routes->get('catalog', 'PortalController::catalog');
    $routes->post('catalog/(:num)/request', 'PortalController::requestItem/$1');
    $routes->get('kb', 'PortalController::kb');
    $routes->get('kb/suggest', 'PortalController::kbSuggest');
    $routes->get('kb/(:num)', 'PortalController::article/$1');
    $routes->post('kb/(:num)/vote', 'PortalController::vote/$1');
    $routes->get('new', 'PortalController::newTicket');
    $routes->post('new', 'PortalController::submitTicket');
    $routes->get('tickets', 'PortalController::myTickets');
    $routes->get('tickets/(:segment)', 'PortalController::ticket/$1');
    $routes->post('tickets/(:segment)/reply', 'PortalController::reply/$1');
    $routes->post('tickets/(:segment)/rate', 'PortalController::rate/$1');
    $routes->get('search', 'PortalController::search');
});

// ---------------------------------------------------------------- module route files

// Each module registers its own routes in app/Config/Routes/<module>.php with
// $routes in scope, so modules can be added without editing this file.
foreach (glob(APPPATH . 'Config/Routes/*.php') ?: [] as $routeFile) {
    require $routeFile;
}
