<?php

namespace Database\Seeders;

use App\Domains\Accounting\Models\Account;
use App\Domains\HumanResources\Models\Employee;
use App\Domains\Identity\Models\Branch;
use App\Domains\Identity\Models\Role;
use App\Domains\Identity\Models\User;
use App\Domains\Laboratory\Models\LabDevice;
use App\Domains\Laboratory\Models\LabOrder;
use App\Domains\Laboratory\Models\LabOrderItem;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Laboratory\Models\LabTestParameter;
use App\Domains\Patients\Models\Patient;
use App\Domains\Radiology\Models\RadiologyDevice;
use App\Domains\Radiology\Models\RadiologyOrder;
use App\Domains\Radiology\Models\RadiologyStudy;
use App\Domains\Services\Models\Service;
use App\Support\Sequences\SequenceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class CatalogSeeder extends Seeder
{
    public function __construct(private readonly SequenceService $sequences) {}

    public function run(): void
    {
        $this->seedLabTests();
        $this->seedDevices();
        $this->seedRadiologyStudies();
        $this->seedRadiologyDevices();
        $this->seedServices();
        $this->seedStaff();
        $this->seedPendingLabSamples();
        $this->seedPendingRadiologyOrders();
    }

    private function seedLabTests(): void
    {
        $p = static fn (string $code, string $name, ?string $unit = null, ?string $range = null, ?string $default = null): array =>
            [$code, $name, $name, $unit, $range, $default];

        $test = static fn (string $name, string $category, ?string $unit = null, ?string $range = null, int $price = 100, array $parameters = [], ?string $default = null): array => [
            'name_ar' => $name,
            'name_en' => $name,
            'category' => $category,
            'unit' => $unit,
            'reference_range' => $range,
            'default_value' => $default,
            'price' => $price,
            'parameters' => $parameters,
        ];

        $catalog = [
            'CBC' => $test('Complete Blood Count', 'hematology', null, null, 350, [
                $p('WBC', 'White Blood Cells', '10^9/L', '4.0 - 11.0', '7.0'),
                $p('RBC', 'Red Blood Cells', '10^12/L', '4.5 - 5.5', '4.8'),
                $p('HB', 'Hemoglobin', 'g/dL', '12.0 - 16.0', '13.0'),
                $p('HCT', 'Hematocrit', '%', '36 - 48', '42'),
                $p('MCV', 'Mean Corpuscular Volume', 'fL', '80 - 100', '90'),
                $p('MCH', 'Mean Corpuscular Hemoglobin', 'pg', '27 - 33', '30'),
                $p('MCHC', 'Mean Corpuscular Hemoglobin Concentration', 'g/dL', '32 - 36', '34'),
                $p('RDW', 'Red Cell Distribution Width', '%', '11.5 - 14.5', '13'),
                $p('PLT', 'Platelets', '10^9/L', '150 - 400', '250'),
                $p('MPV', 'Mean Platelet Volume', 'fL', '7 - 11', '9'),
                $p('NEUT', 'Neutrophils', '%', '40 - 70', '55'),
                $p('LYMPH', 'Lymphocytes', '%', '20 - 45', '32'),
                $p('MONO', 'Monocytes', '%', '2 - 10', '5'),
                $p('EOS', 'Eosinophils', '%', '1 - 4', '2'),
                $p('BASO', 'Basophils', '%', '0 - 1', '0'),
            ]),
            'DIFF' => $test('Differential White Cell Count', 'hematology', '%', null, 180, [
                $p('NEUTABS', 'Absolute Neutrophils', '10^9/L', '1.8 - 7.7', '4.0'),
                $p('LYMPHABS', 'Absolute Lymphocytes', '10^9/L', '1.0 - 4.8', '2.5'),
                $p('MONOABS', 'Absolute Monocytes', '10^9/L', '0.1 - 0.8', '0.4'),
                $p('EOSABS', 'Absolute Eosinophils', '10^9/L', '0.0 - 0.5', '0.2'),
                $p('BASOABS', 'Absolute Basophils', '10^9/L', '0.0 - 0.1', '0.0'),
            ]),
            'RETIC' => $test('Reticulocyte Count', 'hematology', '%', '0.5 - 2.5', 220, [
                $p('RETIC', 'Reticulocytes', '%', '0.5 - 2.5', '1.2'),
                $p('RPI', 'Reticulocyte Production Index', 'index', '0.5 - 2.5', '1.0'),
            ]),
            'ESR' => $test('Erythrocyte Sedimentation Rate', 'hematology', 'mm/h', '0 - 20', 100, [
                $p('ESR1', 'ESR 1st hour', 'mm/h', '0 - 20', '8'),
                $p('ESR2', 'ESR 2nd hour', 'mm/h', '0 - 45', '16'),
            ]),
            'GLU' => $test('Blood Glucose', 'chemistry', 'mg/dL', '70 - 110', 120, [
                $p('GLU', 'Glucose', 'mg/dL', '70 - 110', '90'),
            ], '90'),
            'GLUF' => $test('Fasting Blood Glucose', 'chemistry', 'mg/dL', '70 - 100', 130, [
                $p('FBS', 'Fasting Blood Sugar', 'mg/dL', '70 - 100', '85'),
            ], '85'),
            'GLUR' => $test('Random Blood Glucose', 'chemistry', 'mg/dL', '70 - 140', 120, [
                $p('RBS', 'Random Blood Sugar', 'mg/dL', '70 - 140', '110'),
            ], '110'),
            'HBA1C' => $test('Glycated Hemoglobin HbA1c', 'chemistry', '%', '4.0 - 5.6', 380, [
                $p('HBA1C', 'HbA1c', '%', '4.0 - 5.6', '5.0'),
                $p('EAG', 'Estimated Average Glucose', 'mg/dL', '70 - 120', '95'),
            ]),
            'UREA' => $test('Urea', 'chemistry', 'mg/dL', '15 - 45', 130, [
                $p('UREA', 'Urea', 'mg/dL', '15 - 45', '28'),
            ], '28'),
            'CREA' => $test('Creatinine', 'chemistry', 'mg/dL', '0.6 - 1.3', 150, [
                $p('CREA', 'Creatinine', 'mg/dL', '0.6 - 1.3', '0.9'),
            ], '0.9'),
            'BUN' => $test('Blood Urea Nitrogen', 'chemistry', 'mg/dL', '7 - 20', 140, [
                $p('BUN', 'Blood Urea Nitrogen', 'mg/dL', '7 - 20', '13'),
            ]),
            'UA' => $test('Uric Acid', 'chemistry', 'mg/dL', '3.5 - 7.2', 150, [
                $p('URIC', 'Uric Acid', 'mg/dL', '3.5 - 7.2', '5.0'),
            ]),
            'RFT' => $test('Renal Function Test', 'chemistry', null, null, 520, [
                $p('UREA', 'Urea', 'mg/dL', '15 - 45', '28'),
                $p('CREA', 'Creatinine', 'mg/dL', '0.6 - 1.3', '0.9'),
                $p('BUN', 'Blood Urea Nitrogen', 'mg/dL', '7 - 20', '13'),
                $p('URIC', 'Uric Acid', 'mg/dL', '3.5 - 7.2', '5.0'),
                $p('NA', 'Sodium', 'mmol/L', '135 - 145', '140'),
                $p('K', 'Potassium', 'mmol/L', '3.5 - 5.1', '4.2'),
                $p('CL', 'Chloride', 'mmol/L', '98 - 107', '102'),
                $p('HCO3', 'Bicarbonate', 'mmol/L', '22 - 29', '25'),
                $p('CA', 'Calcium', 'mg/dL', '8.5 - 10.5', '9.4'),
                $p('PO4', 'Phosphate', 'mg/dL', '2.5 - 4.5', '3.4'),
                $p('MG', 'Magnesium', 'mg/dL', '1.7 - 2.2', '2.0'),
                $p('EGFR', 'eGFR', 'mL/min/1.73m²', '> 90', '100'),
            ]),
            'ALT' => $test('Alanine Aminotransferase', 'chemistry', 'U/L', '7 - 55', 160, [
                $p('ALT', 'ALT', 'U/L', '7 - 55', '25'),
            ]),
            'AST' => $test('Aspartate Aminotransferase', 'chemistry', 'U/L', '8 - 48', 160, [
                $p('AST', 'AST', 'U/L', '8 - 48', '24'),
            ]),
            'ALP' => $test('Alkaline Phosphatase', 'chemistry', 'U/L', '40 - 130', 170, [
                $p('ALP', 'Alkaline Phosphatase', 'U/L', '40 - 130', '80'),
            ]),
            'GGT' => $test('Gamma Glutamyl Transferase', 'chemistry', 'U/L', '8 - 61', 190, [
                $p('GGT', 'GGT', 'U/L', '8 - 61', '25'),
            ]),
            'BILI' => $test('Bilirubin Panel', 'chemistry', 'mg/dL', null, 210, [
                $p('TBIL', 'Total Bilirubin', 'mg/dL', '0.1 - 1.2', '0.6'),
                $p('DBIL', 'Direct Bilirubin', 'mg/dL', '0.0 - 0.3', '0.1'),
                $p('IBIL', 'Indirect Bilirubin', 'mg/dL', '0.1 - 0.9', '0.5'),
            ]),
            'PROT' => $test('Total Protein & Albumin', 'chemistry', 'g/dL', null, 220, [
                $p('TP', 'Total Protein', 'g/dL', '6.0 - 8.0', '7.0'),
                $p('ALB', 'Albumin', 'g/dL', '3.5 - 5.0', '4.2'),
                $p('GLB', 'Globulin', 'g/dL', '2.0 - 3.5', '2.8'),
                $p('AG', 'A/G Ratio', 'ratio', '1.0 - 2.1', '1.5'),
            ]),
            'LFT' => $test('Liver Function Test', 'chemistry', null, null, 560, [
                $p('ALT', 'Alanine Aminotransferase', 'U/L', '7 - 55', '25'),
                $p('AST', 'Aspartate Aminotransferase', 'U/L', '8 - 48', '24'),
                $p('ALP', 'Alkaline Phosphatase', 'U/L', '40 - 130', '80'),
                $p('GGT', 'Gamma Glutamyl Transferase', 'U/L', '8 - 61', '25'),
                $p('TBIL', 'Total Bilirubin', 'mg/dL', '0.1 - 1.2', '0.6'),
                $p('DBIL', 'Direct Bilirubin', 'mg/dL', '0.0 - 0.3', '0.1'),
                $p('ALB', 'Albumin', 'g/dL', '3.5 - 5.0', '4.2'),
                $p('TP', 'Total Protein', 'g/dL', '6.0 - 8.0', '7.0'),
                $p('LDH', 'Lactate Dehydrogenase', 'U/L', '140 - 280', '200'),
                $p('PT', 'Prothrombin Time', 's', '11 - 13.5', '12'),
            ]),
            'LIPID' => $test('Lipid Profile', 'chemistry', null, null, 480, [
                $p('CHOL', 'Total Cholesterol', 'mg/dL', '< 200', '170'),
                $p('TRIG', 'Triglycerides', 'mg/dL', '< 150', '110'),
                $p('HDL', 'HDL Cholesterol', 'mg/dL', '> 40', '50'),
                $p('LDL', 'LDL Cholesterol', 'mg/dL', '< 130', '95'),
                $p('VLDL', 'VLDL Cholesterol', 'mg/dL', '< 30', '22'),
                $p('CHOLHDL', 'Cholesterol/HDL Ratio', 'ratio', '< 5.0', '3.4'),
            ]),
            'ELECT' => $test('Electrolyte Panel', 'chemistry', null, null, 340, [
                $p('NA', 'Sodium', 'mmol/L', '135 - 145', '140'),
                $p('K', 'Potassium', 'mmol/L', '3.5 - 5.1', '4.2'),
                $p('CL', 'Chloride', 'mmol/L', '98 - 107', '102'),
                $p('HCO3', 'Bicarbonate', 'mmol/L', '22 - 29', '25'),
                $p('CA', 'Calcium', 'mg/dL', '8.5 - 10.5', '9.4'),
                $p('MG', 'Magnesium', 'mg/dL', '1.7 - 2.2', '2.0'),
                $p('PO4', 'Phosphate', 'mg/dL', '2.5 - 4.5', '3.4'),
            ]),
            'NA' => $test('Sodium', 'electrolytes', 'mmol/L', '135 - 145', 140, [
                $p('NA', 'Sodium', 'mmol/L', '135 - 145', '140'),
            ]),
            'K' => $test('Potassium', 'electrolytes', 'mmol/L', '3.5 - 5.1', 140, [
                $p('K', 'Potassium', 'mmol/L', '3.5 - 5.1', '4.2'),
            ]),
            'CL' => $test('Chloride', 'electrolytes', 'mmol/L', '98 - 107', 140, [
                $p('CL', 'Chloride', 'mmol/L', '98 - 107', '102'),
            ]),
            'BFFM' => $test('Blood Formation & Ferritin Markers', 'hematology', null, null, 640, [
                $p('FER', 'Ferritin', 'ng/mL', '15 - 150', '60'),
                $p('IRON', 'Serum Iron', 'µg/dL', '60 - 170', '100'),
                $p('TIBC', 'Total Iron Binding Capacity', 'µg/dL', '240 - 450', '320'),
                $p('TSAT', 'Transferrin Saturation', '%', '20 - 50', '31'),
                $p('B12', 'Vitamin B12', 'pg/mL', '200 - 900', '450'),
                $p('FOLATE', 'Folate', 'ng/mL', '3.1 - 20.5', '8.0'),
                $p('HB', 'Hemoglobin', 'g/dL', '12.0 - 16.0', '13.0'),
                $p('MCV', 'Mean Corpuscular Volume', 'fL', '80 - 100', '90'),
            ]),
            'TSH' => $test('Thyroid Stimulating Hormone', 'hormones', 'mIU/L', '0.4 - 4.0', 450, [
                $p('TSH', 'TSH', 'mIU/L', '0.4 - 4.0', '2.0'),
            ]),
            'T3' => $test('Triiodothyronine', 'hormones', 'ng/mL', '0.8 - 2.0', 400, [
                $p('T3', 'T3', 'ng/mL', '0.8 - 2.0', '1.4'),
            ]),
            'T4' => $test('Thyroxine', 'hormones', 'µg/dL', '5.1 - 14.1', 400, [
                $p('T4', 'T4', 'µg/dL', '5.1 - 14.1', '9.0'),
            ]),
            'TFT' => $test('Thyroid Function Test', 'hormones', null, null, 720, [
                $p('TSH', 'TSH', 'mIU/L', '0.4 - 4.0', '2.0'),
                $p('T3', 'Total T3', 'ng/mL', '0.8 - 2.0', '1.4'),
                $p('T4', 'Total T4', 'µg/dL', '5.1 - 14.1', '9.0'),
                $p('FT3', 'Free T3', 'pg/mL', '2.3 - 4.2', '3.1'),
                $p('FT4', 'Free T4', 'ng/dL', '0.9 - 1.7', '1.2'),
            ]),
            'PROL' => $test('Prolactin', 'hormones', 'ng/mL', '2 - 25', 480, [
                $p('PROL', 'Prolactin', 'ng/mL', '2 - 25', '10'),
            ]),
            'HORM' => $test('Hormone Panel', 'hormones', null, null, 900, [
                $p('FSH', 'Follicle Stimulating Hormone', 'mIU/mL', '1.5 - 12.5', '5.0'),
                $p('LH', 'Luteinizing Hormone', 'mIU/mL', '1.7 - 8.6', '4.0'),
                $p('EST', 'Estradiol', 'pg/mL', '15 - 350', '80'),
                $p('PROG', 'Progesterone', 'ng/mL', '0.2 - 20', '5.0'),
                $p('TEST', 'Testosterone', 'ng/dL', '250 - 1000', '500'),
                $p('CORT', 'Cortisol', 'µg/dL', '5 - 25', '12'),
                $p('HCG', 'Human Chorionic Gonadotropin', 'mIU/mL', '< 5', '2'),
            ]),
            'COAG' => $test('Coagulation Profile', 'hematology', null, null, 620, [
                $p('PT', 'Prothrombin Time', 's', '11 - 13.5', '12'),
                $p('INR', 'INR', 'ratio', '0.8 - 1.2', '1.0'),
                $p('APTT', 'Activated Partial Thromboplastin Time', 's', '25 - 35', '30'),
                $p('FIB', 'Fibrinogen', 'mg/dL', '200 - 400', '300'),
                $p('TT', 'Thrombin Time', 's', '14 - 21', '17'),
            ]),
            'CARDIAC' => $test('Cardiac Markers', 'chemistry', null, null, 1100, [
                $p('TNI', 'Troponin I', 'ng/mL', '< 0.04', '0.01'),
                $p('CKMB', 'CK-MB', 'ng/mL', '0 - 5', '2'),
                $p('CK', 'Creatine Kinase', 'U/L', '30 - 200', '90'),
                $p('LDH', 'Lactate Dehydrogenase', 'U/L', '140 - 280', '200'),
                $p('BNP', 'B-type Natriuretic Peptide', 'pg/mL', '< 100', '40'),
                $p('MYO', 'Myoglobin', 'ng/mL', '0 - 70', '25'),
            ]),
            'CRP' => $test('C-Reactive Protein', 'chemistry', 'mg/L', '< 5', 240, [
                $p('CRP', 'C-Reactive Protein', 'mg/L', '< 5', '2'),
            ]),
            'INFLAM' => $test('Inflammatory Markers', 'chemistry', null, null, 680, [
                $p('CRP', 'C-Reactive Protein', 'mg/L', '< 5', '2'),
                $p('ESR', 'Erythrocyte Sedimentation Rate', 'mm/h', '0 - 20', '8'),
                $p('RF', 'Rheumatoid Factor', 'IU/mL', '< 14', '8'),
                $p('ANA', 'Antinuclear Antibody', 'index', '< 1.0', '0.5'),
                $p('ASLO', 'Anti-Streptolysin O', 'IU/mL', '< 200', '120'),
            ]),
            'TUMOR' => $test('Tumor Markers', 'chemistry', null, null, 1400, [
                $p('AFP', 'Alpha-Fetoprotein', 'ng/mL', '< 10', '4'),
                $p('CEA', 'Carcinoembryonic Antigen', 'ng/mL', '< 5', '2'),
                $p('CA125', 'Cancer Antigen 125', 'U/mL', '< 35', '18'),
                $p('CA199', 'Cancer Antigen 19-9', 'U/mL', '< 37', '20'),
                $p('PSA', 'Prostate Specific Antigen', 'ng/mL', '< 4', '1.5'),
            ]),
            'SERO' => $test('Serology Panel', 'serology', null, null, 760, [
                $p('HBSAG', 'HBsAg', 'Negative/Positive', 'Negative', 'Negative'),
                $p('ANTIHCV', 'Anti-HCV', 'Negative/Positive', 'Negative', 'Negative'),
                $p('HIV', 'HIV Antibody', 'Negative/Positive', 'Negative', 'Negative'),
                $p('SYPH', 'Syphilis Rapid Test', 'Negative/Positive', 'Negative', 'Negative'),
            ]),
            'GRP' => $test('Blood Group & Rh', 'serology', null, null, 140, [
                $p('ABO', 'ABO Group', 'group', 'A/B/AB/O', 'A'),
                $p('RH', 'Rh Factor', 'Negative/Positive', 'Positive', 'Positive'),
            ]),
            'URINALYSIS' => $test('Urine General', 'urine', null, null, 180, [
                $p('COLOR', 'Color', '—', 'Straw', 'Straw'),
                $p('APPEAR', 'Appearance', '—', 'Clear', 'Clear'),
                $p('SG', 'Specific Gravity', 'SG', '1.005 - 1.030', '1.020'),
                $p('PH', 'pH', 'pH', '4.5 - 8.0', '6.0'),
                $p('PROTEIN', 'Protein', 'Negative/Positive', 'Negative', 'Negative'),
                $p('GLUCOSE', 'Glucose', 'Negative/Positive', 'Negative', 'Negative'),
                $p('KETONES', 'Ketones', 'Negative/Positive', 'Negative', 'Negative'),
                $p('BILIRUBIN', 'Bilirubin', 'Negative/Positive', 'Negative', 'Negative'),
                $p('UROBIL', 'Urobilinogen', 'mg/dL', '0.2 - 1.0', '0.5'),
                $p('NITRITE', 'Nitrite', 'Negative/Positive', 'Negative', 'Negative'),
                $p('LEUCO', 'Leukocytes', 'Negative/Positive', 'Negative', 'Negative'),
                $p('BLOOD', 'Blood', 'Negative/Positive', 'Negative', 'Negative'),
                $p('RBCU', 'Red Blood Cells', 'cells/HPF', '0 - 2', '0'),
                $p('WBCU', 'White Blood Cells', 'cells/HPF', '0 - 5', '1'),
                $p('EPI', 'Epithelial Cells', 'cells/HPF', '0 - 5', '1'),
                $p('CASTS', 'Casts', 'casts/HPF', 'None', 'None'),
                $p('CRYSTALS', 'Crystals', '—', 'None', 'None'),
                $p('BACT', 'Bacteria', 'Negative/Positive', 'Negative', 'Negative'),
            ]),
            'STOOL' => $test('Stool Analysis', 'stool', null, null, 190, [
                $p('COLOR', 'Color', '—', 'Brown', 'Brown'),
                $p('CONSIST', 'Consistency', '—', 'Formed', 'Formed'),
                $p('OCCULT', 'Occult Blood', 'Negative/Positive', 'Negative', 'Negative'),
                $p('OVA', 'Ova & Parasites', 'Negative/Positive', 'Negative', 'Negative'),
                $p('WBC', 'White Blood Cells', 'cells/HPF', '0 - 5', '1'),
                $p('RBC', 'Red Blood Cells', 'cells/HPF', '0 - 2', '0'),
            ]),
            'SEMEN' => $test('Semen Analysis', 'andrology', null, null, 520, [
                $p('VOL', 'Volume', 'mL', '1.5 - 5.0', '3.0'),
                $p('COUNT', 'Sperm Count', '10^6/mL', '> 15', '60'),
                $p('MOTILITY', 'Motility', '%', '> 40', '55'),
                $p('MORPH', 'Normal Morphology', '%', '> 4', '15'),
                $p('WBC', 'White Blood Cells', '10^6/mL', '< 1.0', '0.2'),
            ]),
        ];

        foreach ($catalog as $code => $entry) {
            $model = LabTest::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name_ar' => $entry['name_ar'],
                    'name_en' => $entry['name_en'],
                    'category' => $entry['category'],
                    'unit' => $entry['unit'],
                    'reference_range' => $entry['reference_range'],
                    'default_value' => $entry['default_value'],
                    'price' => $entry['price'],
                    'is_active' => true,
                ],
            );

            $parameterCodes = [];
            foreach ($entry['parameters'] as $index => [$paramCode, $nameAr, $nameEn, $unit, $range, $default]) {
                $parameterCodes[] = $paramCode;
                LabTestParameter::query()->updateOrCreate(
                    ['lab_test_id' => $model->id, 'code' => $paramCode],
                    [
                        'name_ar' => $nameAr,
                        'name_en' => $nameEn,
                        'unit' => $unit,
                        'reference_range' => $range,
                        'default_value' => $default,
                        'sort_order' => $index + 1,
                    ],
                );
            }

            LabTestParameter::query()
                ->where('lab_test_id', $model->id)
                ->whereNotIn('code', $parameterCodes)
                ->delete();
        }
    }

    private function seedDevices(): void
    {
        $devices = [
            ['CBC-01', 'محلل صورة الدم BC-3000', 'Mindray', 'BC-3000', 'HL7', ['CBC']],
            ['CHEM-01', 'محلل الكيمياء الحيوية', 'Hitachi', '902', 'ASTM', ['GLU', 'CREA', 'UREA', 'ALT', 'AST']],
            ['ISE-01', 'محلل الإلكترولايتات', 'Roche', 'ISE-900', 'HL7', ['NA', 'K', 'CL']],
            ['HORM-01', 'محلل الهرمونات', 'Roche', 'Cobas e411', 'HL7', ['TSH', 'T3', 'T4', 'PROL']],
            ['URINE-01', 'Urine Analyzer', 'Sysmex', 'UF-100', 'ASTM', ['URINALYSIS']],
        ];

        foreach ($devices as [$code, $name, $manufacturer, $model, $protocol, $testCodes]) {
            $device = LabDevice::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'manufacturer' => $manufacturer,
                    'model' => $model,
                    'protocol' => $protocol,
                    'status' => 'active',
                ],
            );

            $testIds = LabTest::query()->whereIn('code', $testCodes)->pluck('id');
            $device->tests()->syncWithoutDetaching($testIds);
        }
    }

    private function seedRadiologyStudies(): void
    {
        $studies = [
            ['XR-CHEST', 'أشعة سينية للصدر', 'Chest X-Ray', 'X-Ray', 220],
            ['XR-ABD', 'أشعة سينية للبطن', 'Abdominal X-Ray', 'X-Ray', 220],
            ['US-ABD', 'موجات فوق صوتية للبطن', 'Abdominal Ultrasound', 'Ultrasound', 380],
            ['US-OB', 'موجات فوق صوتية للحمل', 'Obstetric Ultrasound', 'Ultrasound', 420],
            ['CT-BRAIN', 'أشعة مقطعية للمخ', 'Brain CT', 'CT', 1200],
            ['MRI-BRAIN', 'رنين مغناطيسي للمخ', 'Brain MRI', 'MRI', 1800],
            ['ECG', 'تخطيط كهربية القلب', 'Electrocardiogram', 'ECG', 180],
            ['MAMMO', 'ماموغرافيا الثدي', 'Mammography', 'Mammography', 650],
        ];

        foreach ($studies as [$code, $nameAr, $nameEn, $modality, $price]) {
            RadiologyStudy::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name_ar' => $nameAr,
                    'name_en' => $nameEn,
                    'modality' => $modality,
                    'price' => $price,
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedRadiologyDevices(): void
    {
        $devices = [
            ['XR-01', 'جهاز الأشعة السينية', 'Siemens', 'Multix Impact', 'HL7', 'X-Ray', ['XR-CHEST', 'XR-ABD']],
            ['US-01', 'جهاز الموجات فوق الصوتية', 'GE', 'Voluson E8', 'HL7', 'Ultrasound', ['US-ABD', 'US-OB']],
            ['CT-01', 'جهاز الأشعة المقطعية', 'Philips', 'Ingenuity Core', 'DICOM/HL7', 'CT', ['CT-BRAIN']],
            ['MRI-01', 'جهاز الرنين المغناطيسي', 'Siemens', 'Magnetom Vida', 'DICOM/HL7', 'MRI', ['MRI-BRAIN']],
        ];

        foreach ($devices as [$code, $name, $manufacturer, $model, $protocol, $modality, $studyCodes]) {
            $device = RadiologyDevice::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'manufacturer' => $manufacturer,
                    'model' => $model,
                    'protocol' => $protocol,
                    'modality' => $modality,
                    'status' => 'active',
                ],
            );

            $studyIds = RadiologyStudy::query()->whereIn('code', $studyCodes)->pluck('id');
            $device->studies()->syncWithoutDetaching($studyIds);
        }
    }

    private function seedServices(): void
    {
        $services = [
            ['CONSULT', 'كشف طبي عام', 'General Consultation', 'consultation', 300],
            ['FOLLOW', 'زيارة متابعة', 'Follow-up Visit', 'consultation', 200],
            ['DRESS', 'تغيير ضمادة', 'Dressing Change', 'nursing', 100],
            ['INJ', 'حقنة عضلية', 'Intramuscular Injection', 'nursing', 80],
            ['IV', 'محلول وريدي', 'IV Drip', 'nursing', 150],
        ];

        $revenueAccountId = Account::query()->where('code', '4010')->value('id');

        foreach ($services as [$code, $nameAr, $nameEn, $category, $price]) {
            $service = Service::query()->firstOrCreate(
                ['code' => $code],
                [
                    'name_ar' => $nameAr,
                    'name_en' => $nameEn,
                    'category' => $category,
                    'price' => $price,
                    'is_active' => true,
                ],
            );

            if ($revenueAccountId && ! $service->revenue_account_id) {
                $service->update(['revenue_account_id' => $revenueAccountId]);
            }
        }
    }

    private function seedStaff(): void
    {
        $branch = Branch::query()->where('code', 'SCG')->first();
        $password = Hash::make('Scarlet@2026');

        $extraUsers = [
            ['metron', 'ممرضة رئيسة', 'head.nurse@scarlet.care', 'metron', 'ممرضة رئيسة'],
            ['sample', 'محضر عينات', 'sample@scarlet.care', 'sample_collector', 'محضر عينات'],
        ];

        foreach ($extraUsers as [$username, $name, $email, $roleName, $jobTitle]) {
            $user = User::query()->firstOrCreate(
                ['username' => $username],
                [
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'locale' => 'ar',
                    'theme' => 'system',
                    'branch_id' => $branch?->id,
                    'job_title' => $jobTitle,
                    'is_active' => true,
                ],
            );

            $role = Role::query()->where('name', $roleName)->first();
            if ($role) {
                $user->roles()->syncWithoutDetaching([$role->id]);
            }
        }

        $employees = [
            ['EMP-001', 'doctor', 'د. سامر العلي', 'Internal Medicine', 'طبيب باطنة', 12000, 30],
            ['EMP-002', 'dr.mariam', 'د. مريم عبد الرحمن', 'Pediatrics', 'طبيب أطفال', 11000, 25],
            ['EMP-003', 'dr.othman', 'د. عثمان محمد', 'Surgery', 'طبيب جراح', 13000, 35],
            ['EMP-004', 'nurse', 'ممرضة/ممرض', 'Nursing', 'ممرض', 4500, 10],
            ['EMP-005', 'metron', 'الممرضة الرئيسة', 'Nursing', 'ممرضة رئيسة', 6000, 12],
            ['EMP-006', 'lab', 'مشرف المختبر', 'Laboratory', 'مشرف مختبر', 6500, 5],
            ['EMP-007', 'sample', 'محضر العينات', 'Laboratory', 'محضر عينات', 3500, 3],
            ['EMP-008', 'labtech', 'فني المختبر', 'Laboratory', 'فني مختبر', 5000, 5],
        ];

        foreach ($employees as [$number, $username, $name, $department, $title, $salary, $commission]) {
            $user = User::query()->where('username', $username)->first();
            Employee::query()->firstOrCreate(
                ['employee_number' => $number],
                [
                    'user_id' => $user?->id,
                    'name' => $name,
                    'department' => $department,
                    'job_title' => $title,
                    'basic_salary' => $salary,
                    'commission_percent' => $commission,
                    'hired_on' => '2025-01-01',
                    'status' => 'active',
                ],
            );
        }
    }

    private function seedPendingLabSamples(): void
    {
        if (LabOrderItem::query()->exists()) {
            return;
        }

        $branch = Branch::query()->where('code', 'SCG')->first();
        $patients = Patient::query()->orderBy('id')->limit(3)->get();
        $tests = LabTest::query()->whereIn('code', ['CBC', 'GLU', 'TSH'])->orderBy('id')->get();
        $doctor = User::query()->where('username', 'doctor')->first();

        if (! $branch || $patients->isEmpty() || $tests->isEmpty() || ! $doctor) {
            return;
        }

        foreach ($patients as $patient) {
            $order = LabOrder::query()->create([
                'order_number' => (string) $this->sequences->nextNumber('lab_order', '', 1),
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'doctor_id' => $doctor->id,
                'status' => LabOrder::STATUS_ORDERED,
                'ordered_at' => now()->subMinutes(15),
                'notes' => 'طلب تجريبي لاختبار سير عمل المختبر.',
            ]);

            foreach ($tests as $test) {
                $order->items()->create([
                    'lab_test_id' => $test->id,
                    'status' => LabOrderItem::STATUS_PENDING,
                    'result_unit' => $test->unit,
                ]);
            }
        }
    }

    private function seedPendingRadiologyOrders(): void
    {
        if (RadiologyOrder::query()->exists()) {
            return;
        }

        $branch = Branch::query()->where('code', 'SCG')->first();
        $patients = Patient::query()->orderBy('id')->limit(4)->get();
        $studies = RadiologyStudy::query()->whereIn('code', ['XR-CHEST', 'US-ABD', 'CT-BRAIN', 'MRI-BRAIN'])->orderBy('id')->get();
        $doctor = User::query()->where('username', 'doctor')->first();

        if (! $branch || $patients->isEmpty() || $studies->isEmpty() || ! $doctor) {
            return;
        }

        foreach ($studies as $index => $study) {
            $patient = $patients[$index % $patients->count()];

            RadiologyOrder::query()->create([
                'order_number' => $this->sequences->next('radiology_order', 'RAD', 6),
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'doctor_id' => $doctor->id,
                'modality' => $study->modality,
                'study_description' => $study->name_ar,
                'radiology_study_id' => $study->id,
                'status' => RadiologyOrder::STATUS_ORDERED,
                'ordered_at' => now()->subMinutes(20 - ($index * 2)),
            ]);
        }
    }
}
