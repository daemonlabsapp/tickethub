<?php

namespace Config;

use App\Filters\AdminAuth;
use App\Filters\AgentAuth;
use App\Filters\ApiAuth;
use App\Filters\Locale;
use App\Filters\MfaRequired;
use App\Filters\MustChangePassword;
use App\Filters\PortalAuth;
use App\Filters\SecurityHeaders;
use App\Filters\SessionEpoch;
use App\Filters\StepUp;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'agentAuth'     => AgentAuth::class,
        'portalAuth'    => PortalAuth::class,
        'adminAuth'     => AdminAuth::class,
        'apiAuth'       => ApiAuth::class,
        'mustChangePw'  => MustChangePassword::class,
        'sessionEpoch'  => SessionEpoch::class,
        'stepUp'        => StepUp::class,
        'locale'        => Locale::class,
        'mfaRequired'   => MfaRequired::class,
        'appHeaders'    => SecurityHeaders::class,
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'toolbar',     // Debug Toolbar
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            // Starts a fresh CSP nonce for this request; a worker process that
            // serves many requests (FrankenPHP, RoadRunner) would otherwise
            // reuse the first one.
            'appHeaders',
            // 'honeypot',
            'locale' => ['except' => ['api/*']],
            // auth/saml/acs: the POST is from the IdP, not a form of ours — it
            // carries no CSRF token and cannot be made to (the signed SAML
            // response itself is what proves the request is genuine).
            'csrf' => ['except' => ['api/*', 'auth/saml/acs']],
            // A password change/reset bumps users.session_epoch; sessions minted
            // before that are signed out on their next request.
            'sessionEpoch' => ['except' => ['api/*']],
            'mustChangePw' => ['except' => ['login', 'logout', 'forgot', 'reset/*', 'auth/*', 'api/*', 'assets/*', 'branding/*']],
            // Admin policy mfa_required_roles: users in scope must enrol an authenticator first.
            'mfaRequired' => ['except' => ['login', 'login/*', 'logout', 'forgot', 'reset/*', 'auth/*', 'api/*', 'assets/*', 'branding/*', 'account/security', 'account/security/*']],
            // 'invalidchars',
        ],
        'after' => [
            // 'honeypot',
            'secureheaders',
            // CSP, HSTS (production + HTTPS), Permissions-Policy — see App\Filters\SecurityHeaders.
            'appHeaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        // Sensitive admin changes need a recent password (App\Libraries\StepUp).
        'stepUp' => ['before' => [
            'app/admin/identity/*', 'app/admin/sso', 'app/admin/tokens', 'app/admin/tokens/*',
            'app/admin/agents', 'app/admin/agents/*', 'app/admin/people', 'app/admin/people/*',
        ]],
    ];
}
