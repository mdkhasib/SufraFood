<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'proof_required' => 'boolean',
            'active' => 'boolean',
            'last_generated_for' => 'date',
            'start_date' => 'date',
        ];
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function teamLead()
    {
        return $this->belongsTo(User::class, 'team_lead_id');
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    /** "Daily · 09:00, 22:00" */
    public function whenLabel(): string
    {
        $t = implode(', ', array_filter(array_merge([substr((string) $this->due_time, 0, 5)], array_map('trim', explode(',', (string) $this->due_times)))));
        $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        return match ($this->recurrence) {
            'WEEKLY' => 'Weekly ('.collect(explode(',', (string) $this->weekdays))->filter(fn ($d) => $d !== '')->map(fn ($d) => $days[(int) $d])->join(' ').')',
            'MONTHLY' => ((int) $this->every_months > 1 ? 'Every '.$this->every_months.' months' : 'Monthly').' on day '.($this->day_of_month ?: 1),
            default => 'Daily',
        }.' · '.$t;
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
