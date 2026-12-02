<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadWorkSession extends Model
{
    protected $attributes = [
        'state' => 'active', 'starting_event_id' => 0, 'starting_lead_id' => 0, 'cursor' => 1, 'revision' => 1,
    ];

    protected $fillable = [
        'organization_id', 'user_id', 'filters', 'preferred_sort', 'state',
        'starting_event_id', 'starting_lead_id', 'cursor', 'revision', 'last_command', 'started_at',
    ];

    protected function casts(): array
    {
        return ['filters' => 'array', 'started_at' => 'datetime', 'revision' => 'integer', 'cursor' => 'integer'];
    }
}
