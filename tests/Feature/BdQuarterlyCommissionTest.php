<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\BdCommissionOrderReader;
use App\Modules\Order\Application\Services\DatabaseBdCommissionOrderReader;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Data\BdCommissionOrderData;
use App\Modules\Settlement\Application\Services\BdQuarterlyCommissionDocumentGenerator;
use App\Modules\Settlement\Application\Services\BdQuarterlyCommissionService;
use App\Modules\Settlement\Infrastructure\Models\BdCommissionAdjustment;
use App\Modules\Settlement\Infrastructure\Models\BdCommissionRule;
use App\Modules\Settlement\Infrastructure\Models\BdQuarterlyCommission;
use App\Modules\Settlement\Presentation\Livewire\BdQuarterlyCommissionCenter;
use App\Support\Exports\DTO\FinancialDocumentData;
use App\Support\Exports\FinancialWorkbookTemplate;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class BdQuarterlyCommissionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $firstBd;

    private User $secondBd;

    private FakeBdCommissionOrderReader $reader;

    private Agent $agent;

    private Customer $customer;

    private BusinessGroup $firstGroup;

    private BusinessGroup $secondGroup;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-24 10:00:00');
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($this->admin);
        $this->firstBd = User::factory()->create(['role' => UserRole::BdManager]);
        $this->secondBd = User::factory()->create(['role' => UserRole::BdManager]);
        $this->firstGroup = BusinessGroup::query()->create(['code' => 'BD-Q-A', 'name' => 'BD季度组 A', 'is_active' => true, 'created_by' => $this->admin->id]);
        $this->secondGroup = BusinessGroup::query()->create(['code' => 'BD-Q-B', 'name' => 'BD季度组 B', 'is_active' => true, 'created_by' => $this->admin->id]);
        foreach ([[$this->firstBd, $this->firstGroup], [$this->secondBd, $this->secondGroup]] as [$bd, $group]) {
            BusinessGroupMembership::query()->create([
                'business_group_id' => $group->id,
                'user_id' => $bd->id,
                'member_role' => 'bd_manager',
                'effective_from' => '2026-01-01',
                'effective_until' => null,
                'assigned_by' => $this->admin->id,
                'reason' => 'BD commission scope test',
            ]);
        }
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $type = AgentTypeCode::query()->firstOrFail();
        $this->agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'BD-TEST',
            'name' => 'BD测试代理商',
            'cooperation_status' => 'active',
        ]);
        $this->institution = Institution::query()->firstOrFail();
        $this->customer = Customer::query()->create([
            'code' => 'BD-TEST-CUSTOMER',
            'name' => 'BD季度测试客户',
            'source_agent_id' => $this->agent->id,
            'owner_id' => $this->admin->id,
        ]);
        $this->reader = new FakeBdCommissionOrderReader;
        $this->app->instance(BdCommissionOrderReader::class, $this->reader);
        BdCommissionRule::query()->create([
            'base_type' => 'order_amount_krw',
            'currency' => 'KRW',
            'rate_bps' => 1000,
            'effective_from' => '2026-01-01',
            'created_by' => $this->admin->id,
            'reason' => '测试默认规则',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_quarter_boundaries_and_duplicate_orders_are_stable(): void
    {
        $this->reader->orders = [
            $this->order(1001, 10000, '2026-03-31', $this->firstBd->id),
            $this->order(1001, 10000, '2026-03-31', $this->firstBd->id),
            $this->order(1002, 20000, '2026-04-01', $this->firstBd->id),
        ];
        $service = $this->service();

        $preview = $service->preview(CarbonImmutable::parse('2026-03-01'));

        $this->assertSame('2026-01-01', $preview['period_start']);
        $this->assertSame('2026-03-31', $preview['period_end']);
        $this->assertSame(1, $preview['item_count']);
        $this->assertSame(1000, $preview['total_commission_krw']);
    }

    public function test_mid_quarter_agent_or_bd_transfer_uses_order_attribution_snapshot(): void
    {
        $this->reader->orders = [
            $this->order(2001, 10000, '2026-07-01', $this->firstBd->id, 11),
            $this->order(2002, 20000, '2026-08-01', $this->secondBd->id, 22),
        ];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);

        $items = $period->items()->orderBy('order_id')->get();

        $this->assertSame([$this->firstBd->id, $this->secondBd->id], $items->pluck('bd_user_id')->all());
        $this->assertSame([11, 22], $items->pluck('business_group_id')->all());
        $this->assertSame(3000, (int) $period->total_commission_krw);
    }

    public function test_quarter_page_summarizes_saved_order_commissions_by_month_and_filters_order_rows(): void
    {
        $this->reader->orders = [
            $this->order(2101, 10000, '2026-07-15', $this->firstBd->id),
            $this->order(2102, 20000, '2026-08-02', $this->firstBd->id),
            $this->order(2103, 30000, '2026-08-12', $this->secondBd->id),
        ];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);

        Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('selectedPeriodId', (int) $period->id)
            ->assertSee('2026-07')
            ->assertSee('2026-08')
            ->assertSee('2026-09')
            ->assertSee('按月业绩')
            ->set('selectedMonth', '2026-08')
            ->assertSee('2026-08-02')
            ->assertSee('2026-08-12')
            ->assertDontSee('2026-07-15')
            ->assertSee('2,000')
            ->assertSee('3,000');
    }

    public function test_draft_can_be_regenerated_but_confirmed_period_is_immutable(): void
    {
        $this->reader->orders = [$this->order(3001, 10000, '2026-07-15', $this->firstBd->id)];
        $service = $this->service();
        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $period->id, $this->admin->id, null);
        $service->confirm((int) $period->id, $this->admin->id, null);
        $this->reader->orders = [$this->order(3001, 90000, '2026-07-15', $this->firstBd->id)];

        $confirmedPreview = $service->preview(CarbonImmutable::parse('2026-07-01'));

        $this->assertSame(1000, $confirmedPreview['total_commission_krw']);
        $this->expectExceptionMessage('已审核或已确认季度不可重算');
        $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
    }

    public function test_manual_adjustment_requires_reason_and_is_audited(): void
    {
        $this->reader->orders = [$this->order(4001, 10000, '2026-07-15', $this->firstBd->id)];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $adjustment = $this->service()->addAdjustment((int) $period->id, $this->firstBd->id, -200, '人工复核差额', $this->admin->id, null);

        $this->assertSame(-200, (int) $adjustment->amount_krw);
        $this->assertSame(800, (int) $period->fresh()->total_commission_krw);
        $this->assertDatabaseHas('activity_log', ['subject_type' => $adjustment->getMorphClass(), 'subject_id' => $adjustment->id, 'event' => 'adjusted']);
    }

    public function test_bd_can_only_view_own_items_and_cannot_modify(): void
    {
        $this->reader->orders = [
            $this->order(5001, 10000, '2026-07-15', $this->firstBd->id, (int) $this->firstGroup->id),
            $this->order(5002, 20000, '2026-07-16', $this->secondBd->id, (int) $this->secondGroup->id),
        ];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);

        $this->actingAs($this->firstBd);
        $detail = $this->service()->visibleDetail((int) $period->id);

        $this->assertCount(1, $detail['items']);
        $this->assertSame(5001, $detail['items'][0]['order_id']);
        $visiblePeriod = $this->service()->visiblePeriods()->firstOrFail();
        $this->assertSame(1000, (int) $visiblePeriod->total_commission_krw);
        $this->assertSame(1, (int) $visiblePeriod->items_count);
        try {
            $this->service()->addAdjustment((int) $period->id, $this->firstBd->id, 100, '越权调整', $this->firstBd->id, null);
            $this->fail('A BD user must not create a manual adjustment.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_database_bd_order_reader_filters_orders_by_current_group_snapshot(): void
    {
        $this->order(5101, 10000, '2026-07-15', $this->firstBd->id, (int) $this->firstGroup->id);
        $this->order(5102, 20000, '2026-07-16', $this->secondBd->id, (int) $this->secondGroup->id);
        $this->actingAs($this->firstBd);
        $this->app->instance(BdCommissionOrderReader::class, new DatabaseBdCommissionOrderReader(app(AccessContextResolver::class)));

        $preview = $this->service()->preview(CarbonImmutable::parse('2026-07-01'));

        $this->assertSame(1, $preview['item_count']);
        $this->assertSame(10000, $preview['basis_krw']);
        $this->assertSame(1000, $preview['total_commission_krw']);
    }

    public function test_correction_difference_is_put_into_the_next_quarter(): void
    {
        $before = $this->order(6001, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $period->id, $this->admin->id, null);
        $service->confirm((int) $period->id, $this->admin->id, null);

        $service->onOrderCorrected(
            $before,
            $this->order(6001, 20000, '2026-07-15', $this->firstBd->id),
            $this->admin->id,
            null,
        );

        $next = BdQuarterlyCommission::query()->whereDate('quarter_start', '2026-10-01')->firstOrFail();
        $this->assertSame(1000, (int) $next->total_adjustment_krw);
        $this->assertSame('order_correction', $next->adjustments()->value('source'));
    }

    public function test_correction_skips_a_confirmed_next_quarter(): void
    {
        $before = $this->order(6002, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $q1 = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $q1->id, $this->admin->id, null);
        $service->confirm((int) $q1->id, $this->admin->id, null);

        $q2 = $service->generate(CarbonImmutable::parse('2026-10-01'), $this->admin->id, null);
        $service->review((int) $q2->id, $this->admin->id, null);
        $service->confirm((int) $q2->id, $this->admin->id, null);
        $service->onOrderCorrected(
            $before,
            $this->order(6002, 20000, '2026-07-15', $this->firstBd->id),
            $this->admin->id,
            null,
        );

        $q3 = BdQuarterlyCommission::query()->whereDate('quarter_start', '2027-01-01')->firstOrFail();
        $this->assertSame(1000, (int) $q3->total_adjustment_krw);
        $this->assertSame(0, (int) $q2->fresh()->total_adjustment_krw);
    }

    public function test_order_correction_skips_a_reviewed_next_quarter_and_uses_the_next_open_quarter(): void
    {
        $before = $this->order(6101, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $source = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $source->id, $this->admin->id, null);
        $service->confirm((int) $source->id, $this->admin->id, null);

        $reviewed = $service->generate(CarbonImmutable::parse('2026-10-01'), $this->admin->id, null);
        $service->review((int) $reviewed->id, $this->admin->id, null);
        $this->assertSame('reviewed', (string) $reviewed->fresh()->status);

        $service->onOrderCorrected(
            $before,
            $this->order(6101, 20000, '2026-07-15', $this->firstBd->id),
            $this->admin->id,
            null,
        );

        $reviewed->refresh();
        $this->assertSame('reviewed', (string) $reviewed->status);
        $this->assertSame(0, $reviewed->adjustments()->count());
        $this->assertSame(0, (int) $reviewed->total_adjustment_krw);
        $this->assertSame(0, (int) $reviewed->total_commission_krw);
        $this->assertSame(0, $reviewed->adjustments()->where('source_order_id', 6101)->count());

        $next = BdQuarterlyCommission::query()->whereDate('quarter_start', '2027-01-01')->firstOrFail();
        $this->assertSame('draft', (string) $next->status);
        $this->assertSame(2, $next->adjustments()->count());
        $this->assertSame(1000, (int) $next->total_adjustment_krw);
        $this->assertSame(1000, (int) $next->total_commission_krw);
    }

    public function test_order_correction_does_not_write_when_the_only_source_quarter_is_reviewed(): void
    {
        $before = $this->order(6151, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $source = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $source->id, $this->admin->id, null);

        $service->onOrderCorrected(
            $before,
            $this->order(6151, 20000, '2026-07-15', $this->firstBd->id),
            $this->admin->id,
            null,
        );

        $source->refresh();
        $this->assertSame('reviewed', (string) $source->status);
        $this->assertSame(1, $source->items()->count());
        $this->assertSame(0, $source->adjustments()->count());
        $this->assertSame(0, (int) $source->total_adjustment_krw);
        $this->assertSame(1000, (int) $source->total_commission_krw);
        $this->assertSame(0, BdCommissionAdjustment::query()->where('source_order_id', 6151)->count());
        $this->assertSame(0, BdQuarterlyCommission::query()->whereDate('quarter_start', '2026-10-01')->count());
    }

    public function test_repeated_order_correction_is_rejected_without_reversing_the_original_quarter_twice(): void
    {
        $before = $this->order(6201, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $source = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $source->id, $this->admin->id, null);
        $service->confirm((int) $source->id, $this->admin->id, null);

        $service->onOrderCorrected(
            $before,
            $this->order(6201, 20000, '2026-07-15', $this->firstBd->id),
            $this->admin->id,
            null,
        );
        $target = BdQuarterlyCommission::query()->whereDate('quarter_start', '2026-10-01')->firstOrFail();
        $this->assertSame(2, $target->adjustments()->count());
        $this->assertSame(1000, (int) $target->total_adjustment_krw);
        $this->assertSame(1, BdCommissionAdjustment::query()->where('source_order_id', 6201)->where('amount_krw', -1000)->count());

        try {
            $service->onOrderCorrected(
                $before,
                $this->order(6201, 30000, '2026-07-15', $this->firstBd->id),
                $this->admin->id,
                null,
            );
            $this->fail('A second automatic BD correction for the same order must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.order_already_adjusted'), $exception->getMessage());
        }

        $target->refresh();
        $this->assertSame(2, $target->adjustments()->count());
        $this->assertSame(1000, (int) $target->total_adjustment_krw);
        $this->assertSame(1, BdCommissionAdjustment::query()->where('source_order_id', 6201)->where('amount_krw', -1000)->count());
        $this->assertSame(2, BdCommissionAdjustment::query()->where('source_order_id', 6201)->count());
    }

    public function test_order_correction_rejects_an_order_with_an_existing_bd_adjustment(): void
    {
        $order = $this->order(6301, 10000, '2026-07-15', $this->firstBd->id);
        $period = BdQuarterlyCommission::query()->create([
            'quarter_start' => '2026-10-01',
            'quarter_end' => '2026-12-31',
            'status' => 'draft',
            'currency' => 'KRW',
        ]);
        BdCommissionAdjustment::query()->create([
            'quarterly_commission_id' => $period->id,
            'bd_user_id' => $this->firstBd->id,
            'amount_krw' => -100,
            'currency' => 'KRW',
            'source' => 'manual',
            'source_order_id' => $order->orderId,
            'reason' => '既有调整',
            'created_by' => $this->admin->id,
        ]);
        $service = $this->service();

        try {
            $service->onOrderCorrected(
                $order,
                $this->order(6301, 20000, '2026-07-15', $this->firstBd->id),
                $this->admin->id,
                null,
            );
            $this->fail('An order that already has a BD adjustment must not be automatically corrected again.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.order_already_adjusted'), $exception->getMessage());
        }

        $period->refresh();
        $this->assertSame(1, $period->adjustments()->count());
        $this->assertSame(0, (int) $period->total_adjustment_krw);
    }

    public function test_order_correction_rejects_an_order_with_multiple_confirmed_source_quarters(): void
    {
        $before = $this->order(6501, 10000, '2026-07-15', $this->firstBd->id);
        $this->reader->orders = [$before];
        $service = $this->service();
        $first = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $first->id, $this->admin->id, null);
        $service->confirm((int) $first->id, $this->admin->id, null);

        $this->reader->orders = [$this->order(6501, 10000, '2026-10-15', $this->firstBd->id)];
        $second = $service->generate(CarbonImmutable::parse('2026-10-01'), $this->admin->id, null);
        $service->review((int) $second->id, $this->admin->id, null);
        $service->confirm((int) $second->id, $this->admin->id, null);

        try {
            $service->onOrderCorrected(
                $before,
                $this->order(6501, 20000, '2026-10-15', $this->firstBd->id),
                $this->admin->id,
                null,
            );
            $this->fail('An order whose items are confirmed in multiple quarters must not be automatically corrected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.correction_source_ambiguous'), $exception->getMessage());
        }

        $this->assertSame(0, BdCommissionAdjustment::query()->where('source_order_id', 6501)->count());
        $this->assertSame(0, (int) $first->fresh()->total_adjustment_krw);
        $this->assertSame(0, (int) $second->fresh()->total_adjustment_krw);
    }

    public function test_manual_adjustment_is_rejected_after_the_quarter_is_reviewed_or_confirmed(): void
    {
        $this->reader->orders = [$this->order(6401, 10000, '2026-07-15', $this->firstBd->id)];
        $service = $this->service();
        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->addAdjustment((int) $period->id, $this->firstBd->id, -100, '生成态人工调整', $this->admin->id, null);
        $service->review((int) $period->id, $this->admin->id, null);

        try {
            $service->addAdjustment((int) $period->id, $this->firstBd->id, -50, '审核后人工调整', $this->admin->id, null);
            $this->fail('A reviewed BD quarter must not accept a manual adjustment.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.period_locked'), $exception->getMessage());
        }
        $period->refresh();
        $this->assertSame(1, $period->adjustments()->count());
        $this->assertSame(900, (int) $period->total_commission_krw);

        $service->confirm((int) $period->id, $this->admin->id, null);
        try {
            $service->addAdjustment((int) $period->id, $this->firstBd->id, -25, '确认后人工调整', $this->admin->id, null);
            $this->fail('A confirmed BD quarter must not accept a manual adjustment.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.period_locked'), $exception->getMessage());
        }
        $period->refresh();
        $this->assertSame(1, $period->adjustments()->count());
        $this->assertSame(900, (int) $period->total_commission_krw);
    }

    public function test_bd_quarterly_page_is_available_to_bd_and_admin_with_dashboard_back_link(): void
    {
        $this->actingAs($this->admin)
            ->get(route('bd-commissions.index'))
            ->assertOk()
            ->assertSee('BD绩效与提成')
            ->assertSee(route('dashboard'), false)
            ->assertSee('wire:navigate', false);

        $this->actingAs($this->firstBd)
            ->get(route('bd-commissions.index'))
            ->assertOk()
            ->assertSee('BD绩效与提成');
    }

    public function test_bd_can_download_own_formal_documents_but_not_another_bd_document(): void
    {
        $this->reader->orders = [
            $this->order(7001, 10000, '2026-07-15', $this->firstBd->id, (int) $this->firstGroup->id),
            $this->order(7002, 20000, '2026-07-16', $this->secondBd->id, (int) $this->secondGroup->id),
        ];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $route = fn (User $viewer, int $bdUserId, string $format) => $this->actingAs($viewer)
            ->get(route('bd-commissions.documents.download', ['period' => $period->id, 'bdUserId' => $bdUserId, 'format' => $format]));

        $route($this->firstBd, $this->firstBd->id, 'xlsx')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('content-disposition');
        $route($this->firstBd, $this->secondBd->id, 'pdf')->assertForbidden();
        $route(User::factory()->create(), $this->firstBd->id, 'xlsx')->assertForbidden();
        $route($this->admin, $this->secondBd->id, 'pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition');
    }

    public function test_bd_document_generator_uses_visible_detail_amounts_without_recalculation(): void
    {
        $this->reader->orders = [$this->order(7003, 12345, '2026-07-15', $this->firstBd->id)];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $detail = $this->service()->visibleDetail((int) $period->id, $this->firstBd->id);
        $document = app(BdQuarterlyCommissionDocumentGenerator::class)->data($detail, $this->firstBd->id);

        $this->assertSame(1235, $document->primaryAmount);
        $this->assertSame(12345, $document->rows[0]['basis_krw']);
        $this->assertSame(1235, $document->rows[0]['commission_krw']);
        $this->assertSame(1235, $document->summaryRows[2]['value']);
        $this->assertSame('测试代理商', $document->rows[0]['customer_agent']);
        $this->assertSame('测试业务组', $document->metadata[1]['value']);
    }

    public function test_bd_document_generator_does_not_apply_adjustment_twice(): void
    {
        $this->reader->orders = [$this->order(7004, 10000, '2026-07-15', $this->firstBd->id)];
        $period = $this->service()->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $this->service()->addAdjustment((int) $period->id, $this->firstBd->id, -200, '人工复核差额', $this->admin->id, null);

        $detail = $this->service()->visibleDetail((int) $period->id, $this->firstBd->id);
        $document = app(BdQuarterlyCommissionDocumentGenerator::class)->data($detail, $this->firstBd->id);

        $this->assertSame(1000, $document->summaryRows[2]['value']);
        $this->assertSame(-200, $document->summaryRows[3]['value']);
        $this->assertSame(800, $document->primaryAmount);
        $this->assertSame(800, $document->summaryRows[4]['value']);
    }

    public function test_financial_pdf_smoke_contains_chinese_korean_won_and_numbers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gn-financial-pdf-');
        $this->assertNotFalse($path);

        try {
            $pdf = app(FinancialWorkbookTemplate::class)->renderPdf(new FinancialDocumentData(
                title: '简体中文 한글 ₩ ¥ % 123,456.78',
                documentNumber: 'PDF-SMOKE-123',
                documentDate: '2026-08-30',
                subject: '简体中文 한글',
                period: '2026-07-01 — 2026-07-31',
                primaryAmount: 123456,
                currency: 'KRW',
                metadata: [['label' => '测试字段', 'value' => '한글 ₩ ¥ % 123,456.78']],
                columns: [['key' => 'value', 'label' => '金额', 'type' => 'amount']],
                rows: [['value' => 123456]],
                summaryRows: [['label' => '应付金额', 'value' => 123456, 'type' => 'amount']],
            ));
            file_put_contents($path, $pdf);

            $process = new Process(['pdftotext', $path, '-']);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $text = $process->getOutput();
            $this->assertStringContainsString('简体中文', $text);
            $this->assertStringContainsString('한글', $text);
            $this->assertStringContainsString('₩', $text);
            $this->assertStringContainsString('¥', $text);
            $this->assertStringContainsString('%', $text);
            $this->assertStringContainsString('123,456', $text);
            $this->assertStringContainsString('123,456.78', $text);

            $fonts = new Process(['pdffonts', $path]);
            $fonts->run();
            $this->assertTrue($fonts->isSuccessful(), $fonts->getErrorOutput());
            $fontTable = $fonts->getOutput();
            $this->assertStringContainsString('GNSystemSans-Regular', $fontTable);
            $this->assertStringContainsString('GNSystemSans-Bold', $fontTable);
            $this->assertDoesNotMatchRegularExpression('/(?m)^\s*(Arial|Helvetica|DejaVu|Times)/', $fontTable);
        } finally {
            if (is_string($path) && is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_gn_20_bd_commission_excludes_direct_orders_but_rejects_agent_orders_missing_bd(): void
    {
        $this->app->instance(BdCommissionOrderReader::class, new DatabaseBdCommissionOrderReader(app(AccessContextResolver::class)));

        $this->order(7101, 100000, '2026-07-10', $this->firstBd->id, (int) $this->firstGroup->id);
        $channelId = (int) DB::table('direct_customer_channels')->value('id');
        $directCustomer = Customer::query()->create([
            'code' => 'BD-DIRECT-CUST',
            'name' => 'BD直客测试客户',
            'source_type' => 'direct',
            'direct_channel_id' => $channelId,
            'owner_id' => $this->admin->id,
        ]);
        Order::query()->create([
            'customer_id' => $directCustomer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'direct',
            'agent_id' => null,
            'project_name' => '直客测试项目',
            'amount_krw' => 500000,
            'completed_on' => '2026-07-12',
            'occurred_on' => '2026-07-12',
            'completed_at' => '2026-07-12 00:00:00',
            'completion_precision' => 'date',
            'status' => 'completed',
            'record_status' => 'active',
            'owner_id' => $this->admin->id,
            'business_attribution_snapshot' => null,
        ]);

        $service = $this->service();
        $preview = $service->preview(CarbonImmutable::parse('2026-07-01'));
        $this->assertSame(1, $preview['item_count']);
        $this->assertSame(100000, $preview['basis_krw']);
        $this->assertSame(10000, $preview['total_commission_krw']);

        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $this->assertSame(1, $period->items()->count());
        $this->assertSame(7101, (int) $period->items()->value('order_id'));

        $brokenAgentOrder = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institution->id,
            'source_type' => 'agent',
            'agent_id' => $this->agent->id,
            'project_name' => '缺失BD归属代理单',
            'amount_krw' => 200000,
            'completed_on' => '2026-07-15',
            'occurred_on' => '2026-07-15',
            'completed_at' => '2026-07-15 00:00:00',
            'completion_precision' => 'date',
            'status' => 'completed',
            'record_status' => 'active',
            'owner_id' => $this->admin->id,
            'business_attribution_snapshot' => [],
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(__('settlements.bd_commission.errors.attribution_missing', ['order_id' => $brokenAgentOrder->id]));
        $service->preview(CarbonImmutable::parse('2026-07-01'));
    }

    public function test_gn_21_drift_between_snapshot_and_live_orders_blocks_review_and_confirm(): void
    {
        $service = $this->service();
        $this->reader->orders = [$this->order(8101, 50000, '2026-07-10', $this->firstBd->id)];

        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $this->assertSame(5000, (int) $period->total_commission_krw);

        // Retroactively add a second order in the same quarter -> live preview is 7,000 while snapshot is 5,000.
        $this->reader->orders[] = $this->order(8102, 20000, '2026-07-15', $this->firstBd->id);
        $preview = $service->preview(CarbonImmutable::parse('2026-07-01'));
        $this->assertSame(7000, $preview['total_commission_krw']);
        $this->assertSame(5000, $preview['stored_commission_krw']);
        $this->assertSame(2000, $preview['commission_delta_krw']);
        $this->assertTrue($preview['has_drift']);
        $this->assertSame([8102], $preview['added_order_ids']);

        // Review must refuse stale snapshot.
        try {
            $service->review((int) $period->id, $this->admin->id, null);
            $this->fail('Review must fail when live orders drifted from generated snapshot.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.stale_snapshot_regenerate_required', [
                'stored' => '5,000',
                'current' => '7,000',
            ]), $exception->getMessage());
        }
        $this->assertSame('generated', $period->fresh()->status);

        // UI displays drift warnings on both preview and detail.
        Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('quarterStart', '2026-07-01')
            ->set('selectedPeriodId', (int) $period->id)
            ->call('preview')
            ->assertSee('data-test="bd-commission-preview-drift"', false)
            ->assertSee('data-test="bd-commission-detail-drift"', false);

        // Regenerate -> drift clears -> review succeeds.
        $period = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $this->assertSame(7000, (int) $period->total_commission_krw);
        $this->assertFalse($service->preview(CarbonImmutable::parse('2026-07-01'))['has_drift']);
        $service->review((int) $period->id, $this->admin->id, null);
        $this->assertSame('reviewed', $period->fresh()->status);

        // Drift after review -> confirm must be blocked, and the legitimate late order stays in place.
        $this->reader->orders[] = $this->order(8103, 20000, '2026-07-20', $this->firstBd->id);
        try {
            $service->confirm((int) $period->id, $this->admin->id, null);
            $this->fail('Confirm must fail when live orders drifted from reviewed snapshot.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.stale_snapshot_confirm_blocked', [
                'stored' => '7,000',
                'current' => '9,000',
            ]), $exception->getMessage());
        }
        $this->assertSame('reviewed', $period->fresh()->status);

        // Carry reviewed drift into the next open quarter via Livewire UI (never deleting the order).
        $component = Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('quarterStart', '2026-07-01')
            ->set('selectedPeriodId', (int) $period->id)
            ->assertSee('data-test="bd-commission-detail-drift"', false)
            ->assertSee('data-test="bd-commission-carry-drift-panel"', false)
            ->set('driftCarryReason', '审后补录订单结转下一开放季度')
            ->call('carryReviewedDrift')
            ->assertHasNoErrors()
            ->assertSee('data-test="bd-commission-carried-drift"', false)
            ->assertDontSee('data-test="bd-commission-carry-drift-panel"', false);
        $this->assertNull($component->get('error'));

        $q4 = BdQuarterlyCommission::query()->whereDate('quarter_start', '2026-10-01')->firstOrFail();
        $this->assertSame(2000, (int) $q4->total_adjustment_krw);
        $this->assertSame(2000, (int) $q4->total_commission_krw);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $q4->id,
            'source_quarterly_commission_id' => $period->id,
            'source_order_id' => 8103,
            'bd_user_id' => $this->firstBd->id,
            'amount_krw' => 2000,
            'source' => 'reviewed_drift_carry',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'bd-commission',
            'event' => 'reviewed_drift_carried',
            'subject_id' => $q4->id,
        ]);

        // Retrying carry is idempotent and does not duplicate adjustments.
        $retry = $service->carryReviewedDriftToNextQuarter((int) $period->id, '重复点击重试', $this->admin->id, null);
        $this->assertSame(0, $retry['created_count']);
        $this->assertSame(2000, (int) $q4->fresh()->total_adjustment_krw);

        // With the late order still present and carried to Q4, Q3 confirms at its reviewed 7,000 snapshot; total across Q3+Q4 = 9,000.
        $service->confirm((int) $period->id, $this->admin->id, null);
        $this->assertSame('confirmed', $period->fresh()->status);
        $this->assertSame(7000, (int) $period->fresh()->total_commission_krw);
        $this->assertSame(9000, (int) $period->fresh()->total_commission_krw + (int) $q4->fresh()->total_commission_krw);
    }

    public function test_reviewed_drift_handles_bd_swap_removal_and_second_late_order(): void
    {
        $service = $this->service();
        $this->reader->orders = [
            $this->order(8201, 50000, '2026-07-10', $this->firstBd->id),
            $this->order(8202, 20000, '2026-07-12', $this->firstBd->id),
        ];
        $q3 = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $q3->id, $this->admin->id, null);

        // 1) Same amount (2,000), BD attribution swapped from firstBd -> secondBd (net total delta = 0).
        $this->reader->orders[1] = $this->order(8202, 20000, '2026-07-12', $this->secondBd->id);
        $swapDrift = $service->driftForPeriod($q3);
        $this->assertTrue($swapDrift['has_drift']);
        $this->assertSame(0, $swapDrift['commission_delta_krw']);
        $this->assertCount(2, $swapDrift['unresolved_deltas']);

        $swapCarry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, '同金额换归属结转', $this->admin->id, null);
        $this->assertSame(2, $swapCarry['created_count']);
        $this->assertSame(0, $swapCarry['total_delta_krw']);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $swapCarry['target_period_id'],
            'source_order_id' => 8202,
            'bd_user_id' => $this->firstBd->id,
            'amount_krw' => -2000,
            'source' => 'reviewed_drift_carry',
        ]);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $swapCarry['target_period_id'],
            'source_order_id' => 8202,
            'bd_user_id' => $this->secondBd->id,
            'amount_krw' => 2000,
            'source' => 'reviewed_drift_carry',
        ]);
        $this->assertFalse($service->driftForPeriod($q3)['has_drift']);

        // 2) Order cancelled/removed after carry -> blocks confirm again, posts -2,000 reversal for secondBd.
        array_pop($this->reader->orders);
        $this->assertTrue($service->driftForPeriod($q3)['has_drift']);
        $removalCarry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, '撤单差额结转', $this->admin->id, null);
        $this->assertSame(1, $removalCarry['created_count']);
        $this->assertSame(-2000, $removalCarry['total_delta_krw']);
        $this->assertFalse($service->driftForPeriod($q3)['has_drift']);

        // 3) Second late order added before confirm -> blocks confirm again, posts only +1,500.
        $this->reader->orders[] = $this->order(8203, 15000, '2026-07-25', $this->firstBd->id);
        $this->assertTrue($service->driftForPeriod($q3)['has_drift']);
        try {
            $service->confirm((int) $q3->id, $this->admin->id, null);
            $this->fail('Second late order must block confirm until carried.');
        } catch (DomainException) {
            $this->assertSame('reviewed', $q3->fresh()->status);
        }

        $lateCarry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, '二次补录差额结转', $this->admin->id, null);
        $this->assertSame(1, $lateCarry['created_count']);
        $this->assertSame(1500, $lateCarry['total_delta_krw']);

        $service->confirm((int) $q3->id, $this->admin->id, null);
        $q4 = BdQuarterlyCommission::query()->findOrFail($lateCarry['target_period_id']);
        $this->assertSame('confirmed', $q3->fresh()->status);
        $this->assertSame(7000, (int) $q3->fresh()->total_commission_krw);
        $this->assertSame(-500, (int) $q4->fresh()->total_adjustment_krw);
        $this->assertSame(6500, (int) $q3->fresh()->total_commission_krw + (int) $q4->fresh()->total_commission_krw);
    }

    public function test_group_scoped_preview_never_leaks_other_group_totals_or_order_ids(): void
    {
        $this->order(8301, 50000, '2026-07-10', $this->firstBd->id, (int) $this->firstGroup->id);
        $this->order(8302, 20000, '2026-07-15', $this->secondBd->id, (int) $this->secondGroup->id);
        $this->app->instance(BdCommissionOrderReader::class, new DatabaseBdCommissionOrderReader(app(AccessContextResolver::class)));

        $service = $this->service();
        $quarterStart = CarbonImmutable::parse('2026-07-01');
        $period = $service->generate($quarterStart, $this->admin->id, null);
        $this->assertSame(7000, (int) $period->total_commission_krw);

        foreach (['generated', 'reviewed', 'confirmed'] as $state) {
            if ($state === 'reviewed') {
                $this->actingAs($this->admin);
                $service->review((int) $period->id, $this->admin->id, null);
            } elseif ($state === 'confirmed') {
                $this->actingAs($this->admin);
                $service->confirm((int) $period->id, $this->admin->id, null);
            }

            // Group A user must only ever see 5,000 and never see Group B order 8302 or company total 7,000.
            $this->actingAs($this->firstBd);
            $groupPreview = $service->preview($quarterStart);
            $this->assertSame(1, $groupPreview['item_count'], "state={$state}");
            $this->assertSame(50000, $groupPreview['basis_krw'], "state={$state}");
            $this->assertSame(5000, $groupPreview['total_commission_krw'], "state={$state}");
            $this->assertSame(1, $groupPreview['stored_item_count'], "state={$state}");
            $this->assertSame(50000, $groupPreview['stored_basis_krw'], "state={$state}");
            $this->assertSame(5000, $groupPreview['stored_commission_krw'], "state={$state}");
            $this->assertFalse($groupPreview['has_drift'], "state={$state}");
            $this->assertSame(0, $groupPreview['commission_delta_krw'], "state={$state}");
            $this->assertSame([], $groupPreview['added_order_ids'], "state={$state}");
            $this->assertSame([], $groupPreview['removed_order_ids'], "state={$state}");
            $this->assertSame([8301], array_column($groupPreview['items'], 'order_id'), "state={$state}");

            // Admin still sees the full 7,000 quarter.
            $this->actingAs($this->admin);
            $adminPreview = $service->preview($quarterStart);
            $this->assertSame(2, $adminPreview['item_count'], "state={$state}");
            $this->assertSame(7000, $adminPreview['total_commission_krw'], "state={$state}");
            $this->assertSame(7000, $adminPreview['stored_commission_krw'], "state={$state}");
            $this->assertFalse($adminPreview['has_drift'], "state={$state}");
        }
    }

    public function test_admin_filtering_single_bd_or_month_does_not_trigger_false_drift_and_syncs_quarter_switch(): void
    {
        $service = $this->service();
        $this->reader->orders = [
            $this->order(8401, 50000, '2026-07-10', $this->firstBd->id),
            $this->order(8402, 20000, '2026-08-15', $this->secondBd->id),
        ];
        $q3 = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);

        $component = Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('quarterStart', '2026-07-01')
            ->set('selectedPeriodId', (int) $q3->id)
            ->assertDontSee('data-test="bd-commission-detail-drift"', false)
            ->assertSee('7,000');

        foreach ([(string) $this->firstBd->id, (string) $this->secondBd->id, ''] as $bdFilter) {
            $component->set('selectedBdUserId', $bdFilter)
                ->set('selectedMonth', '2026-07')
                ->assertDontSee('data-test="bd-commission-detail-drift"', false)
                ->assertSee('data-test="bd-commission-signoff-target"', false);
            $this->assertDoesNotMatchRegularExpression(
                '/<button\b(?=[^>]*data-test="bd-commission-review-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s',
                $component->html(),
            );
            $component->set('selectedMonth', '');
        }

        // Switching to a real late order disables review regardless of active BD filter.
        $this->reader->orders[] = $this->order(8403, 10000, '2026-07-22', $this->secondBd->id);
        $component->set('selectedBdUserId', (string) $this->firstBd->id)
            ->assertSee('data-test="bd-commission-detail-drift"', false);
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-test="bd-commission-review-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s',
            $component->html(),
        );

        // Switching quarterStart and calling preview syncs selectedPeriodId to the previewed quarter.
        $this->reader->orders[] = $this->order(8404, 30000, '2026-10-05', $this->firstBd->id);
        $q4 = $service->generate(CarbonImmutable::parse('2026-10-01'), $this->admin->id, null);
        $component->set('quarterStart', '2026-10-15')
            ->call('preview')
            ->assertSet('selectedPeriodId', (int) $q4->id)
            ->assertSet('selectedBdUserId', '')
            ->assertSet('selectedMonth', '');
    }

    public function test_cross_quarter_carry_is_visible_in_target_quarter_list_detail_preview_and_export_for_owner_group(): void
    {
        $this->app->instance(BdCommissionOrderReader::class, new DatabaseBdCommissionOrderReader(app(AccessContextResolver::class)));
        $service = $this->service();
        $q3Start = CarbonImmutable::parse('2026-07-01');
        $q4Start = CarbonImmutable::parse('2026-10-01');

        // Q3 Group A order (7,000) generated & reviewed.
        $this->order(9101, 70000, '2026-07-10', $this->firstBd->id, (int) $this->firstGroup->id);
        $q3 = $service->generate($q3Start, $this->admin->id, null);
        $service->review((int) $q3->id, $this->admin->id, null);

        // Late Group A order in Q3 (2,000), carried to Q4 (retry idempotent), then Q3 confirmed at 7,000.
        $this->order(8103, 20000, '2026-07-20', $this->firstBd->id, (int) $this->firstGroup->id);
        $carry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, 'Q3补录结转至Q4', $this->admin->id, null);
        $this->assertSame(1, $carry['created_count']);
        $this->assertSame(2000, $carry['total_delta_krw']);
        $retry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, '重复结转', $this->admin->id, null);
        $this->assertSame(0, $retry['created_count']);
        $service->confirm((int) $q3->id, $this->admin->id, null);
        $q4 = BdQuarterlyCommission::query()->findOrFail($carry['target_period_id']);

        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $q4->id,
            'source_quarterly_commission_id' => $q3->id,
            'source_order_id' => 8103,
            'bd_user_id' => $this->firstBd->id,
            'business_group_id' => $this->firstGroup->id,
            'amount_krw' => 2000,
            'source' => 'reviewed_drift_carry',
        ]);

        // Group A still sees carried-out 2,000 on confirmed Q3 preview.
        $this->actingAs($this->firstBd);
        $q3PreviewA = $service->preview($q3Start);
        $this->assertSame(7000, $q3PreviewA['total_commission_krw']);
        $this->assertSame(2000, $q3PreviewA['carried_commission_krw']);
        $this->assertCount(1, $q3PreviewA['carried_adjustments']);
        $this->assertSame(8103, $q3PreviewA['carried_adjustments'][0]['source_order_id']);

        // Q4 with ONLY the carry adjustment (zero regular Q4 orders): Group A sees 2,000 everywhere; Group B sees nothing.
        $visiblePeriodsA = $service->visiblePeriods()->keyBy('id');
        $this->assertTrue($visiblePeriodsA->has($q4->id));
        $this->assertSame(2000, (int) $visiblePeriodsA->get($q4->id)->total_commission_krw);

        $q4DetailA = $service->visibleDetail((int) $q4->id);
        $this->assertCount(0, $q4DetailA['items']);
        $this->assertCount(1, $q4DetailA['adjustments']);
        $this->assertSame(2000, (int) $q4DetailA['period']->total_commission_krw);

        $q4PreviewA = $service->preview($q4Start);
        $this->assertSame(2000, $q4PreviewA['adjustment_krw']);
        $this->assertSame(2000, $q4PreviewA['total_commission_krw']);

        $exportOnlyCarry = $service->exportDetail((int) $q4->id, $this->firstBd->id);
        $docOnlyCarry = app(BdQuarterlyCommissionDocumentGenerator::class)->data($exportOnlyCarry, $this->firstBd->id);
        $this->assertSame(2000, $docOnlyCarry->primaryAmount);

        $this->actingAs($this->secondBd);
        $this->assertFalse($service->visiblePeriods()->contains('id', $q4->id));
        $this->assertSame(0, $service->preview($q4Start)['total_commission_krw']);
        try {
            $service->visibleDetail((int) $q4->id);
            $this->fail('Group B must not access Group A carry-only Q4 detail.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        // Now add a regular Q4 order (3,000) for Group A -> 5,000 across draft, generated, reviewed, and confirmed.
        $this->actingAs($this->admin);
        $this->order(9102, 30000, '2026-10-08', $this->firstBd->id, (int) $this->firstGroup->id);

        foreach (['draft', 'generated', 'reviewed', 'confirmed'] as $stage) {
            if ($stage === 'generated') {
                $this->actingAs($this->admin);
                $service->generate($q4Start, $this->admin->id, null);
            } elseif ($stage === 'reviewed') {
                $this->actingAs($this->admin);
                $service->review((int) $q4->id, $this->admin->id, null);
            } elseif ($stage === 'confirmed') {
                $this->actingAs($this->admin);
                $service->confirm((int) $q4->id, $this->admin->id, null);
            }

            $this->actingAs($this->firstBd);
            $expectedSnapshotTotal = $stage === 'draft' ? 2000 : 5000;
            $this->assertSame(5000, $service->preview($q4Start)['total_commission_krw'], "stage={$stage}");
            $this->assertSame($expectedSnapshotTotal, (int) $service->visiblePeriods()->firstWhere('id', $q4->id)->total_commission_krw, "stage={$stage}");
            $detail = $service->visibleDetail((int) $q4->id);
            $this->assertSame($expectedSnapshotTotal, (int) $detail['period']->total_commission_krw, "stage={$stage}");
            $export = $service->exportDetail((int) $q4->id, $this->firstBd->id);
            $doc = app(BdQuarterlyCommissionDocumentGenerator::class)->data($export, $this->firstBd->id);
            $this->assertSame($expectedSnapshotTotal, $doc->primaryAmount, "stage={$stage}");

            $this->actingAs($this->secondBd);
            $this->assertSame(0, $service->preview($q4Start)['total_commission_krw'], "stage={$stage}");
            $this->assertFalse($service->visiblePeriods()->contains('id', $q4->id), "stage={$stage}");
        }
    }

    public function test_cross_group_order_swap_isolates_carry_adjustments_per_business_group(): void
    {
        $this->app->instance(BdCommissionOrderReader::class, new DatabaseBdCommissionOrderReader(app(AccessContextResolver::class)));
        $service = $this->service();
        $q3Start = CarbonImmutable::parse('2026-07-01');
        $q4Start = CarbonImmutable::parse('2026-10-01');

        // Order 8202 (2,000) starts in Group A (firstBd).
        $this->order(8202, 20000, '2026-07-12', $this->firstBd->id, (int) $this->firstGroup->id);
        $q3 = $service->generate($q3Start, $this->admin->id, null);
        $service->review((int) $q3->id, $this->admin->id, null);

        // Move Order 8202 to Group B (secondBd) with the exact same 2,000 commission.
        $this->order(8202, 20000, '2026-07-12', $this->secondBd->id, (int) $this->secondGroup->id);

        $carry = $service->carryReviewedDriftToNextQuarter((int) $q3->id, '跨组换归属结转', $this->admin->id, null);
        $this->assertSame(2, $carry['created_count']);
        $this->assertSame(0, $carry['total_delta_krw']);
        $q4 = BdQuarterlyCommission::query()->findOrFail($carry['target_period_id']);

        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $q4->id,
            'bd_user_id' => $this->firstBd->id,
            'business_group_id' => $this->firstGroup->id,
            'amount_krw' => -2000,
            'source' => 'reviewed_drift_carry',
        ]);
        $this->assertDatabaseHas('bd_commission_adjustments', [
            'quarterly_commission_id' => $q4->id,
            'bd_user_id' => $this->secondBd->id,
            'business_group_id' => $this->secondGroup->id,
            'amount_krw' => 2000,
            'source' => 'reviewed_drift_carry',
        ]);

        // Group A sees ONLY -2,000 on both Q3 and Q4, no false drift, and zero Group B / secondBd rows.
        $this->actingAs($this->firstBd);
        $q3PreviewA = $service->preview($q3Start);
        $this->assertFalse($q3PreviewA['has_drift']);
        $this->assertSame(-2000, $q3PreviewA['carried_commission_krw']);
        $this->assertCount(1, $q3PreviewA['carried_adjustments']);
        $this->assertSame($this->firstGroup->id, $q3PreviewA['carried_adjustments'][0]['business_group_id']);
        $this->assertSame($this->firstBd->id, $q3PreviewA['carried_adjustments'][0]['bd_user_id']);
        $q4PreviewA = $service->preview($q4Start);
        $this->assertSame(-2000, $q4PreviewA['adjustment_krw']);
        $this->assertSame(-2000, $q4PreviewA['total_commission_krw']);
        $this->assertSame(-2000, (int) $service->visibleDetail((int) $q4->id)['period']->total_commission_krw);

        // Group B sees ONLY +2,000 on both Q3 and Q4, no false drift, and zero Group A / firstBd rows.
        $this->actingAs($this->secondBd);
        $q3PreviewB = $service->preview($q3Start);
        $this->assertFalse($q3PreviewB['has_drift']);
        $this->assertSame(2000, $q3PreviewB['carried_commission_krw']);
        $this->assertCount(1, $q3PreviewB['carried_adjustments']);
        $this->assertSame($this->secondGroup->id, $q3PreviewB['carried_adjustments'][0]['business_group_id']);
        $this->assertSame($this->secondBd->id, $q3PreviewB['carried_adjustments'][0]['bd_user_id']);
        $q4PreviewB = $service->preview($q4Start);
        $this->assertSame(2000, $q4PreviewB['adjustment_krw']);
        $this->assertSame(2000, $q4PreviewB['total_commission_krw']);
        $this->assertSame(2000, (int) $service->visibleDetail((int) $q4->id)['period']->total_commission_krw);

        // Admin sees both rows summing to net 0 and can confirm Q3.
        $this->actingAs($this->admin);
        $adminPreviewQ3 = $service->preview($q3Start);
        $this->assertFalse($adminPreviewQ3['has_drift']);
        $this->assertSame(0, $adminPreviewQ3['carried_commission_krw']);
        $this->assertCount(2, $adminPreviewQ3['carried_adjustments']);
        $service->confirm((int) $q3->id, $this->admin->id, null);
        $this->assertSame('confirmed', $q3->fresh()->status);
    }

    public function test_changing_quarter_start_without_preview_or_after_failed_preview_cannot_act_on_previous_quarter(): void
    {
        $service = $this->service();
        $this->reader->orders = [
            $this->order(8501, 50000, '2026-07-10', $this->firstBd->id),
        ];
        $q3 = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);

        // Changing quarterStart WITHOUT calling preview clears selection and blocks submitReview.
        $component = Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('quarterStart', '2026-07-01')
            ->set('selectedPeriodId', (int) $q3->id)
            ->set('quarterStart', '2026-10-01')
            ->assertSet('selectedPeriodId', null)
            ->assertSet('previewData', [])
            ->call('submitReview')
            ->assertSet('error', __('settlements.bd_commission.errors.period_required'));
        $this->assertSame('generated', $q3->fresh()->status);

        // Calling preview with an invalid date fails and leaves selection empty.
        $component->set('selectedPeriodId', (int) $q3->id)
            ->set('quarterStart', '2026-99-99')
            ->call('preview')
            ->assertSet('selectedPeriodId', null)
            ->assertSet('error', __('settlements.bd_commission.errors.date_invalid'));
        $this->assertSame('generated', $q3->fresh()->status);

        // Selecting Q3 syncs quarterStart to Q3; changing quarterStart to Q4 clears selection and blocks confirm/carry.
        $service->review((int) $q3->id, $this->admin->id, null);
        $this->reader->orders[] = $this->order(8502, 20000, '2026-07-20', $this->firstBd->id);
        $component->set('quarterStart', '2026-10-01')
            ->set('selectedPeriodId', (int) $q3->id)
            ->assertSet('quarterStart', '2026-07-01')
            ->assertSee('data-test="bd-commission-confirm-button"', false);
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-test="bd-commission-confirm-button")(?=[^>]*\sdisabled="disabled")[^>]*>/s',
            $component->html(),
        );
        $component->set('quarterStart', '2026-10-01')
            ->assertSet('selectedPeriodId', null)
            ->call('confirm')
            ->assertSet('error', __('settlements.bd_commission.errors.period_required'))
            ->set('driftCarryReason', '误操作测试')
            ->call('carryReviewedDrift')
            ->assertSet('error', __('settlements.bd_commission.errors.period_required'));

        // Server-side guard also rejects a forged/stale quarterStart + selectedPeriodId mismatch.
        $forged = new BdQuarterlyCommissionCenter;
        $forged->quarterStart = '2026-10-01';
        $forged->selectedPeriodId = (int) $q3->id;
        $method = new \ReflectionMethod($forged, 'selectedPeriodIdOrFail');
        try {
            $method->invoke($forged, $service);
            $this->fail('Server-side guard must reject mismatched quarterStart and selectedPeriodId.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.bd_commission.errors.quarter_mismatch'), $exception->getMessage());
        }
        $this->assertSame('reviewed', $q3->fresh()->status);
        $this->assertSame(0, BdCommissionAdjustment::query()->where('source', 'reviewed_drift_carry')->count());
    }

    public function test_reviewed_quarter_preview_carry_and_confirm_refreshes_top_summary_and_uses_reviewed_notice(): void
    {
        $service = $this->service();
        $this->reader->orders = [
            $this->order(8601, 70000, '2026-07-10', $this->firstBd->id),
        ];
        $q3 = $service->generate(CarbonImmutable::parse('2026-07-01'), $this->admin->id, null);
        $service->review((int) $q3->id, $this->admin->id, null);

        // Late order adds 2,000 after review -> top preview banner must use reviewed notice (not regenerate).
        $this->reader->orders[] = $this->order(8602, 20000, '2026-07-20', $this->firstBd->id);

        $component = Livewire::actingAs($this->admin)
            ->test(BdQuarterlyCommissionCenter::class)
            ->set('quarterStart', '2026-07-01')
            ->call('preview')
            ->assertSee('data-test="bd-commission-preview-drift"', false)
            ->assertSee(__('settlements.bd_commission.drift_reviewed_notice', [
                'stored' => '7,000',
                'current' => '9,000',
                'delta' => '2,000',
            ]))
            ->assertDontSee('请先重新生成季度提成后再提交审核或确认');

        // Carry drift -> preview refreshes showing carried 2,000 separately.
        $component->set('driftCarryReason', '审后补录结转')
            ->call('carryReviewedDrift')
            ->assertDontSee('data-test="bd-commission-preview-drift"', false)
            ->assertSee('data-test="bd-commission-preview-carried"', false)
            ->assertSee('2,000');

        // Confirm without manually clicking preview again -> top summary automatically refreshes to confirmed 7,000!
        $component->call('confirm')
            ->assertSet('error', null)
            ->assertSet('previewData.period_status', 'confirmed')
            ->assertSet('previewData.total_commission_krw', 7000)
            ->assertSet('previewData.carried_commission_krw', 2000)
            ->assertSee('data-test="bd-commission-preview-carried"', false)
            ->assertSee('7,000')
            ->assertSee('2,000');
        $this->assertSame('confirmed', $q3->fresh()->status);
    }

    private function service(): BdQuarterlyCommissionService
    {
        return app(BdQuarterlyCommissionService::class);
    }

    private function order(int $id, int $amount, string $date, int $bdUserId, ?int $groupId = null): BdCommissionOrderData
    {
        $order = Order::query()->firstOrCreate(['id' => $id], [
            'customer_id' => $this->customer->id,
            'institution_id' => $this->institution->id,
            'agent_id' => $this->agent->id,
            'project_name' => 'BD季度测试项目',
            'amount_krw' => $amount,
            'completed_on' => $date,
            'occurred_on' => $date,
            'completed_at' => $date.' 00:00:00',
            'completion_precision' => 'date',
            'status' => 'completed',
            'record_status' => 'active',
            'owner_id' => $this->admin->id,
            'business_attribution_snapshot' => [],
        ]);
        $snapshot = [
            'agent' => ['id' => $this->agent->id, 'code' => $this->agent->code, 'name' => '测试代理商'],
            'business_group' => [
                'business_group_id' => $groupId ?? ($bdUserId === $this->firstBd->id ? $this->firstGroup->id : $this->secondGroup->id),
                'business_group_name' => '测试业务组',
                'agent_id' => $this->agent->id,
                'bd_manager' => ['user_id' => $bdUserId, 'user_name' => '测试BD'],
            ],
            'occurred_on' => $date,
        ];
        $order->forceFill(['business_attribution_snapshot' => $snapshot])->save();

        return new BdCommissionOrderData(
            orderId: $id,
            amountKrw: $amount,
            occurredOn: CarbonImmutable::parse($date),
            attributionSnapshot: $snapshot,
        );
    }
}

final class FakeBdCommissionOrderReader implements BdCommissionOrderReader
{
    /** @var list<BdCommissionOrderData> */
    public array $orders = [];

    public function completedBetween(CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        return array_values(array_filter(
            $this->orders,
            fn (BdCommissionOrderData $order): bool => $order->occurredOn->betweenIncluded($periodStart, $periodEnd),
        ));
    }
}
