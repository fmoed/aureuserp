<?php

return [
    'navigation' => [
        'title' => 'Products',
    ],

    'label'        => 'Product',
    'plural-label' => 'Products',

    'form' => [
        'sections' => [
            'general' => [
                'title'  => 'General Information',
                'fields' => [
                    'name'                              => 'Product Name',
                    'category'                          => 'Category',
                    'type'                              => 'Product Type',
                    'tracking-mode'                     => 'Tracking Mode',
                    'default-accounting-treatment'      => 'Default Accounting Treatment',
                    'default-accounting-treatment-help' => 'Optional default for newly registered assets; can be overridden per asset or batch.',
                    'default-accounting-treatment-auto' => 'Auto (By Capitalization Threshold)',
                    'type-asset-hint'                   => 'A tracked unit identified by serial number and custody holder.',
                    'type-consumable-hint'              => 'A quantity batch issued in units without return tracking.',
                    'model'                             => 'Model',
                    'cost'                              => 'Standard Cost',
                    'is-active'                         => 'Active',
                    'note'                              => 'Description / Specifications',
                ],
            ],

            'settings' => [
                'title'  => 'Settings',
                'fields' => [
                    'company' => 'Company',
                ],
            ],
        ],
    ],

    'infolist' => [
        'sections' => [
            'general' => [
                'title'   => 'General Information',
                'entries' => [
                    'name'                         => 'Product Name',
                    'category'                     => 'Category',
                    'type'                         => 'Product Type',
                    'tracking-mode'                => 'Tracking Mode',
                    'default-accounting-treatment' => 'Default Accounting Treatment',
                    'model'                        => 'Model',
                    'cost'                         => 'Standard Cost',
                    'is-active'                    => 'Active',
                    'note'                         => 'Description / Specifications',
                ],
            ],

            'settings' => [
                'title'   => 'Settings',
                'entries' => [
                    'company' => 'Company',
                ],
            ],

            'audit' => [
                'title'   => 'Audit Information',
                'entries' => [
                    'creator'    => 'Created By',
                    'created-at' => 'Created At',
                    'updated-at' => 'Updated At',
                ],
            ],
        ],
    ],

    'table' => [
        'columns' => [
            'name'                         => 'Product Name',
            'category'                     => 'Category',
            'type'                         => 'Product Type',
            'tracking-mode'                => 'Tracking Mode',
            'default-accounting-treatment' => 'Default Accounting Treatment',
            'model'                        => 'Model',
            'cost'                         => 'Cost',
            'assets-count'                 => 'Registered Assets',
            'available-assets-count'       => 'Available in Warehouse',
            'held-assets-count'            => 'Issued in Custody',
            'terminated-assets-count'      => 'Scrapped / Lost',
            'total-cost'                   => 'Total Valuation',
            'is-active'                    => 'Active',
            'company'                      => 'Company',
            'deleted-at'                   => 'Archived At',
            'created-at'                   => 'Created At',
            'updated-at'                   => 'Updated At',
        ],

        'groups' => [
            'category' => 'Category',
        ],

        'filters' => [
            'category'                     => 'Category',
            'type'                         => 'Product Type',
            'tracking-mode'                => 'Tracking Mode',
            'default-accounting-treatment' => 'Default Accounting Treatment',
            'is-active'                    => 'Active',
            'company'                      => 'Company',
        ],
    ],

    'views' => [
        'active'          => 'Active Products',
        'durable-assets'  => 'Durable Assets',
        'quantity-assets' => 'Quantity-Tracked Assets',
        'consumables'     => 'Consumables',
        'archived'        => 'Archived Products',
    ],

    'validation' => [
        'cannot-change-tracking-mode-with-assets' => 'Tracking mode cannot be changed after asset records have been registered for this product.',
    ],

    'relation-manager' => [
        'assets' => [
            'title'   => 'Registered Asset Units',
            'actions' => [
                'open' => 'View Asset',
            ],
        ],
    ],
];
