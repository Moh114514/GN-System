<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Data\SystemOperation;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Config\Infrastructure\Models\NotificationRecipientConfig;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Customer\Infrastructure\Models\DirectCustomerChannel;
use App\Modules\Order\Application\Contracts\CustomerOrderGateway;
use App\Modules\Order\Application\Contracts\OrderLifecycleGateway;
use App\Modules\Order\Application\Contracts\ReminderSourceReader;
use App\Modules\Order\Application\Data\CompletedOrderItemData;
use App\Modules\Order\Application\Data\CompletedOrderRegistrationData;
use App\Modules\Order\Application\Data\OrderUpdateData;
use App\Modules\Order\Application\Services\CompletedOrderRegistrar;
use App\Modules\Order\Application\Services\CustomerAppointmentScheduleWorkspace;
use App\Modules\Order\Infrastructure\Models\Appointment;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Reminder\Application\Data\CompletedTreatmentData;
use App\Modules\Reminder\Application\Services\DatabaseOrderReminderReader;
use App\Modules\Reminder\Application\Services\DatabaseTreatmentReminderGateway;
use App\Modules\Reminder\Application\Services\ReminderContentPresenter;
use App\Modules\Reminder\Application\Services\ReminderNotificationDispatcher;
use App\Modules\Reminder\Application\Services\ReminderNotifier;
use App\Modules\Reminder\Application\Services\ReminderRuleManager;
use App\Modules\Reminder\Application\Services\ReminderScheduler;
use App\Modules\Reminder\Application\Services\ReminderWorkspace;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Reminder\Infrastructure\Models\ReminderRule;
use App\Modules\Reminder\Infrastructure\Models\ReminderTemplate;
use App\Modules\Reminder\Jobs\SendReminderNotification;
use App\Modules\Reminder\Presentation\Livewire\ReminderCenter;
use App\Modules\Reminder\Presentation\Livewire\ReminderConfiguration;
use App\Modules\Reminder\Presentation\Livewire\ReminderCreate;
use App\Modules\Settlement\Application\Contracts\DirectCommissionConfigurationGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class PhaseFiveReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $other;

    private User $admin;

    private Customer $customer;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 08:00:00');
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $this->user = User::factory()->create(['name' => '负责客服']);
        $this->other = User::factory()->create(['name' => '其他客服']);
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $groups = app(BusinessGroupManagementGateway::class);
        $groupId = $groups->create('REMINDER-TEST', 'Reminder test group', $this->admin->id, null)['id'];
        foreach ([$this->user, $this->other] as $member) {
            $groups->assignMember($groupId, $member->id, '2026-01-01', null, 'Reminder test scope', $this->admin->id, null);
        }
        $this->agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id'),
            'code' => 'REM-JG',
            'name' => '提醒测试代理商',
            'cooperation_status' => 'active',
        ]);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($this->agent->id, $groupId, '2026-01-01', null, 'Reminder test scope', $this->admin->id, null);
        $this->customer = Customer::query()->create([
            'code' => 'REMIND-0001',
            'name' => '提醒测试客户',
            'birth_date' => '1990-08-02',
            'source_agent_id' => $this->agent->id,
            'owner_id' => $this->user->id,
            'project_intention' => '皮肤管理',
        ]);
        Auth::login($this->user);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function useDirectCustomer(): void
    {
        $roleIds = BusinessRole::query()->whereIn('key', ['customer_service', 'direct_customer_manager'])->pluck('id')->map(fn ($id): int => (int) $id)->all();
        app(PermissionManagementGateway::class)->assignRoles($this->user->id, $roleIds, 'Direct-customer reminder fixture', $this->admin->id, $this->user->fresh()->permission_version);
        $this->customer->update([
            'source_type' => 'direct',
            'source_agent_id' => null,
            'direct_channel_id' => DirectCustomerChannel::query()->firstOrFail()->id,
        ]);
        $this->customer->refresh();
    }

    private function materializeAsSystem(?CarbonImmutable $at = null): int
    {
        $actor = Auth::user();
        Auth::logout();

        try {
            return app(AccessContextResolver::class)->asSystem(
                SystemOperation::ReminderMaterialization,
                fn (): int => app(ReminderScheduler::class)->materialize($at),
            );
        } finally {
            if ($actor instanceof User) {
                Auth::login($actor);
            }
        }
    }

    private function createDirectCustomer(string $code = 'REMIND-DIRECT-0001'): Customer
    {
        return Customer::query()->create([
            'code' => $code,
            'name' => '直客提醒测试客户',
            'birth_date' => '1991-08-02',
            'source_type' => 'direct',
            'direct_channel_id' => DirectCustomerChannel::query()->firstOrFail()->id,
            'owner_id' => $this->user->id,
            'project_intention' => '皮肤管理',
        ]);
    }

    public function test_completed_treatment_creates_two_idempotent_future_reminders(): void
    {
        $this->useDirectCustomer();
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '皮肤管理',
            'amount_krw' => 10000,
            'completed_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $data = new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '皮肤管理',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
        );
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($data);
        $gateway->schedule($data);

        $this->assertDatabaseCount('reminders', 2);
        $this->assertDatabaseHas('reminders', ['customer_id' => $this->customer->id, 'reminder_type' => 'post_treatment', 'status' => 'pending']);
        $this->assertDatabaseCount('reminder_events', 2);
    }

    public function test_each_visit_gets_its_own_follow_up_and_append_order_does_not_duplicate_it(): void
    {
        $this->useDirectCustomer();
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $visitOneOrder = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '首次到院',
            'amount_krw' => 10000,
            'completed_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $firstVisit = new CompletedTreatmentData(
            orderId: $visitOneOrder->id,
            customerId: $this->customer->id,
            projectName: '首次到院',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: 1001,
        );
        $gateway->schedule($firstVisit);
        $gateway->schedule($firstVisit);

        $appendOrder = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '同次追加项目',
            'amount_krw' => 5000,
            'completed_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $gateway->schedule(new CompletedTreatmentData(
            orderId: $appendOrder->id,
            customerId: $this->customer->id,
            projectName: '同次追加项目',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: 1001,
        ));

        $newVisitOrder = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '再次到院',
            'amount_krw' => 8000,
            'completed_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $gateway->schedule(new CompletedTreatmentData(
            orderId: $newVisitOrder->id,
            customerId: $this->customer->id,
            projectName: '再次到院',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: 1002,
        ));

        $this->assertDatabaseCount('reminders', 4);
        $this->assertDatabaseCount('reminder_events', 4);
    }

    public function test_arriving_again_after_a_completed_visit_creates_a_new_visit_record(): void
    {
        $institution = Institution::query()->firstOrFail();
        $previousVisit = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-07-20 10:00:00',
            'arrived_at' => '2026-07-20 10:15:00',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'appointment_id' => $previousVisit->id,
            'agent_id' => $this->agent->id,
            'source_type' => 'agent',
            'project_name' => '上次到院项目',
            'amount_krw' => 10000,
            'occurred_on' => '2026-07-20',
            'completed_on' => '2026-07-20',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);

        $newVisitId = app(CustomerOrderGateway::class)->markAppointmentArrived($this->customer->id);

        $this->assertNotNull($newVisitId);
        $this->assertNotSame((int) $previousVisit->id, $newVisitId);
        $this->assertSame('completed', $previousVisit->fresh()->status);
        $this->assertDatabaseHas('appointments', [
            'id' => $newVisitId,
            'customer_id' => $this->customer->id,
            'status' => 'arrived',
        ]);
        $this->assertNotNull(Appointment::query()->findOrFail($newVisitId)->arrived_at);
    }

    public function test_cancelled_post_treatment_reminders_reactivate_on_order_recompletion(): void
    {
        $this->useDirectCustomer();
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '提醒复活项目',
            'amount_krw' => 10000,
            'completed_on' => '2026-08-05',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $data = new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '提醒复活项目',
            completedOn: CarbonImmutable::parse('2026-08-05'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
        );
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($data);
        $completed = Reminder::query()->where('order_id', $order->id)->where('reminder_type', 'post_treatment')->firstOrFail();
        $completed->update(['status' => 'completed', 'completed_at' => now(), 'completed_by' => $this->user->id]);
        $gateway->cancelForOrder($order->id, $this->admin->id, '订单状态回退');

        $gateway->schedule($data);

        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertSame('completed', $completed->refresh()->status);
        $this->assertSame(1, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('reminder_events', ['event' => 'reactivated']);
    }

    public function test_scheduler_materializes_appointment_and_birthday_without_duplicates(): void
    {
        $institution = Institution::query()->firstOrFail();
        Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-08-04 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
        ]);
        $this->assertSame(2, $this->materializeAsSystem());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertDatabaseHas('reminders', ['title' => '到院前一天联系客户', 'due_at' => '2026-08-03 18:00:00', 'assigned_to' => $this->user->id]);
        $this->assertDatabaseHas('reminders', ['title' => '今日客服联系客户并确认到店', 'due_at' => '2026-08-04 09:00:00', 'assigned_to' => $this->user->id]);
        $this->assertDatabaseHas('reminders', ['notes' => '预计到院时间：2026-08-04 10:00']);
        $this->assertSame(2, Reminder::query()->count());
    }

    public function test_scheduler_creates_one_idempotent_compensation_reminder_after_the_previous_day_cutoff(): void
    {
        $institution = Institution::query()->firstOrFail();
        Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-08-02 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
        ]);
        CarbonImmutable::setTestNow('2026-08-01 20:00:00');

        $this->assertSame(2, $this->materializeAsSystem());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertDatabaseCount('reminders', 2);
        $this->assertDatabaseHas('reminders', [
            'appointment_id' => Appointment::query()->firstOrFail()->id,
            'status' => 'pending',
        ]);
    }

    public function test_appointment_reminders_cover_agent_and_direct_customers(): void
    {
        $institution = Institution::query()->firstOrFail();
        $directCustomer = $this->createDirectCustomer();
        foreach ([$this->customer, $directCustomer] as $customer) {
            Appointment::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $institution->id,
                'scheduled_at' => '2026-08-04 10:00:00',
                'owner_id' => $this->user->id,
                'status' => 'scheduled',
            ]);
        }

        $this->assertSame(4, $this->materializeAsSystem());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(4, Reminder::query()->where('reminder_type', 'appointment')->count());
        $this->assertSame(2, Reminder::query()->where('customer_id', $this->customer->id)->count());
        $this->assertSame(2, Reminder::query()->where('customer_id', $directCustomer->id)->count());
    }

    public function test_post_treatment_reminders_are_limited_to_direct_customers(): void
    {
        $institution = Institution::query()->firstOrFail();
        $directCustomer = $this->createDirectCustomer('REMIND-DIRECT-0002');
        foreach ([[$this->customer, 'agent', $this->agent->id], [$directCustomer, 'direct', null]] as [$customer, $sourceType, $agentId]) {
            Order::query()->create([
                'customer_id' => $customer->id,
                'institution_id' => $institution->id,
                'agent_id' => $agentId,
                'source_type' => $sourceType,
                'project_name' => '皮肤管理',
                'amount_krw' => 10000,
                'completed_on' => '2026-08-01',
                'owner_id' => $this->user->id,
                'status' => 'completed',
            ]);
        }

        $this->assertSame(2, $this->materializeAsSystem());
        $this->assertSame(0, Reminder::query()->where('customer_id', $this->customer->id)->where('reminder_type', 'post_treatment')->count());
        $this->assertSame(2, Reminder::query()->where('customer_id', $directCustomer->id)->where('reminder_type', 'post_treatment')->count());
    }

    public function test_october_consumption_recorded_in_december_creates_no_expired_post_treatment_reminders(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-12-10 10:00:00');
        $order = $this->directCompletedOrder('2026-10-05');

        app(DatabaseTreatmentReminderGateway::class)->schedule($this->treatmentData($order, '2026-10-05'));

        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('reminder_events', 0);
    }

    public function test_post_treatment_reminder_keeps_the_seven_day_schedule_from_the_consumption_date(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');

        app(DatabaseTreatmentReminderGateway::class)->schedule($this->treatmentData($order, '2026-11-05'));

        $this->assertDatabaseHas('reminders', [
            'order_id' => $order->id,
            'reminder_type' => 'post_treatment',
            'priority' => 1,
            'due_at' => '2026-11-12 09:00:00',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('reminders', [
            'order_id' => $order->id,
            'reminder_type' => 'post_treatment',
            'priority' => 2,
            'due_at' => '2026-12-05 09:00:00',
        ]);
    }

    public function test_post_treatment_reminder_keeps_the_thirty_day_schedule_after_the_seven_day_moment_passed(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-25 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');

        app(DatabaseTreatmentReminderGateway::class)->schedule($this->treatmentData($order, '2026-11-05'));

        $this->assertSame(1, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('reminders', [
            'order_id' => $order->id,
            'priority' => 2,
            'due_at' => '2026-12-05 09:00:00',
        ]);
        $this->assertDatabaseMissing('reminders', [
            'order_id' => $order->id,
            'due_at' => '2026-11-12 09:00:00',
        ]);
    }

    public function test_post_treatment_reminder_is_skipped_once_its_due_moment_has_passed_on_the_same_day(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-12 09:30:00');

        $dueEarlierToday = $this->directCompletedOrder('2026-11-05', '当天已过时刻');
        app(DatabaseTreatmentReminderGateway::class)->schedule($this->treatmentData($dueEarlierToday, '2026-11-05'));

        $this->assertDatabaseMissing('reminders', [
            'order_id' => $dueEarlierToday->id,
            'due_at' => '2026-11-12 09:00:00',
        ]);
        $this->assertDatabaseHas('reminders', [
            'order_id' => $dueEarlierToday->id,
            'due_at' => '2026-12-05 09:00:00',
        ]);

        $dueTomorrow = $this->directCompletedOrder('2026-11-06', '次日到期');
        app(DatabaseTreatmentReminderGateway::class)->schedule($this->treatmentData($dueTomorrow, '2026-11-06'));

        $this->assertDatabaseHas('reminders', [
            'order_id' => $dueTomorrow->id,
            'due_at' => '2026-11-13 09:00:00',
        ]);
    }

    public function test_agent_customers_never_receive_post_treatment_reminders(): void
    {
        CarbonImmutable::setTestNow('2026-08-02 08:00:00');
        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => $this->agent->id,
            'source_type' => 'agent',
            'project_name' => '代理商术后项目',
            'amount_krw' => 10000,
            'completed_on' => '2026-08-01',
            'occurred_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);

        app(DatabaseTreatmentReminderGateway::class)->schedule(new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '代理商术后项目',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'agent',
        ));

        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('reminder_events', 0);
    }

    public function test_repeated_completion_of_the_same_visit_keeps_idempotent_post_treatment_reminders(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-08-02 08:00:00');
        $order = $this->directCompletedOrder('2026-08-01');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $data = new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '皮肤管理',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: 9001,
        );

        $gateway->schedule($data);
        $gateway->schedule($data);
        $gateway->schedule($data);

        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->distinct()->count('dedupe_key'));
        $this->assertDatabaseCount('reminder_events', 2);
    }

    public function test_post_treatment_reminders_follow_the_consumption_date_instead_of_the_appointment_date(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        Auth::login($this->admin);
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 1000,
            effectiveFrom: CarbonImmutable::parse('2026-01-01'),
            effectiveUntil: null,
            reason: '术后提醒按消费日期计算的用例前置费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-11-20 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
        ]);

        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: $this->customer->id,
            institutionId: $institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('皮肤管理', 10000)],
            occurredOn: CarbonImmutable::parse('2026-11-05'),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $this->user->id,
            source: 'reminder_consumption_date',
            appointmentId: $appointment->id,
        ));

        $this->assertSame('2026-11-05', Order::query()->findOrFail($orderId)->occurred_on->toDateString());
        $this->assertDatabaseHas('reminders', ['order_id' => $orderId, 'due_at' => '2026-11-12 09:00:00']);
        $this->assertDatabaseHas('reminders', ['order_id' => $orderId, 'due_at' => '2026-12-05 09:00:00']);
        $this->assertDatabaseMissing('reminders', ['order_id' => $orderId, 'due_at' => '2026-11-27 09:00:00']);
    }

    public function test_correcting_the_consumption_date_reschedules_or_closes_post_treatment_reminders(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 10:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $visitData = fn (string $completedOn): CompletedTreatmentData => new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '皮肤管理',
            completedOn: CarbonImmutable::parse($completedOn),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: 9001,
        );

        $gateway->schedule($visitData('2026-11-05'));
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-11-12 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-12-05 09:00:00', 'status' => 'pending']);

        $gateway->schedule($visitData('2026-11-01'));
        $this->assertDatabaseMissing('reminders', ['order_id' => $order->id, 'due_at' => '2026-11-08 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-12-01 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-11-12 09:00:00', 'status' => 'cancelled']);
        $this->assertDatabaseHas('reminder_events', ['event' => 'rescheduled']);
    }

    public function test_correcting_the_consumption_date_without_an_appointment_reschedules_the_same_reminder_rows(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);

        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->count());
        $this->assertDatabaseCount('reminder_events', 2);

        // Orders without an appointment use a stable per-order dedupe key, so a
        // corrected consumption date reschedules the existing rows in place.
        $gateway->schedule($this->treatmentData($order, '2026-11-01'));
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('status', 'cancelled')->count());
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-11-08 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $order->id, 'due_at' => '2026-12-01 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseMissing('reminders', ['order_id' => $order->id, 'due_at' => '2026-12-05 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseCount('reminder_events', 4);

        $gateway->schedule($this->treatmentData($order, '2026-11-01'));
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('reminder_events', 4);
    }

    public function test_manual_cancelled_post_treatment_reminder_is_not_reactivated_by_scheduler(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $reminder = Reminder::query()->where('order_id', $order->id)->where('priority', 1)->firstOrFail();

        app(ReminderWorkspace::class)->cancel($reminder->id, '人工关闭', $this->user);
        $this->assertDatabaseHas('reminders', ['id' => $reminder->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('reminder_events', ['reminder_id' => $reminder->id, 'event' => 'cancelled']);
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame('cancelled', $reminder->refresh()->status);
        $this->assertDatabaseMissing('reminder_events', ['reminder_id' => $reminder->id, 'event' => 'reactivated']);
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('reminder_events', 3);

        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(3, DB::table('reminder_events')->count());
    }

    public function test_cancelled_reminder_without_rollback_source_is_never_reactivated(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $reminder = Reminder::query()->where('order_id', $order->id)->where('priority', 1)->firstOrFail();
        $reminder->update(['status' => 'cancelled', 'notification_status' => 'cancelled']);
        DB::table('reminder_events')->insert([
            'reminder_id' => $reminder->id,
            'event' => 'cancelled',
            'actor_id' => null,
            'properties' => json_encode(['reason' => 'legacy close without source'], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame('cancelled', $reminder->refresh()->status);
        $this->assertDatabaseMissing('reminder_events', ['reminder_id' => $reminder->id, 'event' => 'reactivated']);
    }

    public function test_sent_reminders_keep_sent_fact_when_rolled_back_and_restored_without_duplicate_dispatch(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        Reminder::query()->where('order_id', $order->id)->update(['notification_status' => 'sent', 'notified_at' => now()]);

        $gateway->cancelForOrder($order->id, $this->admin->id, '订单状态回退');
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'cancelled')->where('notification_status', 'sent')->count());
        $cancelledEvents = DB::table('reminder_events')->where('event', 'cancelled')->orderBy('id')->get();
        $this->assertCount(2, $cancelledEvents);
        foreach ($cancelledEvents as $event) {
            $properties = json_decode((string) $event->properties, true);
            $this->assertSame('order_status_rollback', $properties['source'] ?? null);
            $this->assertSame('pending', $properties['before_status'] ?? null);
            $this->assertSame('sent', $properties['notification_status_before'] ?? null);
        }

        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('status', 'pending')->where('notification_status', 'sent')->count());
        $this->assertDatabaseCount('reminder_events', 6);

        Queue::fake();
        $dispatched = app(ReminderNotificationDispatcher::class)->dispatchDue(CarbonImmutable::parse('2026-12-10 09:30:00'));
        $this->assertSame(0, $dispatched);
        Queue::assertNothingPushed();
    }

    public function test_same_visit_orders_share_one_reminder_set_and_rehang_after_rollback_and_restore(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-11-05 10:00:00',
            'arrived_at' => '2026-11-05 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $base = [
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'appointment_id' => $appointment->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'occurred_on' => '2026-11-05',
            'completed_on' => '2026-11-05',
            'owner_id' => $this->user->id,
            'status' => 'completed',
            'record_status' => 'active',
        ];
        $first = Order::query()->create([...$base, 'project_name' => '首次项目', 'amount_krw' => 10000]);
        $second = Order::query()->create([...$base, 'project_name' => '同次追加项目', 'amount_krw' => 5000]);
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $schedule = function (Order $order) use ($gateway, $appointment): void {
            $gateway->schedule(new CompletedTreatmentData(
                orderId: $order->id,
                customerId: $this->customer->id,
                projectName: (string) $order->project_name,
                completedOn: CarbonImmutable::parse('2026-11-05'),
                ownerId: $this->user->id,
                actorId: $this->user->id,
                sourceType: 'direct',
                visitId: $appointment->id,
            ));
        };

        $schedule($first);
        $this->assertSame(2, Reminder::query()->where('order_id', $first->id)->where('status', 'pending')->count());
        $this->assertDatabaseCount('reminder_events', 2);

        // Order side schedules the remaining order before it updates the rolled-back
        // row, so the row is still transiently completed when rehang runs. The
        // explicit remaining order must win over the reader's earliest valid order.
        $schedule($second);
        $this->assertSame(2, Reminder::query()->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $second->id)->where('status', 'pending')->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $first->id)->count());
        $this->assertDatabaseCount('reminder_events', 2);
        $first->update(['status' => 'pending', 'occurred_on' => null, 'completed_on' => null, 'completed_at' => null]);

        // Last valid order rolled back (1 -> 0) closes unfinished reminders.
        $second->update(['status' => 'pending', 'occurred_on' => null, 'completed_on' => null, 'completed_at' => null]);
        $gateway->cancelForOrder($second->id, $this->admin->id, '最后有效单回退');
        $this->assertSame(2, Reminder::query()->where('status', 'cancelled')->count());
        $this->assertDatabaseCount('reminder_events', 4);

        // Restoring the first order (0 -> 1) resurrects the rollback-cancelled set once.
        $first->update(['status' => 'completed', 'occurred_on' => '2026-11-05', 'completed_on' => '2026-11-05', 'completed_at' => now()]);
        $schedule($first);
        $this->assertSame(2, Reminder::query()->where('status', 'pending')->where('order_id', $first->id)->count());
        $this->assertSame(2, Reminder::query()->count());
        $this->assertDatabaseCount('reminder_events', 6);
        $this->assertDatabaseHas('reminder_events', ['event' => 'reactivated']);
    }

    public function test_conflicting_consumption_dates_for_the_same_visit_skip_reminder_management_without_churn(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-11-05 10:00:00',
            'arrived_at' => '2026-11-05 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        $base = [
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'appointment_id' => $appointment->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'completed_on' => '2026-11-05',
            'owner_id' => $this->user->id,
            'status' => 'completed',
            'record_status' => 'active',
        ];
        $first = Order::query()->create([...$base, 'project_name' => '冲突项目一', 'amount_krw' => 10000, 'occurred_on' => '2026-11-05']);
        Order::query()->create([...$base, 'project_name' => '冲突项目二', 'amount_krw' => 5000, 'occurred_on' => '2026-11-01']);
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule(new CompletedTreatmentData(
            orderId: $first->id,
            customerId: $this->customer->id,
            projectName: '冲突项目一',
            completedOn: CarbonImmutable::parse('2026-11-05'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
            visitId: $appointment->id,
        ));
        $this->assertSame(0, Reminder::query()->where('reminder_type', 'post_treatment')->count());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(0, Reminder::query()->where('reminder_type', 'post_treatment')->count());
        $this->assertDatabaseCount('reminder_events', 0);
    }

    public function test_orders_without_appointment_on_the_same_day_keep_separate_reminder_sets(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $first = $this->directCompletedOrder('2026-11-05', '上午项目');
        $second = $this->directCompletedOrder('2026-11-05', '下午项目');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($first, '2026-11-05'));
        $gateway->schedule($this->treatmentData($second, '2026-11-05'));

        $this->assertSame(4, Reminder::query()->where('reminder_type', 'post_treatment')->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $first->id)->count());
        $this->assertSame(2, Reminder::query()->where('order_id', $second->id)->count());
        $this->assertDatabaseCount('reminder_events', 4);

        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(4, Reminder::query()->where('reminder_type', 'post_treatment')->count());
        $this->assertDatabaseCount('reminder_events', 4);
    }

    public function test_legacy_date_key_rows_are_adopted_without_duplicating_completed_history(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $legacyDate = CarbonImmutable::parse('2026-11-05')->toIso8601String();
        $pending = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'order_id' => $order->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'post_treatment',
            'title' => '旧七天后回访',
            'priority' => 1,
            'due_at' => '2026-11-12 09:00:00',
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', "customer:{$this->customer->id}:treatment:{$legacyDate}:postop_7d"),
        ]);
        $closedOld = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'order_id' => $order->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'post_treatment',
            'title' => '旧日期已关闭回访',
            'priority' => 1,
            'due_at' => '2026-11-01 09:00:00',
            'status' => 'cancelled',
            'notification_status' => 'cancelled',
            'dedupe_key' => hash('sha256', 'legacy-closed-old-7d'),
        ]);
        $completed = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'order_id' => $order->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'post_treatment',
            'title' => '旧三十天已完成回访',
            'priority' => 2,
            'due_at' => '2026-12-05 09:00:00',
            'status' => 'completed',
            'notification_status' => 'sent',
            'completed_at' => now(),
            'completed_by' => $this->user->id,
            'dedupe_key' => hash('sha256', "customer:{$this->customer->id}:treatment:{$legacyDate}:postop_30d"),
        ]);
        $gateway = app(DatabaseTreatmentReminderGateway::class);

        $gateway->schedule($this->treatmentData($order, '2026-11-05'));

        $this->assertSame(3, Reminder::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('reminder_events', 0);
        $this->assertSame(hash('sha256', "customer:{$this->customer->id}:treatment:order:{$order->id}:postop_7d"), $pending->refresh()->dedupe_key);
        $this->assertSame('pending', $pending->status);
        $this->assertSame('cancelled', $closedOld->refresh()->status);
        $this->assertSame(hash('sha256', "customer:{$this->customer->id}:treatment:order:{$order->id}:postop_30d"), $completed->refresh()->dedupe_key);
        $this->assertSame('completed', $completed->status);

        // The pending row moves with a corrected consumption date; completed history is untouched.
        $gateway->schedule($this->treatmentData($order, '2026-11-01'));
        $this->assertDatabaseHas('reminders', ['id' => $pending->id, 'due_at' => '2026-11-08 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['id' => $completed->id, 'due_at' => '2026-12-05 09:00:00', 'status' => 'completed']);
        $this->assertDatabaseCount('reminder_events', 1);
    }

    public function test_ambiguous_legacy_reminder_candidates_are_skipped_without_changes(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        foreach ([1, 2] as $index) {
            Reminder::query()->create([
                'customer_id' => $this->customer->id,
                'order_id' => $order->id,
                'assigned_to' => $this->user->id,
                'created_by' => $this->user->id,
                'source_type' => 'system',
                'reminder_type' => 'post_treatment',
                'title' => '旧重复回访 '.$index,
                'priority' => 1,
                'due_at' => '2026-11-12 09:00:00',
                'status' => 'pending',
                'notification_status' => 'pending',
                'dedupe_key' => hash('sha256', 'legacy-duplicate-7d-'.$index),
            ]);
        }
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $this->assertSame(2, Reminder::query()->where('order_id', $order->id)->where('priority', 1)->count());
        $this->assertSame(0, Reminder::query()->where('order_id', $order->id)->where('priority', 2)->count());
        $this->assertDatabaseCount('reminder_events', 0);
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertDatabaseCount('reminder_events', 0);
    }

    public function test_snoozed_and_transferred_reminders_keep_state_and_new_owner_across_reschedule(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 08:00:00');
        $order = $this->directCompletedOrder('2026-11-05');
        $gateway = app(DatabaseTreatmentReminderGateway::class);
        $gateway->schedule($this->treatmentData($order, '2026-11-05'));
        $sevenDay = Reminder::query()->where('order_id', $order->id)->where('priority', 1)->firstOrFail();
        $thirtyDay = Reminder::query()->where('order_id', $order->id)->where('priority', 2)->firstOrFail();

        app(ReminderWorkspace::class)->snooze($sevenDay->id, CarbonImmutable::parse('2026-11-15 10:00:00'), '客户改期', $this->user);
        $thirtyDay->update(['notification_status' => 'sent', 'notified_at' => now()]);
        $this->assertSame(2, $gateway->transferForCustomer($this->customer->id, $this->other->id, $this->user->id));

        $sevenDay->refresh();
        $thirtyDay->refresh();
        $this->assertSame('snoozed', $sevenDay->status);
        $this->assertSame($this->other->id, (int) $sevenDay->assigned_to);
        $this->assertSame('2026-11-15 10:00', $sevenDay->due_at->format('Y-m-d H:i'));
        $this->assertSame('transferred', $thirtyDay->status);
        $this->assertSame($this->other->id, (int) $thirtyDay->assigned_to);
        $this->assertSame('sent', $thirtyDay->notification_status);
        $this->assertDatabaseHas('reminder_events', ['reminder_id' => $sevenDay->id, 'event' => 'owner_transferred']);

        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame('snoozed', $sevenDay->refresh()->status);
        $this->assertSame('transferred', $thirtyDay->refresh()->status);
        $this->assertSame('sent', $thirtyDay->notification_status);

        $gateway->schedule($this->treatmentData($order, '2026-11-01'));
        $sevenDay->refresh();
        $thirtyDay->refresh();
        $this->assertSame('snoozed', $sevenDay->status);
        $this->assertSame('2026-11-15 10:00', $sevenDay->due_at->format('Y-m-d H:i'));
        $this->assertSame('transferred', $thirtyDay->status);
        $this->assertSame($this->other->id, (int) $thirtyDay->assigned_to);
        $this->assertSame('sent', $thirtyDay->notification_status);
        $this->assertSame('2026-12-01 09:00', $thirtyDay->due_at->format('Y-m-d H:i'));
        $this->assertDatabaseHas('reminder_events', ['reminder_id' => $thirtyDay->id, 'event' => 'rescheduled']);
    }

    public function test_reminder_center_and_history_show_real_statuses(): void
    {
        CarbonImmutable::setTestNow('2026-11-08 10:00:00');
        $create = fn (string $title, string $status, string $dueAt, string $key): Reminder => Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => $title,
            'due_at' => $dueAt,
            'status' => $status,
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', $key),
        ]);
        $create('逾期待处理提醒', 'pending', '2026-11-08 09:00:00', 'status-overdue');
        $create('未来待处理提醒', 'pending', '2026-11-08 12:00:00', 'status-pending');
        $create('延后提醒', 'snoozed', '2026-11-10 10:00:00', 'status-snoozed');
        $create('转交提醒', 'transferred', '2026-11-09 10:00:00', 'status-transferred');
        $create('已关闭历史提醒', 'cancelled', '2026-11-07 09:00:00', 'status-cancelled');

        Livewire::actingAs($this->user)->test(ReminderCenter::class)
            ->assertSee('逾期待处理提醒')
            ->assertSee('延后提醒')
            ->assertSee('转交提醒')
            ->assertSee(__('reminders.statuses.snoozed'))
            ->assertSee(__('reminders.statuses.transferred'))
            ->assertSee(__('reminders.statuses.overdue'))
            ->assertDontSee('已关闭历史提醒');

        $this->actingAs($this->user)->get(route('reminders.history'))
            ->assertOk()
            ->assertSee('已关闭历史提醒')
            ->assertSeeInOrder(['已关闭历史提醒', __('reminders.statuses.cancelled')])
            ->assertDontSee('reminders.statuses.');

        $this->user->update(['preferred_locale' => 'ko_KR']);
        $this->actingAs($this->user)->get(route('reminders.index'))
            ->assertOk()
            ->assertSee('연기됨')
            ->assertSee('전달됨');
    }

    public function test_voided_completed_orders_are_not_reminder_sources(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-08-01 08:00:00');
        $order = $this->directCompletedOrder('2026-08-01');
        $order->update(['record_status' => 'voided']);

        $this->assertSame([], app(ReminderSourceReader::class)->completedOrders());
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(0, Reminder::query()->where('reminder_type', 'post_treatment')->count());
        $this->assertDatabaseCount('reminder_events', 0);
    }

    public function test_source_reader_reports_legacy_fallback_and_date_mismatch(): void
    {
        $this->useDirectCustomer();
        $legacy = $this->directCompletedOrder('2026-08-01', '历史兜底项目');
        $legacy->update(['occurred_on' => null]);
        $mismatch = $this->directCompletedOrder('2026-08-01', '日期不一致项目');
        $mismatch->update(['occurred_on' => '2026-08-02', 'completed_on' => '2026-08-01']);

        $sources = app(ReminderSourceReader::class)->completedOrders();
        $this->assertCount(2, $sources);
        $this->assertTrue($sources[0]->legacyDateFallback);
        $this->assertFalse($sources[0]->dateMismatch);
        $this->assertSame('2026-08-01', $sources[0]->completedOn->toDateString());
        $this->assertFalse($sources[1]->legacyDateFallback);
        $this->assertTrue($sources[1]->dateMismatch);
        $this->assertSame('2026-08-02', $sources[1]->completedOn->toDateString());
    }

    public function test_post_procedure_rule_uses_latest_order_when_customer_has_multiple_orders(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-08-01 08:00:00');
        $this->directCompletedOrder('2026-08-01', '较早消费项目');
        $this->directCompletedOrder('2026-08-05', '较新消费项目');
        app(ReminderRuleManager::class)->saveRule(
            id: null,
            name: '最新术后规则',
            triggerType: 'date_offset',
            triggerConfig: ['field' => 'completed_on', 'offset_days' => 0, 'time' => '09:00'],
            scopeType: 'all_customers',
            scopeConfig: [],
            title: '最新术后规则回访',
            suggestion: null,
            priority: 2,
            actorId: $this->admin->id,
        );

        $this->materializeAsSystem();

        $this->assertDatabaseHas('reminders', ['title' => '最新术后规则回访', 'due_at' => '2026-08-05 09:00:00']);
        $this->assertDatabaseMissing('reminders', ['title' => '最新术后规则回访', 'due_at' => '2026-08-01 09:00:00']);
    }

    public function test_order_business_date_correction_moves_post_treatment_followups_off_the_registration_date(): void
    {
        $this->useDirectCustomer();
        CarbonImmutable::setTestNow('2026-11-08 10:00:00');
        Auth::login($this->admin);
        app(DirectCommissionConfigurationGateway::class)->saveRate(
            rateBps: 1000,
            effectiveFrom: CarbonImmutable::parse('2026-01-01'),
            effectiveUntil: null,
            reason: '业务日期更正后重排术后提醒的用例前置费率',
            actorId: $this->admin->id,
            ipAddress: null,
        );
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-11-20 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
        ]);
        $orderId = app(CompletedOrderRegistrar::class)->register(new CompletedOrderRegistrationData(
            customerId: $this->customer->id,
            institutionId: $institution->id,
            agentId: null,
            items: [new CompletedOrderItemData('皮肤管理', 10000)],
            occurredOn: CarbonImmutable::parse('2026-11-05'),
            actorId: $this->admin->id,
            ipAddress: null,
            ownerId: $this->user->id,
            source: 'followup_reschedule_test',
            appointmentId: $appointment->id,
        ));
        $this->assertDatabaseHas('reminders', ['order_id' => $orderId, 'due_at' => '2026-11-12 09:00:00', 'status' => 'pending']);

        $order = Order::query()->findOrFail($orderId);
        app(OrderLifecycleGateway::class)->updatePending(new OrderUpdateData(
            orderId: $orderId,
            institutionId: $institution->id,
            agentId: null,
            projectName: (string) $order->project_name,
            amountKrw: 10000,
            translatorName: null,
            notes: null,
            treatmentProjectId: null,
            translatorLanguageId: null,
            translatorLanguageName: null,
            occurredOn: CarbonImmutable::parse('2026-11-01'),
            items: [[
                'project_name' => (string) $order->project_name,
                'quantity' => '1',
                'unit_price_krw' => 10000,
                'amount_krw' => 10000,
            ]],
            reason: '更正消费日期',
            expectedUpdatedAt: $order->updated_at?->format('Y-m-d H:i:s.u'),
        ), $this->admin->id, null);

        $this->assertDatabaseMissing('reminders', ['order_id' => $orderId, 'due_at' => '2026-11-12 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseMissing('reminders', ['order_id' => $orderId, 'due_at' => '2026-12-05 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $orderId, 'due_at' => '2026-12-01 09:00:00', 'status' => 'pending']);
        $this->assertDatabaseHas('reminders', ['order_id' => $orderId, 'due_at' => '2026-11-12 09:00:00', 'status' => 'cancelled']);
    }

    private function directCompletedOrder(string $completedOn, string $projectName = '皮肤管理'): Order
    {
        return Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => $projectName,
            'amount_krw' => 10000,
            'completed_on' => $completedOn,
            'occurred_on' => $completedOn,
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
    }

    private function treatmentData(Order $order, string $completedOn): CompletedTreatmentData
    {
        return new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: (string) $order->project_name,
            completedOn: CarbonImmutable::parse($completedOn),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
        );
    }

    public function test_automatic_reminder_rules_apply_to_direct_customers_but_never_agent_customers(): void
    {
        $directCustomer = $this->createDirectCustomer('REMIND-DIRECT-RULES');
        $rules = app(ReminderRuleManager::class);
        foreach ([
            ['fixed_cycle', ['interval_days' => 1, 'time' => '09:00']],
            ['date_offset', ['field' => 'created_at', 'offset_days' => 0, 'time' => '09:00']],
            ['date_offset', ['field' => 'birth_date', 'offset_days' => 0, 'time' => '09:00']],
            ['status_change', ['offset_days' => 0, 'time' => '09:00']],
        ] as $index => [$triggerType, $triggerConfig]) {
            $rules->saveRule(
                id: null,
                name: '自动规则 '.$index,
                triggerType: $triggerType,
                triggerConfig: $triggerConfig,
                scopeType: 'all_customers',
                scopeConfig: [],
                title: '自动规则提醒 '.$index,
                suggestion: null,
                priority: 2,
                actorId: $this->admin->id,
            );
        }

        $this->materializeAsSystem();

        $this->assertSame(0, Reminder::query()->where('customer_id', $this->customer->id)->where('source_type', 'rule')->count());
        $this->assertGreaterThan(0, Reminder::query()->where('customer_id', $directCustomer->id)->where('source_type', 'rule')->count());
    }

    public function test_arrived_and_completed_appointments_can_be_corrected_without_recreating_arrival_reminders(): void
    {
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-08-04 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'arrived',
        ]);

        app(CustomerAppointmentScheduleWorkspace::class)->reschedule(
            customerId: $this->customer->id,
            appointmentId: $appointment->id,
            scheduledAt: CarbonImmutable::parse('2026-08-05 11:00:00'),
            actorId: $this->user->id,
            ipAddress: null,
        );

        $this->assertSame('2026-08-05 11:00', $appointment->refresh()->scheduled_at->format('Y-m-d H:i'));
        $this->assertDatabaseCount('reminders', 0);

        $appointment->update(['status' => 'completed']);
        app(CustomerAppointmentScheduleWorkspace::class)->reschedule(
            customerId: $this->customer->id,
            appointmentId: $appointment->id,
            scheduledAt: CarbonImmutable::parse('2026-08-06 12:00:00'),
            actorId: $this->user->id,
            ipAddress: null,
        );

        $this->assertSame('2026-08-06 12:00', $appointment->refresh()->scheduled_at->format('Y-m-d H:i'));
        $this->assertDatabaseCount('reminders', 0);
    }

    public function test_rescheduling_an_appointment_replaces_unsent_reminder_and_preserves_sent_history(): void
    {
        $institution = Institution::query()->firstOrFail();
        $appointment = Appointment::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institution->id,
            'scheduled_at' => '2026-08-04 10:00:00',
            'owner_id' => $this->user->id,
            'status' => 'scheduled',
        ]);
        $this->materializeAsSystem();
        $old = Reminder::query()->where('appointment_id', $appointment->id)->firstOrFail();

        app(CustomerAppointmentScheduleWorkspace::class)->reschedule(
            customerId: $this->customer->id,
            appointmentId: $appointment->id,
            scheduledAt: CarbonImmutable::parse('2026-08-05 11:00:00'),
            actorId: $this->user->id,
            ipAddress: null,
        );
        $replacement = Reminder::query()->where('appointment_id', $appointment->id)->where('status', 'pending')->firstOrFail();
        $this->assertSame('cancelled', $old->refresh()->status);
        $this->assertSame('2026-08-04 18:00', $replacement->due_at->format('Y-m-d H:i'));

        $replacement->update(['notification_status' => 'sent']);
        app(CustomerAppointmentScheduleWorkspace::class)->reschedule(
            customerId: $this->customer->id,
            appointmentId: $appointment->id,
            scheduledAt: CarbonImmutable::parse('2026-08-06 11:00:00'),
            actorId: $this->user->id,
            ipAddress: null,
        );

        $this->assertSame('sent', $replacement->refresh()->notification_status);
        $this->assertDatabaseHas('reminders', [
            'appointment_id' => $appointment->id,
            'due_at' => '2026-08-05 18:00:00',
            'status' => 'pending',
        ]);
    }

    public function test_appointment_reminder_normalization_migration_cancels_legacy_pending_instances(): void
    {
        $reminder = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'appointment',
            'title' => '旧到院提醒',
            'due_at' => '2026-08-02 09:00:00',
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'legacy-appointment-reminder'),
        ]);

        $migration = require database_path('migrations/2026_09_01_000100_normalize_appointment_reminders.php');
        $migration->up();

        $this->assertDatabaseHas('reminders', [
            'id' => $reminder->id,
            'status' => 'cancelled',
            'notification_status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('reminder_events', [
            'reminder_id' => $reminder->id,
            'event' => 'cancelled',
        ]);

        $sent = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'appointment',
            'title' => '旧已发送到院提醒',
            'due_at' => '2026-08-02 10:00:00',
            'status' => 'pending',
            'notification_status' => 'sent',
            'dedupe_key' => hash('sha256', 'legacy-sent-appointment-reminder'),
        ]);
        $migration->up();

        $this->assertDatabaseHas('reminders', [
            'id' => $sent->id,
            'status' => 'cancelled',
            'notification_status' => 'sent',
        ]);
    }

    public function test_holiday_date_rules_materialize_for_each_date_and_remain_idempotent_across_days(): void
    {
        $this->useDirectCustomer();
        $manager = app(ReminderRuleManager::class);
        $manager->saveRule(
            null,
            '节日第一天',
            'holiday_date',
            ['date' => '2026-08-02', 'time' => '09:00'],
            'all_customers',
            [],
            '节日联系客户',
            '联系客户表达节日关怀',
            2,
            $this->admin->id,
        );
        $firstRule = ReminderRule::query()->where('name', '节日第一天')->firstOrFail();
        $manager->saveRule(
            null,
            '节日第二天',
            'holiday_date',
            ['date' => '2026-08-03', 'time' => '10:00'],
            'owner',
            ['value' => (string) $this->user->id],
            '节日第二次联系客户',
            '继续跟进客户',
            2,
            $this->admin->id,
        );

        $this->assertSame(2, $this->materializeAsSystem());
        $this->assertSame(2, Reminder::query()->where('reminder_type', 'holiday_date')->count());
        $this->assertDatabaseHas('reminders', [
            'reminder_type' => 'holiday_date',
            'assigned_to' => $this->user->id,
            'due_at' => '2026-08-02 09:00:00',
            'dedupe_key' => hash('sha256', 'holiday-rule:'.$firstRule->id.':'.$this->customer->id.':2026-08-02'),
        ]);
        $this->assertDatabaseHas('reminders', ['due_at' => '2026-08-03 10:00:00', 'assigned_to' => $this->user->id]);

        CarbonImmutable::setTestNow('2026-08-02 09:30:00');
        $this->assertSame(0, $this->materializeAsSystem());
        CarbonImmutable::setTestNow('2026-08-03 11:00:00');
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertSame(2, Reminder::query()->where('reminder_type', 'holiday_date')->count());
    }

    public function test_disabled_holiday_rule_does_not_materialize_and_invalid_date_is_rejected(): void
    {
        $manager = app(ReminderRuleManager::class);
        $manager->saveRule(
            null,
            '停用节日规则',
            'holiday_date',
            ['date' => '2026-08-05', 'time' => '09:00'],
            'all_customers',
            [],
            '不应生成',
            null,
            3,
            $this->admin->id,
        );
        $rule = ReminderRule::query()->where('name', '停用节日规则')->firstOrFail();
        $manager->toggleRule($rule->id, $this->admin->id);

        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertDatabaseMissing('reminders', ['rule_id' => $rule->id]);

        $this->expectException(\DomainException::class);
        $manager->saveRule(
            null,
            '无效节日规则',
            'holiday_date',
            ['date' => '2026-02-30', 'time' => '09:00'],
            'all_customers',
            [],
            '无效日期',
            null,
            3,
            $this->admin->id,
        );
    }

    public function test_editing_holiday_date_reschedules_pending_reminders_without_touching_history(): void
    {
        $this->useDirectCustomer();
        $manager = app(ReminderRuleManager::class);
        $manager->saveRule(
            null,
            '可调整节日规则',
            'holiday_date',
            ['date' => '2026-08-05', 'time' => '09:00'],
            'all_customers',
            [],
            '节日联系客户',
            null,
            3,
            $this->admin->id,
        );
        $rule = ReminderRule::query()->where('name', '可调整节日规则')->firstOrFail();
        $this->assertSame(1, $this->materializeAsSystem());
        $reminder = Reminder::query()->where('rule_id', $rule->id)->firstOrFail();
        $historical = $reminder->replicate();
        $historical->fill([
            'dedupe_key' => hash('sha256', 'holiday-rule:'.$rule->id.':'.$this->customer->id.':2026-08-04'),
            'due_at' => '2026-08-04 09:00:00',
            'status' => 'completed',
            'completed_at' => now(),
            'completed_by' => $this->user->id,
        ])->save();

        $manager->saveRule(
            $rule->id,
            '可调整节日规则',
            'holiday_date',
            ['date' => '2026-08-06', 'time' => '10:00'],
            'all_customers',
            [],
            '节日联系客户',
            null,
            3,
            $this->admin->id,
        );
        $this->assertSame('pending', $reminder->refresh()->status);
        $this->assertSame('2026-08-06 10:00', $reminder->due_at->format('Y-m-d H:i'));
        $this->assertSame('completed', $historical->refresh()->status);
        $this->assertSame('2026-08-04 09:00', $historical->due_at->format('Y-m-d H:i'));
        $this->assertSame(0, $this->materializeAsSystem());
        $this->assertDatabaseHas('reminder_events', ['reminder_id' => $reminder->id, 'event' => 'rescheduled']);
    }

    public function test_custom_reminder_visibility_lifecycle_and_recurrence(): void
    {
        $workspace = app(ReminderWorkspace::class);
        $id = $workspace->createCustom(
            customerId: $this->customer->id,
            assignedTo: $this->user->id,
            title: '自定义回访',
            dueAt: CarbonImmutable::now()->addHour(),
            notes: null,
            suggestion: null,
            recurrence: ['unit' => 'week', 'interval' => 1],
            templateId: null,
            actorId: $this->user->id,
        );
        $this->assertSame(1, $workspace->paginate($this->user, false)->total());
        $this->assertSame(0, $workspace->paginate($this->other, false)->total());
        $this->assertSame(1, $workspace->paginate($this->admin, false)->total());

        $workspace->snooze($id, CarbonImmutable::now()->addDay(), '客户改期', $this->user);
        $workspace->transfer($id, $this->other->id, $this->user);
        $workspace->complete($id, $this->other, '已电话回访');
        $this->assertDatabaseHas('reminders', ['id' => $id, 'status' => 'completed', 'completed_by' => $this->other->id]);
        $this->assertDatabaseHas('reminders', ['source_type' => 'custom', 'status' => 'pending']);
        $this->assertDatabaseHas('reminder_events', ['reminder_id' => $id, 'event' => 'transferred']);
    }

    public function test_dingtalk_notification_uses_queue_and_records_delivery(): void
    {
        config([
            'dingtalk.enabled' => true,
            'dingtalk.webhook_url' => 'https://oapi.dingtalk.com/robot/send?access_token=test',
            'dingtalk.secret' => 'secret',
        ]);
        $this->user->update([
            'preferred_locale' => 'ko_KR',
            'dingtalk_mention_type' => 'user_id',
            'dingtalk_mention_value' => ' dt-owner-1 ',
        ]);
        NotificationRecipientConfig::query()->create([
            'event_type' => 'reminder',
            'user_id' => $this->user->id,
            'channel' => 'internal',
            'enabled' => true,
        ]);

        Http::fake(['oapi.dingtalk.com/*' => Http::response(['errcode' => 0, 'errmsg' => 'ok'])]);
        $reminder = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '到期提醒',
            'due_at' => now()->subMinute(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'dingtalk-test'),
        ]);
        Queue::fake();
        $this->assertSame(1, app(ReminderNotificationDispatcher::class)->dispatchDue());
        Queue::assertPushed(
            SendReminderNotification::class,
            fn (SendReminderNotification $job): bool => $job->locale === 'ko_KR',
        );
        (new SendReminderNotification($reminder->id, 'ko_KR'))->handle(app(ReminderNotifier::class));

        $this->assertDatabaseHas('reminders', ['id' => $reminder->id, 'notification_status' => 'sent']);
        $this->assertDatabaseHas('internal_notifications', [
            'user_id' => $this->user->id,
            'event_type' => 'reminder',
            'event_key' => 'reminder:'.$reminder->id,
        ]);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'timestamp=') && str_contains($request->url(), 'sign='));
        Http::assertSent(fn ($request): bool => str_contains((string) $request->data()['markdown']['text'], trans('permissions.notification_external', [], 'ko_KR'))
            && ! str_contains((string) $request->data()['markdown']['text'], $this->customer->name)
            && str_contains((string) $request->data()['markdown']['text'], '@dt-owner-1')
            && $request->data()['at'] === ['atUserIds' => ['dt-owner-1'], 'isAtAll' => false]);
    }

    public function test_reminder_pages_follow_two_level_permissions_and_navigation(): void
    {
        $this->actingAs($this->user)->get(route('reminders.index'))->assertOk()->assertSee('主动提醒');
        $this->actingAs($this->user)->get(route('reminders.history'))
            ->assertOk()->assertSee('返回主动提醒')->assertSee('href="'.route('reminders.index').'"', false);
        $this->actingAs($this->user)->get(route('reminder-configuration.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reminder-configuration.index'))
            ->assertOk()->assertSee('返回配置中心')->assertSee('href="'.route('configuration.index').'"', false)
            ->assertSee('指定节假日');
        Livewire::actingAs($this->admin)->test(ReminderConfiguration::class)
            ->set('triggerType', 'holiday_date')
            ->assertSee('节假日期');
    }

    public function test_reminder_center_keeps_action_forms_collapsed_and_only_opens_one_at_a_time(): void
    {
        $first = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '第一个提醒',
            'suggestion' => '先联系客户',
            'due_at' => now()->addHour(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'compact-ui-first'),
        ]);
        $second = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '第二个提醒',
            'suggestion' => '再联系客户',
            'due_at' => now()->addHours(2),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'compact-ui-second'),
        ]);

        $component = Livewire::actingAs($this->user)->test(ReminderCenter::class);

        $component->assertSet('activeReminderId', null)
            ->assertSet('actionMode', '')
            ->assertSee('href="'.route('customers.show', ['customer' => $this->customer->id, 'reminder' => $first->id]).'"', false)
            ->assertSee('href="'.route('customers.show', ['customer' => $this->customer->id, 'reminder' => $second->id]).'"', false)
            ->assertDontSee(__('reminders.center.complete_notes'))
            ->assertDontSee(__('reminders.center.snooze_until'))
            ->assertDontSee(__('reminders.center.snooze_reason'))
            ->assertDontSee(__('reminders.center.transfer_to'));

        $component->call('openAction', $first->id, 'complete')
            ->assertSet('activeReminderId', $first->id)
            ->assertSet('actionMode', 'complete')
            ->assertSee(__('reminders.center.complete_notes'))
            ->assertDontSee(__('reminders.center.snooze_until'));

        $component->call('openAction', $second->id, 'snooze')
            ->assertSet('activeReminderId', $second->id)
            ->assertSet('actionMode', 'snooze')
            ->assertSee(__('reminders.center.snooze_until'))
            ->assertSee(__('reminders.center.snooze_reason'))
            ->assertDontSee(__('reminders.center.complete_notes'))
            ->assertDontSee(__('reminders.center.transfer_to'));

        $component->call('openAction', $first->id, 'transfer')
            ->assertSet('activeReminderId', $first->id)
            ->assertSet('actionMode', 'transfer')
            ->assertSee(__('reminders.center.transfer_to'))
            ->assertDontSee(__('reminders.center.snooze_until'))
            ->assertDontSee(__('reminders.center.snooze_reason'));

        $component->call('openAction', $second->id, 'cancel')
            ->assertSet('activeReminderId', $second->id)
            ->assertSet('actionMode', 'cancel')
            ->assertSee(__('reminders.center.complete_notes'))
            ->assertDontSee(__('reminders.center.snooze_until'))
            ->assertDontSee(__('reminders.center.transfer_to'));

        $component->call('closeAction')
            ->assertSet('activeReminderId', null)
            ->assertSet('actionMode', '')
            ->assertDontSee('data-test="reminder-action-form"', false);
    }

    public function test_reminder_center_orders_reminders_by_due_time(): void
    {
        $later = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => 'later reminder',
            'due_at' => now()->addHours(2),
            'priority' => 1,
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'chronological-later'),
        ]);
        $earlier = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => 'earlier reminder',
            'due_at' => now()->addHour(),
            'priority' => 5,
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'chronological-earlier'),
        ]);

        $page = app(ReminderWorkspace::class)->paginate($this->user, false);

        $this->assertSame([$earlier->id, $later->id], $page->getCollection()->pluck('id')->all());
    }

    public function test_reminder_center_can_filter_overdue_reminders_by_business_group(): void
    {
        $groupId = (int) AgentBusinessGroupAssignment::query()->where('agent_id', $this->agent->id)->value('business_group_id');
        $otherGroupId = app(BusinessGroupManagementGateway::class)->create('REMINDER-OTHER', 'Other reminder group', $this->admin->id, null)['id'];
        $otherAgent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->where('code', 'JG')->value('id'),
            'code' => 'REM-OTHER',
            'name' => '其他提醒代理商',
            'cooperation_status' => 'active',
        ]);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($otherAgent->id, $otherGroupId, '2026-01-01', null, 'Reminder group filter test', $this->admin->id, null);
        $otherCustomer = Customer::query()->create([
            'code' => 'REMIND-OTHER',
            'name' => '其他提醒客户',
            'source_agent_id' => $otherAgent->id,
            'owner_id' => $this->admin->id,
        ]);
        $groupReminder = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '业务组逾期提醒',
            'due_at' => now()->subHour(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'group-overdue'),
        ]);
        Reminder::query()->create([
            'customer_id' => $otherCustomer->id,
            'assigned_to' => $this->admin->id,
            'created_by' => $this->admin->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '其他业务组逾期提醒',
            'due_at' => now()->subHour(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'other-group-overdue'),
        ]);

        $page = app(ReminderWorkspace::class)->paginate($this->admin, false, null, true, $groupId);
        $this->assertSame([$groupReminder->id], $page->getCollection()->pluck('id')->all());
        Livewire::actingAs($this->admin)->test(ReminderCenter::class)
            ->assertSet('businessGroupId', '')
            ->set('businessGroupId', (string) $groupId)
            ->set('overdue', true)
            ->assertSee('业务组逾期提醒')
            ->assertDontSee('其他业务组逾期提醒');
    }

    public function test_korean_user_sees_localized_reminder_pages(): void
    {
        $user = User::factory()->create(['preferred_locale' => 'ko_KR']);

        $this->actingAs($user)->get(route('reminders.index'))
            ->assertOk()
            ->assertSee('<html lang="ko-KR"', false)
            ->assertSee('능동 알림')
            ->assertSee('알림 기록')
            ->assertDontSee('主动提醒');

        $this->actingAs($user)->get(route('reminders.history'))
            ->assertOk()
            ->assertSee('능동 알림으로 돌아가기')
            ->assertSee('과거 알림이 없습니다.');
    }

    public function test_system_templates_and_generated_reminders_are_projected_in_korean(): void
    {
        $this->useDirectCustomer();
        $manager = app(ReminderRuleManager::class);
        $manager->ensureSystemTemplates();
        $template = ReminderTemplate::query()->where('system_key', 'pre_visit_confirmation')->firstOrFail();
        $this->assertSame('术前确认', $template->name);

        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');
        $this->assertSame('시술 전 확인', app(ReminderContentPresenter::class)->template($template)['name']);
        App::setLocale($previousLocale);

        $order = Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '피부 관리',
            'amount_krw' => 10000,
            'completed_on' => '2026-08-01',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);
        app(DatabaseTreatmentReminderGateway::class)->schedule(new CompletedTreatmentData(
            orderId: $order->id,
            customerId: $this->customer->id,
            projectName: '피부 관리',
            completedOn: CarbonImmutable::parse('2026-08-01'),
            ownerId: $this->user->id,
            actorId: $this->user->id,
            sourceType: 'direct',
        ));
        $this->user->update(['preferred_locale' => 'ko_KR']);

        $generatedReminder = Reminder::query()->where('order_id', $order->id)->firstOrFail();
        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');
        try {
            $generatedContent = app(ReminderContentPresenter::class)->reminder($generatedReminder);
            $this->assertNotSame((string) $generatedReminder->title, $generatedContent['title']);
            $this->assertNotSame((string) $generatedReminder->notes, $generatedContent['notes']);
            $orderReminder = app(DatabaseOrderReminderReader::class)->forOrder($order->id)[0];
            $this->assertSame($generatedContent['title'], $orderReminder['title']);
            $this->assertSame($generatedContent['notes'], $orderReminder['notes']);
        } finally {
            App::setLocale($previousLocale);
        }

        $this->actingAs($this->user)->get(route('reminders.index'))
            ->assertOk()
            ->assertSee('시술 후 7일차 후속 관리')
            ->assertDontSee('术后第 1 天跟进');
    }

    public function test_localization_migration_backfills_legacy_system_content(): void
    {
        $migration = require database_path('migrations/2026_08_07_000500_add_localized_content_to_reminders.php');
        $migration->down();
        $now = now();

        $templateId = DB::table('reminder_templates')->insertGetId([
            'name' => '术前确认',
            'title' => '术前准备确认',
            'suggestion' => '确认客户到店准备和术前注意事项',
            'default_trigger_type' => 'date_offset',
            'default_trigger_config' => json_encode(['field' => 'appointment_at', 'offset_days' => -3, 'time' => '09:00'], JSON_THROW_ON_ERROR),
            'is_system' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $duplicateTemplateId = DB::table('reminder_templates')->insertGetId([
            'name' => '术前确认',
            'title' => '术前准备确认',
            'suggestion' => '确认客户到店准备和术前注意事项',
            'default_trigger_type' => 'date_offset',
            'default_trigger_config' => json_encode(['field' => 'appointment_at', 'offset_days' => -3, 'time' => '09:00'], JSON_THROW_ON_ERROR),
            'is_system' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $appointmentReminderId = DB::table('reminders')->insertGetId([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'appointment',
            'title' => '术前 3 天确认',
            'suggestion' => '确认客户到店准备和术前注意事项',
            'due_at' => $now->addDay(),
            'dedupe_key' => hash('sha256', 'legacy-appointment'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $postTreatmentReminderId = DB::table('reminders')->insertGetId([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'source_type' => 'system',
            'reminder_type' => 'post_treatment',
            'title' => '术后第 1 天跟进',
            'suggestion' => '问候恢复情况',
            'notes' => '项目：皮肤管理',
            'due_at' => $now->addDays(2),
            'dedupe_key' => hash('sha256', 'legacy-post-treatment'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $migration->up();

        $this->assertSame('pre_visit_confirmation', DB::table('reminder_templates')->where('id', $templateId)->value('system_key'));
        $this->assertNull(DB::table('reminder_templates')->where('id', $duplicateTemplateId)->value('system_key'));
        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');
        try {
            $presenter = app(ReminderContentPresenter::class);
            $duplicateTemplate = ReminderTemplate::query()->findOrFail($duplicateTemplateId);
            $this->assertSame(
                $presenter->template(ReminderTemplate::query()->findOrFail($templateId))['name'],
                $presenter->template($duplicateTemplate)['name'],
            );
            $this->assertSame('시술 3일 전 확인', $presenter->reminder(Reminder::query()->findOrFail($appointmentReminderId))['title']);
            $postTreatmentReminder = Reminder::query()->findOrFail($postTreatmentReminderId);
            $postTreatmentContent = $presenter->reminder($postTreatmentReminder);
            $this->assertSame('시술 후 1일차 후속 관리', $postTreatmentContent['title']);
            $this->assertNotSame((string) $postTreatmentReminder->notes, $postTreatmentContent['notes']);
        } finally {
            App::setLocale($previousLocale);
        }
    }

    public function test_reminder_business_errors_follow_the_current_locale(): void
    {
        $previousLocale = App::getLocale();
        App::setLocale('ko_KR');

        try {
            app(ReminderWorkspace::class)->createCustom(
                customerId: $this->customer->id,
                assignedTo: $this->user->id,
                title: '사용자 입력',
                dueAt: CarbonImmutable::now()->subMinute(),
                notes: null,
                suggestion: null,
                recurrence: null,
                templateId: null,
                actorId: $this->user->id,
            );
            $this->fail('Expected a localized reminder exception.');
        } catch (\DomainException $exception) {
            $this->assertSame('사용자 지정 알림 시각은 현재보다 이전일 수 없습니다.', $exception->getMessage());
        } finally {
            App::setLocale($previousLocale);
        }
    }

    public function test_creating_a_custom_reminder_dispatches_a_success_toast_before_navigation(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ReminderCreate::class)
            ->set('customerId', (string) $this->customer->id)
            ->set('assignedTo', (string) $this->user->id)
            ->set('title', '创建后的提醒')
            ->set('dueAt', CarbonImmutable::now()->addDay()->format('Y-m-d\\TH:i'))
            ->call('save')
            ->assertDispatched('toast-show')
            ->assertRedirect(route('reminders.index'));

        $this->assertDatabaseHas('reminders', [
            'customer_id' => $this->customer->id,
            'title' => '创建后的提醒',
        ]);
    }

    public function test_reminder_create_only_offers_active_accepted_assignees_and_rejects_invalid_assignees(): void
    {
        $inactive = User::factory()->create([
            'name' => 'inactive-reminder-assignee',
            'is_active' => false,
            'invitation_status' => 'accepted',
        ]);
        $pending = User::factory()->create([
            'name' => 'pending-reminder-assignee',
            'is_active' => true,
            'invitation_status' => 'pending',
        ]);

        $this->actingAs($this->user);
        $component = Livewire::test(ReminderCreate::class)
            ->assertSee($this->user->name)
            ->assertDontSee($inactive->name)
            ->assertDontSee($pending->name);

        $component
            ->set('customerId', (string) $this->customer->id)
            ->set('assignedTo', (string) $inactive->id)
            ->set('title', 'invalid inactive assignee')
            ->set('dueAt', CarbonImmutable::now()->addDay()->format('Y-m-d\\TH:i'))
            ->call('save')
            ->assertHasErrors('assignedTo');

        $component
            ->set('assignedTo', (string) $pending->id)
            ->call('save')
            ->assertHasErrors('assignedTo');
    }

    public function test_reminder_transfer_only_offers_and_accepts_eligible_assignees(): void
    {
        $inactive = User::factory()->create([
            'name' => 'inactive-transfer-assignee',
            'is_active' => false,
            'invitation_status' => 'accepted',
        ]);
        $pending = User::factory()->create([
            'name' => 'pending-transfer-assignee',
            'is_active' => true,
            'invitation_status' => 'pending',
        ]);
        $reminder = Reminder::query()->create([
            'customer_id' => $this->customer->id,
            'assigned_to' => $this->user->id,
            'created_by' => $this->user->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => 'transfer eligibility reminder',
            'due_at' => now()->addDay(),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'transfer-eligibility'),
        ]);

        $this->actingAs($this->user);
        $component = Livewire::test(ReminderCenter::class)
            ->call('openAction', $reminder->id, 'transfer')
            ->assertSee($this->user->name)
            ->assertSee($this->other->name)
            ->assertDontSee($inactive->name)
            ->assertDontSee($pending->name);

        $component
            ->set('assigneeId', (string) $inactive->id)
            ->call('transfer', $reminder->id);

        $this->assertDatabaseHas('reminders', [
            'id' => $reminder->id,
            'assigned_to' => $this->user->id,
            'status' => 'pending',
        ]);

        $component
            ->set('assigneeId', (string) $this->other->id)
            ->call('transfer', $reminder->id);

        $this->assertDatabaseHas('reminders', [
            'id' => $reminder->id,
            'assigned_to' => $this->other->id,
            'status' => 'transferred',
        ]);
    }

    public function test_shallow_rule_materializes_birthday_and_template_changes_do_not_rewrite_reminder(): void
    {
        $this->useDirectCustomer();
        $manager = app(ReminderRuleManager::class);
        $manager->saveRule(
            null,
            '生日提醒',
            'date_offset',
            ['field' => 'birth_date', 'offset_days' => 0, 'time' => '09:00'],
            'all_customers',
            [],
            '生日关怀',
            '联系客户表达生日祝福',
            2,
            $this->admin->id,
        );
        $this->materializeAsSystem();
        $reminder = Reminder::query()->where('title', '生日关怀')->firstOrFail();
        $this->assertSame('2026-08-02 09:00', $reminder->due_at->format('Y-m-d H:i'));

        $rule = ReminderRule::query()->firstOrFail();
        $manager->saveRule(
            $rule->id,
            '生日提醒',
            'date_offset',
            ['field' => 'birth_date', 'offset_days' => 0, 'time' => '10:00'],
            'all_customers',
            [],
            '新的生日标题',
            '新建议',
            2,
            $this->admin->id,
        );
        $this->assertSame('生日关怀', $reminder->refresh()->title);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'reminder-configuration', 'subject_id' => $rule->id]);
    }

    public function test_post_procedure_rule_prefers_occurred_on_and_skips_past_due_backfill(): void
    {
        $this->useDirectCustomer();
        $institutionId = Institution::query()->firstOrFail()->id;

        // Order occurred on 2026-08-01 (now is 2026-08-01 08:00), completed_on is earlier (2026-07-10).
        Order::query()->create([
            'customer_id' => $this->customer->id,
            'institution_id' => $institutionId,
            'agent_id' => null,
            'source_type' => 'direct',
            'project_name' => '发生日优先项目',
            'amount_krw' => 20000,
            'occurred_on' => '2026-08-01',
            'completed_on' => '2026-07-10',
            'owner_id' => $this->user->id,
            'status' => 'completed',
        ]);

        $sourceOrders = app(ReminderSourceReader::class)->completedOrders();
        $this->assertCount(1, $sourceOrders);
        $this->assertSame('2026-08-01', $sourceOrders[0]->completedOn->toDateString());

        $rules = app(ReminderRuleManager::class);
        // Same day at 07:00 is already before current time 08:00 -> must NOT backfill.
        $rules->saveRule(
            null,
            '过期术后规则',
            'date_offset',
            ['field' => 'completed_on', 'offset_days' => 0, 'time' => '07:00'],
            'all_customers',
            [],
            '不应补发术后提醒',
            null,
            2,
            $this->admin->id,
        );
        // Future day (+3 days) -> must schedule.
        $rules->saveRule(
            null,
            '未来术后规则',
            'date_offset',
            ['field' => 'completed_on', 'offset_days' => 3, 'time' => '09:00'],
            'all_customers',
            [],
            '未来术后回访',
            null,
            2,
            $this->admin->id,
        );

        $this->materializeAsSystem();

        $this->assertDatabaseMissing('reminders', ['title' => '不应补发术后提醒']);
        $this->assertDatabaseHas('reminders', ['title' => '未来术后回访']);
    }
}
