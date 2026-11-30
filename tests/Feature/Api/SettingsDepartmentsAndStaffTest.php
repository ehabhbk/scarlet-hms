<?php

namespace Tests\Feature\Api;

use App\Domains\Accounting\Models\Account;
use App\Domains\HumanResources\Models\Employee;
use App\Domains\Identity\Models\Department;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\Schema;

class SettingsDepartmentsAndStaffTest extends ApiTestCase
{
    public function test_admin_can_create_update_and_delete_a_clinic_department(): void
    {
        $this->actingAsRole('super_admin');

        $created = $this->postJson('/api/v1/departments', [
            'branch_id' => $this->branch->id,
            'code' => 'CLINIC-NEW',
            'name_ar' => 'عيادة جديدة',
            'name_en' => 'New clinic',
            'type' => 'clinic',
            'sort_order' => 9,
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.type', 'clinic')
            ->assertJsonPath('data.name_ar', 'عيادة جديدة');

        $departmentId = $created->json('data.id');

        $this->getJson('/api/v1/departments?per_page=200')
            ->assertOk()
            ->assertJsonFragment(['code' => 'CLINIC-NEW']);

        $this->patchJson('/api/v1/departments/'.$departmentId, [
            'branch_id' => $this->branch->id,
            'code' => 'CLINIC-NEW',
            'name_ar' => 'عيادة محدثة',
            'type' => 'department',
        ])->assertOk()
            ->assertJsonPath('data.name_ar', 'عيادة محدثة')
            ->assertJsonPath('data.type', 'department');

        $this->deleteJson('/api/v1/departments/'.$departmentId)->assertOk();

        $this->assertSoftDeleted('departments', ['id' => $departmentId]);
    }

    public function test_department_cannot_be_deleted_when_it_is_in_use(): void
    {
        $this->actingAsRole('super_admin');

        $this->deleteJson('/api/v1/departments/'.$this->department->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertNotSoftDeleted('departments', ['id' => $this->department->id]);
    }

    public function test_staff_profile_links_clinical_details_and_expense_account(): void
    {
        $this->seed([ChartOfAccountsSeeder::class]);
        $doctor = $this->userWithRole('doctor');
        $account = Account::query()->where('code', '5010')->firstOrFail();

        $this->actingAsRole('super_admin');

        $response = $this->postJson('/api/v1/employees', [
            'user_id' => $doctor->id,
            'employee_number' => 'DOC-PROFILE-1',
            'name' => 'د. سارة عظام',
            'staff_type' => 'doctor',
            'specialty' => 'استشاري عظام',
            'job_title' => 'استشاري',
            'department_id' => $this->department->id,
            'salary_mode' => 'monthly',
            'salary_account_id' => $account->id,
            'basic_salary' => 15000,
            'status' => 'active',
        ])->assertCreated()
            ->assertJsonPath('data.staff_type', 'doctor')
            ->assertJsonPath('data.specialty', 'استشاري عظام')
            ->assertJsonPath('data.salary_mode', 'monthly');

        $employee = Employee::query()->findOrFail($response->json('data.id'));
        $this->assertEquals($this->department->id, $employee->department_id);
        $this->assertEquals($account->id, $employee->salary_account_id);

        $doctor->refresh();
        $this->assertSame('doctor', $doctor->staff_type);
        $this->assertSame('استشاري عظام', $doctor->specialty);
        $this->assertSame('monthly', $doctor->salary_mode);
        $this->assertEquals($account->id, $doctor->salary_account_id);
        $this->assertEquals($this->department->id, $doctor->department_id);

        $this->getJson('/api/v1/meta/bootstrap')
            ->assertOk()
            ->assertJsonFragment(['specialty' => 'استشاري عظام'])
            ->assertJsonFragment(['salary_mode' => 'monthly']);

        $this->getJson('/api/v1/reception/staff?department_id='.$this->department->id)
            ->assertOk()
            ->assertJsonFragment(['salary_account_id' => $account->id]);
    }

    public function test_staff_salary_account_must_be_a_leaf_expense_account(): void
    {
        $this->seed([ChartOfAccountsSeeder::class]);
        $this->actingAsRole('super_admin');

        $parent = Account::query()->where('code', '5000')->firstOrFail();

        $this->postJson('/api/v1/employees', [
            'employee_number' => 'DOC-PROFILE-2',
            'name' => 'د. اختبار',
            'staff_type' => 'doctor',
            'salary_account_id' => $parent->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('salary_account_id');
    }

    public function test_departments_and_expense_accounts_are_available_to_settings(): void
    {
        $this->seed([ChartOfAccountsSeeder::class]);
        $this->actingAsRole('super_admin');

        $this->getJson('/api/v1/departments?per_page=200')
            ->assertOk()
            ->assertJsonFragment(['type' => 'clinical']);

        $this->getJson('/api/v1/accounting/chart-of-accounts')
            ->assertOk()
            ->assertJsonFragment(['code' => '5010']);

        $this->assertTrue(Schema::hasColumn('employees', 'salary_account_id'));
        $this->assertTrue(Schema::hasColumn('users', 'salary_account_id'));
    }
}
