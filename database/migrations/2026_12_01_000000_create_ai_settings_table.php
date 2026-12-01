<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Satu baris saja: pengaturan AI berlaku untuk semua unit.
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->default('anthropic'); // anthropic | custom (kompatibel OpenAI)
            $table->string('base_url')->nullable(); // hanya untuk provider custom
            $table->text('api_key')->nullable(); // terenkripsi (cast di model)
            $table->string('model');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_settings');
    }
};
