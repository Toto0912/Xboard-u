<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CANONICAL = ['EPay', 'AlipayF2F', 'BTCPay', 'CoinPayments', 'MGate'];

    public function up(): void
    {
        $byKey = [];
        foreach (self::CANONICAL as $name) {
            $byKey[$this->key($name)] = $name;
        }

        $rows = DB::table('v2_payment')->select('id', 'payment')->get();
        foreach ($rows as $row) {
            $legacy = (string) $row->payment;
            $canonical = $byKey[$this->key($legacy)] ?? null;
            if ($canonical !== null && $canonical !== $legacy) {
                DB::table('v2_payment')->where('id', $row->id)->update(['payment' => $canonical]);
            }
        }
    }

    public function down(): void
    {
        // Historical gateway identifiers are normalized in place; no reversal.
    }

    private function key(string $method): string
    {
        return strtolower((string) preg_replace('/[\s_-]+/', '', trim($method)));
    }
};
