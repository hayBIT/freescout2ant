<?php

namespace Modules\AmeiseModule\Entities;

use App\Conversation;
use App\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Eine fehlgeschlagene Archivierung eines Threads für eine Zuordnung.
 */
class CrmArchiveFailure extends Model
{
    protected $table = 'crm_archive_failures';
    protected $guarded = ['id'];

    protected $casts = [
        'attempts' => 'integer',
        'given_up' => 'boolean',
    ];

    protected $dates = ['last_failed_at', 'next_attempt_at'];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
