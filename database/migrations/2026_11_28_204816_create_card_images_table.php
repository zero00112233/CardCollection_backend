
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_images', function (Blueprint $table) {

            // A fénykép egyedi azonosítója
            $table->id();

            // A kapcsolódó kártyapakli azonosítója
            $table->string('card_id');

            // A képfájl elérési útja
            $table->string('image_path');

            // Akadálymentes képleírás
            $table->string('alt_text')->nullable();

            // A fénykép alatt megjelenő felirat
            $table->text('caption')->nullable();

            // A fénykép megjelenítési sorrendje
            $table->unsignedInteger('sort_order')
                ->default(0);

            // Létrehozás és módosítás időpontja
            $table->timestamps();

            // Kapcsolat a cards táblával
            $table->foreign('card_id')
                ->references('card_id')
                ->on('cards')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            // A galéria lekérdezésének gyorsítása
            $table->index(['card_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_images');
    }
};
