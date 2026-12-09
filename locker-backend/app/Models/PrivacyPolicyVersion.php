<?php

declare(strict_types=1);

namespace App\Models;

use App\Projectors\PrivacyPolicyProjector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One published, immutable version of the server's privacy policy (ADR-0090).
 * Written only by {@see PrivacyPolicyProjector}.
 */
class PrivacyPolicyVersion extends Model
{
    protected $fillable = [
        'version',
        'content',
        'published_at',
        'published_by_user_id',
    ];

    protected $casts = [
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, PrivacyPolicyVersion>
     */
    public function publishedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }
}
