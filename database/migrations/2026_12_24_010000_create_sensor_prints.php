<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sensor_prints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cm_id')->nullable()->constrained('cms')->cascadeOnDelete();
            $table->string('run', 64);
            $table->string('kind', 12);
            $table->unsignedTinyInteger('completed')->default(0);
            $table->string('automatic', 80)->nullable()->unique();
            $table->string('state', 16);
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['cm_id', 'run', 'kind']);
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sensor_prints');
    }
};
