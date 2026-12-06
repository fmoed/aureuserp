<?php

return [
    'label'        => 'Custody Document',
    'plural-label' => 'Custody Documents',
    'navigation'   => [
        'title' => 'Custody Documents',
    ],
    'pages' => [
        'list' => [
            'header-actions' => [
                'create' => [
                    'label' => 'New Custody Document',
                ],
            ],
        ],
    ],
    'form' => [
        'sections' => [
            'general' => 'Document & Parties',
            'lines'   => 'Asset Lines',
            'notes'   => 'Notes & Official Attachments',
        ],
        'fields' => [
            'type'             => 'Document Type',
            'write-off-reason' => 'Write-Off Reason',
            'from-warehouse'   => 'From Warehouse',
            'from-employee'    => 'From Employee',
            'from-site'        => 'From Site',
            'to-warehouse'     => 'To Warehouse',
            'to-employee'      => 'To Employee',
            'to-site'          => 'To Site',
            'note'             => 'Notes',
            'attachments'      => 'Attachments / Signed Copy',
        ],
        'helpers' => [
            'duplicated-product' => 'Producto duplicado: :product. Seleccione una unidad disponible del mismo producto.',
        ],
    ],
    'table' => [
        'columns' => [
            'number'      => 'Document No.',
            'status'      => 'Status',
            'lines-count' => 'Lines',
            'occurred-at' => 'Occurred At',
        ],
    ],
    'infolist' => [
        'entries' => [
            'from'               => 'From',
            'to'                 => 'To',
            'expected-return-at' => 'Expected Return Date',
            'confirmed-by'       => 'Confirmed By',
            'confirmed-at'       => 'Confirmed At',
        ],
    ],
    'actions' => [
        'duplicate' => [
            'label' => 'Duplicar',
        ],
        'confirm' => [
            'label'             => 'Confirm & Execute',
            'modal-heading'     => 'Confirm Custody Document',
            'modal-description' => 'Confirming this document updates warehouse balances, active custodies, and ledger movements permanently.',
            'notification'      => [
                'title' => 'Document Confirmed',
                'body'  => 'Asset and custody balances have been updated.',
            ],
        ],
        'print' => [
            'label' => 'Print PDF',
        ],
        'cancel' => [
            'label' => 'Cancel Draft',
        ],
        'load-custodies' => [
            'label' => 'Load All Employee Custodies',
        ],
        'upload-attachments' => [
            'label' => 'Attach Signed Copy',
            'saved' => 'Attachments and notes saved.',
        ],
    ],
    'print' => [
        'default-terms' => 'I acknowledge receipt of the above-listed items in the stated condition and undertake to safeguard and return them upon request or clearance.',
        'deliverer'     => 'Delivered By',
        'receiver'      => 'Received By',
        'approver'      => 'Approved By',
        'signature'     => 'Name & Signature',
    ],
];
