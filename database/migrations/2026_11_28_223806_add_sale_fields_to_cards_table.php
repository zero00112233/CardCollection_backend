
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table) {

            $table->boolean('is_for_sale')
                ->default(false);

            $table->decimal('price', 12, 2)
                ->nullable();

            $table->char('currency', 3)
                ->default('HUF');

        });
    }

    public function down(): void
    {
        Schema::table('cards', function (Blueprint $table) {

            $table->dropColumn([
                'is_for_sale',
                'price',
                'currency',
            ]);

        });
    }
};
