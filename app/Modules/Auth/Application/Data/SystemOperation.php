<?php

namespace App\Modules\Auth\Application\Data;

enum SystemOperation: string
{
    case SettlementGeneration = 'scheduled_settlement_generation';
    case ReminderMaterialization = 'scheduled_reminder_materialization';
    case NotificationDispatch = 'scheduled_notification_dispatch';
    case SettlementReconciliation = 'scheduled_settlement_reconciliation';
}
