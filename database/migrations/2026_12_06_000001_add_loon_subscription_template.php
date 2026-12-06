<?php

use App\Models\SubscribeTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        SubscribeTemplate::firstOrCreate(['name' => 'loon'], ['content' => null]);
    }

    public function down(): void
    {
        // Older versions ignore this row. Preserve the administrator's template.
    }
};

