<?php

namespace App\Modules\Auth\Application\Services;

use InvalidArgumentException;

/**
 * The single source of truth for permissions exposed by the application.
 *
 * Permission records intentionally contain the scope choices supported by the
 * permission itself.  A role or a user override may select only one of these
 * values; scope is never inferred from another permission in the same module.
 */
final class PermissionCatalog
{
    /** @var array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>|null */
    private static ?array $definitions = null;

    /**
     * Return locale-independent structural permission definitions.
     *
     * @return array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>
     */
    public static function all(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $definitions = [];
        $add = static function (
            string $module,
            string $prefix,
            array $operations,
            array $scopes,
            ?string $readPermission = null,
            array $riskOverrides = [],
            array $systemOnly = [],
        ) use (&$definitions): void {
            foreach ($operations as $operation) {
                $key = $prefix.'.'.$operation;
                $risk = $riskOverrides[$operation] ?? self::riskFor($operation, $prefix);
                $requires = [];
                if ($readPermission !== null && $operation !== 'view' && $readPermission !== $key) {
                    $requires[] = $readPermission;
                }
                $definitions[$key] = [
                    'label' => 'permissions.items.'.$key,
                    'module' => $module,
                    'risk' => $risk,
                    'scopes' => array_values($scopes),
                    'requires' => $requires,
                    'system_only' => in_array($operation, $systemOnly, true),
                ];
            }
        };

        $add('dashboard', 'dashboard', ['view', 'organization.view', 'export'], ['own', 'organization_read'], 'dashboard.view');
        $add('search', 'search', ['global.use'], ['own', 'group', 'organization_read']);
        $add('direct.team', 'direct.team', ['view'], ['own', 'organization_read']);
        $add('offline.team', 'offline.team', ['view'], ['group', 'organization_read']);

        foreach (['direct', 'offline'] as $kind) {
            $scopes = $kind === 'direct' ? ['own', 'organization_read'] : ['own', 'group', 'organization_read'];
            $base = $kind.'.customers.view';
            $add($kind.'.customers', $kind.'.customers', [
                'view', 'create', 'update', 'sensitive.view', 'sensitive.download',
            ], $scopes, null, [
                'sensitive.view' => 'sensitive',
                'sensitive.download' => 'sensitive',
            ]);
            $definitions[$kind.'.customers.sensitive.view']['requires'] = [$base];
            $definitions[$kind.'.customers.sensitive.download']['requires'] = [$base, $kind.'.customers.sensitive.view'];

            $add($kind.'.followups', $kind.'.followups', ['view', 'create'], $scopes, $kind.'.customers.view');
            $add($kind.'.customer_status', $kind.'.customer_status', [
                'change', 'rollback.request', 'rollback.withdraw', 'rollback.review',
            ], $scopes, $kind.'.customers.view');
            $definitions[$kind.'.customer_status.rollback.request']['risk'] = 'high';
            $definitions[$kind.'.customer_status.rollback.review']['risk'] = 'high';
            $add($kind.'.transfers', $kind.'.transfers', [
                'request', 'withdraw', 'review', 'execute', 'bulk',
            ], $scopes, $kind.'.customers.view');
            $definitions[$kind.'.transfers.review']['risk'] = 'high';
            $definitions[$kind.'.transfers.execute']['risk'] = 'high';
            $definitions[$kind.'.transfers.bulk']['risk'] = 'high';
            $add($kind.'.orders', $kind.'.orders', [
                'view', 'create', 'draft.manage', 'update', 'correct', 'cancel', 'reopen',
                'rollback_completed', 'complete', 'restore_completion', 'delete', 'restore', 'recycle_bin.view',
            ], $scopes, null, [
                'correct' => 'high', 'rollback_completed' => 'high', 'complete' => 'high', 'restore_completion' => 'high',
                'delete' => 'high', 'restore' => 'high',
            ]);
            foreach (['draft.manage', 'update', 'correct', 'cancel', 'reopen', 'rollback_completed', 'complete', 'restore_completion', 'delete', 'restore', 'recycle_bin.view'] as $operation) {
                $definitions[$kind.'.orders.'.$operation]['requires'] = [$kind.'.orders.view'];
            }
            $add($kind.'.appointments', $kind.'.appointments', ['view', 'reschedule'], $scopes, $kind.'.customers.view');
            $add($kind.'.order_evidence', $kind.'.order_evidence', ['upload', 'download'], $scopes, $kind.'.orders.view', ['download' => 'sensitive']);
        }

        $add('offline.agents', 'offline.agents', [
            'view', 'create', 'update', 'status', 'grade.correct',
        ], ['group', 'organization_read'], 'offline.agents.view', ['grade.correct' => 'high']);

        $add('direct.commissions', 'direct.commissions', ['view'], ['own', 'organization_read']);
        $add('bd_commissions', 'bd_commissions', [
            'view', 'preview', 'generate', 'approve', 'confirm', 'adjust', 'export',
        ], ['group', 'organization_read'], 'bd_commissions.view', ['generate' => 'high', 'approve' => 'high', 'confirm' => 'high', 'adjust' => 'high', 'export' => 'sensitive']);
        $add('institutions.sales', 'institutions.sales', [
            'view', 'detail', 'export',
        ], ['organization_read', 'group'], 'institutions.sales.view');
        $add('institutions.returns', 'institutions.returns', [
            'view', 'template.download', 'upload', 'process', 'download',
        ], ['own', 'group', 'organization_read'], 'institutions.returns.view', ['process' => 'high', 'download' => 'sensitive']);

        $add('reminders', 'reminders', [
            'view', 'create', 'complete', 'snooze', 'transfer', 'cancel', 'history.view', 'notifications.retry',
        ], ['own', 'group', 'organization_read'], 'reminders.view', ['transfer' => 'high', 'notifications.retry' => 'high']);
        $add('reports', 'reports', [
            'query', 'saved_queries.create', 'saved_queries.update', 'saved_queries.delete', 'saved_queries.shared.manage',
        ], ['own', 'group', 'organization_read'], 'reports.query', ['saved_queries.shared.manage' => 'high']);
        $add('reports.export', 'reports.export', [
            'create', 'retry', 'download',
        ], ['own', 'group', 'organization_read'], 'reports.query', ['download' => 'sensitive']);

        $add('settlements', 'settlements', [
            'view', 'detail.view', 'history.view', 'preview', 'generate', 'historical.generate',
            'approve', 'reject', 'payment.record', 'status.correct', 'refresh', 'refresh.batch', 'runs.supplement',
            'reconciliation.export', 'late.submit', 'late.review', 'late.post', 'late.reverse',
            'documents.regenerate', 'documents.download', 'archive.download', 'exceptions.view', 'exceptions.download',
            'runs.retry', 'runs.redispatch', 'notifications.retry', 'generation.regenerate', 'recovery.historical', 'recovery.batch',
        ], ['group', 'organization_read'], 'settlements.view', [
            'generate' => 'high', 'historical.generate' => 'high', 'approve' => 'high', 'reject' => 'high', 'payment.record' => 'high',
            'status.correct' => 'high', 'refresh' => 'high', 'refresh.batch' => 'high', 'runs.supplement' => 'high',
            'reconciliation.export' => 'sensitive', 'late.submit' => 'normal', 'late.review' => 'high', 'late.post' => 'high', 'late.reverse' => 'high',
            'documents.regenerate' => 'high', 'archive.download' => 'sensitive',
            'documents.download' => 'sensitive', 'exceptions.download' => 'sensitive', 'runs.retry' => 'high', 'runs.redispatch' => 'high',
            'notifications.retry' => 'high', 'generation.regenerate' => 'high', 'recovery.historical' => 'high', 'recovery.batch' => 'high',
        ], ['generate', 'historical.generate', 'runs.retry', 'runs.redispatch', 'recovery.batch']);
        $add('settlements.paid_orders', 'settlements.paid_orders', ['correct'], ['group', 'organization_read'], 'settlements.view', ['correct' => 'high']);

        $add('config.users', 'config.users', [
            'view', 'invite', 'activate', 'deactivate', 'invitation.resend', 'password.reset', 'notifications.update',
        ], ['none'], 'config.users.view', ['deactivate' => 'high', 'password.reset' => 'sensitive']);
        $add('config.business_groups', 'config.business_groups', [
            'view', 'create', 'update', 'deactivate', 'members.assign', 'members.end', 'bd.replace', 'agents.assign', 'agents.end',
        ], ['none'], 'config.business_groups.view', ['deactivate' => 'high', 'members.end' => 'high', 'bd.replace' => 'high', 'agents.end' => 'high']);
        $add('config', 'config', [
            'customer_status.manage', 'direct_channels.manage', 'agent_types.manage', 'agent_policies.manage',
            'agent_grades.manage', 'institutions.manage', 'dictionaries.manage', 'parameters.manage',
            'direct_commission_rates.manage', 'agent_commission_rates.manage', 'agent_special_rates.manage', 'bd_commission_rules.manage',
            'settlement_periods.manage', 'reminder_rules.manage', 'reminder_templates.manage', 'notification_recipients.manage',
        ], ['none'], null, [
            'direct_commission_rates.manage' => 'high', 'agent_commission_rates.manage' => 'high', 'agent_special_rates.manage' => 'high',
            'bd_commission_rules.manage' => 'high', 'settlement_periods.manage' => 'high',
        ]);
        foreach (['customer', 'agent', 'settlement'] as $owner) {
            $add('config.'.$owner, 'config.'.$owner, ['history.view', 'rollback'], ['none'], null, ['rollback' => 'high']);
        }
        $add('imports.historical', 'imports.historical', [
            'view', 'templates.download', 'upload', 'preflight', 'reparse', 'issues.resolve', 'issues.download', 'commit', 'rollback',
        ], ['none'], 'imports.historical.view', ['commit' => 'high', 'rollback' => 'high', 'issues.resolve' => 'high']);
        $add('imports.reference', 'imports.reference', [
            'view', 'templates.download', 'upload', 'preflight', 'reparse', 'issues.download', 'commit',
        ], ['none'], 'imports.reference.view', ['commit' => 'high']);
        $add('audit', 'audit', ['view'], ['none']);
        $add('auth', 'auth', [
            'roles.view', 'roles.manage', 'roles.assign', 'permissions.assign', 'scopes.assign', 'changes.view',
        ], ['none'], null, [
            'roles.manage' => 'high', 'roles.assign' => 'high', 'permissions.assign' => 'high', 'scopes.assign' => 'high', 'changes.view' => 'sensitive',
        ]);

        $definitions['offline.customers.create']['requires'] = ['offline.customers.view'];
        $definitions['offline.customers.update']['requires'] = ['offline.customers.view'];
        $definitions['direct.customers.create']['requires'] = ['direct.customers.view'];
        $definitions['direct.customers.update']['requires'] = ['direct.customers.view'];
        foreach (['direct', 'offline'] as $kind) {
            $definitions[$kind.'.orders.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.orders.restore']['requires'][] = $kind.'.orders.recycle_bin.view';
            $definitions[$kind.'.orders.create']['requires'] = [$kind.'.orders.view', $kind.'.customers.view'];
            $definitions[$kind.'.followups.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.appointments.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.transfers.bulk']['requires'][] = $kind.'.transfers.execute';
        }
        $definitions['audit.view']['risk'] = 'sensitive';
        $definitions['config.settlement_exchange_rates.manage'] = [
            'label' => 'permissions.items.config.settlement_exchange_rates.manage', 'module' => 'config.settlement_exchange_rates',
            'risk' => 'high', 'scopes' => ['none'], 'requires' => [], 'system_only' => false,
        ];

        return self::$definitions = self::normalizeDefinitions($definitions);
    }

    /**
     * Return permission definitions enriched with current-locale labels without caching translated strings.
     *
     * @return array<string, array{label: string, module: string, module_label: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>
     */
    public static function localized(): array
    {
        $localized = [];
        foreach (self::all() as $key => $definition) {
            $localized[$key] = [
                ...$definition,
                'label' => self::label($key),
                'module_label' => self::moduleLabel($definition['module']),
            ];
        }

        return $localized;
    }

    public static function label(string $permission): string
    {
        $items = __('permissions.items');
        if (is_array($items) && isset($items[$permission]) && is_string($items[$permission])) {
            return $items[$permission];
        }

        return $permission;
    }

    public static function moduleLabel(string $module): string
    {
        $modules = __('permissions.modules');
        if (is_array($modules) && isset($modules[$module]) && is_string($modules[$module])) {
            return $modules[$module];
        }

        return $module;
    }

    /**
     * @param  array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>  $definitions
     * @return array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>
     */
    private static function normalizeDefinitions(array $definitions): array
    {
        foreach ($definitions as $key => &$definition) {
            $definition['system_only'] = $definition['system_only'] || in_array($key, [
                'settlements.generate', 'settlements.historical.generate', 'settlements.runs.retry', 'settlements.runs.redispatch',
                'settlements.recovery.batch',
                'imports.historical.commit', 'imports.historical.rollback', 'imports.reference.commit',
            ], true);
            $read = preg_match('/(?:\\.view|\\.download|\\.export|\\.query|\\.preview|\\.detail|global\\.use)$/', $key) === 1
                || str_starts_with($key, 'reports.export.') || str_contains($key, 'saved_queries');
            if (! $read) {
                $definition['scopes'] = array_values(array_diff($definition['scopes'], ['organization_read']));
            }
        }
        unset($definition);

        return $definitions;
    }

    public static function has(string $permission): bool
    {
        return array_key_exists($permission, self::all());
    }

    /** @return array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool} */
    public static function definition(string $permission): array
    {
        $definition = self::all()[$permission] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException("Unknown permission: {$permission}");
        }

        return $definition;
    }

    private static function riskFor(string $operation, string $prefix): string
    {
        if (str_contains($operation, 'sensitive') || in_array($operation, ['download', 'export'], true)) {
            return 'sensitive';
        }
        if (str_contains($operation, 'rollback') || str_contains($operation, 'delete') || str_contains($operation, 'restore') || str_contains($operation, 'correct') || str_contains($operation, 'commit')) {
            return 'high';
        }
        if (str_starts_with($prefix, 'auth')) {
            return 'high';
        }

        return 'normal';
    }
}
