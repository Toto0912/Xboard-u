<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Older installations stored copies of the bundled files as overrides.
        // Match only the shipped bytes, allowing checkout line-ending differences.
        $previous = [
            'singbox' => '88d3550fd24b5edf1508cd84d670be67ca0302c9121083122025d068d9cd9e47',
            'clash' => '08d1041a2dc858864fcf0bc67efda9a916598b7e4be348b9504b0dcb0b3358f1',
            'clashmeta' => '8056ceff575ed553f1edc1a0cf48f578fd5eb77feec00a5a972f58fe8a98b363',
            'surge' => '26395bf0d4f45619cdbe7b6419bde4b41d65c3106576313fb1da83ecb80c7804',
            'surfboard' => 'f57e3309c026693519d28688e8ed1271ddab3dc085b35b083ecc60f6c001e474',
            'stash' => '8056ceff575ed553f1edc1a0cf48f578fd5eb77feec00a5a972f58fe8a98b363',
        ];
        DB::transaction(function () use ($previous) {
            foreach ($previous as $name => $digest) {
                $row = DB::table('v2_subscribe_templates')->where('name', $name)->lockForUpdate()->first();
                if ($row && $row->content !== null && hash('sha256', str_replace("\r\n", "\n", $row->content)) === $digest) {
                    DB::table('v2_subscribe_templates')->where('id', $row->id)->update(['content' => null]);
                }
            }
        });
    }

    public function down(): void
    {
        // A data migration cannot infer which defaults an administrator has since edited.
    }
};
