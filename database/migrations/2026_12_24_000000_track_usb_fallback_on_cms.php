<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cms', fn (Blueprint $table) => $table->boolean('usb_fallback')->default(false));
    }

    public function down(): void
    {
        Schema::table('cms', fn (Blueprint $table) => $table->dropColumn('usb_fallback'));
    }
};
