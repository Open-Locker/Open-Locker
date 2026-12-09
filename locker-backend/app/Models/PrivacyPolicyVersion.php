<?php

declare(strict_types=1);

namespace App\Models;

use App\Projectors\PrivacyPolicyProjector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of the server's privacy policy: an editable draft, or a
 * published, immutable version. Publishing goes through
 * {@see PrivacyPolicyProjector}.
 */
class PrivacyPolicyVersion extends Model
{
    protected $fillable = [
        'version',
        'content',
        'is_published',
        'published_at',
        'created_by_user_id',
        'published_by_user_id',
    ];

    protected $casts = [
        'version' => 'integer',
        'is_published' => 'boolean',
        'published_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, PrivacyPolicyVersion>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, PrivacyPolicyVersion>
     */
    public function publishedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }
}
