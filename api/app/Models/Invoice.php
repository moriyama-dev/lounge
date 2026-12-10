<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'company_id',
        'invoice_number',
        'status',
        'currency',
        'issued_at',
        'due_at',
        'paid_at',
        'subtotal',
        'tax_rate',
        'tax_label',
        'tax_amount',
        'total',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'date',
            'due_at' => 'date',
            'paid_at' => 'datetime',
            // 金額は小数第2位まで（CAD のセント）。MySQL と SQLite（テスト）で同じ "137.80" の形にそろえる。
            'subtotal' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /** 領収書番号。請求書1通につき1枚しか出ないので、番号から導出できる。 */
    public function receiptNumber(): string
    {
        return preg_replace('/^INV-/', 'RCT-', (string) $this->invoice_number);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
