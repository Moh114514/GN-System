<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_group_memberships', function (Blueprint $table): void {
            $table->unique(['id', 'business_group_id'], 'memberships_id_group_unique');
        });
        Schema::create('business_group_membership_roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('business_group_id');
            $table->string('role_key', 32);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamps();
            $table->foreign(['membership_id', 'business_group_id'], 'membership_roles_parent_fk')
                ->references(['id', 'business_group_id'])->on('business_group_memberships')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE business_group_membership_roles ADD CONSTRAINT membership_roles_key_check CHECK (role_key IN ('bd_manager','customer_service'))");
        DB::statement('ALTER TABLE business_group_membership_roles ADD CONSTRAINT membership_roles_date_check CHECK (effective_until IS NULL OR effective_until >= effective_from)');
        DB::statement("ALTER TABLE business_group_membership_roles ADD CONSTRAINT membership_roles_bd_exclude EXCLUDE USING gist (business_group_id WITH =, daterange(effective_from, effective_until + 1, '[)') WITH &&) WHERE (role_key = 'bd_manager')");
        DB::statement("ALTER TABLE business_group_membership_roles ADD CONSTRAINT membership_roles_role_exclude EXCLUDE USING gist (membership_id WITH =, role_key WITH =, daterange(effective_from, effective_until + 1, '[)') WITH &&)");
        DB::statement('INSERT INTO business_group_membership_roles (membership_id,business_group_id,role_key,effective_from,effective_until,assigned_by,reason,created_at,updated_at) SELECT id,business_group_id,member_role,effective_from,effective_until,assigned_by,reason,created_at,updated_at FROM business_group_memberships');
        DB::statement('ALTER TABLE business_group_memberships DROP CONSTRAINT business_group_memberships_bd_overlap_exclude');
        DB::statement('ALTER TABLE business_group_memberships ALTER COLUMN member_role DROP NOT NULL');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gn_check_membership_role_period() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE checked_membership bigint;
BEGIN
    IF TG_TABLE_NAME = 'business_group_memberships' THEN checked_membership := NEW.id; ELSE checked_membership := NEW.membership_id; END IF;
    PERFORM id FROM business_group_memberships WHERE id = checked_membership FOR UPDATE;
    IF EXISTS (
        SELECT 1 FROM business_group_membership_roles p JOIN business_group_memberships m ON m.id=p.membership_id
        WHERE m.id = checked_membership AND NOT (daterange(m.effective_from,m.effective_until+1,'[)') @> daterange(p.effective_from,p.effective_until+1,'[)'))
    ) THEN
        RAISE EXCEPTION 'Membership role period exceeds parent membership' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER membership_role_period_check AFTER INSERT OR UPDATE ON business_group_membership_roles
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gn_check_membership_role_period();
CREATE CONSTRAINT TRIGGER membership_parent_period_check AFTER UPDATE ON business_group_memberships
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gn_check_membership_role_period();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Multi-position membership history cannot be rolled back. Restore a verified backup or deploy a forward fix.');
    }
};
