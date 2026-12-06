<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_subscribe_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique()->comment('Template key, e.g. singbox, clash');
            $table->mediumText('content')->nullable()->comment('Template content');
            $table->timestamps();
        });

        $this->seedDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_subscribe_templates');
    }

    private function seedDefaults(): void
    {
        // Import any legacy custom file. A null row follows the bundled default.
        $protocols = [
            'singbox' => [
                'resources/rules/custom.sing-box.json',
            ],
            'clash' => [
                'resources/rules/custom.clash.yaml',
            ],
            'clashmeta' => [
                'resources/rules/custom.clashmeta.yaml',
                'resources/rules/custom.clash.yaml',
            ],
            'stash' => [
                'resources/rules/custom.stash.yaml',
                'resources/rules/custom.clash.yaml',
            ],
            'surge' => [
                'resources/rules/custom.surge.conf',
            ],
            'surfboard' => [
                'resources/rules/custom.surfboard.conf',
            ],
        ];

        foreach ($protocols as $name => $fileFallbacks) {
            $existing = DB::table('v2_settings')
                ->where('name', "subscribe_template_{$name}")
                ->value('value');

            if ($existing !== null && $existing !== '') {
                $content = $existing;
            } else {
                $content = null;
                foreach ($fileFallbacks as $file) {
                    $path = base_path($file);
                    if (File::exists($path)) {
                        $content = File::get($path);
                        break;
                    }
                }
            }

            DB::table('v2_subscribe_templates')->insert([
                'name' => $name,
                'content' => $content,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Clean up old entries from v2_settings
        DB::table('v2_settings')
            ->where('name', 'like', 'subscribe_template_%')
            ->delete();
    }
};
