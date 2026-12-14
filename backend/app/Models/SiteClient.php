<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/** A website that may call the API with its own secret key. */
class SiteClient extends Model
{
    protected $guarded = [];

    protected $hidden = ['key_hash', 'refresh_secret'];

    protected function casts(): array
    {
        return ['portal' => 'boolean', 'active' => 'boolean', 'last_used_at' => 'datetime'];
    }

    /** [the client, its key]. The key is shown this once: only its hash is kept. */
    public static function make(string $name, bool $portal, ?string $refreshUrl = null): array
    {
        $key = 'sfk_'.Str::random(48);
        $c = static::create(['name' => $name, 'portal' => $portal] + static::keyColumns($key) + static::refreshColumns($refreshUrl));

        return [$c, $key];
    }

    /** a new key for the same website; the old one stops at once */
    public function newKey(): string
    {
        $key = 'sfk_'.Str::random(48);
        $this->update(static::keyColumns($key));

        return $key;
    }

    private static function keyColumns(string $key): array
    {
        return ['key_hash' => hash('sha256', $key), 'key_start' => substr($key, 0, 10)];
    }

    public static function refreshColumns(?string $url): array
    {
        return $url ? ['refresh_url' => $url, 'refresh_secret' => Crypt::encryptString(Str::random(40))] : ['refresh_url' => null, 'refresh_secret' => null];
    }

    public function refreshSecret(): ?string
    {
        return $this->refresh_secret ? Crypt::decryptString($this->refresh_secret) : null;
    }

    public static function findByKey(?string $key): ?self
    {
        return $key ? static::where('key_hash', hash('sha256', $key))->where('active', true)->first() : null;
    }
}
