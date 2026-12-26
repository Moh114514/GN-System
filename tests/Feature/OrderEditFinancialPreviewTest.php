<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\CustomerStatus;
use App\Modules\Order\Application\Data\OrderEvidenceUploadData;
use App\Modules\Order\Application\Data\OrderStatusChangeData;
use App\Modules\Order\Application\Services\OrderManagementWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Order\Presentation\Livewire\OrderEdit;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use App\Modules\Settlement\Infrastructure\Models\OrderCommission;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Financial preview behavior on the order edit form, including recalculating
 * previews after line items are removed server-side.
 */
final class OrderEditFinancialPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Institution $institution;

    private int $sequence = 0;

    private ?int $agentId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->owner = User::factory()->create();
        $this->institution = Institution::query()->firstOrFail();
        $this->actingAs($this->admin);
        config([
            'order_lifecycle.recovery_enabled' => true,
            'order_lifecycle.combined_actions_enabled' => true,
        ]);
        $this->saveDirectRate();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    public function test_removing_nonzero_item_from_completed_direct_order_shows_direct_payment_gap_hint(): void
    {
        $order = $this->completedDirectOrder('直客删除非零明细提示客户', [60000, 40000]);

        $component = $this->editPage($order);
        $component
            ->assertDontSee('data-test="direct-payment-gap-hint"', false)
            ->assertSet('directCommissionPreview.financial_fields_changed', false)
            ->assertSet('directCommissionPreview.direct_commission_affected', false);

        $component->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 60000)
            ->assertSet('directCommissionPreview.financial_fields_changed', true)
            ->assertSet('directCommissionPreview.direct_commission_affected', true)
            ->assertSet('commissionPreview', null)
            ->assertSet('commissionPreviewError', '')
            ->assertSee('data-test="direct-payment-gap-hint"', false)
            ->assertSee('data-payment-gap-context="edit"', false)
            ->assertSee(__('orders.edit.direct_commission_gap_title'))
            ->assertSee(__('orders.edit.direct_commission_gap_hint'));
    }

    public function test_restoring_remaining_item_amount_to_original_order_total_hides_direct_payment_gap_hint(): void
    {
        $order = $this->completedDirectOrder('直客恢复金额提示客户', [60000, 40000]);

        $component = $this->editPage($order);
        $component->call('removeItem', 1)
            ->assertSee('data-test="direct-payment-gap-hint"', false);

        $component->set('items.0.amount_krw', '100000')
            ->assertSet('directCommissionPreview.financial_fields_changed', false)
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);

        // The unchanged date keeps the preview quiet; changing and restoring it
        // still toggles the hint based on the real server-side impact.
        $component->set('occurredOn', '2026-12-04')
            ->assertSet('directCommissionPreview.direct_commission_affected', true)
            ->assertSee('data-test="direct-payment-gap-hint"', false);
        $component->set('occurredOn', '2026-12-05')
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
    }

    public function test_removing_item_from_completed_agent_order_refreshes_expected_commission_and_difference(): void
    {
        [$order, $commission] = $this->completedAgentOrderWithHistoricalSnapshot(
            '代理商删除收费明细客户',
            [60000, 40000],
            1500,
        );

        $component = $this->editPage($order);
        $component
            ->assertDontSee('data-test="direct-payment-gap-hint"', false)
            ->assertSet('commissionPreview.old_amount_krw', 100000)
            ->assertSet('commissionPreview.new_amount_krw', 100000)
            ->assertSet('commissionPreview.rate_bps', 1500)
            ->assertSet('commissionPreview.old_commission_krw', 15000)
            ->assertSet('commissionPreview.new_commission_krw', 15000)
            ->assertSet('commissionPreview.commission_delta_krw', 0)
            ->assertSet('commissionPreviewError', '');

        $component->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 60000)
            ->assertSet('commissionPreview.old_amount_krw', 100000)
            ->assertSet('commissionPreview.new_amount_krw', 60000)
            ->assertSet('commissionPreview.old_commission_krw', 15000)
            ->assertSet('commissionPreview.new_commission_krw', 9000)
            ->assertSet('commissionPreview.commission_delta_krw', -6000)
            ->assertSet('commissionPreviewError', '')
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);

        // Previewing alone never mutates the persisted commission record.
        $this->assertSame(15000, (int) $commission->fresh()->amount_krw);
        $this->assertSame(1500, (int) $commission->fresh()->rate_bps);
    }

    public function test_removing_zero_amount_item_keeps_previews_clean_without_warnings(): void
    {
        $directOrder = $this->completedDirectOrder('直客零金额明细客户', [100000, 0]);
        $directComponent = $this->editPage($directOrder);
        $directComponent
            ->assertDontSee('data-test="direct-payment-gap-hint"', false)
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertSet('commissionPreviewError', '');

        $directComponent->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 100000)
            ->assertSet('directCommissionPreview.financial_fields_changed', false)
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertSet('commissionPreviewError', '')
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);

        [$agentOrder] = $this->completedAgentOrderWithHistoricalSnapshot(
            '代理商零金额明细客户',
            [100000, 0],
            1500,
        );
        $agentComponent = $this->editPage($agentOrder);
        $agentComponent
            ->assertSet('commissionPreview.new_amount_krw', 100000)
            ->assertSet('commissionPreview.new_commission_krw', 15000)
            ->assertSet('commissionPreviewError', '');

        $agentComponent->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 100000)
            ->assertSet('commissionPreview.new_amount_krw', 100000)
            ->assertSet('commissionPreview.new_commission_krw', 15000)
            ->assertSet('commissionPreview.commission_delta_krw', 0)
            ->assertSet('commissionPreviewError', '')
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
    }

    public function test_editing_only_notes_does_not_trigger_financial_preview_queries_or_hints(): void
    {
        $recordedQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$recordedQueries): void {
            $recordedQueries[] = $query->sql;
        });

        $directOrder = $this->completedDirectOrder('直客仅改备注客户', [60000, 40000]);
        $directComponent = $this->editPage($directOrder);
        $recordedQueries = [];

        $directComponent->set('notes', '仅修改订单备注')
            ->assertSet('notes', '仅修改订单备注')
            ->assertSet('directCommissionPreview.financial_fields_changed', false)
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
        $this->assertNoFinancialPreviewQueries($recordedQueries);

        [$agentOrder] = $this->completedAgentOrderWithHistoricalSnapshot(
            '代理商仅改备注客户',
            [60000, 40000],
            1500,
        );
        $agentComponent = $this->editPage($agentOrder);
        $recordedQueries = [];

        $agentComponent->set('notes', '仅修改代理商订单备注')
            ->assertSet('notes', '仅修改代理商订单备注')
            ->assertSet('commissionPreview.new_amount_krw', 100000)
            ->assertSet('commissionPreview.new_commission_krw', 15000)
            ->assertSet('commissionPreview.commission_delta_krw', 0)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
        $this->assertNoFinancialPreviewQueries($recordedQueries);
    }

    public function test_consecutive_item_removals_refresh_commission_preview_each_time(): void
    {
        [$order] = $this->completedAgentOrderWithHistoricalSnapshot(
            '代理商连续删除明细客户',
            [50000, 30000, 20000],
            1500,
        );

        $component = $this->editPage($order);
        $component
            ->assertSet('commissionPreview.new_amount_krw', 100000)
            ->assertSet('commissionPreview.new_commission_krw', 15000)
            ->assertSet('commissionPreview.commission_delta_krw', 0);

        $component->call('removeItem', 2)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 2)
            ->assertSet('commissionPreview.new_amount_krw', 80000)
            ->assertSet('commissionPreview.new_commission_krw', 12000)
            ->assertSet('commissionPreview.commission_delta_krw', -3000)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);

        $component->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 50000)
            ->assertSet('commissionPreview.new_amount_krw', 50000)
            ->assertSet('commissionPreview.new_commission_krw', 7500)
            ->assertSet('commissionPreview.commission_delta_krw', -7500)
            ->assertSet('commissionPreviewError', '');

        // A temporarily invalid amount clears stale preview values instead of
        // leaving the previous calculation on screen; fixing it restores them.
        $component->set('items.0.amount_krw', 'invalid')
            ->assertSet('commissionPreview', null)
            ->assertSet('commissionPreviewError', __('orders.errors.order_items_invalid'));
        $component->set('items.0.amount_krw', '50000')
            ->assertSet('commissionPreviewError', '')
            ->assertSet('commissionPreview.new_amount_krw', 50000)
            ->assertSet('commissionPreview.new_commission_krw', 7500)
            ->assertSet('commissionPreview.commission_delta_krw', -7500);

        // Adding a zero-amount row keeps the preview accurate, and removing an
        // invalid row recalculates from the remaining valid item on the server.
        $component->call('addItem')
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 2)
            ->assertSet('commissionPreview.new_amount_krw', 50000)
            ->assertSet('commissionPreview.new_commission_krw', 7500);
        $component->set('items.1.amount_krw', 'invalid')
            ->assertSet('commissionPreview', null)
            ->assertSet('commissionPreviewError', __('orders.errors.order_items_invalid'));
        $component->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('items', fn (array $items): bool => count($items) === 1 && (int) $items[0]['amount_krw'] === 50000)
            ->assertSet('commissionPreviewError', '')
            ->assertSet('commissionPreview.new_amount_krw', 50000)
            ->assertSet('commissionPreview.new_commission_krw', 7500)
            ->assertSet('commissionPreview.commission_delta_krw', -7500);
    }

    public function test_remove_item_is_noop_when_only_one_item_remains(): void
    {
        [$order] = $this->completedAgentOrderWithHistoricalSnapshot(
            '代理商仅剩一条明细客户',
            [100000],
            1500,
        );

        $component = $this->editPage($order);
        $itemsBefore = $component->get('items');
        $previewBefore = $component->get('commissionPreview');
        $this->assertIsArray($itemsBefore);
        $this->assertIsArray($previewBefore);

        $component->call('removeItem', 0)
            ->assertHasNoErrors()
            ->assertSet('items', $itemsBefore)
            ->assertSet('commissionPreview', $previewBefore)
            ->assertSet('commissionPreviewError', '');

        $this->assertCount(1, $component->get('items'));
        $this->assertSame(100000, (int) $component->get('commissionPreview.new_amount_krw'));
        $this->assertSame(15000, (int) $component->get('commissionPreview.new_commission_krw'));
        $this->assertSame(0, (int) $component->get('commissionPreview.commission_delta_krw'));
    }

    public function test_removing_item_without_saving_leaves_database_unchanged(): void
    {
        $order = $this->completedDirectOrder('直客删除后未保存客户', [60000, 40000]);
        $before = $this->persistedStateOf($order);

        $component = $this->editPage($order);
        $component->call('removeItem', 1)
            ->assertHasNoErrors()
            ->assertSet('directCommissionPreview.direct_commission_affected', true)
            ->assertSee('data-test="direct-payment-gap-hint"', false);

        $this->assertSame($before, $this->persistedStateOf($order));
        $this->assertSame(100000, (int) $order->fresh()->amount_krw);
        $this->assertCount(2, $order->fresh()->items);

        // Reopening the edit page discards the unsaved removal and preview.
        $reopened = $this->editPage($order);
        $reopened
            ->assertSet('items', fn (array $items): bool => count($items) === 2)
            ->assertSet('directCommissionPreview.direct_commission_affected', false)
            ->assertDontSee('data-test="direct-payment-gap-hint"', false);
    }

    private function editPage(Order $order): Testable
    {
        return Livewire::actingAs($this->admin)->test(OrderEdit::class, ['order' => $order->id]);
    }

    /**
     * @param  list<string>  $queries
     */
    private function assertNoFinancialPreviewQueries(array $queries): void
    {
        $matched = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => preg_match(
                '/\b(?:orders|order_items|order_commissions|direct_order_commissions|settlement_adjustments|settlement_items)\b/i',
                $sql,
            ) === 1,
        ));

        $this->assertSame([], $matched, '仅修改备注不应触发财务预览查询：'.implode(' | ', $matched));
    }

    /**
     * @return array<string, mixed>
     */
    private function persistedStateOf(Order $order): array
    {
        return [
            'order' => (array) DB::table('orders')->where('id', $order->id)->firstOrFail(),
            'items' => DB::table('order_items')
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all(),
            'direct_commissions' => DB::table('direct_order_commissions')
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all(),
            'order_commissions' => DB::table('order_commissions')
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all(),
            'audit_count' => DB::table('activity_log')
                ->where('log_name', 'order')
                ->where('subject_id', $order->id)
                ->count(),
            'snapshot_count' => DB::table('order_lifecycle_snapshots')
                ->where('order_id', $order->id)
                ->count(),
            'adjustment_count' => DB::table('settlement_adjustments')
                ->where('source_order_id', $order->id)
                ->count(),
        ];
    }

    private function saveDirectRate(): void
    {
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 300,
            effectiveFrom: CarbonImmutable::parse('2026-11-20'),
            effectiveUntil: null,
            reason: '订单编辑财务预览测试费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
    }

    private function agentId(): int
    {
        if ($this->agentId !== null) {
            return $this->agentId;
        }
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id') ?? AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'FIN-PREVIEW-AGENT',
            'name' => '订单编辑财务预览测试代理商',
            'cooperation_started_on' => '2026-01-01',
            'cooperation_status' => 'active',
        ]);

        return $this->agentId = (int) $agent->id;
    }

    /**
     * @param  list<int>  $itemAmounts
     */
    private function completedDirectOrder(string $name, array $itemAmounts, string $occurredOn = '2026-12-05'): Order
    {
        [$customer, $appointment] = $this->arrivedCustomer($name, $occurredOn);
        $order = $this->pendingOrder($customer, $appointment, array_sum($itemAmounts));
        foreach (array_values($itemAmounts) as $index => $amount) {
            $order->items()->create([
                'project_snapshot' => '直客项目 '.($index + 1),
                'quantity' => 1,
                'unit_price_krw' => $amount,
                'amount_krw' => $amount,
            ]);
        }
        $this->change($order, 'completed', [
            'occurredOn' => $occurredOn,
            'evidence' => [$this->evidence()],
            'reasonCode' => null,
            'reason' => '',
        ]);

        return $order->fresh();
    }

    /**
     * @param  list<int>  $itemAmounts
     * @return array{0: Order, 1: OrderCommission}
     */
    private function completedAgentOrderWithHistoricalSnapshot(string $name, array $itemAmounts, int $rateBps): array
    {
        $agentId = $this->agentId();
        $amountKrw = array_sum($itemAmounts);
        $occurredOn = '2026-10-15';
        $this->sequence++;
        $customer = Customer::query()->create([
            'code' => 'FIN-PREVIEW-AGENT-C-'.$this->sequence,
            'name' => $name,
            'source_type' => 'agent',
            'source_agent_id' => $agentId,
            'owner_id' => $this->owner->id,
        ]);
        $order = Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'agent_id' => $agentId,
            'source_type' => 'agent',
            'project_name' => '历史快照订单',
            'amount_krw' => $amountKrw,
            'status' => 'completed',
            'owner_id' => $this->owner->id,
            'occurred_on' => $occurredOn,
            'completed_on' => $occurredOn,
            'completed_at' => CarbonImmutable::parse($occurredOn.' 12:00:00'),
            'completion_precision' => 'datetime',
        ]);
        foreach (array_values($itemAmounts) as $index => $itemAmount) {
            $order->items()->create([
                'project_snapshot' => '历史项目 '.($index + 1),
                'quantity' => 1,
                'unit_price_krw' => $itemAmount,
                'amount_krw' => $itemAmount,
            ]);
        }
        $commission = OrderCommission::query()->create([
            'order_id' => $order->id,
            'agent_id' => $agentId,
            'rate_bps' => $rateBps,
            'amount_krw' => (int) round($amountKrw * $rateBps / 10000, 0, PHP_ROUND_HALF_UP),
            'rule_snapshot' => [
                'source' => 'historical_import',
                'institution' => $this->institution->name,
                'rate_bps' => $rateBps,
            ],
            'override_reason' => '保留确认的历史费率',
        ]);

        return [$order, $commission];
    }

    /**
     * @return array{0: Customer, 1: Appointment}
     */
    private function arrivedCustomer(string $name, string $arrivedOn): array
    {
        $this->sequence++;
        $channelId = (int) DB::table('direct_customer_channels')->where('code', 'wechat')->value('id');
        if ($channelId === 0) {
            $channelId = (int) DB::table('direct_customer_channels')->value('id');
        }
        $arrivedStatus = CustomerStatus::query()->where('key', 'arrived')->firstOrFail();
        $customer = Customer::query()->create([
            'code' => 'FIN-PREVIEW-'.$this->sequence,
            'name' => $name,
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
            'current_status_id' => $arrivedStatus->id,
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);
        $appointment = Appointment::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'owner_id' => $this->admin->id,
            'status' => 'arrived',
            'arrived_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
            'scheduled_at' => CarbonImmutable::parse($arrivedOn.' 10:00:00'),
        ]);

        return [$customer, $appointment];
    }

    private function pendingOrder(Customer $customer, Appointment $appointment, int $amountKrw): Order
    {
        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => $this->institution->id,
            'appointment_id' => $appointment->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '皮肤管理',
            'amount_krw' => $amountKrw,
            'status' => 'pending',
            'owner_id' => $customer->owner_id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function change(Order $order, string $target, array $options = []): int
    {
        return app(OrderManagementWorkspace::class)->changeStatus(new OrderStatusChangeData(
            orderId: (int) $order->id,
            targetStatus: $target,
            expectedVersion: $options['expectedVersion'] ?? (Order::withTrashed()->findOrFail($order->id)->updated_at?->format('Y-m-d H:i:s') ?? ''),
            requestId: (string) Str::uuid(),
            reasonCode: array_key_exists('reasonCode', $options) ? $options['reasonCode'] : 'misentry',
            reason: (string) ($options['reason'] ?? '订单编辑财务预览测试'),
            actorId: (int) ($options['actorId'] ?? $this->admin->id),
            ipAddress: null,
            occurredOn: $options['occurredOn'] ?? null,
            evidence: $options['evidence'] ?? [],
            appointmentId: $options['appointmentId'] ?? null,
            appointmentArrivedAt: $options['appointmentArrivedAt'] ?? null,
        ));
    }

    private function evidence(): OrderEvidenceUploadData
    {
        return new OrderEvidenceUploadData(
            type: 'communication_screenshot',
            originalName: 'proof.png',
            mimeType: 'image/png',
            contents: 'proof-image-bytes',
        );
    }
}
