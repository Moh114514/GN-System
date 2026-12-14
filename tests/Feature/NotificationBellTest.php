<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Config\Application\Contracts\NotificationRecipientGateway;
use App\Modules\Config\Infrastructure\Models\InternalNotification;
use App\Modules\Config\Presentation\Livewire\NotificationBell;
use App\Modules\Customer\Infrastructure\Models\Customer;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationBellTest extends TestCase
{
    use RefreshDatabase;

    public function test_bell_shows_only_current_users_unread_reminders_and_marks_opened_notification_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        DB::table('user_business_roles')->where('user_id', $user->id)->delete();
        $notification = InternalNotification::query()->create([
            'user_id' => $user->id,
            'event_type' => 'reminder',
            'event_key' => 'reminder:4321',
            'title' => '客户回访提醒',
            'body' => '请联系客户并记录结果。',
            'link' => route('reminders.index'),
        ]);
        InternalNotification::query()->create([
            'user_id' => $otherUser->id,
            'event_type' => 'reminder',
            'event_key' => 'reminder:9876',
            'title' => '其他员工通知',
            'body' => '不应展示给当前用户。',
            'link' => route('reminders.index'),
        ]);
        $this->actingAs($user);

        Livewire::test(NotificationBell::class)
            ->assertSee('data-test="notification-unread-count"', false)
            ->assertSee('1')
            ->call('toggle')
            ->assertSee(__('permissions.notification_title'))
            ->assertSee(__('permissions.notification_body'))
            ->assertDontSee('客户回访提醒')
            ->assertDontSee('请联系客户并记录结果。')
            ->assertDontSee('其他员工通知')
            ->call('openNotification', $notification->id)
            ->assertRedirect(route('reminders.index'));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_customer_notification_is_visible_then_redacted_after_customer_permission_is_revoked(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $role = $permissions->saveRole(null, 'notification_customer_reader', 'notification_customer_reader', '', [
            'direct.customers.view' => ['own'],
        ], '建立通知可见性测试角色', $admin->id);
        $permissions->assignRoles($user->id, [$role], '分配通知可见性测试角色', $admin->id, $user->fresh()->permission_version);
        $customer = Customer::query()->create([
            'code' => 'NOTIFY-DIRECT-0001',
            'name' => '通知测试直客',
            'source_type' => 'direct',
            'direct_channel_id' => DB::table('direct_customer_channels')->value('id'),
            'owner_id' => $user->id,
        ]);
        $notification = InternalNotification::query()->create([
            'user_id' => $user->id,
            'event_type' => 'customer',
            'event_key' => 'customer:'.$customer->id,
            'title' => '客户资料已更新',
            'body' => '客户业务正文，仅授权时可见。',
            'link' => route('direct-customers.show', $customer->id),
        ]);

        $before = app(NotificationRecipientGateway::class)->unreadForUser($user->id);
        $this->assertSame('客户资料已更新', $before[0]['title']);
        $this->assertSame('客户业务正文，仅授权时可见。', $before[0]['body']);
        $this->assertSame(route('direct-customers.show', $customer->id), $before[0]['link']);
        Livewire::actingAs($user)->test(NotificationBell::class)
            ->call('toggle')
            ->assertSee('客户资料已更新')
            ->assertSee('客户业务正文，仅授权时可见。');

        $permissions->setOverride($user->id, 'direct.customers.view', 'deny', [], '撤销客户通知关联权限', $admin->id, $user->fresh()->permission_version);

        $after = app(NotificationRecipientGateway::class)->unreadForUser($user->id);
        $this->assertSame(__('permissions.notification_title'), $after[0]['title']);
        $this->assertSame(__('permissions.notification_body'), $after[0]['body']);
        $this->assertNull($after[0]['link']);
        Livewire::actingAs($user)->test(NotificationBell::class)
            ->call('toggle')
            ->assertSee(__('permissions.notification_title'))
            ->assertSee(__('permissions.notification_body'))
            ->assertDontSee('客户资料已更新')
            ->assertDontSee('客户业务正文，仅授权时可见。');
    }
}
