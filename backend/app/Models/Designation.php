<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Designation extends Model
{
    use HasFactory;

    protected $primaryKey = 'designation_id';

    protected $fillable = [
        'tenant_id',
        'name',
        'code',
        'level',
        'description',
    ];

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'designation_id', 'designation_id');
    }
}
