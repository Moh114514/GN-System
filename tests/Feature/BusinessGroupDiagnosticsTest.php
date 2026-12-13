<?php

namespace Tests\Feature;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Services\BusinessGroupAssignmentDiagnostics;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessGroupDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const NO_ANOMALIES = [
        'invalid_membership_periods' => 0,
        'invalid_role_periods' => 0,
        'invalid_agent_assignment_periods' => 0,
        'overlapping_memberships' => 0,
        'overlapping_roles' => 0,
        'overlapping_group_bd_roles' => 0,
        'overlapping_agent_assignments' => 0,
        'roles_outside_membership' => 0,
        'roles_with_cancelled_membership' => 0,
        'inactive_group_memberships' => 0,
        'inactive_group_roles' => 0,
        'inactive_group_agent_assignments' => 0,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.deployment_environment' => 'testing', 'app.time_travel_enabled' => true]);
        app(BusinessClock::class)->set(CarbonImmutable::parse('2032-02-29 12:00', config('app.timezone')));
    }

    public function test_future_assignments_are_informational_and_the_scan_is_read_only(): void
    {
        $this->createAssignmentHistory();

        DB::enableQueryLog();
        $this->assertSame(0, Artisan::call('app:business-group-diagnostics'));
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([
            'business_date' => '2032-02-29',
            'future' => ['memberships' => 1, 'roles' => 2, 'agent_assignments' => 1],
            'anomalies' => self::NO_ANOMALIES,
        ], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, 'business_clock_states')));
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete|truncate|merge)\b/i', $sql);
        }
    }

    public function test_inactive_groups_fail_for_inclusive_today_and_future_but_not_expired_or_cancelled_periods(): void
    {
        $groupId = $this->createAssignmentHistory();
        DB::table('business_groups')->where('id', $groupId)->update(['is_active' => false]);

        $this->assertSame(1, Artisan::call('app:business-group-diagnostics'));
        $this->assertSame([
            'business_date' => '2032-02-29',
            'future' => ['memberships' => 1, 'roles' => 2, 'agent_assignments' => 1],
            'anomalies' => array_replace(self::NO_ANOMALIES, [
                'inactive_group_memberships' => 3,
                'inactive_group_roles' => 3,
                'inactive_group_agent_assignments' => 2,
            ]),
        ], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_postgres_aggregates_detect_invalid_nested_and_conflicting_history_without_changing_constraints(): void
    {
        DB::enableQueryLog();
        app(BusinessGroupAssignmentDiagnostics::class)->scan();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Replay the actual aggregate statements against query-local rows only. No invalid rows are persisted.
        $fixtures = <<<'SQL'
            WITH business_groups(id, is_active) AS (VALUES (1, true), (2, true)),
            business_group_memberships(id, user_id, business_group_id, effective_from, effective_until, cancelled_at) AS (
                VALUES (1, 10, 1, DATE '2032-01-01', NULL::date, NULL::timestamp),
                       (2, 10, 2, DATE '2032-01-02', DATE '2032-01-03', NULL),
                       (3, 10, 2, DATE '2032-01-04', DATE '2032-01-04', NULL),
                       (4, 11, 1, DATE '2032-01-02', NULL, NULL),
                       (5, 12, 1, DATE '2032-01-03', DATE '2032-01-10', NULL),
                       (6, 13, 1, DATE '2032-01-11', DATE '2032-01-10', NULL),
                       (7, 14, 1, DATE '2032-01-01', NULL, TIMESTAMP '2031-12-31'),
                       (8, 15, 1, DATE '2032-01-01', NULL, NULL)
            ),
            agent_business_group_assignments AS (
                SELECT id, user_id AS agent_id, business_group_id, effective_from, effective_until, cancelled_at
                FROM business_group_memberships
            ),
            business_group_membership_roles(id, membership_id, business_group_id, role_key, effective_from, effective_until, cancelled_at) AS (
                VALUES (1, 1, 1, 'bd_manager', DATE '2032-01-01', DATE '2032-01-10', NULL::timestamp),
                       (2, 4, 1, 'bd_manager', DATE '2032-01-02', DATE '2032-01-02', NULL),
                       (3, 5, 1, 'bd_manager', DATE '2032-01-10', DATE '2032-01-10', NULL),
                       (4, 8, 1, 'bd_manager', DATE '2032-01-11', NULL, NULL),
                       (5, 1, 1, 'customer_service', DATE '2032-01-01', NULL, NULL),
                       (6, 1, 1, 'customer_service', DATE '2032-01-02', DATE '2032-01-02', NULL),
                       (7, 1, 1, 'customer_service', DATE '2032-01-03', DATE '2032-01-03', NULL),
                       (8, 1, 1, 'customer_service', DATE '2032-01-03', DATE '2032-01-04', NULL),
                       (9, 5, 1, 'customer_service', DATE '2032-01-01', DATE '2032-01-02', NULL),
                       (10, 5, 1, 'customer_service', DATE '2032-01-04', NULL, NULL),
                       (11, 7, 1, 'customer_service', DATE '2032-01-02', DATE '2032-01-02', NULL),
                       (12, 1, 1, 'customer_service', DATE '2032-01-06', DATE '2032-01-05', NULL)
            )
            SQL;

        $counts = [];
        foreach (['business_group_memberships', 'business_group_membership_roles', 'agent_business_group_assignments'] as $table) {
            $statement = collect($queries)->sole(fn ($q) => str_contains($q['query'], 'FROM '.$table));
            $counts[$table] = DB::selectOne($fixtures."\n".$statement['query'], $statement['bindings']);
        }

        foreach (['business_group_memberships', 'agent_business_group_assignments'] as $table) {
            $this->assertSame(1, $counts[$table]->invalid);
            $this->assertSame(2, $counts[$table]->overlapping);
        }
        $roles = $counts['business_group_membership_roles'];
        $this->assertSame(1, $roles->invalid);
        $this->assertSame(3, $roles->overlapping);
        $this->assertSame(2, $roles->overlapping_bd);
        $this->assertSame(2, $roles->outside_membership);
        $this->assertSame(1, $roles->cancelled_parent);
    }

    public function test_authenticated_context_cannot_request_unscoped_diagnostics(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertSame(1, Artisan::call('app:business-group-diagnostics'));
        $this->assertSame(['errors' => ['scan_failed' => 1]], json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR));

        $this->expectException(AuthorizationException::class);
        app(AgentBusinessGroupAssignmentGateway::class)->assignmentDiagnostics('2032-02-29', []);
    }

    private function createAssignmentHistory(): int
    {
        $active = DB::table('business_groups')->insertGetId(['code' => 'N', 'name' => 'North']);
        $inactive = DB::table('business_groups')->insertGetId(['code' => 'S', 'name' => 'South', 'is_active' => false]);
        $user = User::factory()->create();
        $type = AgentTypeCode::query()->create(['code' => 'DIA', 'name' => 'Diagnostics', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id, 'code' => 'DIA-001', 'name' => 'Example agent', 'cooperation_status' => 'active',
        ]);

        foreach ([
            [$inactive, '2032-02-01', '2032-02-28', null, ['bd_manager']],
            [$active, '2032-02-29', '2032-02-29', null, ['bd_manager']],
            [$active, '2032-03-01', null, null, ['bd_manager', 'customer_service']],
            [$inactive, '2032-03-01', null, '2032-02-28 12:00:00', ['bd_manager']],
        ] as [$group, $start, $end, $cancelled, $roles]) {
            $period = [
                'business_group_id' => $group, 'effective_from' => $start, 'effective_until' => $end,
                'cancelled_at' => $cancelled, 'reason' => 'Not for console output',
            ];
            $membership = DB::table('business_group_memberships')->insertGetId($period + ['user_id' => $user->id]);
            foreach ($roles as $role) {
                DB::table('business_group_membership_roles')->insert($period + ['membership_id' => $membership, 'role_key' => $role]);
            }
            $agent->businessGroupAssignments()->create($period);
        }
        DB::table('business_group_memberships')->insert([
            'business_group_id' => $active, 'user_id' => User::factory()->create()->id,
            'effective_from' => '2032-02-29', 'reason' => 'Valid without a position',
        ]);

        return $active;
    }
}
