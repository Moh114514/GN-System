<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['business_group_memberships', 'business_group_membership_roles', 'agent_business_group_assignments'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('cancellation_reason')->nullable();
                $table->index('cancelled_at', $name.'_cancelled_at_index');
            });
        }

        $this->replaceExclusions(true);
        $this->replacePeriodCheck(true);
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereNotNull('cancelled_at')->exists()) {
                throw new RuntimeException('Assignment cancellation history cannot be rolled back. Restore a verified backup or deploy a forward fix.');
            }
        }

        $this->replaceExclusions(false);
        $this->replacePeriodCheck(false);
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex($name.'_cancelled_at_index');
                $table->dropConstrainedForeignId('cancelled_by');
                $table->dropColumn(['cancelled_at', 'cancellation_reason']);
            });
        }
    }

    private function replaceExclusions(bool $excludeCancelled): void
    {
        $range = "daterange(effective_from, COALESCE(effective_until + 1, 'infinity'::date), '[)') WITH &&";
        $positionRange = "daterange(effective_from, effective_until + 1, '[)') WITH &&";
        $active = $excludeCancelled ? ' WHERE (cancelled_at IS NULL)' : '';
        $bd = $excludeCancelled ? " WHERE (role_key = 'bd_manager' AND cancelled_at IS NULL)" : " WHERE (role_key = 'bd_manager')";
        foreach ([
            ['business_group_memberships', 'business_group_memberships_user_overlap_exclude', "user_id WITH =, {$range}", $active],
            ['business_group_membership_roles', 'membership_roles_bd_exclude', "business_group_id WITH =, {$positionRange}", $bd],
            ['business_group_membership_roles', 'membership_roles_role_exclude', "membership_id WITH =, role_key WITH =, {$positionRange}", $active],
            ['agent_business_group_assignments', 'agent_business_group_assignments_overlap_exclude', "agent_id WITH =, {$range}", $active],
        ] as [$table, $constraint, $keys, $condition]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}, ADD CONSTRAINT {$constraint} EXCLUDE USING gist ({$keys}){$condition}");
        }
    }

    private function replacePeriodCheck(bool $excludeCancelled): void
    {
        $position = $excludeCancelled ? 'AND p.cancelled_at IS NULL' : '';
        $parent = $excludeCancelled ? 'm.cancelled_at IS NOT NULL OR' : '';

        DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION gn_check_membership_role_period() RETURNS trigger LANGUAGE plpgsql AS \$\$
DECLARE checked_membership bigint;
BEGIN
    IF TG_TABLE_NAME = 'business_group_memberships' THEN checked_membership := NEW.id; ELSE checked_membership := NEW.membership_id; END IF;
    PERFORM id FROM business_group_memberships WHERE id = checked_membership FOR UPDATE;
    IF EXISTS (
        SELECT 1 FROM business_group_membership_roles p JOIN business_group_memberships m ON m.id = p.membership_id
        WHERE m.id = checked_membership {$position}
          AND ({$parent} NOT (daterange(m.effective_from, m.effective_until + 1, '[)') @> daterange(p.effective_from, p.effective_until + 1, '[)')))
    ) THEN
        RAISE EXCEPTION 'Membership role period exceeds parent membership or parent is cancelled' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END \$\$;
SQL);
    }
};
