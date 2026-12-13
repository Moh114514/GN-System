<?php

namespace App\Modules\Auth\Application\Services;

use InvalidArgumentException;

/** Initial permission templates used when migrating the legacy single-role model. */
final class LegacyPermissionTemplates
{
    /** @return array<string, list<string>> */
    public static function forRole(string $role): array
    {
        if (! in_array($role, ['super_admin', 'operations_director', 'bd_manager', 'customer_service', 'direct_customer_manager'], true)) {
            throw new InvalidArgumentException("Unknown legacy role: {$role}");
        }

        $all = array_keys(PermissionCatalog::all());
        if ($role === 'super_admin') {
            return array_fill_keys($all, ['organization_read']);
        }

        $template = [];
        $grant = static function (array $permissions, array $scope) use (&$template): void {
            foreach ($permissions as $permission) {
                if (PermissionCatalog::has($permission)) {
                    $template[$permission] = $scope;
                }
            }
        };

        if ($role === 'operations_director') {
            $grant([
                'dashboard.view', 'dashboard.organization.view', 'search.global.use', 'direct.team.view', 'offline.team.view',
                'direct.customers.view', 'offline.customers.view', 'offline.agents.view', 'institutions.sales.view', 'institutions.sales.detail',
                'institutions.returns.view', 'reports.query', 'reports.export.create', 'reports.export.retry', 'reports.export.download',
                'config.users.view', 'config.users.invite', 'config.users.activate', 'config.users.deactivate', 'config.users.invitation.resend',
                'config.users.password.reset', 'config.users.notifications.update', 'config.business_groups.view', 'config.business_groups.create',
                'config.business_groups.update', 'config.business_groups.deactivate', 'config.business_groups.members.assign', 'config.business_groups.members.end',
                'config.business_groups.bd.replace', 'config.business_groups.agents.assign', 'config.business_groups.agents.end',
                'config.customer_status.manage', 'config.direct_channels.manage', 'config.agent_types.manage', 'config.agent_policies.manage',
                'config.agent_grades.manage', 'config.institutions.manage', 'config.dictionaries.manage', 'config.parameters.manage',
                'config.reminder_rules.manage', 'config.reminder_templates.manage', 'config.notification_recipients.manage',
                'config.customer.history.view', 'config.agent.history.view', 'config.settlement.history.view',
            ], ['organization_read']);
        } elseif ($role === 'bd_manager') {
            $grant([
                'dashboard.view', 'search.global.use', 'offline.team.view', 'offline.customers.view', 'offline.customers.create', 'offline.customers.update',
                'offline.customers.sensitive.view', 'offline.customers.sensitive.download', 'offline.followups.view', 'offline.followups.create',
                'offline.customer_status.change', 'offline.transfers.request', 'offline.transfers.withdraw', 'offline.transfers.review', 'offline.transfers.execute',
                'offline.orders.view', 'offline.orders.create', 'offline.orders.draft.manage', 'offline.orders.update', 'offline.orders.cancel',
                'offline.appointments.view', 'offline.appointments.reschedule', 'offline.order_evidence.upload', 'offline.order_evidence.download',
                'offline.agents.view', 'reports.query', 'reports.saved_queries.create', 'reports.saved_queries.update', 'reports.saved_queries.delete',
                'reports.export.create', 'reports.export.retry', 'reports.export.download', 'settlements.view', 'settlements.detail.view', 'settlements.preview',
                'bd_commissions.view', 'bd_commissions.preview', 'bd_commissions.export',
            ], ['group']);
        } elseif ($role === 'customer_service') {
            $grant([
                'dashboard.view', 'search.global.use', 'offline.customers.update', 'offline.followups.view', 'offline.followups.create',
                'offline.customer_status.change', 'offline.transfers.request', 'offline.transfers.withdraw', 'offline.orders.view', 'offline.orders.create',
                'offline.orders.draft.manage', 'offline.appointments.view', 'offline.appointments.reschedule', 'offline.order_evidence.upload',
                'reminders.view', 'reminders.create', 'reminders.complete', 'reminders.snooze', 'reminders.transfer', 'reminders.cancel', 'reminders.history.view',
                'reports.query', 'reports.saved_queries.create', 'reports.saved_queries.update', 'reports.saved_queries.delete',
                'reports.export.create', 'reports.export.retry', 'reports.export.download',
            ], ['own']);
            $grant(['offline.customers.view'], ['own', 'group']);
        } else {
            $grant([
                'dashboard.view', 'search.global.use', 'direct.customers.view', 'direct.customers.create', 'direct.customers.update',
                'direct.customers.sensitive.view', 'direct.customers.sensitive.download', 'direct.followups.view', 'direct.followups.create',
                'direct.customer_status.change', 'direct.transfers.request', 'direct.transfers.withdraw', 'direct.orders.view', 'direct.orders.create',
                'direct.orders.draft.manage', 'direct.orders.update', 'direct.appointments.view', 'direct.appointments.reschedule',
                'direct.order_evidence.upload', 'direct.order_evidence.download', 'direct.commissions.view', 'reminders.view', 'reminders.create',
                'reminders.complete', 'reminders.snooze', 'reminders.transfer', 'reminders.cancel', 'reminders.history.view', 'reports.query',
                'reports.saved_queries.create', 'reports.saved_queries.update', 'reports.saved_queries.delete', 'reports.export.create',
                'reports.export.retry', 'reports.export.download',
            ], ['own']);
        }

        if ($role === 'operations_director') {
            $grant(['dashboard.export', 'direct.orders.view', 'offline.orders.view', 'direct.followups.view', 'offline.followups.view',
                'direct.appointments.view', 'offline.appointments.view', 'direct.commissions.view', 'bd_commissions.view', 'bd_commissions.preview', 'bd_commissions.export',
                'institutions.sales.export', 'reports.saved_queries.create', 'reports.saved_queries.update', 'reports.saved_queries.delete',
                'config.direct_commission_rates.manage', 'config.agent_commission_rates.manage', 'config.agent_special_rates.manage',
                'config.bd_commission_rules.manage', 'config.customer.rollback', 'config.agent.rollback', 'config.settlement.rollback'], ['organization_read']);
        } elseif ($role === 'bd_manager') {
            $grant(['dashboard.export', 'offline.transfers.bulk', 'offline.customer_status.rollback.review',
                'reminders.view', 'reminders.create', 'reminders.complete', 'reminders.snooze', 'reminders.transfer', 'reminders.cancel', 'reminders.history.view',
                'reminders.notifications.retry', 'institutions.returns.view', 'institutions.returns.template.download', 'institutions.returns.upload', 'institutions.returns.process'], ['group']);
            $grant(['offline.customers.sensitive.view', 'offline.customers.sensitive.download', 'offline.order_evidence.download', 'institutions.returns.download'], ['own']);
            unset($template['offline.transfers.request'], $template['offline.transfers.withdraw']);
        } elseif ($role === 'customer_service') {
            $grant(['dashboard.export', 'offline.customers.create', 'offline.customers.sensitive.view', 'offline.customers.sensitive.download',
                'offline.customer_status.rollback.request', 'offline.customer_status.rollback.withdraw', 'offline.order_evidence.download',
                'institutions.returns.view', 'institutions.returns.template.download', 'institutions.returns.upload', 'institutions.returns.process', 'institutions.returns.download',
                'reminders.notifications.retry'], ['own']);
        } else {
            $grant(['dashboard.export', 'direct.team.view', 'direct.customer_status.rollback.request', 'direct.customer_status.rollback.withdraw',
                'institutions.returns.view', 'institutions.returns.template.download', 'institutions.returns.upload', 'institutions.returns.process', 'institutions.returns.download',
                'reminders.notifications.retry'], ['own']);
        }
        foreach ($template as $key => &$scopes) {
            if (str_starts_with($key, 'config.')) {
                $scopes = ['none'];
            } elseif ($key === 'dashboard.view' || $key === 'dashboard.export') {
                $scopes = $role === 'operations_director' ? ['organization_read'] : ['own'];
            }
        }
        unset($scopes);

        return $template;

    }
}
