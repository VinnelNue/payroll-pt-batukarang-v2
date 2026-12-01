<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FingerprintNameMapping extends Model
{
    protected $table = 'fingerprint_name_mappings';

    protected $fillable = [
        'employee_id',
        'source_name',
        'normalized_name',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'id_employee');
    }
}
