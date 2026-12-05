<?php

declare(strict_types=1);

namespace App\Core\Support;

final class CompanyFields
{
    /** key => label (all text; the logo is a data: URI) */
    public const LABELS = [
        'name' => 'Company name',
        'address' => 'Address (registered / billing)',
        'phone' => 'Phone',
        'email' => 'Email',
        'website' => 'Website',
        'gstin' => 'GSTIN',
        'udyam' => 'UDYAM',
        'iec' => 'IEC',
        'delivery_name' => 'Delivery: company / site name',
        'delivery_address' => 'Delivery address',
        'delivery_gstin' => 'Delivery GSTIN',
        'delivery_attn' => 'Delivery: attention (ATTN)',
        'document_footer' => 'Footer on documents',
    ];

    public const KEYS = ['name', 'address', 'phone', 'email', 'website', 'gstin', 'udyam', 'iec',
        'delivery_name', 'delivery_address', 'delivery_gstin', 'delivery_attn', 'document_footer', 'logo'];
}
