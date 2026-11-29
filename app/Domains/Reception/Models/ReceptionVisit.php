<?php

namespace App\Domains\Reception\Models;

use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Identity\Models\Branch;
use App\Domains\Identity\Models\Department;
use App\Domains\Identity\Models\User;
use App\Domains\Insurance\Models\InsuranceClaim;
use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Patients\Models\Patient;
use App\Domains\Scheduling\Models\QueueTicket;
use App\Domains\Services\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReceptionVisit extends Model
{
    public const KIND_REGISTRATION = 'registration';

    public const KIND_SERVICE = 'service';

    public const KIND_EXTRA = 'extra';

    protected $fillable = [
        'receipt_number',
        'registration_number',
        'kind',
        'parent_visit_id',
        'patient_id',
        'insurance_provider_id',
        'insurance_claim_id',
        'reception_shift_id',
        'reception_department_session_id',
        'branch_id',
        'department_id',
        'service_id',
        'service_code',
        'service_name_ar',
        'service_name_en',
        'service_price',
        'amount',
        'patient_amount',
        'insurance_company_amount',
        'discount_amount',
        'payment_method_id',
        'payment_splits',
        'payment_method_code',
        'payment_method_name_ar',
        'payment_method_name_en',
        'invoice_id',
        'payment_id',
        'queue_ticket_id',
        'queue_number',
        'queue_prefix',
        'queue_date',
        'collected_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'service_price' => 'decimal:2',
            'amount' => 'decimal:2',
            'patient_amount' => 'decimal:2',
            'insurance_company_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'registration_number' => 'integer',
            'queue_number' => 'integer',
            'queue_date' => 'date',
            'payment_splits' => 'array',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function queueTicket(): BelongsTo
    {
        return $this->belongsTo(QueueTicket::class);
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function parentVisit(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_visit_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(ReceptionShift::class, 'reception_shift_id');
    }

    public function departmentSession(): BelongsTo
    {
        return $this->belongsTo(ReceptionDepartmentSession::class, 'reception_department_session_id');
    }

    public function insuranceProvider(): BelongsTo
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }

    public function insuranceClaim(): BelongsTo
    {
        return $this->belongsTo(InsuranceClaim::class, 'insurance_claim_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReceptionVisitItem::class, 'reception_visit_id');
    }
}
