<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sensor_label_batches', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('endpoint', 64);
            $table->uuid('revision');
            $table->text('items');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sensor_label_batches');
    }
};
