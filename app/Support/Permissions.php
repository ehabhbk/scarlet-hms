<?php

namespace App\Support;

class Permissions
{
    public const DASHBOARD_VIEW = 'dashboard.view';

    public const PATIENTS_VIEW = 'patients.view';
    public const PATIENTS_CREATE = 'patients.create';
    public const PATIENTS_UPDATE = 'patients.update';
    public const PATIENTS_MERGE = 'patients.merge';

    public const APPOINTMENTS_VIEW = 'appointments.view';
    public const APPOINTMENTS_CREATE = 'appointments.create';
    public const APPOINTMENTS_MANAGE = 'appointments.manage';

    public const QUEUES_VIEW = 'queues.view';
    public const QUEUES_MANAGE = 'queues.manage';

    public const RECEPTION_VIEW = 'reception.view';
    public const RECEPTION_MANAGE = 'reception.manage';
    public const RECEPTION_SHIFT_MANAGE = 'reception.shift.manage';
    public const RECEPTION_DISCOUNT = 'reception.discount';
    public const RECEPTION_DEPARTMENTS_OVERRIDE = 'reception.departments.override';
    public const RECEPTION_PAYMENT_DELETE = 'reception.payment.delete';

    public const ENCOUNTERS_VIEW = 'encounters.view';
    public const ENCOUNTERS_CREATE = 'encounters.create';
    public const ENCOUNTERS_UPDATE = 'encounters.update';
    public const ENCOUNTERS_SIGN = 'encounters.sign';

    public const VITALS_CREATE = 'vitals.create';
    public const DIAGNOSES_CREATE = 'diagnoses.create';
    public const CLINICAL_NOTES_CREATE = 'clinical_notes.create';

    public const PRESCRIPTIONS_VIEW = 'prescriptions.view';
    public const PRESCRIPTIONS_CREATE = 'prescriptions.create';
    public const PRESCRIPTIONS_DISPENSE = 'prescriptions.dispense';

    // Pharmacy (extended)
    public const PHARMACY_VIEW = 'pharmacy.view';
    public const PHARMACY_MANAGE = 'pharmacy.manage';
    public const PHARMACY_INVENTORY_VIEW = 'pharmacy.inventory.view';
    public const PHARMACY_INVENTORY_MANAGE = 'pharmacy.inventory.manage';
    public const PHARMACY_PURCHASING_VIEW = 'pharmacy.purchasing.view';
    public const PHARMACY_PURCHASING_MANAGE = 'pharmacy.purchasing.manage';
    public const PHARMACY_SALES_VIEW = 'pharmacy.sales.view';
    public const PHARMACY_SALES_CREATE = 'pharmacy.sales.create';
    public const PHARMACY_SALES_RETURN = 'pharmacy.sales.return';
    public const PHARMACY_SHIFT_MANAGE = 'pharmacy.shift.manage';
    public const PHARMACY_STOCKTAKE_MANAGE = 'pharmacy.stocktake.manage';
    public const PHARMACY_REPORTS_VIEW = 'pharmacy.reports.view';

    public const LABORATORY_VIEW = 'laboratory.view';
    public const LABORATORY_MANAGE = 'laboratory.manage';
    public const LABORATORY_APPROVE = 'laboratory.approve';

    public const RADIOLOGY_VIEW = 'radiology.view';
    public const RADIOLOGY_MANAGE = 'radiology.manage';

    public const BILLING_VIEW = 'billing.view';
    public const PAYMENTS_COLLECT = 'payments.collect';
    public const REFUNDS_APPROVE = 'refunds.approve';

    public const INSURANCE_VIEW = 'insurance.view';
    public const INSURANCE_MANAGE = 'insurance.manage';

    public const REPORTS_VIEW = 'reports.view';
    public const REPORTS_EXPORT = 'reports.export';

    public const SETTINGS_MANAGE = 'settings.manage';
    public const USERS_MANAGE = 'users.manage';
    public const ROLES_MANAGE = 'roles.manage';
    public const BRANCHES_MANAGE = 'branches.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const ACCOUNTING_VIEW = 'accounting.view';
    public const ACCOUNTING_MANAGE = 'accounting.manage';

    /**
     * @return array<string, array{ar: string, en: string, permissions: array<int, string>}>
     */
    public static function roles(): array
    {
        $clinical = [
            self::DASHBOARD_VIEW,
            self::PATIENTS_VIEW,
            self::APPOINTMENTS_VIEW,
            self::QUEUES_VIEW,
            self::ENCOUNTERS_VIEW,
        ];

        return [
            'super_admin' => [
                'ar' => 'مدير النظام',
                'en' => 'Super Administrator',
                'permissions' => self::all(),
            ],
            'hospital_admin' => [
                'ar' => 'مدير المستشفى',
                'en' => 'Hospital Administrator',
                'permissions' => array_merge($clinical, [
                    self::PATIENTS_CREATE, self::PATIENTS_UPDATE, self::PATIENTS_MERGE,
                    self::APPOINTMENTS_CREATE, self::APPOINTMENTS_MANAGE,
                    self::QUEUES_MANAGE,
                    self::RECEPTION_VIEW, self::RECEPTION_MANAGE, self::RECEPTION_SHIFT_MANAGE, self::RECEPTION_DISCOUNT,
                    self::RECEPTION_DEPARTMENTS_OVERRIDE, self::RECEPTION_PAYMENT_DELETE,
                    self::BILLING_VIEW, self::REPORTS_VIEW, self::REPORTS_EXPORT, self::INSURANCE_VIEW,
                    self::USERS_MANAGE, self::AUDIT_VIEW, self::SETTINGS_MANAGE,
                    self::ACCOUNTING_VIEW, self::ACCOUNTING_MANAGE,
                    self::PHARMACY_VIEW, self::PHARMACY_MANAGE, self::PHARMACY_INVENTORY_VIEW, self::PHARMACY_INVENTORY_MANAGE,
                    self::PHARMACY_PURCHASING_VIEW, self::PHARMACY_PURCHASING_MANAGE, self::PHARMACY_SALES_VIEW,
                    self::PHARMACY_SALES_CREATE, self::PHARMACY_SALES_RETURN, self::PHARMACY_SHIFT_MANAGE,
                    self::PHARMACY_STOCKTAKE_MANAGE, self::PHARMACY_REPORTS_VIEW,
                ]),
            ],
            'medical_director' => [
                'ar' => 'المدير الطبي',
                'en' => 'Medical Director',
                'permissions' => array_merge($clinical, [
                    self::ENCOUNTERS_CREATE, self::ENCOUNTERS_UPDATE, self::ENCOUNTERS_SIGN,
                    self::VITALS_CREATE, self::DIAGNOSES_CREATE, self::CLINICAL_NOTES_CREATE,
                    self::PRESCRIPTIONS_VIEW, self::PRESCRIPTIONS_CREATE,
                    self::LABORATORY_VIEW, self::LABORATORY_APPROVE, self::RADIOLOGY_VIEW,
                    self::REPORTS_VIEW, self::REPORTS_EXPORT, self::PHARMACY_VIEW, self::PHARMACY_REPORTS_VIEW,
                ]),
            ],
            'doctor' => [
                'ar' => 'طبيب',
                'en' => 'Doctor',
                'permissions' => array_merge($clinical, [
                    self::ENCOUNTERS_CREATE, self::ENCOUNTERS_UPDATE, self::ENCOUNTERS_SIGN,
                    self::VITALS_CREATE, self::DIAGNOSES_CREATE, self::CLINICAL_NOTES_CREATE,
                    self::PRESCRIPTIONS_VIEW, self::PRESCRIPTIONS_CREATE,
                    self::LABORATORY_VIEW, self::RADIOLOGY_VIEW,
                ]),
            ],
            'nurse' => [
                'ar' => 'ممرض',
                'en' => 'Nurse',
                'permissions' => array_merge($clinical, [
                    self::ENCOUNTERS_UPDATE, self::VITALS_CREATE, self::CLINICAL_NOTES_CREATE,
                    self::PRESCRIPTIONS_VIEW, self::LABORATORY_VIEW,
                ]),
            ],
            'receptionist' => [
                'ar' => 'موظف استقبال',
                'en' => 'Receptionist',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::PATIENTS_CREATE, self::PATIENTS_UPDATE,
                    self::APPOINTMENTS_VIEW, self::APPOINTMENTS_CREATE, self::APPOINTMENTS_MANAGE,
                    self::QUEUES_VIEW, self::QUEUES_MANAGE,
                    self::RECEPTION_VIEW, self::RECEPTION_MANAGE, self::RECEPTION_DISCOUNT,
                    self::BILLING_VIEW, self::PAYMENTS_COLLECT, self::INSURANCE_VIEW,
                ],
            ],
            'cashier' => [
                'ar' => 'أمين صندوق',
                'en' => 'Cashier',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::APPOINTMENTS_VIEW, self::QUEUES_VIEW,
                    self::RECEPTION_VIEW, self::RECEPTION_MANAGE, self::RECEPTION_DISCOUNT,
                    self::BILLING_VIEW, self::PAYMENTS_COLLECT, self::INSURANCE_VIEW,
                    self::PHARMACY_SALES_VIEW, self::PHARMACY_SALES_CREATE, self::PHARMACY_SHIFT_MANAGE,
                ],
            ],
            'laboratory_technician' => [
                'ar' => 'فني مختبر',
                'en' => 'Laboratory Technician',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::ENCOUNTERS_VIEW, self::LABORATORY_VIEW, self::LABORATORY_MANAGE],
            ],
            'laboratory_supervisor' => [
                'ar' => 'مشرف مختبر',
                'en' => 'Laboratory Supervisor',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::ENCOUNTERS_VIEW, self::LABORATORY_VIEW, self::LABORATORY_MANAGE, self::LABORATORY_APPROVE, self::REPORTS_VIEW],
            ],
            'radiologist' => [
                'ar' => 'أخصائي أشعة',
                'en' => 'Radiologist',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::ENCOUNTERS_VIEW, self::RADIOLOGY_VIEW, self::RADIOLOGY_MANAGE, self::REPORTS_VIEW],
            ],
            'pharmacist' => [
                'ar' => 'صيدلي',
                'en' => 'Pharmacist',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::PATIENTS_VIEW,
                    self::PRESCRIPTIONS_VIEW, self::PRESCRIPTIONS_DISPENSE, self::PRESCRIPTIONS_CREATE,
                    self::PHARMACY_VIEW, self::PHARMACY_MANAGE,
                    self::PHARMACY_INVENTORY_VIEW, self::PHARMACY_INVENTORY_MANAGE,
                    self::PHARMACY_PURCHASING_VIEW,
                    self::PHARMACY_SALES_VIEW, self::PHARMACY_SALES_CREATE, self::PHARMACY_SALES_RETURN,
                    self::PHARMACY_SHIFT_MANAGE, self::PHARMACY_STOCKTAKE_MANAGE, self::PHARMACY_REPORTS_VIEW,
                    self::BILLING_VIEW, self::PAYMENTS_COLLECT, self::INSURANCE_VIEW,
                ],
            ],
            'pharmacy_storekeeper' => [
                'ar' => 'أمين مخزن صيدلية',
                'en' => 'Pharmacy Storekeeper',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::PHARMACY_VIEW, self::PHARMACY_INVENTORY_VIEW, self::PHARMACY_INVENTORY_MANAGE,
                    self::PHARMACY_PURCHASING_VIEW, self::PHARMACY_STOCKTAKE_MANAGE, self::PHARMACY_REPORTS_VIEW,
                ],
            ],
            'pharmacy_purchasing' => [
                'ar' => 'مسؤول مشتريات صيدلية',
                'en' => 'Pharmacy Purchasing Officer',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::PHARMACY_VIEW, self::PHARMACY_INVENTORY_VIEW,
                    self::PHARMACY_PURCHASING_VIEW, self::PHARMACY_PURCHASING_MANAGE, self::PHARMACY_REPORTS_VIEW, self::ACCOUNTING_VIEW,
                ],
            ],
            'accountant' => [
                'ar' => 'محاسب',
                'en' => 'Accountant',
                'permissions' => [
                    self::DASHBOARD_VIEW, self::BILLING_VIEW, self::PAYMENTS_COLLECT, self::REFUNDS_APPROVE,
                    self::REPORTS_VIEW, self::REPORTS_EXPORT, self::ACCOUNTING_VIEW, self::ACCOUNTING_MANAGE,
                    self::PHARMACY_VIEW, self::PHARMACY_REPORTS_VIEW, self::PHARMACY_SALES_VIEW, self::PHARMACY_PURCHASING_VIEW,
                ],
            ],
            'insurance_officer' => [
                'ar' => 'موظف تأمين',
                'en' => 'Insurance Officer',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::BILLING_VIEW, self::INSURANCE_VIEW, self::INSURANCE_MANAGE, self::PHARMACY_VIEW, self::PHARMACY_SALES_VIEW],
            ],
            'hr_manager' => [
                'ar' => 'مدير الموارد البشرية',
                'en' => 'HR Manager',
                'permissions' => [self::DASHBOARD_VIEW, self::USERS_MANAGE, self::REPORTS_VIEW],
            ],
            'metron' => [
                'ar' => 'كبير الممرضين',
                'en' => 'Head Nurse (Metron)',
                'permissions' => array_merge($clinical, [self::VITALS_CREATE, self::CLINICAL_NOTES_CREATE, self::QUEUES_MANAGE, self::LABORATORY_VIEW]),
            ],
            'sample_collector' => [
                'ar' => 'جامع عينات',
                'en' => 'Sample Collector',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::LABORATORY_VIEW, self::LABORATORY_MANAGE],
            ],
            'auditor' => [
                'ar' => 'مدقق',
                'en' => 'Auditor',
                'permissions' => [self::DASHBOARD_VIEW, self::PATIENTS_VIEW, self::ENCOUNTERS_VIEW, self::BILLING_VIEW, self::REPORTS_VIEW, self::AUDIT_VIEW, self::PHARMACY_VIEW, self::PHARMACY_REPORTS_VIEW],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::DASHBOARD_VIEW,
            self::PATIENTS_VIEW, self::PATIENTS_CREATE, self::PATIENTS_UPDATE, self::PATIENTS_MERGE,
            self::APPOINTMENTS_VIEW, self::APPOINTMENTS_CREATE, self::APPOINTMENTS_MANAGE,
            self::QUEUES_VIEW, self::QUEUES_MANAGE,
            self::RECEPTION_VIEW, self::RECEPTION_MANAGE, self::RECEPTION_SHIFT_MANAGE, self::RECEPTION_DISCOUNT, self::RECEPTION_DEPARTMENTS_OVERRIDE, self::RECEPTION_PAYMENT_DELETE,
            self::ENCOUNTERS_VIEW, self::ENCOUNTERS_CREATE, self::ENCOUNTERS_UPDATE, self::ENCOUNTERS_SIGN,
            self::VITALS_CREATE, self::DIAGNOSES_CREATE, self::CLINICAL_NOTES_CREATE,
            self::PRESCRIPTIONS_VIEW, self::PRESCRIPTIONS_CREATE, self::PRESCRIPTIONS_DISPENSE,
            self::PHARMACY_VIEW, self::PHARMACY_MANAGE,
            self::PHARMACY_INVENTORY_VIEW, self::PHARMACY_INVENTORY_MANAGE,
            self::PHARMACY_PURCHASING_VIEW, self::PHARMACY_PURCHASING_MANAGE,
            self::PHARMACY_SALES_VIEW, self::PHARMACY_SALES_CREATE, self::PHARMACY_SALES_RETURN,
            self::PHARMACY_SHIFT_MANAGE, self::PHARMACY_STOCKTAKE_MANAGE, self::PHARMACY_REPORTS_VIEW,
            self::LABORATORY_VIEW, self::LABORATORY_MANAGE, self::LABORATORY_APPROVE,
            self::RADIOLOGY_VIEW, self::RADIOLOGY_MANAGE,
            self::BILLING_VIEW, self::PAYMENTS_COLLECT, self::REFUNDS_APPROVE,
            self::INSURANCE_VIEW, self::INSURANCE_MANAGE,
            self::REPORTS_VIEW, self::REPORTS_EXPORT,
            self::SETTINGS_MANAGE, self::USERS_MANAGE, self::ROLES_MANAGE, self::BRANCHES_MANAGE,
            self::AUDIT_VIEW, self::ACCOUNTING_VIEW, self::ACCOUNTING_MANAGE,
        ];
    }

    /**
     * @return array<string, array{ar: string, en: string}>
     */
    public static function labels(): array
    {
        return [
            self::DASHBOARD_VIEW => ['ar' => 'عرض لوحة التحكم', 'en' => 'View dashboard'],
            self::PATIENTS_VIEW => ['ar' => 'عرض المرضى', 'en' => 'View patients'],
            self::PATIENTS_CREATE => ['ar' => 'تسجيل مريض', 'en' => 'Register patient'],
            self::PATIENTS_UPDATE => ['ar' => 'تعديل بيانات المريض', 'en' => 'Update patients'],
            self::PATIENTS_MERGE => ['ar' => 'دمج سجلات المرضى', 'en' => 'Merge duplicate records'],
            self::APPOINTMENTS_VIEW => ['ar' => 'عرض المواعيد', 'en' => 'View appointments'],
            self::APPOINTMENTS_CREATE => ['ar' => 'حجز موعد', 'en' => 'Book appointment'],
            self::APPOINTMENTS_MANAGE => ['ar' => 'إدارة المواعيد', 'en' => 'Manage appointments'],
            self::QUEUES_VIEW => ['ar' => 'عرض الطوابير', 'en' => 'View queues'],
            self::QUEUES_MANAGE => ['ar' => 'إدارة الطوابير', 'en' => 'Manage queues'],
            self::RECEPTION_VIEW => ['ar' => 'عرض الاستقبال', 'en' => 'View reception'],
            self::RECEPTION_MANAGE => ['ar' => 'إدارة الاستقبال وتحصيل الرسوم', 'en' => 'Register reception and collect fees'],
            self::RECEPTION_SHIFT_MANAGE => ['ar' => 'فتح وإغلاق وردية الاستقبال', 'en' => 'Open and close reception shift'],
            self::RECEPTION_DISCOUNT => ['ar' => 'تطبيق خصم على الخدمات', 'en' => 'Apply discount to services and tests'],
            self::RECEPTION_DEPARTMENTS_OVERRIDE => ['ar' => 'عرض وتعديل أقسام الاستقبال', 'en' => 'View and edit all open reception departments'],
            self::RECEPTION_PAYMENT_DELETE => ['ar' => 'حذف خدمة/دفعة استقبال', 'en' => 'Delete a reception service/test or payment'],
            self::ENCOUNTERS_VIEW => ['ar' => 'عرض الزيارات الطبية', 'en' => 'View encounters'],
            self::ENCOUNTERS_CREATE => ['ar' => 'بدء زيارة طبية', 'en' => 'Start encounter'],
            self::ENCOUNTERS_UPDATE => ['ar' => 'تعديل الزيارة الطبية', 'en' => 'Update encounter'],
            self::ENCOUNTERS_SIGN => ['ar' => 'توقيع الزيارة الطبية', 'en' => 'Sign encounter'],
            self::VITALS_CREATE => ['ar' => 'تسجيل العلامات الحيوية', 'en' => 'Record vital signs'],
            self::DIAGNOSES_CREATE => ['ar' => 'إضافة تشخيص', 'en' => 'Add diagnosis'],
            self::CLINICAL_NOTES_CREATE => ['ar' => 'إضافة ملاحظة طبية', 'en' => 'Add clinical notes'],
            self::PRESCRIPTIONS_VIEW => ['ar' => 'عرض الوصفات', 'en' => 'View prescriptions'],
            self::PRESCRIPTIONS_CREATE => ['ar' => 'إنشاء وصفة', 'en' => 'Create prescription'],
            self::PRESCRIPTIONS_DISPENSE => ['ar' => 'صرف دواء', 'en' => 'Dispense medication'],
            self::PHARMACY_VIEW => ['ar' => 'عرض الصيدلية', 'en' => 'View pharmacy'],
            self::PHARMACY_MANAGE => ['ar' => 'إدارة الصيدلية والمنتجات', 'en' => 'Manage pharmacy and products'],
            self::PHARMACY_INVENTORY_VIEW => ['ar' => 'عرض مخزون الصيدلية', 'en' => 'View pharmacy inventory'],
            self::PHARMACY_INVENTORY_MANAGE => ['ar' => 'إدارة مخزون الصيدلية', 'en' => 'Manage pharmacy inventory'],
            self::PHARMACY_PURCHASING_VIEW => ['ar' => 'عرض مشتريات الصيدلية', 'en' => 'View pharmacy purchasing'],
            self::PHARMACY_PURCHASING_MANAGE => ['ar' => 'إدارة مشتريات الصيدلية', 'en' => 'Manage pharmacy purchasing'],
            self::PHARMACY_SALES_VIEW => ['ar' => 'عرض مبيعات الصيدلية', 'en' => 'View pharmacy sales'],
            self::PHARMACY_SALES_CREATE => ['ar' => 'إنشاء مبيعات صيدلية (POS)', 'en' => 'Create pharmacy sales (POS)'],
            self::PHARMACY_SALES_RETURN => ['ar' => 'مرتجعات مبيعات الصيدلية', 'en' => 'Pharmacy sales returns'],
            self::PHARMACY_SHIFT_MANAGE => ['ar' => 'إدارة ورديات الصيدلية', 'en' => 'Manage pharmacy shifts'],
            self::PHARMACY_STOCKTAKE_MANAGE => ['ar' => 'إدارة جرد الصيدلية', 'en' => 'Manage pharmacy stocktake'],
            self::PHARMACY_REPORTS_VIEW => ['ar' => 'عرض تقارير الصيدلية', 'en' => 'View pharmacy reports'],
            self::LABORATORY_VIEW => ['ar' => 'عرض المختبر', 'en' => 'View laboratory'],
            self::LABORATORY_MANAGE => ['ar' => 'إدارة المختبر', 'en' => 'Manage laboratory'],
            self::LABORATORY_APPROVE => ['ar' => 'اعتماد نتائج المختبر', 'en' => 'Approve lab results'],
            self::RADIOLOGY_VIEW => ['ar' => 'عرض الأشعة', 'en' => 'View radiology'],
            self::RADIOLOGY_MANAGE => ['ar' => 'إدارة الأشعة', 'en' => 'Manage radiology'],
            self::BILLING_VIEW => ['ar' => 'عرض الفوترة', 'en' => 'View billing'],
            self::PAYMENTS_COLLECT => ['ar' => 'تحصيل المدفوعات', 'en' => 'Collect payments'],
            self::REFUNDS_APPROVE => ['ar' => 'اعتماد المرتجعات المالية', 'en' => 'Approve refunds'],
            self::INSURANCE_VIEW => ['ar' => 'عرض التأمين', 'en' => 'View insurance'],
            self::INSURANCE_MANAGE => ['ar' => 'إدارة التأمين', 'en' => 'Manage insurance'],
            self::REPORTS_VIEW => ['ar' => 'عرض التقارير', 'en' => 'View reports'],
            self::REPORTS_EXPORT => ['ar' => 'تصدير التقارير', 'en' => 'Export reports'],
            self::SETTINGS_MANAGE => ['ar' => 'إدارة الإعدادات', 'en' => 'Manage settings'],
            self::USERS_MANAGE => ['ar' => 'إدارة المستخدمين', 'en' => 'Manage users'],
            self::ROLES_MANAGE => ['ar' => 'إدارة الأدوار', 'en' => 'Manage roles'],
            self::BRANCHES_MANAGE => ['ar' => 'إدارة الفروع', 'en' => 'Manage branches'],
            self::AUDIT_VIEW => ['ar' => 'عرض سجل التدقيق', 'en' => 'View audit log'],
            self::ACCOUNTING_VIEW => ['ar' => 'عرض الحسابات', 'en' => 'View accounting'],
            self::ACCOUNTING_MANAGE => ['ar' => 'إدارة الحسابات', 'en' => 'Manage accounting'],
        ];
    }
}
