<?php

namespace App\Modules\Auth\Console;

use App\Modules\Auth\Application\Services\LegacyPermissionTemplates;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use App\Modules\Auth\Application\Services\StoredTemplateComparison;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Http\Middleware\EnsurePermission;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class PermissionBaselineCommand extends Command
{
    protected $signature = 'app:permission-baseline
        {--summary : Omit the full catalog, template grants and route list}
        {--stored : Also compare the three stored built-in business roles with their initial templates}';

    protected $description = 'Inspect permission definitions, initial grants and registered route guards (JSON, read only)';

    public function handle(Router $router, StoredTemplateComparison $comparison): int
    {
        $catalog = PermissionCatalog::all();
        ksort($catalog);
        $templates = [];
        $invalidGrants = [];
        foreach (UserRole::cases() as $role) {
            // Super administrators bypass grants for known keys; the legacy placeholder is not a writable scope.
            if ($role === UserRole::SuperAdmin) {
                continue;
            }
            $grants = LegacyPermissionTemplates::forRole($role->value);
            ksort($grants);
            $templates[$role->value] = $grants;
            foreach ($grants as $key => $scopes) {
                if (! isset($catalog[$key]) || $catalog[$key]['system_only'] || $scopes === [] || array_diff($scopes, $catalog[$key]['scopes']) !== []) {
                    $invalidGrants[$role->value][] = $key;
                }
            }
        }

        $routes = $this->guardedRoutes($router);
        $routeKeys = [];
        $guarded = 0;
        foreach ($routes as $route) {
            if ($route['permission_groups'] !== []) {
                $guarded++;
                foreach ($route['permission_groups'] as $group) {
                    foreach ($group as $key) {
                        $routeKeys[$key] = true;
                    }
                }
            }
        }
        $unknown = array_keys(array_diff_key($routeKeys, $catalog));
        sort($unknown);
        $report = [
            'catalog_count' => count($catalog),
            'risk_counts' => array_count_values(array_column($catalog, 'risk')),
            'catalog_bypass' => UserRole::SuperAdmin->value,
            'initial_grant_counts' => array_map('count', $templates),
            'route_count' => count($routes),
            'routes_with_permission' => $guarded,
            'route_key_count' => count($routeKeys),
            'unknown_route_keys' => $unknown,
            'invalid_initial_grants' => $invalidGrants,
        ];
        if (! $this->option('summary')) {
            $report += ['catalog' => $catalog, 'initial_grants' => $templates, 'routes' => $routes];
        }
        $valid = $unknown === [] && $invalidGrants === [];
        if ($this->option('stored')) {
            unset($templates[UserRole::OperationsDirector->value]);
            try {
                $report['stored_comparison'] = $comparison->compare($templates);
            } catch (Throwable) {
                // Never include database exceptions or a partial baseline in the report.
                $this->line('{"errors":{"stored_comparison_failed":1}}');

                return self::FAILURE;
            }
            foreach ($report['stored_comparison'] as $role) {
                if ($role['status'] !== 'active' || $role['invalid_grants'] > 0) {
                    $valid = false;
                }
            }
        }
        $this->output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return $valid ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{name: ?string, methods: list<string>, uri: string, action: string, auth: bool, auth_middleware: list<string>, permission_groups: list<list<string>>}> */
    private function guardedRoutes(Router $router): array
    {
        $rows = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $auth = false;
            $guards = [];
            $groups = [];
            // Resolve aliases, nested middleware groups and withoutMiddleware exclusions as the router does.
            foreach ($router->gatherRouteMiddleware($route) as $middleware) {
                if (! is_string($middleware)) {
                    continue;
                }
                [$class, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');
                if ($class === Authenticate::class) {
                    $auth = true;
                } elseif ($class === EnsurePermission::class) {
                    // One middleware is an OR; distinct middleware are cumulative.
                    $groups[] = explode(',', $parameters);
                } elseif (str_starts_with($class, 'App\\Modules\\Auth\\Http\\Middleware\\')) {
                    $guards[] = class_basename($class);
                }
            }
            if ($auth || $groups !== []) {
                $rows[] = [
                    'name' => $route->getName(), 'methods' => array_values($route->methods()),
                    'uri' => $route->uri(), 'action' => $route->getActionName(),
                    'auth' => $auth, 'auth_middleware' => $guards, 'permission_groups' => $groups,
                ];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['uri'], $a['methods'], $a['name']] <=> [$b['uri'], $b['methods'], $b['name']]);

        return $rows;
    }
}
