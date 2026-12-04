<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>الملف الطبي - {{ $encounter->encounter_number }}</title>
    <style>
        @page {
            margin: 16mm 13mm 22mm 13mm;
            footer: html_footer;
        }

        * {
            font-family: xbriyaz, dejavusans, sans-serif;
        }

        body {
            color: #1f2937;
            font-size: 10.5px;
            line-height: 1.75;
            direction: rtl;
            text-align: right;
            margin: 0;
        }

        h1, h2, h3, h4, p {
            margin: 0;
        }

        h2 {
            font-size: 12.5px;
            color: #7f1d1d;
            border-bottom: 1.5px solid #b91c1c;
            padding-bottom: 3px;
            margin: 16px 0 7px;
        }

        h3 {
            font-size: 11px;
            color: #374151;
            margin: 10px 0 4px;
        }

        .muted { color: #6b7280; }
        .empty { color: #9ca3af; }
        .small { font-size: 9px; }

        .brand {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 3px solid #7f1d1d;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }

        .brand td {
            vertical-align: middle;
            padding: 0 6px;
        }

        .brand .logo {
            width: 24mm;
        }

        .brand .logo img {
            max-width: 22mm;
            max-height: 20mm;
        }

        .brand .identity {
            text-align: right;
        }

        .brand .hospital-name {
            font-size: 18px;
            font-weight: bold;
            color: #7f1d1d;
            line-height: 1.3;
        }

        .brand .hospital-name-en {
            font-size: 10px;
            color: #6b7280;
            direction: ltr;
            text-align: right;
        }

        .brand .tagline {
            font-size: 9.5px;
            color: #4b5563;
        }

        .brand .contact {
            font-size: 9px;
            color: #6b7280;
            direction: ltr;
            text-align: left;
        }

        .document-title {
            text-align: center;
            margin: 6px 0 10px;
        }

        .document-title .title {
            display: inline-block;
            background: #7f1d1d;
            color: #ffffff;
            font-size: 13px;
            font-weight: bold;
            padding: 4px 22px;
            border-radius: 14px;
        }

        .document-title .meta {
            margin-top: 4px;
            font-size: 9.5px;
            color: #6b7280;
        }

        .section-title {
            background: #fef2f2;
            border-right: 4px solid #b91c1c;
            color: #7f1d1d;
            font-size: 11.5px;
            font-weight: bold;
            padding: 4px 8px;
            margin: 14px 0 6px;
        }

        table.kv {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }

        table.kv td {
            border: 1px solid #e5e7eb;
            padding: 4px 7px;
            vertical-align: top;
            font-size: 10px;
        }

        table.kv td.label {
            background: #f9fafb;
            color: #4b5563;
            font-weight: bold;
            width: 22%;
            white-space: nowrap;
        }

        table.data {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 7px;
        }

        table.data th {
            background: #7f1d1d;
            color: #ffffff;
            border: 1px solid #7f1d1d;
            padding: 4px 6px;
            text-align: right;
            font-size: 9.5px;
            font-weight: bold;
        }

        table.data td {
            border: 1px solid #e5e7eb;
            padding: 4px 6px;
            font-size: 9.5px;
            vertical-align: top;
        }

        table.data tr:nth-child(even) td {
            background: #fafafa;
        }

        .block {
            border: 1px solid #e5e7eb;
            border-right: 3px solid #d1d5db;
            background: #fcfcfc;
            padding: 6px 9px;
            margin-bottom: 6px;
            white-space: pre-wrap;
            font-size: 10px;
        }

        .badge {
            display: inline-block;
            border: 1px solid #e5e7eb;
            background: #f9fafb;
            border-radius: 9px;
            padding: 1px 7px;
            margin: 1px 2px;
            font-size: 9px;
            color: #374151;
        }

        .badge-danger {
            background: #fef2f2;
            border-color: #fecaca;
            color: #991b1b;
        }

        .note {
            border: 1px solid #e5e7eb;
            border-radius: 5px;
            padding: 6px 9px;
            margin-bottom: 6px;
        }

        .note .note-head {
            font-size: 9.5px;
            color: #6b7280;
            margin-bottom: 3px;
        }

        .signature {
            margin-top: 22px;
            width: 100%;
            border-collapse: collapse;
        }

        .signature td {
            width: 33%;
            padding-top: 24px;
            border-top: 1px solid #d1d5db;
            text-align: center;
            font-size: 9.5px;
            color: #6b7280;
        }

        .page-break {
            page-break-before: always;
        }

        table.lab-result td.value {
            font-weight: bold;
            color: #111827;
        }

        .flag-high { color: #b91c1c; font-weight: bold; }
        .flag-low { color: #1d4ed8; font-weight: bold; }
    </style>
</head>
<body>
    <htmlpagefooter name="footer">
        <table width="100%" style="border-top: 1px solid #d1d5db; padding-top: 4px; font-size: 8.5px; color: #6b7280;">
            <tr>
                <td style="text-align: right;">{{ $settings['hospital_name_ar'] ?? 'المستشفى' }} — ملف طبي إلكتروني</td>
                <td style="text-align: center;">صفحة {PAGENO} من {nbpg}</td>
                <td style="text-align: left; direction: ltr;">{{ $encounter->encounter_number }} · {{ optional($encounter->started_at)->format('Y-m-d H:i') }}</td>
            </tr>
        </table>
    </htmlpagefooter>

    <table class="brand">
        <tr>
            @if ($logo)
                <td class="logo" style="text-align: center;">
                    <img src="{{ $logo }}" alt="logo">
                </td>
            @endif
            <td class="identity">
                <div class="hospital-name">{{ $settings['hospital_name_ar'] ?? 'المستشفى' }}</div>
                @if (! empty($settings['hospital_name_en']))
                    <div class="hospital-name-en">{{ $settings['hospital_name_en'] }}</div>
                @endif
                @if (! empty($settings['brand_tagline_ar']))
                    <div class="tagline">{{ $settings['brand_tagline_ar'] }}</div>
                @endif
                @if (! empty($settings['hospital_address_ar']))
                    <div class="tagline">{{ $settings['hospital_address_ar'] }}</div>
                @endif
            </td>
            <td class="contact" style="width: 38mm;">
                @if (! empty($settings['hospital_phone']))
                    <div>{{ $settings['hospital_phone'] }}</div>
                @endif
                @if (! empty($settings['hospital_email']))
                    <div>{{ $settings['hospital_email'] }}</div>
                @endif
                @if (! empty($settings['hospital_address_en']))
                    <div>{{ $settings['hospital_address_en'] }}</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="document-title">
        <span class="title">الملف الطبي الكامل</span>
        <div class="meta">
            رقم الزيارة: {{ $encounter->encounter_number }}
            &nbsp;·&nbsp; تاريخ الإصدار: {{ now()->format('Y-m-d H:i') }}
            @if ($encounter->isSigned())
                &nbsp;·&nbsp; زيارة موقعة
            @endif
        </div>
    </div>

    <div class="section-title">بيانات المريض</div>
    <table class="kv">
        <tr>
            <td class="label">الاسم بالكامل</td>
            <td colspan="3">{{ trim(($patient?->first_name_ar ?? '') . ' ' . ($patient?->last_name_ar ?? '')) ?: ($patient?->first_name_en . ' ' . $patient?->last_name_en) ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">رقم الملف</td>
            <td>{{ $patient?->mrn ?? '—' }}</td>
            <td class="label">النوع</td>
            <td>{{ $patient?->gender === 'female' ? 'أنثى' : ($patient?->gender === 'male' ? 'ذكر' : '—') }}</td>
        </tr>
        <tr>
            <td class="label">تاريخ الميلاد</td>
            <td>{{ optional($patient?->date_of_birth)->format('Y-m-d') ?? '—' }}</td>
            <td class="label">العمر</td>
            <td>{{ $patient?->age !== null ? $patient->age . ' سنة' : '—' }}</td>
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
            <td class="label">الحساسية المسجلة</td>
            <td colspan="3">
                @forelse (($patient?->allergies ?? collect())->where('status', 'active') as $allergy)
                    <span class="badge badge-danger">{{ $allergy->allergen }}</span>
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
                    <span class="empty">لا توجد أمراض مزمنة مسجلة</span>
                @endforelse
            </td>
        </tr>
        @php($insurance = $patient?->insurances?->firstWhere('status', 'active'))
        @if ($insurance)
            <tr>
                <td class="label">التأمين</td>
                <td>{{ $insurance->provider?->name ?? '—' }}</td>
                <td class="label">رقم البوليصة</td>
                <td>{{ $insurance->policy_number ?? '—' }}</td>
            </tr>
        @endif
    </table>

    <div class="section-title">بيانات الزيارة</div>
    <table class="kv">
        <tr>
            <td class="label">رقم الزيارة</td>
            <td>{{ $encounter->encounter_number }}</td>
            <td class="label">نوع الزيارة</td>
            <td>{{ $encounter->type }}</td>
        </tr>
        <tr>
            <td class="label">القسم</td>
            <td>{{ $encounter->department?->name_ar ?? '—' }}</td>
            <td class="label">الطبيب المعالج</td>
            <td>{{ $encounter->doctor?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">الممرض</td>
            <td>{{ $encounter->nurse?->name ?? '—' }}</td>
            <td class="label">الفرع</td>
            <td>{{ $encounter->branch?->name_ar ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">وقت البدء</td>
            <td>{{ optional($encounter->started_at)->format('Y-m-d H:i') ?? '—' }}</td>
            <td class="label">وقت الانتهاء</td>
            <td>{{ optional($encounter->ended_at)->format('Y-m-d H:i') ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">الحالة</td>
            <td>{{ $encounter->isSigned() ? 'موقعة' : $encounter->status }}</td>
            <td class="label">وقت التوقيع</td>
            <td>{{ optional($encounter->signed_at)->format('Y-m-d H:i') ?? '—' }}</td>
        </tr>
    </table>

    @php($history = $encounter->history_data ?? [])
    @php($examination = $encounter->examination_data ?? [])
    <div class="section-title">التاريخ المرضي</div>
    <table class="kv">
        <tr>
            <td class="label">الشكوى الحالية</td>
            <td colspan="3">{{ ($history['current_complaint'] ?? null) ?: ($encounter->chief_complaint ?: '—') }}</td>
        </tr>
        <tr>
            <td class="label">مكان الألم</td>
            <td>{{ data_get($history, 'current_illness.pain_location', '—') ?: '—' }}</td>
            <td class="label">انتشار الألم</td>
            <td>{{ data_get($history, 'current_illness.spread', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">أعراض مصاحبة</td>
            <td>{{ data_get($history, 'current_illness.accompanying_symptoms', '—') ?: '—' }}</td>
            <td class="label">نمط التكرار</td>
            <td>{{ data_get($history, 'current_illness.repetition', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">عوامل مشددة</td>
            <td>{{ data_get($history, 'current_illness.aggravating_factors', '—') ?: '—' }}</td>
            <td class="label">عوامل مخففة</td>
            <td>{{ data_get($history, 'current_illness.relieving_factors', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">مدى الألم</td>
            <td colspan="3">{{ data_get($history, 'current_illness.pain_extent', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">التاريخ المرضي السابق</td>
            <td colspan="3">{{ data_get($history, 'previous_illness', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">الأمراض المزمنة</td>
            <td colspan="3">{{ data_get($history, 'surgical_history.chronic_diseases', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">الجراحات السابقة</td>
            <td colspan="3">{{ data_get($history, 'surgical_history.previous_surgeries', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">التنويم السابق</td>
            <td colspan="3">{{ data_get($history, 'surgical_history.previous_hospitalization', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">التطعيمات</td>
            <td colspan="3">{{ data_get($history, 'surgical_history.vaccinations', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">تاريخ الأدوية السابق</td>
            <td colspan="3">{{ data_get($history, 'drug_history', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">الحساسية الدوائية</td>
            <td colspan="3">{{ data_get($history, 'allergies', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">التاريخ العائلي</td>
            <td colspan="3">{{ data_get($history, 'family_history', '—') ?: '—' }}</td>
        </tr>
        <tr>
            <td class="label">التاريخ الاجتماعي</td>
            <td colspan="3">{{ data_get($history, 'social_history', '—') ?: '—' }}</td>
        </tr>
    </table>

    <div class="section-title">الفحص السريري</div>
    <table class="kv">
        <tr><td class="label">المظهر العام</td><td colspan="3">{{ data_get($examination, 'general_appearance') ?: '—' }}</td></tr>
        <tr><td class="label">الجلد</td><td colspan="3">{{ data_get($examination, 'skin') ?: '—' }}</td></tr>
        <tr><td class="label">الرأس والرقبة</td><td colspan="3">{{ data_get($examination, 'head_neck') ?: '—' }}</td></tr>
        <tr><td class="label">العينان</td><td colspan="3">{{ data_get($examination, 'eyes') ?: '—' }}</td></tr>
        <tr><td class="label">الأذن والأنف والحنجرة</td><td colspan="3">{{ data_get($examination, 'ent') ?: '—' }}</td></tr>
        <tr><td class="label">الصدر والرئتان (بالسماعة)</td><td colspan="3">{{ data_get($examination, 'chest') ?: '—' }}</td></tr>
        <tr><td class="label">القلب والدورة الدموية (بالسماعة)</td><td colspan="3">{{ data_get($examination, 'heart') ?: '—' }}</td></tr>
        <tr><td class="label">البطن</td><td colspan="3">{{ data_get($examination, 'abdomen') ?: '—' }}</td></tr>
        <tr><td class="label">الأطراف والمفاصل</td><td colspan="3">{{ data_get($examination, 'extremities') ?: '—' }}</td></tr>
        <tr><td class="label">الفحص العصبي</td><td colspan="3">{{ data_get($examination, 'neurological') ?: '—' }}</td></tr>
        <tr><td class="label">ملاحظات الفحص</td><td colspan="3">{{ data_get($examination, 'notes') ?: '—' }}</td></tr>
    </table>

    <div class="section-title">التقييم والخطة</div>
    <table class="kv">
        <tr><td class="label">التاريخ المرضي</td><td colspan="3">{{ $encounter->history ?: '—' }}</td></tr>
        <tr><td class="label">الفحص</td><td colspan="3">{{ $encounter->examination ?: '—' }}</td></tr>
        <tr><td class="label">التقييم</td><td colspan="3">{{ $encounter->assessment ?: '—' }}</td></tr>
        <tr><td class="label">الخطة العلاجية</td><td colspan="3">{{ $encounter->plan ?: '—' }}</td></tr>
        <tr><td class="label">المصير</td><td colspan="3">{{ $encounter->disposition ?: '—' }}</td></tr>
    </table>

    <div class="section-title">العلامات الحيوية</div>
    <table class="data">
        <thead>
            <tr>
                <th>التاريخ</th>
                <th>الحرارة</th>
                <th>النبض</th>
                <th>التنفس</th>
                <th>الضغط</th>
                <th>الأكسجين</th>
                <th>الوزن</th>
                <th>الطول</th>
                <th>الألم</th>
                <th>المسجل</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($patientVitals as $vital)
                <tr>
                    <td>{{ optional($vital->recorded_at)->format('Y-m-d H:i') }}</td>
                    <td>{{ $vital->temperature_c ?? '—' }}</td>
                    <td>{{ $vital->heart_rate ?? '—' }}</td>
                    <td>{{ $vital->respiratory_rate ?? '—' }}</td>
                    <td>{{ $vital->systolic_bp && $vital->diastolic_bp ? $vital->systolic_bp . '/' . $vital->diastolic_bp : '—' }}</td>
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

    <div class="section-title">التشخيصات</div>
    <table class="data">
        <thead>
            <tr><th>التشخيص</th><th>ICD-10</th><th>النوع</th><th>اليقين</th><th>الطبيب</th></tr>
        </thead>
        <tbody>
            @forelse ($encounter->diagnoses as $diagnosis)
                <tr>
                    <td>{{ $diagnosis->name_ar ?: $diagnosis->name_en }}</td>
                    <td>{{ $diagnosis->icd10_code ?? '—' }}</td>
                    <td>{{ $diagnosis->type === 'primary' ? 'رئيسي' : 'ثانوي' }}</td>
                    <td>{{ $diagnosis->certainty === 'confirmed' ? 'مؤكد' : ($diagnosis->certainty === 'rule_out' ? 'مستبعد' : 'محتمل') }}</td>
                    <td>{{ $diagnosis->diagnosedBy?->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">لا توجد تشخيصات</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">الملاحظات السريرية</div>
    @forelse ($encounter->clinicalNotes as $note)
        <div class="note">
            <div class="note-head">
                <strong>{{ $note->type }}</strong>
                — {{ $note->author?->name ?? '—' }}
                · {{ optional($note->created_at)->format('Y-m-d H:i') }}
                · {{ $note->is_signed ? 'موقعة' : 'مسودة' }}
            </div>
            <div style="white-space: pre-wrap;">{{ $note->content }}</div>
        </div>
    @empty
        <p class="empty">لا توجد ملاحظات سريرية</p>
    @endforelse

    <div class="section-title">نتائج المختبر</div>
    @forelse ($labOrders as $order)
        <h3>{{ $order->order_number }} — {{ $order->status }} — {{ optional($order->ordered_at)->format('Y-m-d H:i') }}</h3>
        <table class="data lab-result">
            <thead><tr><th>الفحص</th><th>النتيجة</th><th>الوحدة</th><th>المعدل الطبيعي</th><th>التنبيه</th><th>الحالة</th></tr></thead>
            <tbody>
                @foreach ($order->items as $item)
                    <tr>
                        <td>{{ $item->test?->name_ar ?: $item->test?->name_en ?: '—' }}</td>
                        <td class="value">{{ $item->result_value ?? '—' }}</td>
                        <td>{{ $item->result_unit ?? $item->test?->unit ?? '—' }}</td>
                        <td>{{ $item->test?->reference_range ?? '—' }}</td>
                        <td class="{{ $item->flag === 'high' ? 'flag-high' : ($item->flag === 'low' ? 'flag-low' : '') }}">{{ $item->flag ?: '—' }}</td>
                        <td>{{ $item->status }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="empty">لا توجد طلبات مختبر لهذه الزيارة</p>
    @endforelse

    <div class="section-title">الخدمات والمدفوعات</div>
    @forelse ($visits as $visit)
        @if ($visit->items->isNotEmpty())
            <h3>إيصال {{ $visit->receipt_number }} — {{ optional($visit->created_at)->format('Y-m-d H:i') }}</h3>
            <table class="data">
                <thead><tr><th>الصنف</th><th>النوع</th><th>الكمية</th><th>السعر</th><th>المدفوع</th><th>الطبيب</th></tr></thead>
                <tbody>
                    @foreach ($visit->items as $item)
                        <tr>
                            <td>{{ $item->name_ar ?: $item->name_en }}</td>
                            <td>{{ $item->type }}</td>
                            <td>{{ $item->quantity ?? 1 }}</td>
                            <td>{{ $item->price }}</td>
                            <td>{{ $item->paid_amount }}</td>
                            <td>{{ $item->doctor?->name ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @empty
        <p class="empty">لا توجد خدمات مسجلة</p>
    @endforelse

    <div class="section-title">الأشعة</div>
    @forelse ($radiologyOrders as $order)
        <div class="block">
            <strong>{{ $order->order_number }}</strong>
            — {{ $order->study_description }}
            ({{ $order->status }})
            @if ($order->study?->name_ar) · {{ $order->study->name_ar }} @endif
            @if ($order->reporter) · {{ $order->reporter->name }} @endif
            <br>{!! nl2br(e($order->report ?: 'لا يوجد تقرير')) !!}
            @if ($order->images->isNotEmpty())
                <br><span class="muted">عدد الصور: {{ $order->images->count() }}</span>
            @endif
        </div>
    @empty
        <p class="empty">لا توجد طلبات أشعة لهذه الزيارة</p>
    @endforelse

    <div class="section-title">العلاجات الموصوفة</div>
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
        <p class="empty">لا توجد علاجات موصوفة</p>
    @endforelse

    <div class="section-title">المواعيد</div>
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

    <div class="section-title">الزيارات السابقة</div>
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

    <table class="signature">
        <tr>
            <td>الطبيب المعالج<br>{{ $encounter->doctor?->name ?? '—' }}</td>
            <td>الممرض<br>{{ $encounter->nurse?->name ?? '—' }}</td>
            <td>الختم والتوقيع</td>
        </tr>
    </table>

    <p class="small muted" style="margin-top: 10px; text-align: center;">
        هذا الملف الطبي صادر إلكترونياً من نظام {{ $settings['hospital_name_ar'] ?? 'المستشفى' }} — {{ now()->format('Y-m-d H:i') }}
    </p>
</body>
</html>
