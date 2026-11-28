<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Card extends Model
{
    /** @use HasFactory<\Database\Factories\CardFactory> */
    use HasFactory;
     protected $primaryKey = 'card_id';

    public $incrementing = false;

    protected $keyType = 'string';
    protected $fillable=[
        'card_id',
        'name',
        'manufacturer',
        'manufacturer_short',
        'city',
        'country',
        'signetta',
        'year',
        'card_count',
        'joker',
        'extra_cards',
        'suit',
        'index',
        'size',
        'type1',
        'type2',
        'cover_image',
        'description',
        'description',
'is_for_sale',
'price',
'currency',
    ];
    public function images(): HasMany
{
    return $this->hasMany(
        CardImage::class,
        'card_id',
        'card_id'
    )
    ->orderBy('sort_order')
    ->orderBy('id');
}

protected $casts = [
    'is_for_sale' => 'boolean',
    'price' => 'decimal:2',
];
}
