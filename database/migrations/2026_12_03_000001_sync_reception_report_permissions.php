<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Make the reception permissions added in code available to the roles
     * screen without re-running the full access control seeder (which would
     * reset custom role assignments).
     */
    public function up(): void
    {
        $permissions = [
            'reception.departments.override' => [
                'ar' => 'عرض وتعديل كل الأقسام المفتوحة في الاستقبال',
                'en' => 'View and edit all open reception departments',
            ],
            'reception.payment.delete' => [
                'ar' => 'حذف خدمة/فحص أو سداد في الاستقبال',
                'en' => 'Delete a reception service/test or payment',
            ],
        ];

        $roleIds = DB::table('roles')
            ->whereIn('name', ['super_admin', 'hospital_admin'])
            ->pluck('id');

        foreach ($permissions as $name => $labels) {
            $existing = DB::table('permissions')->where('name', $name)->first();

            if ($existing) {
                DB::table('permissions')->where('id', $existing->id)->update([
                    'module' => Str::before($name, '.'),
                    'name_ar' => $labels['ar'],
                    'name_en' => $labels['en'],
                    'updated_at' => now(),
                ]);
                $permissionId = $existing->id;
            } else {
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'module' => Str::before($name, '.'),
                    'name_ar' => $labels['ar'],
                    'name_en' => $labels['en'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($roleIds as $roleId) {
                $exists = DB::table('permission_role')
                    ->where('permission_id', $permissionId)
                    ->where('role_id', $roleId)
                    ->exists();

                if (! $exists) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permissionId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep permissions and role assignments when rolling back; they are
        // configuration data that administrators may already be using.
    }
};
