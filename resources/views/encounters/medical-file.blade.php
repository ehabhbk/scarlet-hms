<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1f2937; font-size: 11px; line-height: 1.6; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 13px; margin: 18px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #d1d5db; color: #7f1d1d; }
        h3 { font-size: 11px; margin: 10px 0 4px; }
        .muted { color: #6b7280; }
        .header { border-bottom: 2px solid #7f1d1d; padding-bottom: 8px; margin-bottom: 10px; }
        .grid { width: 100%; border-collapse: collapse; }
        .grid td { padding: 3px 6px; vertical-align: top; }
        .kv { width: 100%; border-collapse: collapse; }
        .kv td { border: 1px solid #e5e7eb; padding: 4px 6px; }
        .kv td.label { background: #f9fafb; color: #6b7280; width: 28%; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        table.data th { background: #f3f4f6; border: 1px solid #d1d5db; padding: 4px 6px; text-align: right; font-size: 10px; }
        table.data td { border: 1px solid #e5e7eb; padding: 4px 6px; font-size: 10px; vertical-align: top; }
        .block { border: 1px solid #e5e7eb; padding: 6px 8px; margin-bottom: 6px; white-space: pre-wrap; }
        .badge { display: inline-block; border: 1px solid #d1d5db; border-radius: 8px; padding: 0 5px; font-size: 9px; }
        .empty { color: #9ca3af; }
        .page-break { page-break-after: always; }
        .flags { color: #b45309; }
    </style>
</head>
<body>
    <div class="header">
        <h1>الملف الطبي الكامل</h1>
        <p class="muted" style="margin:0;">
            {{ $patient?->first_name_ar }} {{ $patient?->last_name_ar }}
            &nbsp;·&nbsp; رقم الملف: {{ $patient?->mrn }}
            &nbsp;·&nbsp; زيارة: {{ $encounter->encounter_number }}
            &nbsp;·&nbsp; {{ optional($encounter->started_at)->format('Y-m-d H:i') }}
        </p>
    </div>

    <h2>بيانات المريض</h2>
    <table class="kv">
        <tr>
            <td class="label">الاسم</td>
            <td>{{ $patient?->first_name_ar }} {{ $patient?->last_name_ar }}</td>
            <td class="label">رقم الملف</td>
            <td>{{ $patient?->mrn }}</td>
        </tr>
        <tr>
            <td class="label">النوع</td>
            <td>{{ $patient?->gender === 'female' ? 'أنثى' : ($patient?->gender === 'male' ? 'ذكر' : '—') }}</td>
            <td class="label">تاريخ الميلاد</td>
            <td>{{ $patient?->date_of_birth ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">الهاتف</td>
            <td>{{ $patient?->phone ?? '—' }}</td>
            <td class="label">فصيلة الدم</td>
            <td>{{ $patient?->blood_type ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">العنوان</td>
            <td colspan="3">{{ $patient?->address ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">الحساسية</td>
            <td colspan="3">
                @forelse (($patient?->allergies ?? collect())->where('status', 'active') as $allergy)
                    <span class="badge">{{ $allergy->allergen }}</span>
                @empty
                    <span class="empty">لا توجد حساسية مسجلة</span>
                @endforelse
            </td>
        </tr>
        <tr>
            <td class="label">الأمراض المزمنة</td>
            <td colspan="3">
                @forelse (($patient?->conditions ?? collect()) as $condition)
                    <span class="badge">{{ $condition->name_ar ?: $condition->name_en }}</span>
                @empty
                    <span class="empty">لا توجد أمراض مزمنة</span>
                @endforelse
            </td>
        </tr>
    </table>

    <h2>بيانات الزيارة</h2>
    <table class="kv">
        <tr>
            <td class="label">رقم الزيارة</td>
            <td>{{ $encounter->encounter_number }}</td>
            <td class="label">النوع</td>
            <td>{{ $encounter->type }}</td>
        </tr>
        <tr>
            <td class="label">القسم</td>
            <td>{{ $encounter->department?->name_ar ?? '—' }}</td>
            <td class="label">الطبيب</td>
            <td>{{ $encounter->doctor?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">الممرض</td>
            <td>{{ $encounter->nurse?->name ?? '—' }}</td>
            <td class="label">الحالة</td>
            <td>{{ $encounter->isSigned() ? 'موقعة' : $encounter->status }}</td>
        </tr>
        <tr>
            <td class="label">الفرع</td>
            <td>{{ $encounter->branch?->name_ar ?? '—' }}</td>
            <td class="label">وقت التوقيع</td>
            <td>{{ optional($encounter->signed_at)->format('Y-m-d H:i') ?? '—' }}</td>
        </tr>
    </table>

    @php($history = $encounter->history_data ?? [])
    <h2>التاريخ المرضي</h2>
    <table class="kv">
        <tr><td class="label">الشكوى الحالية</td><td colspan="3">{{ ($history['current_complaint'] ?? null) ?: ($encounter->chief_complaint ?: '—') }}</td></tr>
        <tr><td class="label">مكان الألم</td><td>{{ data_get($history, 'current_illness.pain_location', '—') }}</td><td class="label">انتشار الألم</td><td>{{ data_get($history, 'current_illness.spread', '—') }}</td></tr>
        <tr><td class="label">أعراض مصاحبة</td><td>{{ data_get($history, 'current_illness.accompanying_symptoms', '—') }}</td><td class="label">نمط التكرار</td><td>{{ data_get($history, 'current_illness.repetition', '—') }}</td></tr>
        <tr><td class="label">عوامل مشددة</td><td>{{ data_get($history, 'current_illness.aggravating_factors', '—') }}</td><td class="label">عوامل مخففة</td><td>{{ data_get($history, 'current_illness.relieving_factors', '—') }}</td></tr>
        <tr><td class="label">مدى الألم</td><td colspan="3">{{ data_get($history, 'current_illness.pain_extent', '—') }}</td></tr>
        <tr><td class="label">التاريخ المرضي السابق</td><td colspan="3">{{ data_get($history, 'previous_illness', '—') }}</td></tr>
        <tr><td class="label">الجراحات السابقة</td><td colspan="3">{{ data_get($history, 'surgical_history.previous_surgeries', '—') }}</td></tr>
        <tr><td class="label">التنويم السابق</td><td colspan="3">{{ data_get($history, 'surgical_history.previous_hospitalization', '—') }}</td></tr>
        <tr><td class="label">التطعيمات</td><td colspan="3">{{ data_get($history, 'surgical_history.vaccinations', '—') }}</td></tr>
        <tr><td class="label">تاريخ الأدوية</td><td colspan="3">{{ data_get($history, 'drug_history', '—') }}</td></tr>
        <tr><td class="label">التاريخ العائلي</td><td colspan="3">{{ data_get($history, 'family_history', '—') }}</td></tr>
        <tr><td class="label">التاريخ الاجتماعي</td><td colspan="3">{{ data_get($history, 'social_history', '—') }}</td></tr>
    </table>

    <h2>الفحص السريري</h2>
    <table class="kv">
        <tr><td class="label">الشكوى الرئيسية</td><td colspan="3">{{ $encounter->chief_complaint ?: '—' }}</td></tr>
        <tr><td class="label">التاريخ المرضي</td><td colspan="3">{{ $encounter->history ?: '—' }}</td></tr>
        <tr><td class="label">الفحص</td><td colspan="3">{{ $encounter->examination ?: '—' }}</td></tr>
        <tr><td class="label">التقييم</td><td colspan="3">{{ $encounter->assessment ?: '—' }}</td></tr>
        <tr><td class="label">الخطة</td><td colspan="3">{{ $encounter->plan ?: '—' }}</td></tr>
        <tr><td class="label">المصير</td><td colspan="3">{{ $encounter->disposition ?: '—' }}</td></tr>
    </table>

    <h2>العلامات الحيوية</h2>
    <table class="data">
        <thead>
            <tr>
                <th>التاريخ</th><th>الحرارة</th><th>النبض</th><th>التنفس</th>
                <th>الضغط</th><th>الأكسجين</th><th>الوزن</th><th>الطول</th>
                <th>الألم</th><th>المسجل</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($patientVitals as $vital)
                <tr>
                    <td>{{ optional($vital->recorded_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ $vital->temperature_c ?? '—' }}</td>
                    <td>{{ $vital->heart_rate ?? '—' }}</td>
                    <td>{{ $vital->respiratory_rate ?? '—' }}</td>
                    <td>{{ $vital->systolic_bp && $vital->diastolic_bp ? $vital->systolic_bp.'/'.$vital->diastolic_bp : '—' }}</td>
                    <td>{{ $vital->oxygen_saturation ?? '—' }}</td>
                    <td>{{ $vital->weight_kg ?? '—' }}</td>
                    <td>{{ $vital->height_cm ?? '—' }}</td>
                    <td>{{ $vital->pain_score ?? '—' }}</td>
                    <td>{{ $vital->recordedBy?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="empty">لا توجد علامات حيوية مسجلة</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>التشخيصات</h2>
    <table class="data">
        <thead><tr><th>التشخيص</th><th>ICD-10</th><th>النوع</th><th>اليقين</th><th>الطبيب</th></tr></thead>
        <tbody>
            @forelse ($encounter->diagnoses as $diagnosis)
                <tr>
                    <td>{{ $diagnosis->name_ar ?: $diagnosis->name_en }}</td>
                    <td>{{ $diagnosis->icd10_code ?? '—' }}</td>
                    <td>{{ $diagnosis->type }}</td>
                    <td>{{ $diagnosis->certainty }}</td>
                    <td>{{ $diagnosis->diagnosedBy?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">لا توجد تشخيصات</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>الملاحظات السريرية</h2>
    @forelse ($encounter->clinicalNotes as $note)
        <div class="block">
            <strong>{{ $note->type }}</strong> — {{ $note->author?->name ?? '—' }}
            ({{ optional($note->created_at)->format('Y-m-d H:i') }})
            <br>{{ $note->content }}
        </div>
    @empty
        <p class="empty">لا توجد ملاحظات</p>
    @endforelse

    <h2>المختبر</h2>
    @forelse ($labOrders as $order)
        <h3>{{ $order->order_number }} — {{ $order->status }}</h3>
        <table class="data">
            <thead><tr><th>الفحص</th><th>النتيجة</th><th>الوحدة</th><th>الحالة</th></tr></thead>
            <tbody>
                @foreach ($order->items as $item)
                    <tr>
                        <td>{{ $item->test?->name_ar ?: $item->test?->name_en ?: '—' }}</td>
                        <td>{{ $item->result_value ?? '—' }}</td>
                        <td>{{ $item->result_unit ?? $item->test?->unit ?? '—' }}</td>
                        <td>{{ $item->status }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="empty">لا توجد طلبات مختبر</p>
    @endforelse

    <h2>الخدمات والمدفوعات</h2>
    @forelse ($visits as $visit)
        @if ($visit->items->isNotEmpty())
            <h3>إيصال {{ $visit->receipt_number }} — {{ optional($visit->created_at)->format('Y-m-d H:i') }}</h3>
            <table class="data">
                <thead><tr><th>الصنف</th><th>النوع</th><th>السعر</th><th>المدفوع</th><th>الطبيب</th></tr></thead>
                <tbody>
                    @foreach ($visit->items as $item)
                        <tr>
                            <td>{{ $item->name_ar ?: $item->name_en }}</td>
                            <td>{{ $item->type }}</td>
                            <td>{{ $item->price }}</td>
                            <td>{{ $item->paid_amount }}</td>
                            <td>{{ $item->doctor?->name ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @empty
        <p class="empty">لا توجد خدمات</p>
    @endforelse

    <h2>الأشعة</h2>
    @forelse ($radiologyOrders as $order)
        <div class="block">
            <strong>{{ $order->order_number }}</strong> — {{ $order->study_description }} ({{ $order->status }})
            @if ($order->study?->name_ar) <span class="muted">· {{ $order->study->name_ar }}</span> @endif
            @if ($order->reporter) <span class="muted">· {{ $order->reporter->name }}</span> @endif
            <br>{!! nl2br(e($order->report ?: 'لا يوجد تقرير')) !!}
            @if ($order->images->isNotEmpty())
                <br><span class="muted">عدد الصور: {{ $order->images->count() }}</span>
            @endif
        </div>
    @empty
        <p class="empty">لا توجد طلبات أشعة</p>
    @endforelse

    <h2>العلاجات</h2>
    @forelse ($prescriptions as $prescription)
        <h3>{{ $prescription->prescription_number }} — {{ $prescription->status }}</h3>
        <table class="data">
            <thead><tr><th>الدواء</th><th>الجرعة</th><th>التكرار</th><th>المدة</th><th>الكمية</th></tr></thead>
            <tbody>
                @foreach ($prescription->items as $item)
                    <tr>
                        <td>{{ $item->medication?->name_ar ?: $item->medication?->name_en ?: '—' }}</td>
                        <td>{{ $item->dosage ?? '—' }}</td>
                        <td>{{ $item->frequency ?? '—' }}</td>
                        <td>{{ $item->duration ?? '—' }}</td>
                        <td>{{ $item->quantity ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="empty">لا توجد علاجات</p>
    @endforelse

    <h2>المواعيد</h2>
    <table class="data">
        <thead><tr><th>رقم الموعد</th><th>التاريخ</th><th>الطبيب</th><th>القسم</th><th>الحالة</th></tr></thead>
        <tbody>
            @forelse ($appointments as $appointment)
                <tr>
                    <td>{{ $appointment->appointment_number }}</td>
                    <td>{{ optional($appointment->scheduled_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ $appointment->doctor?->name ?? '—' }}</td>
                    <td>{{ $appointment->department?->name_ar ?? '—' }}</td>
                    <td>{{ $appointment->status }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">لا توجد مواعيد</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>الزيارات السابقة</h2>
    <table class="data">
        <thead><tr><th>رقم الزيارة</th><th>التاريخ</th><th>القسم</th><th>الطبيب</th><th>الحالة</th></tr></thead>
        <tbody>
            @forelse ($previousEncounters as $previous)
                <tr>
                    <td>{{ $previous->encounter_number }}</td>
                    <td>{{ optional($previous->started_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ $previous->department?->name_ar ?? '—' }}</td>
                    <td>{{ $previous->doctor?->name ?? '—' }}</td>
                    <td>{{ $previous->isSigned() ? 'موقعة' : $previous->status }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">لا توجد زيارات سابقة</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
