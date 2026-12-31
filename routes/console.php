<?php

use App\Infrastructure\Queue\QueueHeartbeat;
use App\Infrastructure\Time\BusinessClock;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Data\SystemOperation;
use App\Modules\Reminder\Application\Services\ReminderNotificationDispatcher;
use App\Modules\Reminder\Application\Services\ReminderScheduler;
use App\Modules\Settlement\Application\Services\MissingOrderCommissionDiagnostic;
use App\Modules\Settlement\Application\Services\SettlementNotificationDispatcher;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementRunReconciler;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:queue-heartbeat', function (): void {
    QueueHeartbeat::dispatch();
})->purpose('Dispatch a short-lived queue health heartbeat');

Artisan::command('app:scheduler-heartbeat', function (): void {
    Cache::put(
        'gn-system:scheduler-heartbeat',
        now()->toIso8601String(),
        now()->addMinutes(5),
    );
})->purpose('Record a short-lived scheduler health heartbeat');

Artisan::command('app:offsite-backup-monitor', function (): void {
    $marker = storage_path('app/backups/.offsite-sync-success');
    $maximumAge = (int) config('operations.offsite_sync_max_age_minutes');

    if (! is_file($marker) || filemtime($marker) < now()->subMinutes($maximumAge)->timestamp) {
        $alertEmail = config('operations.alert_email');

        if (is_string($alertEmail) && $alertEmail !== '') {
            Mail::raw(
                'GN-System offsite backup synchronization is missing or stale.',
                fn ($message) => $message
                    ->to($alertEmail)
                    ->subject('GN-System offsite backup alert'),
            );
        }

        throw new RuntimeException('The offsite backup sync marker is missing or stale.');
    }
})->purpose('Fail when the host offsite backup sync is stale');

Artisan::command('app:generate-settlements', function (SettlementRunManager $manager): void {
    $run = app(AccessContextResolver::class)->asSystem(SystemOperation::SettlementGeneration, fn () => $manager->startIfDue());
    $this->info($run === null ? '当前时间无需生成月结。' : "月结批次 {$run->id} 已启动。");
})->purpose('Generate the due monthly settlement run');

Artisan::command('app:business-anomalies', function (BusinessClock $clock, MissingOrderCommissionDiagnostic $commissions): int {
    $queries = [
        '已完成订单缺少项目明细' => DB::table('orders as o')
            ->where('o.status', 'completed')
            ->where('o.record_status', 'active')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('order_items as oi')->whereColumn('oi.order_id', 'o.id')),
        '订单金额与项目明细合计不一致' => DB::table('orders')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereRaw('amount_krw <> (SELECT COALESCE(SUM(oi.amount_krw), 0) FROM order_items oi WHERE oi.order_id = orders.id)'),
        '已完成订单没有关联到院记录' => DB::table('orders')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNull('appointment_id'),
        '已到院记录缺少实际到院时间' => DB::table('appointments')
            ->where('status', 'arrived')->whereNull('arrived_at'),
        '已完成到院记录缺少实际到院时间' => DB::table('appointments as a')
            ->where('a.status', 'completed')
            ->whereNull('a.arrived_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('orders as o')
                ->whereColumn('o.appointment_id', 'a.id')
                ->where('o.status', 'completed')
                ->where('o.record_status', 'active')),
        '月结缺少付款截止日' => DB::table('settlements')->whereNull('payment_due_on'),
        '已到可结算期但尚未分配的差额' => DB::table('settlement_adjustments')
            ->whereNull('target_settlement_id')
            ->whereDate('eligible_period_start', '<=', $clock->now()->startOfMonth()->toDateString()),
        '负月结余额缺少结转记录' => DB::table('settlements')
            ->where('total_commission_krw', '<', 0)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('settlement_adjustments as sa')
                ->whereRaw("sa.adjustment_key = CONCAT('carry:settlement:', settlements.id)")),
        '已完成有效订单缺少消费日期' => DB::table('orders')
            ->where('status', 'completed')
            ->where('record_status', 'active')
            ->whereNull('deleted_at')
            ->whereNull('occurred_on'),
        '历史回退缺少生命周期快照' => DB::table('activity_log as a')
            ->select('a.subject_id as id')
            ->where('a.log_name', 'order')
            ->where('a.event', 'completion_rolled_back')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('order_lifecycle_snapshots as s')
                ->whereColumn('s.order_id', 'a.subject_id')
                ->whereNotNull('s.snapshot')
                ->whereIn('s.action', ['rollback_completed', 'void_completed', 'delete_with_effects']))
            ->distinct(),
        '直客存在多条有效提成' => DB::table('direct_order_commissions as d')
            ->select('d.id')
            ->where('d.status', 'active')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('direct_order_commissions as d2')
                ->whereColumn('d2.order_id', 'd.order_id')
                ->where('d2.status', 'active')
                ->whereColumn('d2.id', '<', 'd.id')),
        '同一到院存在多个生效消费日' => DB::table('orders as o')
            ->select('o.id')
            ->where('o.status', 'completed')
            ->where('o.record_status', 'active')
            ->whereNull('o.deleted_at')
            ->whereNotNull('o.appointment_id')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('orders as o2')
                ->whereColumn('o2.appointment_id', 'o.appointment_id')
                ->where('o2.status', 'completed')
                ->where('o2.record_status', 'active')
                ->whereNull('o2.deleted_at')
                ->whereRaw('COALESCE(o2.occurred_on, o2.completed_on) <> COALESCE(o.occurred_on, o.completed_on)')
                ->whereColumn('o2.id', '<', 'o.id')),
        '已完成订单已进入月结（回退/作废/删除将被阻断）' => DB::table('orders as o')
            ->where('o.status', 'completed')
            ->where('o.record_status', 'active')
            ->whereNull('o.deleted_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('settlement_items as si')
                ->join('order_commissions as oc', 'oc.id', '=', 'si.order_commission_id')
                ->whereColumn('oc.order_id', 'o.id')),
        '月结周期存在重叠账单' => DB::table('settlements as s1')
            ->join('settlements as s2', 's2.agent_id', '=', 's1.agent_id')
            ->whereColumn('s2.id', '>', 's1.id')
            ->whereRaw('s1.period_start <= s2.period_end')
            ->whereRaw('s1.period_end >= s2.period_start')
            ->where(function ($query): void {
                $query->whereColumn('s1.period_start', '!=', 's2.period_start')
                    ->orWhereColumn('s1.period_end', '!=', 's2.period_end');
            })
            ->select('s1.id as id'),
        '月结成员与账单归属或周期不一致' => DB::table('settlement_run_members as m')
            ->join('settlements as s', 's.id', '=', 'm.settlement_id')
            ->join('settlement_runs as r', 'r.id', '=', 'm.settlement_run_id')
            ->where(function ($query): void {
                $query->whereColumn('m.agent_id', '!=', 's.agent_id')
                    ->orWhereColumn('r.period_start', '!=', 's.period_start')
                    ->orWhereColumn('r.period_end', '!=', 's.period_end');
            })
            ->select('m.id as id'),
        '同一订单跨多个账单重复计入' => DB::table('settlement_items as item')
            ->join('order_commissions as commission', 'commission.id', '=', 'item.order_commission_id')
            ->select('commission.order_id as id')
            ->groupBy('commission.order_id')
            ->havingRaw('COUNT(DISTINCT item.settlement_id) > 1'),
        '漏单补结待处理个案' => DB::table('settlement_late_cases')
            ->whereIn('status', ['pending_review', 'returned', 'awaiting_target'])
            ->select('id'),
        '补结已入账但尚未分配到目标账单的调整' => DB::table('settlement_adjustments')
            ->whereIn('kind', ['late_order', 'late_reversal'])
            ->whereNull('target_settlement_id')
            ->whereNull('reserved_target_settlement_id')
            ->select('id'),
        '已完成订单被已审核/确认 BD 季度占用（回退/作废/删除将被阻断）' => DB::table('orders as o')
            ->where('o.status', 'completed')
            ->where('o.record_status', 'active')
            ->whereNull('o.deleted_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('bd_quarterly_commission_items as bi')
                ->join('bd_quarterly_commissions as bq', 'bq.id', '=', 'bi.quarterly_commission_id')
                ->whereColumn('bi.order_id', 'o.id')
                ->whereIn('bq.status', ['reviewed', 'confirmed'])),
    ];
    $rows = [];
    foreach ($queries as $label => $query) {
        $rows[] = [
            $label,
            (clone $query)->count(),
            (clone $query)->orderBy('id')->limit(100)->pluck('id')->map(static fn ($id): string => (string) $id)->implode(', '),
        ];
    }
    $rows[] = $commissions->summarize();
    $this->table(['异常类型', '数量', '样本 ID（最多 100 个）'], $rows);
    $this->line('查询只读，不修改订单、到院记录、差额或月结。');

    return 0;
})->purpose('Read-only report of order, visit, commission, and settlement anomalies');

Artisan::command('app:materialize-reminders', function (ReminderScheduler $scheduler): void {
    $this->info('已生成 '.app(AccessContextResolver::class)->asSystem(SystemOperation::ReminderMaterialization, fn () => $scheduler->materialize()).' 条新提醒。');
})->purpose('Materialize built-in and configured reminder instances');

Artisan::command('app:dispatch-reminder-notifications', function (ReminderNotificationDispatcher $dispatcher): void {
    $this->info('已派发 '.app(AccessContextResolver::class)->asSystem(SystemOperation::NotificationDispatch, fn () => $dispatcher->dispatchDue()).' 条到期提醒通知。');
})->purpose('Dispatch due reminder notifications');

Artisan::command('app:dispatch-settlement-notifications', function (SettlementNotificationDispatcher $dispatcher): void {
    $this->info('已派发 '.app(AccessContextResolver::class)->asSystem(SystemOperation::NotificationDispatch, fn () => $dispatcher->dispatchCompleted()).' 条月结完成通知。');
})->purpose('Dispatch completed settlement notifications');

Artisan::command('app:reconcile-settlement-updates', function (SettlementUpdateOperationService $operations): void {
    $result = $operations->reconcileAbandoned();
    $this->info(sprintf('Settlement update items redispatched %d; timed out %d.', $result['redispatched'], $result['timed_out']));
})->purpose('Redispatch pending or time out interrupted settlement update items');

Artisan::command('app:reconcile-settlement-runs', function (SettlementRunReconciler $reconciler): void {
    $result = app(AccessContextResolver::class)->asSystem(SystemOperation::SettlementReconciliation, fn () => $reconciler->reconcile());
    $this->info(sprintf(
        'Checked %d settlement runs; stalled %d; repaired %d.',
        $result['checked'],
        $result['stalled'],
        $result['repaired'],
    ));
})->purpose('Reconcile settlement member state with Laravel queue batches');

Schedule::command('app:scheduler-heartbeat')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:queue-heartbeat')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('backup:run --only-db')
    ->cron('0 0-1,3-23 * * *')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('backup:run')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('backup:clean')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('backup:monitor')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:offsite-backup-monitor')
    ->hourlyAt(15)
    ->withoutOverlapping()
    ->onOneServer()
    ->when(fn (): bool => config('operations.offsite_backup_monitor_enabled'));

Schedule::command('app:purge-imports')
    ->hourlyAt(30)
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:purge-report-exports')
    ->hourlyAt(40)
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:generate-settlements')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:materialize-reminders')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:dispatch-reminder-notifications')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:dispatch-settlement-notifications')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:reconcile-settlement-runs')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('app:reconcile-settlement-updates')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();
