<?php

return [
    'label'        => 'عهدة نشطة',
    'plural-label' => 'العهد النشطة',
    'navigation'   => [
        'title' => 'العهد النشطة',
    ],
    'table' => [
        'columns' => [
            'asset-tag'          => 'رمز الأصل',
            'product'            => 'الصنف / الموديل',
            'category'           => 'الفئة',
            'serial-no'          => 'الرقم التسلسلي',
            'quantity'           => 'الكمية',
            'employee'           => 'الموظف المستلم',
            'department'         => 'القسم',
            'site'               => 'الموقع / المنطقة',
            'condition'          => 'الحالة الفنية',
            'issued-at'          => 'تاريخ التسليم',
            'expected-return-at' => 'الإرجاع المتوقع',
            'note'               => 'ملاحظات',
        ],
    ],
    'actions' => [
        'bulk-return' => [
            'label' => 'إرجاع جماعي / إخلاء طرف',
        ],
    ],
];
