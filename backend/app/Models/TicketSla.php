<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * P0-13: Helpdesk Service Level Agreement (SLA) Policy Model
 */
class TicketSla extends Model
{
    use BelongsToTenant;

    protected $table = 'ticket_slas';

    protected $primaryKey = 'sla_id';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'priority',
        'response_time_minutes',
        'resolution_time_minutes',
    ];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'response_time_minutes' => 'integer',
            'resolution_time_minutes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);
    }
}
