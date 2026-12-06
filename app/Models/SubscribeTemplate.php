<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SubscribeTemplate extends Model
{
    protected $table = 'v2_subscribe_templates';
    protected $guarded = [];
    protected $casts = [
        'name' => 'string',
        'content' => 'string',
    ];

    // A new generation avoids stale defaults when Docker migrates before its
    // bundled Redis starts. Custom template content remains in the database.
    private static string $cachePrefix = 'subscribe_template:v20261114:';

    public static function getContent(string $name): ?string
    {
        $cacheKey = self::$cachePrefix . $name;

        return Cache::store('redis')->remember($cacheKey, 3600, function () use ($name) {
            return self::where('name', $name)->value('content');
        });
    }

    public static function setContent(string $name, ?string $content): void
    {
        self::updateOrCreate(
            ['name' => $name],
            ['content' => $content]
        );
        self::flushCache($name);
    }

    public static function getAllContents(): array
    {
        return self::pluck('content', 'name')->toArray();
    }

    public static function flushCache(string $name): void
    {
        if ($name === 'loon') Cache::store('redis')->forget(\App\Support\LoonTemplate::CACHE_KEY);
        Cache::store('redis')->forget(self::$cachePrefix . $name);
    }
}
