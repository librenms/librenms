<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationAttrib extends Model
{
    public $timestamps = false;
    protected $table = 'notifications_attribs';
    protected $primaryKey = 'attrib_id';
    protected $fillable = ['notifications_id', 'user_id', 'key', 'value'];

    // ---- Define Relationships ----
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Notification, $this>
     */
    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class, 'notifications_id');
    }
}
