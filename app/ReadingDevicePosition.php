<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * One device's last place in a series — one row per (reader, novel, device;
 * '' = no device id). Written and read through App\Services\ReadingPositions
 * (record(), furthest()).
 */
class ReadingDevicePosition extends Model
{
    protected $fillable = ['user_id', 'novel_id', 'device_id', 'device_name', 'novel_chapter_id', 'progress', 'recorded_at'];

    protected $casts = [
        'user_id' => 'integer',
        'novel_id' => 'integer',
        'novel_chapter_id' => 'integer',
        'progress' => 'integer',
        'recorded_at' => 'datetime',
    ];
}
