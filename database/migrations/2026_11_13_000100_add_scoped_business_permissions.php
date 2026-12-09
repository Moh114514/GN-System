<?php

use App\Modules\Auth\Application\Services\LegacyPermissionTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('system_role', 32)->nullable();
            $table->unsignedBigInteger('permission_version')->default(1);
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_system_role_check CHECK (system_role IS NULL OR system_role IN ('super_admin', 'operations_director'))");
        DB::statement("UPDATE users SET system_role = role WHERE role IN ('super_admin', 'operations_director')");
        Schema::create('business_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_builtin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement("ALTER TABLE business_roles ADD CONSTRAINT business_roles_system_key_reserved CHECK (key NOT IN ('super_admin', 'operations_director', 'employee', 'system', 'unauthorized'))");
        Schema::create('user_business_roles', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('business_roles')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'role_id']);
        });
        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('role_id')->constrained('business_roles')->restrictOnDelete();
            $table->string('permission_key', 120);
            $table->jsonb('scope_keys');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['role_id', 'permission_key']);
        });
        Schema::create('user_permission_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission_key', 120);
            $table->string('effect', 8);
            $table->jsonb('scope_keys');
            $table->text('reason');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'permission_key']);
        });
        DB::statement("ALTER TABLE user_permission_overrides ADD CONSTRAINT permission_override_effect_check CHECK (effect IN ('grant', 'deny'))");
        Schema::create('permission_delegations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->jsonb('permission_scopes');
            $table->jsonb('business_group_ids');
            $table->jsonb('user_ids');
            $table->jsonb('role_ids');
            $table->text('reason');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique('user_id');
        });
        foreach (['bd_manager' => 'BD经理', 'customer_service' => '客服', 'direct_customer_manager' => '直客负责人'] as $key => $name) {
            $id = DB::table('business_roles')->insertGetId(['key' => $key, 'name' => $name, 'is_builtin' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach (LegacyPermissionTemplates::forRole($key) as $permission => $scopes) {
                DB::table('role_permissions')->insert(['role_id' => $id, 'permission_key' => $permission, 'scope_keys' => json_encode($scopes, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (DB::table('users')->where('role', $key)->pluck('id') as $userId) {
                DB::table('user_business_roles')->insert(['user_id' => $userId, 'role_id' => $id]);
            }
        }
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION gn_check_system_business_roles() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE checked_user bigint;
BEGIN
    IF TG_TABLE_NAME = 'users' THEN checked_user := NEW.id; ELSE checked_user := NEW.user_id; END IF;
    PERFORM id FROM users WHERE id = checked_user FOR UPDATE;
    IF EXISTS (SELECT 1 FROM users u JOIN user_business_roles r ON r.user_id=u.id WHERE u.id=checked_user AND u.system_role IS NOT NULL) THEN
        RAISE EXCEPTION 'System identity and business roles are mutually exclusive' USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER users_system_business_exclusive AFTER INSERT OR UPDATE ON users
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gn_check_system_business_roles();
CREATE CONSTRAINT TRIGGER roles_system_business_exclusive AFTER INSERT OR UPDATE ON user_business_roles
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gn_check_system_business_roles();
SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Scoped permissions cannot be rolled back to single-role authorization. Restore a verified backup or deploy a forward fix.');
    }
};
