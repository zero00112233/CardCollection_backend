<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;


class CardImage extends Model
{
    protected $table = 'card_images';

    protected $fillable = [
        'card_id',
        'image_path',
        'alt_text',
        'caption',
        'sort_order',
    ];

    protected $casts = [
        'card_id' => 'string',
        'sort_order' => 'integer',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(
            Card::class,
            'card_id',
            'card_id'
        );
    }
}
