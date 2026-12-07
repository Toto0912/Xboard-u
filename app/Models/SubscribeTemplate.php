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

    public const DEFAULT_FILES = [
        'singbox' => 'default.sing-box.json',
        'clash' => 'default.clash.yaml',
        'clashmeta' => 'default.clashmeta.yaml',
        'stash' => 'default.clashmeta.yaml',
        'surge' => 'default.surge.conf',
        'surfboard' => 'default.surfboard.conf',
    ];

    private const CACHE_PREFIX = 'subscribe_template:state:v2.4.8-r2:';

    public static function state(string $name): array
    {
        return Cache::store('redis')->remember(self::CACHE_PREFIX . $name, 3600, function () use ($name) {
            $stored = self::where('name', $name)->value('content');
            if (isset(self::DEFAULT_FILES[$name]) && trim((string) $stored) === '') {
                return ['source' => 'default', 'text' => file_get_contents(resource_path('rules/' . self::DEFAULT_FILES[$name]))];
            }
            return ['source' => 'custom', 'text' => $stored];
        });
    }

    public static function getContent(string $name): ?string
    {
        return self::state($name)['text'];
    }

    public static function setContent(string $name, ?string $content): void
    {
        if (trim((string) $content) === '') {
            $content = null;
        }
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
        if ($name === 'loon') {
            Cache::store('redis')->forget(\App\Support\LoonTemplate::CACHE_KEY);
            Cache::store('redis')->forget('subscribe_template:loon:remote-nodes:v2');
        }
        Cache::store('redis')->forget('subscribe_template:v20261114:' . $name);
        Cache::store('redis')->forget(self::CACHE_PREFIX . $name);
    }
}
