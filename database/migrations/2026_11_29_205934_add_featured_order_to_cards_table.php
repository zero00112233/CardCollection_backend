<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->unsignedTinyInteger('featured_order')
                ->nullable()
                ->unique();
        });

        // Jelenlegi főoldali kiemelések megőrzése

        $featuredCards = [
            'F 04029',
            'S 00024',
            'F 00146',
        ];

        foreach ($featuredCards as $index => $cardId) {
            DB::table('cards')
                ->where('card_id', $cardId)
                ->update([
                    'featured_order' => $index + 1,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table) {
            $table->dropUnique(['featured_order']);
            $table->dropColumn('featured_order');
        });
    }
};
