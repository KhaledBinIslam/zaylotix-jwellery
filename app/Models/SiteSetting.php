<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Singleton row (always id 1) for platform-wide settings: the platform logo shown in the admin console, and how many
 * days before a subscription ends the daily reminder starts (see SendPaymentReminders).
 */
class SiteSetting extends Model
{
    protected $fillable = ['logo_path', 'reminder_days'];

    protected $appends = ['logo_url'];

    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null);
    }

    public static function current(): self
    {
        // The default is passed explicitly, not left to the column's DB-level default: firstOrCreate()'s returned
        // in-memory instance never picks up a value that exists only because the database applied its own default on
        // insert, so the very first read after a fresh install would otherwise see `reminder_days` as null.
        return static::firstOrCreate(['id' => 1], ['reminder_days' => 3]);
    }
}
