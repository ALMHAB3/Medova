<?php

// What the patient reads in the list of those who opened the record: one for each action of RecordAccess.
return [
    'allergies_read' => 'اطلع على الحساسية',
    'allergy_added' => 'أضاف حساسية إلى ملفك',
    'allergy_withdrawn' => 'سحب تسجيلًا كتبه في ملفك',
    'no_allergies_stated' => 'سجل أنه لا توجد حساسية معروفة',

    // Told to a patient who withdraws an entry, by its kind: doctors still see a withdrawn allergy, and not a withdrawn statement.
    'withdrawn_by_patient' => [
        'allergy' => 'سُحب التسجيل. يبقى ظاهرًا، مع تاريخ سحبه، لكل طبيب توافق على فتح ملفك، حتى يسألك عنه عند الحاجة.',
        'none_known' => 'سُحب قولك إنه لا توجد حساسية معروفة، ولن يظهر للأطباء بعد الآن.',
    ],
];
